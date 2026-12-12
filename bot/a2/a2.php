<?php
#_die();
return (new class {
    
    use Base;
    
    private $api;
    
    // ========= SINGLE ACCOUNT =========
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;
    
    private string $host = 'https://adcoins.cc';
    
    // ========= CẤU HÌNH YOUTUBE / PTC =========
    private bool $youtube_enabled = true;
    private int $ptc_time_limit = 900;
    
    private string $avisoUa = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
    
    // ========= FAUCET ROUND 35-55 LẦN MỖI CYCLE =========
    private int $faucet_round_min = 35;
    private int $faucet_round_max = 55;
    
    // ========= SLEEP 60-85s SAU MỖI FAUCET =========
    private int $claim_wait_min = 60;
    private int $claim_wait_max = 85;
    
    // ========= RÚT TIỀN THEO THỜI GIAN (20 - 75 PHÚT) =========
    private int $withdraw_time_min = 20;
    private int $withdraw_time_max = 120;
    private int $next_withdraw_time = 0;
    private int $withdraw_max = 5000;
    
    // ========= ERROR / FAILED =========
    private int $error_count = 0;
    private bool $failed = false;
    private string $fail_reason = '';
    
    public function __construct() {
        $this->api = onKeys();
        
        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua    = $this->acc['ua'] ?? Config::uagent('mobile');
        
        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");
        
        // Đặt bộ đếm thời gian rút tiền lần đầu
        $this->reset_withdraw_timer();
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "AdCoins.cc (PTC → Faucet → Time-based Withdraw)");
        $b->task2('info', "acc: {$this->mail}");
        $b->task2('info', "rút tiền: random {$this->withdraw_time_min}-{$this->withdraw_time_max} phút");
    }
    
    // ================== FLOW CHÍNH ==================
    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);
        
        while (true) {
            if ($this->failed) {
                echo "\n" . str_repeat("=", 60) . "\n";
                echo FGd['RED'] . " [✗] TÀI KHOẢN BỊ LOẠI — TOOL DỪNG LẠI!\n";
                echo FGd['YLW'] . "     → Mail   : {$this->mail}\n";
                echo FGd['RED'] . "     → Lý do  : {$this->fail_reason}\n";
                echo str_repeat("=", 60) . "\n";
                die();
            }
            
            // ---------- KIỂM TRA TIMER RÚT TIỀN (Trước khi vào PTC) ----------
            $this->check_and_execute_withdraw($ck);
            
            // ---------- [1] LOGIN VÀ KIỂM TRA ----------
            $login_res = $this->single_req(
                "{$this->host}/api.php", 'POST',
                ['action' => 'login', 'email' => $this->mail],
                $ck, "{$this->host}/", $this->ua, $this->proxy
            );
            $login_data = json_decode($login_res, true);
            
            if (isset($login_data['success']) && $login_data['success'] === true) {
                echo "\n" . FGd['GRN'] . " [✓] Đăng nhập THÀNH CÔNG!\n";
            } else {
                echo "\n" . FGd['RED'] . " [✗] Đăng nhập THẤT BẠI (hoặc bị Cloudflare chặn)\n";
            }
            
            // ---------- [2] XEM TẤT CẢ PTC ----------
            if ($this->youtube_enabled) {
                echo "\n" . str_repeat("═", 60) . "\n";
                echo FGd['CYN'] . " [PTC] Xem tất cả task YouTube...\n";
                $ptc = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit);
                
                if ($ptc > 0)       echo FGd['GRN'] . " [PTC] ✓ Hoàn thành {$ptc} task\n";
                elseif ($ptc === 0) echo FGd['YLW'] . " [PTC] Không có task nào khả dụng → quay lại faucet\n";
                else                echo FGd['RED'] . " [PTC] ✗ Lỗi tải task → quay lại faucet\n";
            }
            
            // ---------- [3] FAUCET ROUND ----------
            $round_target = rand($this->faucet_round_min, $this->faucet_round_max);
            echo "\n" . str_repeat("═", 60) . "\n";
            echo FGd['CYN'] . " [FAUCET] Round mới: {$round_target} lần claim\n";
            echo str_repeat("─", 60) . "\n";
            
            for ($i = 1; $i <= $round_target; $i++) {
                if ($this->failed) break;
                
                echo FGd['CYN'] . " [Faucet {$i}/{$round_target}] ";
                $result = $this->process_account();
                
                if ($this->failed) break;
                
                // ---------- KIỂM TRA TIMER RÚT TIỀN (Sau mỗi lần Faucet) ----------
                $this->check_and_execute_withdraw($ck);
                
                if ($result['status'] === 'success') {
                    $wait = rand($this->claim_wait_min, $this->claim_wait_max);
                } elseif ($result['status'] === 'cooldown') {
                    $wait = $result['wait'] ?? rand($this->claim_wait_min, $this->claim_wait_max);
                } else {
                    $wait = rand(10, 30);
                }
                
                if ($i < $round_target && $wait > 0) {
                    echo FGd['CYN'] . " [zZ] Nghỉ {$wait}s...\n";
                    sleep($wait);
                }
            }
            
            if ($this->failed) continue;
            echo "\n" . FGd['GRN'] . " [CYCLE] Hoàn thành round faucet → quay lại PTC...\n";
        }
    }
    
    // ========= HÀM KIỂM TRA VÀ RÚT TIỀN THEO THỜI GIAN =========
    private function check_and_execute_withdraw($ck) {
        if (time() >= $this->next_withdraw_time) {
            echo "\n" . str_repeat("★", 60) . "\n";
            echo FGd['YLW'] . " [⏰] ĐÃ ĐỦ THỜI GIAN CHỜ (" . ($this->withdraw_time_min) . "-" . ($this->withdraw_time_max) . " phút).\n";
            echo FGd['YLW'] . " [\$] TỰ ĐỘNG KÍCH HOẠT RÚT TIỀN...\n";
            echo str_repeat("★", 60) . "\n";
            
            $this->check_and_withdraw($this->mail, $this->proxy, $this->ua, $ck);
            
            // Reset lại bộ đếm thời gian cho lần tiếp theo
            $this->reset_withdraw_timer();
        } else {
            $remaining = $this->next_withdraw_time - time();
            $mins = floor($remaining / 60);
            if ($remaining <= 300 && $remaining > 295) {
                echo FGd['CYN'] . " [⏰] Còn khoảng {$mins} phút nữa sẽ tự động rút tiền...\n";
            }
        }
    }
    
    private function reset_withdraw_timer() {
        $random_mins = rand($this->withdraw_time_min, $this->withdraw_time_max);
        $this->next_withdraw_time = time() + ($random_mins * 60);
        echo FGd['CYN'] . " [⏰] Hẹn giờ rút tiền tiếp theo sau: {$random_mins} phút.\n";
    }
    
    // ========= XỬ LÝ 1 LẦN CLAIM =========
    private function process_account(): array {
        $ck = Config::cookie(md5($this->mail));
        
        $result = $this->single_claim($this->mail, $this->proxy, $this->ua, $ck);
        $wait_override = null;
        
        switch ($result['status']) {
            case 'success':
                $this->error_count = 0;
                echo FGd['GRN'] . " [+] Claim OK +{$result['amount']} AC\n";
                break;
            
            case 'cooldown':
                $this->error_count = 0;
                $wait_override = $result['wait'] ?? rand($this->claim_wait_min, $this->claim_wait_max);
                echo FGd['CYN'] . " [!] Cooldown (chờ {$wait_override}s).\n";
                break;
            
            case 'out_of_turns':
                $this->failed = true;
                $this->fail_reason = 'Hết lượt faucet hôm nay';
                echo FGd['RED'] . " [!] Hết lượt faucet hôm nay → DỪNG TOOL.\n";
                break;
            
            default:
                $this->error_count++;
                $reason = $result['reason'] ?? 'không rõ';
                if ($this->error_count >= 3) {
                    $this->failed = true;
                    $this->fail_reason = "Lỗi 3 lần liên tiếp ({$reason})";
                    echo FGd['RED'] . " [-] Lỗi lần {$this->error_count}/3 ({$reason}) → DỪNG TOOL.\n";
                } else {
                    echo FGd['RED'] . " [-] Lỗi lần {$this->error_count}/3 ({$reason}), tiếp tục thử.\n";
                    $wait_override = rand(10, 30);
                }
                break;
        }
        
        return ['status' => $result['status'], 'wait' => $wait_override];
    }
    
    // ============================================================
    // ============ PTC / YOUTUBE TASKS (aviso.bz) ================
    // ============================================================
    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        
        $page_headers = [
            'accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1',
            'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: document',
            'sec-fetch-mode: navigate',
            'sec-fetch-site: same-origin',
            'sec-fetch-user: ?1',
            'upgrade-insecure-requests: 1'
        ];
        
        $html = $this->single_req(
            "{$this->host}/youtubetasks", 'GET', null, $ck,
            "{$this->host}/youtubetasks", $this->avisoUa, $this->proxy, $page_headers
        );
        
        $hash = ''; $userId = ''; $userSig = ''; $apiKey = '';
        
        if (!empty($html)) {
            // 1. Tìm trong mã nguồn HTML thông thường
            if (preg_match('/["\']hash["\']\s*:\s*["\']([a-f0-9]{64})["\']/i', $html, $m)) $hash = $m[1];
            if (preg_match('/["\']userId["\']\s*:\s*["\']?(\d+)["\']?/i', $html, $m)) $userId = $m[1];
            if (preg_match('/["\']userSig["\']\s*:\s*["\']([^"\']+)["\']/i', $html, $m)) $userSig = $m[1];
            if (preg_match('/ak_[a-f0-9]{40}/i', $html, $m)) $apiKey = $m[0];

            // 2. Nếu thất bại, thử bóc tách từ JSON của Next.js (__NEXT_DATA__)
            if (empty($hash) || empty($userId) || empty($userSig)) {
                if (preg_match('/<script id="__NEXT_DATA__" type="application\/json">(.*?)<\/script>/is', $html, $m)) {
                    $json_data = json_decode($m[1], true);
                    if (is_array($json_data)) {
                        $found = $this->searchTokenInArray($json_data, ['hash', 'userId', 'userSig', 'apiKey']);
                        if (!empty($found['hash'])) $hash = $found['hash'];
                        if (!empty($found['userId'])) $userId = $found['userId'];
                        if (!empty($found['userSig'])) $userSig = $found['userSig'];
                        if (!empty($found['apiKey'])) $apiKey = $found['apiKey'];
                    }
                }
            }
        }
        
        if (empty($hash) || empty($userId) || empty($userSig)) {
            echo FGd['RED'] . " [PTC] Không có Token. Dừng PTC.\n";
            return -1;
        }
        
        // Identify
        $fpSeed = md5($this->mail);
        $identifyPayload = [
            "hash" => $hash, "ip" => null, "userAgent" => $this->avisoUa,
            "fingerprint" => [
                "fp"        => $fpSeed,
                "hashFont"  => md5($fpSeed . 'font'),
                "langs"     => "vi-VN, vi, fr-FR, fr, en-US, en",
                "timezone"  => "Asia/Saigon",
                "platform"  => "Linux armv81",
                "gpu"       => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen"    => "360x806",
                "memory"    => 4,
                "cpuCores"  => 8
            ]
        ];
        $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/identify', $identifyPayload, $apiKey, $ck);
        
        // Available Tasks
        $res = $this->avisoGet(
            "https://aviso.bz/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81",
            $apiKey, $ck
        );
        
        $taskIds = [];
        if (is_array($res)) {
            foreach (['ads', 'like', 'sub'] as $cat) {
                if (isset($res[$cat]) && is_array($res[$cat])) {
                    foreach ($res[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id'       => $task['id'],
                                'type'     => $task['type'] ?? $cat,
                                'duration' => (int)($task['duration'] ?? 10)
                            ];
                        }
                    }
                }
            }
        }
        
        if (empty($taskIds)) return 0;
        
        $total = count($taskIds);
        echo FGd['CYN'] . " [PTC] Tìm thấy {$total} task\n";
        
        $done = 0;
        $failCount = 0;
        
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration  = $taskData['duration'];
            $estimated = $duration + 5;
            
            if (microtime(true) + $estimated > $deadline) {
                echo FGd['YLW'] . " [PTC] Sắp hết giờ, dừng tại task {$num}/{$total}\n";
                break;
            }
            
            // Start
            $startPayload = [
                "taskId"   => (int)$taskData['id'],
                "hash"     => $hash,
                "type"     => $taskData['type'],
                "platform" => "Linux armv81",
                "userId"   => (string)$userId,
                "userSig"  => $userSig
            ];
            $startRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/start', $startPayload, $apiKey, $ck);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [PTC] Task {$num}/{$total} - Start fail: " . json_encode($startRes) . "\n";
                $failCount++;
                if ($failCount >= 3) {
                     echo FGd['RED'] . " [PTC] Fail 3 task liên tiếp, dừng PTC!\n";
                     break;
                }
                continue;
            }
            $failCount = 0;
            
            $attemptId = $startRes['attemptId'];
            
            // Timer Start
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'start'], $apiKey, $ck);
            
            // Watch Time
            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [PTC] Task {$num}/{$total} - Chờ {$j}s...  " . RSET;
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";
            
            // Timer Complete
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $apiKey, $ck);
            
            // Timer Check
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'check'], $apiKey, $ck);
            
            // Complete
            $completeRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/complete',
                ['attemptId' => $attemptId], $apiKey, $ck);
            
            if (isset($completeRes['earned'])) {
                echo FGd['GRN'] . " [PTC] Task {$num}/{$total} - OK (+{$completeRes['earned']})\n";
                $done++;
            } else {
                $err = $completeRes['error'] ?? $completeRes['message'] ?? 'unknown';
                echo FGd['RED'] . " [PTC] Task {$num}/{$total} - Fail ({$err})\n";
            }
            _sle(1);
        }
        
        return $done;
    }

    // Hàm đệ quy tìm Token trong cục JSON (Next.js)
    private function searchTokenInArray($array, $keys) {
        $results = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($array));
        foreach ($iterator as $key => $value) {
            if (in_array($key, $keys) && is_string($value)) {
                $results[$key] = $value;
            }
        }
        return $results;
    }
    
    private function avisoGet($url, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en',
            "origin: {$this->host}", "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($url, 'GET', null, $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers);
        return json_decode($res, true) ?: ['error' => 'parse_fail'];
    }
    
    private function avisoPost($url, $payload, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', 'content-type: application/json',
            "origin: {$this->host}", "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers);
        return json_decode($res, true) ?: ['error' => 'parse_fail'];
    }
    
    // ========= RÚT TIỀN (ĐÃ FIX REGEX SỐ DƯ VÀ COIN) =========
    private function check_and_withdraw($mail, $proxy, $ua, $ck): bool {
        $withdraw_url = "{$this->host}/withdraw";
        $html = $this->single_req($withdraw_url, 'GET', null, $ck, "{$this->host}/dashboard", $ua, $proxy);
        
        $balance = 0;
        $balance_raw_str = 'Không tìm thấy';
        
        // 1. SỬA LỖI REGEX: Thêm dấu phẩy (,) vào bộ lọc để bắt được số 2,610
        if (preg_match('/(?:BALANCE|Balance|balance)[^\d]*([\d\.,]+)/is', $html, $m)) {
            $balance_raw_str = trim($m[1]);
            $balance_str = $balance_raw_str;
            
            // Xử lý định dạng số (Ví dụ: 2,610.00 hoặc 2.610,00)
            if (strpos($balance_str, ',') !== false && strpos($balance_str, '.') !== false) {
                if (strrpos($balance_str, ',') > strrpos($balance_str, '.')) {
                    $balance_str = str_replace('.', '', $balance_str);
                    $balance_str = str_replace(',', '.', $balance_str);
                } else {
                    $balance_str = str_replace(',', '', $balance_str);
                }
            } else {
                // Nếu chỉ có dấu phẩy, xóa nó đi để thành số nguyên (2,610 -> 2610)
                $balance_str = str_replace(',', '', $balance_str);
            }
            $balance = (float)$balance_str;
        }
        
        // 2. THÊM LOG: In ra số dư thực tế đọc được từ web để dễ kiểm tra
        echo FGd['CYN'] . " [*] Số dư quét từ HTML: {$balance_raw_str} → Số dư chuẩn: " . number_format($balance, 2) . " AC\n";
        
        if ($balance <= 0) {
            echo FGd['RED'] . " [-] Balance = 0 → không rút được (lỗi server hoặc chưa có tiền).\n";
            return false;
        }
        
        // Rút toàn bộ số dư hiện có (tối đa withdraw_max)
        $amount = round(min($balance, $this->withdraw_max - 0.01), 2);
        $withdraw_amount = number_format($amount, 2, '.', '');
        $pct_actual = round(($amount / $balance) * 100, 2);
        
        // 3. SỬA LỖI INVALID CRYPTO: Đổi 'tether' thành 'usdt'
        $cryptos = ['ltc', 'usdt', 'trx', 'sol', 'doge', 'bnb', 'pol', 'ton'];
        $random_crypto = $cryptos[array_rand($cryptos)];
        
        echo FGd['YLW'] . " [\$] Chuẩn bị rút {$withdraw_amount} AC ({$pct_actual}%) → " . strtoupper($random_crypto) . "...\n";
        
        $cap_data = $this->process_captcha($withdraw_url, $ck, $ua, $proxy);
        if (!$cap_data) {
            echo FGd['RED'] . " [-] Không giải được captcha\n";
            return false;
        }
        
        $payload = [
            'action' => 'withdraw', 'amount' => $withdraw_amount,
            'crypto' => $random_crypto,
            'n1_token' => $cap_data['token'], 'n1_answer' => 'verified'
        ];
        
        $res  = $this->single_req("{$this->host}/api.php", 'POST', $payload, $ck, $withdraw_url, $ua, $proxy);
        $data = json_decode($res, true);
        
        if (isset($data['success']) && $data['success'] === true) {
            echo FGd['GRN'] . " [\$] RÚT THÀNH CÔNG {$withdraw_amount} AC → " . strtoupper($random_crypto) . "!\n";
            return true;
        }
        
        $msg = $data['message'] ?? 'Không rõ lỗi';
        echo FGd['RED'] . " [-] Rút thất bại: {$msg}\n";
        return false;
    }
    
    // ========= CAPTCHA =========
    private function process_captcha(string $page_url, string $ck, string $ua, ?string $proxy): ?array {
        $gen_url = "{$this->host}/captcha/generate.php";
        $gen_headers = [
            'Accept: */*', 'Content-Length: 0',
            "Origin: {$this->host}", "Referer: {$page_url}",
            'Sec-Fetch-Dest: empty', 'Sec-Fetch-Mode: cors', 'Sec-Fetch-Site: same-origin'
        ];
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $gen_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $gen_headers);
        if ($ck) { curl_setopt($ch, CURLOPT_COOKIEJAR, $ck); curl_setopt($ch, CURLOPT_COOKIEFILE, $ck); }
        if ($ua) curl_setopt($ch, CURLOPT_USERAGENT, $ua);
        if (!empty($proxy)) {
            $parsed = parse_url($proxy);
            if ($parsed && isset($parsed['host'])) {
                curl_setopt($ch, CURLOPT_PROXY, $parsed['host'] . ':' . ($parsed['port'] ?? 80));
                if (isset($parsed['user'])) curl_setopt($ch, CURLOPT_PROXYUSERPWD, $parsed['user'] . ':' . ($parsed['pass'] ?? ''));
            }
        }
        $res = curl_exec($ch);
        $header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $header_str = substr($res, 0, $header_size);
        $body_str = substr($res, $header_size);
        @curl_close($ch);
        
        $cap_token = ''; $cap_image = '';
        if (preg_match('/[a-f0-9]{64}/i', $header_str . $body_str, $m)) $cap_token = $m[0];
        if (strpos($body_str, 'IHDR') !== false || strpos($body_str, 'JFIF') !== false) {
            $cap_image = base64_encode($body_str);
        } else {
            $cap_data = json_decode($body_str, true);
            if (isset($cap_data['image'])) $cap_image = $cap_data['image'];
            if (isset($cap_data['token'])) $cap_token = $cap_data['token'];
        }
        if (empty($cap_token) || empty($cap_image)) return null;
        
        $solution = Solve::img($this->api, $this->host, 'upside', $cap_image);
        
        $x = 0; $y = 0;
        if (is_array($solution) && isset($solution[0]['x'])) {
            $x = (int)$solution[0]['x']; $y = (int)$solution[0]['y'];
        } elseif (preg_match('/x=(\d+)\s*,\s*y=(\d+)/i', (string)$solution, $m)) {
            $x = (int)$m[1]; $y = (int)$m[2];
        } elseif (isset($solution['x'])) {
            $x = (int)$solution['x']; $y = (int)$solution['y'];
        } else {
            return null;
        }
        
        $verify_payload = json_encode(['token' => $cap_token, 'answer' => 'click', 'click_x' => $x, 'click_y' => $y]);
        $verify_headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/plain, */*',
            "Origin: {$this->host}", "Referer: {$page_url}"
        ];
        $verify_res  = $this->single_req("{$this->host}/captcha/verify.php", 'POST', $verify_payload, $ck, $page_url, $ua, $proxy, $verify_headers);
        $verify_data = json_decode($verify_res, true);
        
        if (!isset($verify_data['success']) || !$verify_data['success']) return null;
        return ['token' => $cap_token];
    }
    
    private function single_claim(string $mail, ?string $proxy, string $ua, string $ck): array {
        $this->single_req("{$this->host}/api.php", 'POST', ['action' => 'login', 'email' => $mail], $ck, "{$this->host}/", $ua, $proxy);
        
        $faucet_url = "{$this->host}/faucet";
        $this->single_req($faucet_url, 'GET', null, $ck, "{$this->host}/dashboard", $ua, $proxy);
        
        $cap_data = $this->process_captcha($faucet_url, $ck, $ua, $proxy);
        if (!$cap_data) return ['status' => 'error', 'reason' => 'Không giải được Captcha'];
        
        $claim_payload = ['action' => 'claim', 'n1_token' => $cap_data['token'], 'n1_answer' => 'verified'];
        $claim_res  = $this->single_req("{$this->host}/api.php", 'POST', $claim_payload, $ck, $faucet_url, $ua, $proxy);
        $claim_data = json_decode($claim_res, true);
        
        if (isset($claim_data['success']) && $claim_data['success'] === true) {
            $amount = $claim_data['reward'] ?? $claim_data['amount'] ?? '10';
            return ['status' => 'success', 'amount' => $amount];
        }
        
        if (isset($claim_data['message'])) {
            if (stripos($claim_data['message'], 'wait') !== false || stripos($claim_data['message'], 'cooldown') !== false) {
                if (preg_match('/(\d+)/', $claim_data['message'], $m)) return ['status' => 'cooldown', 'wait' => (int)$m[1]];
                return ['status' => 'cooldown'];
            }
            if (stripos($claim_data['message'], 'limit') !== false || stripos($claim_data['message'], 'exceeded') !== false) {
                return ['status' => 'out_of_turns'];
            }
            return ['status' => 'error', 'reason' => $claim_data['message']];
        }
        
        return ['status' => 'error', 'reason' => 'Không rõ kết quả Claim'];
    }
    
    private function single_req($url, $method, $payload, $ck, $ref, $ua, $proxy, $headers = null) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        
        if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($ck) { curl_setopt($ch, CURLOPT_COOKIEJAR, $ck); curl_setopt($ch, CURLOPT_COOKIEFILE, $ck); }
        if ($ua) curl_setopt($ch, CURLOPT_USERAGENT, $ua);
        if ($ref) curl_setopt($ch, CURLOPT_REFERER, $ref);
        
        if (!empty($proxy)) {
            $parsed = parse_url($proxy);
            if ($parsed && isset($parsed['host'])) {
                curl_setopt($ch, CURLOPT_PROXY, $parsed['host'] . ':' . ($parsed['port'] ?? 80));
                if (isset($parsed['user'])) curl_setopt($ch, CURLOPT_PROXYUSERPWD, $parsed['user'] . ':' . ($parsed['pass'] ?? ''));
            }
        }
        
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($payload) ? http_build_query($payload) : $payload);
        }
        
        $res = curl_exec($ch);
        @curl_close($ch);
        return $res;
    }
})->exec();