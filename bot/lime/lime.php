<?php
#_die();
return (new class {
    
    use Base;
    
    private $api;
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;
    
    private string $host = 'https://limefaucet.com';
    private string $avisoHost = 'https://aviso.bz';
    
    private int $default_wait_min = 120;
    private int $default_wait_max = 125;
    
    private int $withdraw_time_min = 30;
    private int $withdraw_time_max = 30;
    private int $next_withdraw_time = 0;
    
    private int $error_count = 0;
    private bool $failed = false;
    private string $fail_reason = '';
    
    private bool $youtube_enabled = true;
    private int $ptc_time_limit = 900; // Giới hạn thời gian làm task Youtube mỗi lần (giây)
    
    public function __construct() {
        $this->api = onKeys();
        
        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua    = $this->acc['ua'] ?? 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
        
        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");
        
        $this->reset_withdraw_timer();
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "LimeFaucet.com (JWT Auth - Rotation Captcha)");
        $b->task2('info', "acc: {$this->mail}");
    }
    
    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);
        
        // Vòng lặp vô hạn bên ngoài (Đảm bảo đăng nhập lại nếu rớt mạng/session)
        while (true) {
            if ($this->failed) {
                echo "\n" . str_repeat("=", 60) . "\n";
                echo FGd['RED'] . " [✗] TÀI KHOẢN BỊ LOẠI — TOOL DỪNG LẠI!\n";
                echo FGd['YLW'] . "     → Mail   : {$this->mail}\n";
                echo FGd['RED'] . "     → Lý do  : {$this->fail_reason}\n";
                echo str_repeat("=", 60) . "\n";
                die();
            }
            
            $this->check_and_execute_withdraw($ck);
            
            // Đăng nhập
            $login_ok = $this->login($ck);
            if (!$login_ok) {
                echo FGd['RED'] . " [✗] Đăng nhập THẤT BẠI, thử lại sau 60s...\n";
                sleep(60);
                continue;
            }
            
            // Vòng lặp vô hạn bên trong (Luân phiên Youtube -> Faucet -> Youtube)
            while (true) {
                if ($this->failed) break; // Phá vỡ vòng lặp trong để thoát ra ngoài và die()
                
                // ==========================================
                // GIAI ĐOẠN 1: LÀM SẠCH TASK YOUTUBE
                // ==========================================
                if ($this->youtube_enabled) {
                    echo "\n" . str_repeat("═", 60) . "\n";
                    echo FGd['CYN'] . " [PTC] Kiểm tra và làm task YouTube...\n";
                    echo str_repeat("─", 60) . "\n";
                    
                    $ptc_done = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit);
                    
                    if ($ptc_done > 0) {
                        echo FGd['GRN'] . " [PTC] ✓ Hoàn thành {$ptc_done} task YouTube.\n";
                    } elseif ($ptc_done === 0) {
                        echo FGd['YLW'] . " [PTC] Không có task nào khả dụng.\n";
                    } else {
                        echo FGd['RED'] . " [PTC] Lỗi khi tải task.\n";
                    }
                }
                
                if ($this->failed) break;
                
                // ==========================================
                // GIAI ĐOẠN 2: CLAIM FAUCET
                // ==========================================
                echo "\n" . str_repeat("═", 60) . "\n";
                echo FGd['CYN'] . " [FAUCET] Bắt đầu Claim...\n";
                echo str_repeat("─", 60) . "\n";
                
                echo FGd['CYN'] . " [Faucet] ";
                $result = $this->process_account($ck);
                
                if ($this->failed) break;
                
                $this->check_and_execute_withdraw($ck);
                
                // Xử lý kết quả Claim
                if ($result['status'] === 'success') {
                    $wait = $result['wait'] ?? rand($this->default_wait_min, $this->default_wait_max);
                    echo FGd['GRN'] . " [+] Claim OK +{$result['amount']}\n";
                    
                    $me = $this->getProfile($ck);
                    if ($me && isset($me['balance'])) {
                        echo FGd['YLW'] . " [Balance] Số dư hiện tại: " . ($me['balance'] ?? $me['user']['balance'] ?? '0') . "\n";
                    }
                } elseif ($result['status'] === 'cooldown') {
                    $wait = $result['wait'] ?? rand($this->default_wait_min, $this->default_wait_max);
                    echo FGd['CYN'] . " [!] Cooldown (chờ {$wait}s)...\n";
                } else {
                    $wait = rand(15, 30);
                    echo FGd['RED'] . " [!] " . ($result['reason'] ?? 'Lỗi không xác định') . "\n";
                }
                
                // ==========================================
                // GIAI ĐOẠN 3: CHỜ ĐỢI THÔNG MINH (Vừa chờ Faucet vừa check Task)
                // ==========================================
                if ($wait > 0) {
                    $end_wait_time = time() + $wait;
                    
                    while (time() < $end_wait_time) {
                        $time_left = $end_wait_time - time();
                        
                        // Nếu bật Youtube và còn đủ thời gian để check (trên 10s)
                        if ($this->youtube_enabled && $time_left > 10) {
                            echo "\n" . FGd['CYN'] . " [PTC] Đang chờ Faucet (còn {$time_left}s). Kiểm tra task YouTube...\n";
                            
                            // Giới hạn thời gian làm task không vượt quá thời gian chờ
                            $ptc_done = $this->executeAllYouTubeTasks($ck, $time_left);
                            
                            if ($ptc_done > 0) {
                                echo FGd['GRN'] . " [PTC] ✓ Đã hoàn thành {$ptc_done} task trong lúc chờ.\n";
                            } else {
                                // Không có task, nghỉ 90s rồi check lại (đã sửa từ 15s -> 90s)
                                $sleep_time = min(90, $end_wait_time - time());
                                if ($sleep_time > 0) {
                                    echo FGd['CYN'] . " [zZ] Không có task mới, chờ Faucet... (Nghỉ {$sleep_time}s)\n";
                                    sleep($sleep_time);
                                }
                            }
                        } else {
                            // Không bật Youtube hoặc thời gian còn lại quá ít, chỉ ngủ (đã sửa từ 15s -> 90s)
                            $sleep_time = min(90, $end_wait_time - time());
                            if ($sleep_time > 0) {
                                echo "\r" . FGd['CYN'] . " [zZ] Đang chờ Faucet (còn {$time_left}s)...   " . RSET;
                                sleep($sleep_time);
                            }
                        }
                    }
                    echo "\n" . FGd['GRN'] . " [FAUCET] Đã hết thời gian chờ, quay lại Claim Faucet.\n";
                }
            }
        }
    }

    // ==========================================
    // PHẦN YOUTUBE TASKS
    // ==========================================

    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        
        $headers = [
            'accept: */*', 'content-type: application/json', "origin: {$this->host}", "referer: {$this->host}/youtube",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: same-origin'
        ];

        // 1. Gọi API lấy Identity
        $id_res = $this->single_req("{$this->host}/api/youtube/identity", 'GET', null, $ck, "{$this->host}/youtube", $this->ua, $this->proxy, $headers);
        $id_data = json_decode($id_res, true);

        $hash = $id_data['user_hash'] ?? $id_data['hash'] ?? $id_data['userHash'] ?? '';
        $userId = $id_data['user_id'] ?? $id_data['userId'] ?? $id_data['uid'] ?? $id_data['id'] ?? '';
        $userSig = $id_data['user_sig'] ?? $id_data['userSig'] ?? $id_data['sig'] ?? $id_data['signature'] ?? '';
        $apiKey = $id_data['api_key'] ?? $id_data['apiKey'] ?? '';
        
        if (empty($apiKey) && preg_match('/ak_[a-f0-9]{20,60}/i', $id_res, $m)) {
            $apiKey = $m[0];
        }

        // Fallback nếu lỗi
        if (empty($hash) || empty($userId) || empty($userSig) || empty($apiKey)) {
            $offers_res = $this->single_req("{$this->host}/api/watch/offers", 'GET', null, $ck, "{$this->host}/youtube", $this->ua, $this->proxy, $headers);
            
            if (empty($hash) && preg_match('/"user_hash"\s*:\s*"([^"]+)"/i', $offers_res, $m)) $hash = $m[1];
            if (empty($hash) && preg_match('/"hash"\s*:\s*"([^"]+)"/i', $offers_res, $m)) $hash = $m[1];
            if (empty($userId) && preg_match('/"user_id"\s*:\s*"?(\d+)"?/i', $offers_res, $m)) $userId = $m[1];
            if (empty($userId) && preg_match('/"userId"\s*:\s*"?(\d+)"?/i', $offers_res, $m)) $userId = $m[1];
            if (empty($userSig) && preg_match('/"user_sig"\s*:\s*"([^"]+)"/i', $offers_res, $m)) $userSig = $m[1];
            if (empty($userSig) && preg_match('/"userSig"\s*:\s*"([^"]+)"/i', $offers_res, $m)) $userSig = $m[1];
            if (empty($apiKey) && preg_match('/ak_[a-f0-9]{20,60}/i', $offers_res, $m)) $apiKey = $m[0];
        }

        if (empty($hash) || empty($userId) || empty($userSig) || empty($apiKey)) {
            echo FGd['RED'] . " [PTC] Lỗi: Thiếu Token xác thực (hash/uid/sig/key)\n";
            return -1;
        }
        
        // 2. Identify
        $fpSeed = md5($this->mail);
        $identifyPayload = [
            "hash" => $hash, "ip" => null, "userAgent" => $this->ua,
            "fingerprint" => [
                "fp" => $fpSeed, "hashFont" => md5($fpSeed . 'font'), "langs" => "vi", "timezone" => "Asia/Saigon",
                "platform" => "Linux armv81", "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen" => "360x806", "memory" => 4, "cpuCores" => 8
            ]
        ];
        $this->avisoPost("/api/v1/youtube/tasks/identify", $identifyPayload, $apiKey, $ck);
        
        // 3. Lấy danh sách Task
        $res = $this->avisoGet("/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81", $apiKey, $ck);

        $taskIds = [];
        $tasksList = $res['tasks'] ?? $res; 

        if (is_array($tasksList)) {
            foreach (['ads', 'like', 'sub'] as $cat) {
                if (isset($tasksList[$cat]) && is_array($tasksList[$cat])) {
                    foreach ($tasksList[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id' => $task['id'], 
                                'type' => $task['type'] ?? $cat, 
                                'duration' => (int)($task['duration'] ?? $task['timer'] ?? 5) 
                            ];
                        }
                    }
                }
            }
        }
        
        if (empty($taskIds)) return 0;
        
        $total = count($taskIds);
        echo FGd['CYN'] . " [PTC] Tìm thấy {$total} task khả dụng.\n";
        $done = 0; 
        $failCount = 0;
        
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration = $taskData['duration'];
            
            if (microtime(true) + $duration + 5 > $deadline) break;
            
            echo FGd['CYN'] . " [PTC {$num}/{$total}] Đang làm task ID: {$taskData['id']}...\n";
            
            $startPayload = [
                "taskId" => (int)$taskData['id'], "hash" => $hash, "type" => $taskData['type'],
                "platform" => "Linux armv81", "userId" => (string)$userId, "userSig" => $userSig
            ];
            $startRes = $this->avisoPost("/api/v1/youtube/tasks/start", $startPayload, $apiKey, $ck);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [PTC] Task {$num} - Start thất bại (Response: " . json_encode($startRes) . ")\n";
                if (++$failCount >= 3) break;
                continue;
            }
            $failCount = 0; 
            $attemptId = $startRes['attemptId'];
            
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'start'], $apiKey, $ck);
            
            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [PTC {$num}/{$total}] Đang xem... chờ {$j}s...  " . RSET;
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";
            
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $apiKey, $ck);
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'check'], $apiKey, $ck);
            
            $completeRes = $this->avisoPost("/api/v1/youtube/tasks/complete", ['attemptId' => $attemptId], $apiKey, $ck);
            
            if (isset($completeRes['earned']) || isset($completeRes['ok']) || isset($completeRes['success']) || (isset($completeRes['status']) && $completeRes['status'] == 'success')) {
                echo FGd['GRN'] . " [PTC {$num}/{$total}] ✓ Thành công!\n";
                $done++;
            } else {
                echo FGd['RED'] . " [PTC {$num}/{$total}] ✗ Lỗi chốt: " . json_encode($completeRes) . "\n";
            }
            _sle(1);
        }
        
        return $done;
    }

    private function avisoGet($path, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', "origin: {$this->host}", "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site', 'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($this->avisoHost . $path, 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode($res, true) ?: [];
    }
    
    private function avisoPost($path, $payload, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', 'content-type: application/json', "origin: {$this->host}", "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site', 'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($this->avisoHost . $path, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode($res, true) ?: [];
    }

    // ==========================================
    // PHẦN FAUCET & AUTH
    // ==========================================

    private function login($ck): bool {
        $this->single_req("{$this->host}/", 'GET', null, $ck, "{$this->host}/faucet", $this->ua, $this->proxy);
        $payload = json_encode(['email' => $this->mail, 'referral_code' => null]);
        $headers = [
            'accept: */*', 'content-type: application/json', "origin: {$this->host}", "referer: {$this->host}/",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: same-origin'
        ];
        $this->single_req("{$this->host}/api/auth/login", 'POST', $payload, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);

        $me = $this->getProfile($ck);
        if ($me && !isset($me['error']) && !isset($me['message'])) {
            $email = $me['email'] ?? ($me['user']['email'] ?? $this->mail);
            $balance = $me['balance'] ?? ($me['user']['balance'] ?? '0');
            echo FGd['GRN'] . " [✓] Đăng nhập thành công! (User: {$email} | Balance: {$balance})\n";
            return true;
        }
        return false;
    }

    private function getProfile($ck) {
        $headers = ['accept: */*', 'content-type: application/json', "referer: {$this->host}/"];
        $res = $this->single_req("{$this->host}/api/auth/me", 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode($res, true);
    }

    private function process_account($ck): array {
        $faucet_url = "{$this->host}/faucet";
        $headers = [
            'accept: */*', 'content-type: application/json', "origin: {$this->host}", "referer: {$faucet_url}",
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: same-origin'
        ];

        $ch_res = $this->single_req("{$this->host}/api/faucet/rotation-captcha/challenge", 'POST', '{}', $ck, $faucet_url, $this->ua, $this->proxy, $headers);
        $ch_data = json_decode($ch_res, true);

        if (!isset($ch_data['session_id'])) {
            return ['status' => 'error', 'reason' => 'Lỗi Challenge: ' . substr(strip_tags($ch_res), 0, 100)];
        }

        $session_id = $ch_data['session_id'];
        $bg_url = $this->host . '/captcha-lime.jpg';
        $piece_path = $ch_data['challenge']['image'] ?? '';
        $piece_url = '';
        
        if (!empty($piece_path)) {
            if (strpos($piece_path, 'http') === 0) {
                $piece_url = $piece_path;
            } else {
                $piece_url = $this->host . '/' . ltrim($piece_path, '/');
            }
        }

        if (empty($piece_url)) {
            return ['status' => 'error', 'reason' => 'Không tìm thấy URL mảnh ghép'];
        }

        $bg_b64 = '';
        $piece_b64 = '';

        $bg_raw = $this->single_req($bg_url, 'GET', null, $ck, $faucet_url, $this->ua, $this->proxy, ['accept: image/*']);
        if (strlen($bg_raw) > 500) $bg_b64 = base64_encode($bg_raw);

        $piece_raw = $this->single_req($piece_url, 'GET', null, $ck, $faucet_url, $this->ua, $this->proxy, ['accept: image/*']);
        if (strlen($piece_raw) > 500) $piece_b64 = base64_encode($piece_raw);

        if (empty($bg_b64) || empty($piece_b64)) {
            return ['status' => 'error', 'reason' => "Lỗi tải ảnh"];
        }

        $solution = Solve::img($this->api, $this->host, 'ttround', $bg_b64, ['task' => $piece_b64, 'json' => 1]);
        
        $solved_angle = 0;
        if (is_array($solution) && isset($solution['request'])) {
            $solved_angle = (int)$solution['request'];
        } elseif (is_array($solution) && isset($solution['angle'])) {
            $solved_angle = (int)$solution['angle'];
        } elseif (is_numeric($solution)) {
            $solved_angle = (int)$solution;
        } elseif (preg_match('/-?\d+/', (string)$solution, $m)) {
            $solved_angle = (int)$m[0];
        } else {
            $sol_str = is_array($solution) ? json_encode($solution) : (string)$solution;
            return ['status' => 'error', 'reason' => 'Xevil giải thất bại: ' . $sol_str];
        }

        $final_angle = $solved_angle;
        if ($final_angle < 0) {
            $final_angle = 360 + ($final_angle % 360);
        }
        $final_angle = $final_angle % 360;

        echo FGd['CYN'] . " [Góc: {$final_angle}°] → ";

        $verify_payload = json_encode(['session_id' => $session_id, 'angle' => $final_angle]);
        $verify_res = $this->single_req("{$this->host}/api/faucet/rotation-captcha/verify", 'POST', $verify_payload, $ck, $faucet_url, $this->ua, $this->proxy, $headers);
        $verify_data = json_decode($verify_res, true);

        $is_verify_ok = ($verify_data['ok'] ?? false) === true || ($verify_data['success'] ?? false) === true;

        if (!$is_verify_ok) {
            $err_msg = $verify_data['message'] ?? json_encode($verify_data);
            return ['status' => 'error', 'reason' => 'Verify fail: ' . $err_msg];
        }

        $captcha_token = $verify_data['token'] ?? $verify_data['captcha_token'] ?? '';
        if (empty($captcha_token)) {
            return ['status' => 'error', 'reason' => 'Không lấy được captcha_token'];
        }

        echo FGd['GRN'] . "OK → ";

        $client_payload = [
            "webdriver" => false, "chrome_runtime" => true, "plugins" => 0, "ua_mobile" => true, "ua_platform" => "Android",
            "max_touch_points" => 2, "hardware_concurrency" => 8, "device_memory" => 4, "screen" => "360x806",
            "viewport" => "360x666", "dpr" => 2, "languages" => 1, "webgl_vendor" => "Google Inc. (ARM)",
            "webgl_renderer" => "ANGLE (ARM, Mali-G57, OpenGL ES 3.2)", "pointer_events" => 12, "key_events" => 0, "visibility_changes" => 6
        ];

        $claim_payload = json_encode(['captcha_token' => $captcha_token, 'client' => $client_payload]);
        $claim_res = $this->single_req("{$this->host}/api/faucet/claim", 'POST', $claim_payload, $ck, $faucet_url, $this->ua, $this->proxy, $headers);
        $claim_data = json_decode($claim_res, true);

        $is_claim_ok = ($claim_data['ok'] ?? false) === true 
                    || ($claim_data['success'] ?? false) === true 
                    || ($claim_data['payout_status'] ?? '') === 'success';

        if ($is_claim_ok) {
            $amount = $claim_data['reward_crypto'] ?? $claim_data['amount'] ?? $claim_data['reward'] ?? '???';
            $currency = $claim_data['currency'] ?? 'Coin';
            
            $exact_wait = null;
            $info_res = $this->single_req("{$this->host}/api/faucet/info", 'GET', null, $ck, $faucet_url, $this->ua, $this->proxy, $headers);
            $info_data = json_decode($info_res, true);
            
            if (is_array($info_data)) {
                if (isset($info_data['time_remaining_seconds']) && is_numeric($info_data['time_remaining_seconds'])) {
                    $exact_wait = (int)$info_data['time_remaining_seconds'];
                } elseif (isset($info_data['next_claim_at'])) {
                    $next_ts = strtotime($info_data['next_claim_at']);
                    if ($next_ts !== false) $exact_wait = $next_ts - time();
                } elseif (isset($info_data['cooldown_minutes']) && is_numeric($info_data['cooldown_minutes'])) {
                    $exact_wait = (int)$info_data['cooldown_minutes'] * 60;
                }
            }
            
            if ($exact_wait !== null && $exact_wait > 0) $exact_wait += 3; 
            
            return ['status' => 'success', 'amount' => "{$amount} {$currency}", 'wait' => $exact_wait];
        }

        $msg = $claim_data['message'] ?? json_encode($claim_data);
        if (stripos($msg, 'wait') !== false || stripos($msg, 'cooldown') !== false) {
            if (preg_match('/(\d+)/', $msg, $m)) return ['status' => 'cooldown', 'wait' => (int)$m[1]];
            return ['status' => 'cooldown'];
        }

        return ['status' => 'error', 'reason' => 'Claim thất bại: ' . $msg];
    }

    private function check_and_execute_withdraw($ck) {
        if (time() >= $this->next_withdraw_time) {
            echo "\n" . str_repeat("★", 60) . "\n";
            echo FGd['YLW'] . " [⏰] ĐÃ ĐỦ THỜI GIAN CHỜ RÚT TIỀN.\n";
            echo str_repeat("★", 60) . "\n";
            $this->reset_withdraw_timer();
        }
    }

    private function reset_withdraw_timer() {
        $mins = rand($this->withdraw_time_min, $this->withdraw_time_max);
        $this->next_withdraw_time = time() + ($mins * 60);
        echo FGd['CYN'] . " [⏰] Hẹn giờ rút tiền tiếp theo sau: {$mins} phút.\n";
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        
        $res = curl_exec($ch);
        @curl_close($ch);
        return $res;
    }
})->exec();