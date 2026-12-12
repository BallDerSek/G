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
    private string $batchStatePath;
    
    // ========= CẤU HÌNH YOUTUBE / PTC =========
    private bool $youtube_enabled = true;
    private int $ptc_time_limit = 900;
    
    // TOKEN CẤU HÌNH TAY (Lấy từ Network)
    private string $manual_hash    = 'b6d622bbd3ce298fee47b5ed4e72b58bc190aca5d6109dd1c89eefd00569fd6d';
    private string $manual_userId  = '37754';
    private string $manual_userSig = 'b7e16e02e9a283df118d7408601d01fa0a0851a471c2ba9f3888c267c19413f9';
    private string $manual_apiKey  = 'ak_e443aaa3f9890a3bb00a3c137f2e5776266757d6';
    
    // Ép cứng UA này cho riêng Aviso.bz để không bị lệch với userSig
    private string $avisoUa = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
    
    // ========= FAUCET ROUND 35-55 LẦN MỖI CYCLE =========
    private int $faucet_round_min = 35;
    private int $faucet_round_max = 55;
    
    // ========= SLEEP 60-85s SAU MỖI FAUCET =========
    private int $claim_wait_min = 60;
    private int $claim_wait_max = 85;
    
    // ========= BATCH RÚT 50-160 LẦN FAUCET =========
    private int $batch_min = 50;
    private int $batch_max = 160;
    private int $withdraw_max = 5000;
    
    private int $batch_target = 0;
    private int $batch_count  = 0;
    private int $batch_number = 1;
    
    // ========= ERROR / FAILED =========
    private int $error_count = 0;
    private int $withdraw_fail_streak = 0;
    private bool $failed = false;
    private string $fail_reason = '';
    
    public function __construct() {
        $this->api = onKeys();
        $this->batchStatePath = __DIR__ . '/batch_state.json';
        
        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua    = $this->acc['ua'] ?? Config::uagent('mobile');
        
        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");
        
        $this->_init();
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "AdCoins.cc (PTC → Faucet Round → repeat)");
        $b->task2('info', "acc: {$this->mail}");
    }
    
    // ================== FLOW CHÍNH ==================
    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);
        
        while (true) {
            if ($this->failed) {
                echo "\n" . str_repeat("=", 60) . "\n";
                echo FGd['RED'] . " [✗] TÀI KHOẢN BỊ LOẠI — TOOL DỪNG LẠI!\n";
                echo FGd['YEL'] . "     → Mail   : {$this->mail}\n";
                echo FGd['RED'] . "     → Lý do  : {$this->fail_reason}\n";
                echo str_repeat("=", 60) . "\n";
                die();
            }
            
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
    
    // ========= XỬ LÝ 1 LẦN CLAIM =========
    private function process_account(): array {
        $ck = Config::cookie(md5($this->mail));
        echo FGd['CYN'] . "Đợt {$this->batch_number}: {$this->batch_count}/{$this->batch_target}\n";
        
        $result = $this->single_claim($this->mail, $this->proxy, $this->ua, $ck);
        $wait_override = null;
        
        switch ($result['status']) {
            case 'success':
                $this->error_count = 0;
                $this->batch_count++;
                
                $pct_done = round(($this->batch_count / $this->batch_target) * 100, 1);
                echo FGd['GRN'] . " [+] Claim OK +{$result['amount']} AC | Đợt {$this->batch_number}: {$this->batch_count}/{$this->batch_target} ({$pct_done}%)\n";
                
                if ($this->batch_count >= $this->batch_target) {
                    echo FGd['YEL'] . " [\$] ĐỦ {$this->batch_target} faucet → RÚT TIỀN đợt {$this->batch_number}\n";
                    $ok = $this->check_and_withdraw($this->mail, $this->proxy, $this->ua, $ck);
                    
                    if ($ok) {
                        $this->withdraw_fail_streak = 0;
                        $this->batch_number++;
                        $this->batch_count  = 0;
                        $this->batch_target = rand($this->batch_min, $this->batch_max);
                        $this->save_batch_state();
                        echo FGd['CYN'] . " [*] Sang đợt {$this->batch_number} (mục tiêu {$this->batch_target} faucet)\n";
                    } else {
                        $this->withdraw_fail_streak++;
                        if ($this->withdraw_fail_streak >= 5) {
                            echo FGd['RED'] . " [!] Rút fail 5 lần liên tiếp → FORCE reset batch\n";
                            $this->withdraw_fail_streak = 0;
                            $this->batch_number++;
                            $this->batch_count  = 0;
                            $this->batch_target = rand($this->batch_min, $this->batch_max);
                            $this->save_batch_state();
                        } else {
                            echo FGd['RED'] . " [!] Rút thất bại lần {$this->withdraw_fail_streak}/5 → giữ counter\n";
                        }
                    }
                } else {
                    $this->save_batch_state();
                }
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
        
        // [CẬP NHẬT] Ép cứng UA và header chuẩn xác 100%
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
            if (preg_match('/["\']hash["\']\s*:\s*["\']([a-f0-9]{64})["\']/i', $html, $m)) $hash = $m[1];
            if (preg_match('/["\']userId["\']\s*:\s*["\']?(\d+)["\']?/i', $html, $m)) $userId = $m[1];
            if (preg_match('/["\']userSig["\']\s*:\s*["\']([^"\']+)["\']/i', $html, $m)) $userSig = $m[1];
            if (preg_match('/ak_[a-f0-9]{40}/i', $html, $m)) $apiKey = $m[0];
        }
        
        if (empty($hash) || empty($userId) || empty($userSig) || empty($apiKey)) {
            echo FGd['YLW'] . " [PTC] Regex thất bại. Dùng Token cấu hình tay...\n";
            $hash    = $this->manual_hash;
            $userId  = $this->manual_userId;
            $userSig = $this->manual_userSig;
            $apiKey  = $this->manual_apiKey;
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
            
            // [BƯỚC 1]: Start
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
                     echo FGd['RED'] . " [PTC] Fail 3 task liên tiếp (Token có thể đã hết hạn), dừng PTC!\n";
                     break;
                }
                continue;
            }
            $failCount = 0;
            
            $attemptId = $startRes['attemptId'];
            
            // [BƯỚC 2]: Timer Start
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'start'], $apiKey, $ck);
            
            // [BƯỚC 3]: Watch Time
            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [PTC] Task {$num}/{$total} - Chờ {$j}s...  " . RSET;
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";
            
            // [BƯỚC 4]: Timer Complete
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $apiKey, $ck);
            
            // [BƯỚC 5]: Timer Check
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status',
                ['attemptId' => $attemptId, 'action' => 'check'], $apiKey, $ck);
            
            // [BƯỚC 6]: Complete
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
    
    private function avisoGet($url, $apiKey, $ck) {
        // Cập nhật Header chuẩn xác như cURL của bạn
        $headers = [
            'accept: */*', 
            'accept-language: en',
            "origin: {$this->host}", 
            "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1', 
            'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 
            'sec-fetch-mode: cors', 
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($url, 'GET', null, $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers);
        return json_decode($res, true) ?: ['error' => 'parse_fail'];
    }
    
    private function avisoPost($url, $payload, $apiKey, $ck) {
        // Cập nhật Header chuẩn xác như cURL của bạn
        $headers = [
            'accept: */*', 
            'accept-language: en', 
            'content-type: application/json',
            "origin: {$this->host}", 
            "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1', 
            'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 
            'sec-fetch-mode: cors', 
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers);
        return json_decode($res, true) ?: ['error' => 'parse_fail'];
    }
    
    // ========= RÚT TIỀN =========
    private function check_and_withdraw($mail, $proxy, $ua, $ck): bool {
        $withdraw_url = "{$this->host}/withdraw";
        $html = $this->single_req($withdraw_url, 'GET', null, $ck, "{$this->host}/dashboard", $ua, $proxy);
        
        $balance = 0;
        if (preg_match('/BALANCE.*?>([\d\.]+)/is', $html, $m)) $balance = (float)$m[1];
        elseif (preg_match('/Balance.*?>([\d\.]+)/is', $html, $m)) $balance = (float)$m[1];
        
        echo FGd['CYN'] . " [*] Balance: {$balance} AC (không check min)\n";
        
        if ($balance <= 0) {
            echo FGd['RED'] . " [-] Balance = 0 → không rút được (lỗi server?)\n";
            return false;
        }
        
        $amount = round(min($balance, $this->withdraw_max - 0.01), 2);
        $withdraw_amount = number_format($amount, 2, '.', '');
        $pct_actual = round(($amount / $balance) * 100, 2);
        
        $cryptos = ['ltc', 'tether', 'trx', 'sol', 'doge', 'bnb', 'pol', 'ton'];
        $random_crypto = $cryptos[array_rand($cryptos)];
        
        echo FGd['YEL'] . " [\$] Rút {$withdraw_amount} AC ({$pct_actual}%) → " . strtoupper($random_crypto) . "...\n";
        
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
    
    // ========= PERSIST =========
    private function load_batch_state(): array {
        if (!file_exists($this->batchStatePath)) return [];
        $raw = @file_get_contents($this->batchStatePath);
        if ($raw === false) return [];
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
    
    private function save_batch_state(): void {
        @file_put_contents($this->batchStatePath, json_encode([
            'mail'    => $this->mail,
            'target'  => $this->batch_target,
            'count'   => $this->batch_count,
            'number'  => $this->batch_number,
            'updated' => date('Y-m-d H:i:s'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
    
    private function _init() {
        $state = $this->load_batch_state();
        
        if (!empty($state['mail']) && $state['mail'] === $this->mail
            && isset($state['target'], $state['count'], $state['number'])) {
            $this->batch_target = (int)$state['target'];
            $this->batch_count  = (int)$state['count'];
            $this->batch_number = (int)$state['number'];
            echo FGd['CYN'] . " [i] {$this->mail}: khôi phục đợt "
                . $this->batch_number . " ({$this->batch_count}/{$this->batch_target})\n";
        } else {
            $this->batch_target = rand($this->batch_min, $this->batch_max);
            $this->batch_count  = 0;
            $this->batch_number = 1;
        }
        
        $this->save_batch_state();
    }
})->exec();