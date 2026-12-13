<?php
#_die();
return (new class {
    
    use Base;
    
    private $api;
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;
    
    private string $host = 'https://moonptc.com';
    
    // Cấu hình rút tiền
    private string $withdraw_crypto = 'USDT'; 
    private string $turnstile_sitekey = '0x4AAAAAAEFiuCNTLp_xRBDo'; 
    
    private bool $youtube_enabled = true;
    private int $ptc_time_limit = 0; 
    private string $avisoUa = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
    
    public function __construct() {
        $this->api = onKeys();
        
        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua    = $this->acc['ua'] ?? Config::uagent('mobile');
        
        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "MoonPTC.com (Withdraw + Task YouTube)");
        $b->task2('info', "acc: {$this->mail}");
    }
    
    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);
        
        while (true) {
            $login_headers = [
                'accept: */*', 'content-type: application/json',
                'origin: ' . $this->host, 'referer: ' . $this->host . '/',
                'user-agent: ' . $this->ua
            ];
            $login_res = $this->single_req("{$this->host}/api/auth/email-login", 'POST', json_encode(['email' => $this->mail]), $ck, "{$this->host}/", $this->ua, $this->proxy, $login_headers);
            $login_data = json_decode($login_res, true);
            
            if (isset($login_data['ok']) && $login_data['ok'] === true) {
                echo "\n" . FGd['GRN'] . " [✓] Đăng nhập THÀNH CÔNG! (ID: " . ($login_data['userId'] ?? 'N/A') . ")\n";
                
                // 1. Kiểm tra và Rút tiền (Withdraw)
                $this->perform_withdraw($ck);

                // 2. Chạy toàn bộ Task YouTube khả dụng
                if ($this->youtube_enabled) {
                    echo "\n" . str_repeat("═", 60) . "\n";
                    echo FGd['CYN'] . " [PTC] Bắt đầu kiểm tra và xem task YouTube...\n";
                    
                    $ptc = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit);
                    
                    if ($ptc > 0) {
                        echo FGd['GRN'] . " [PTC] ✓ Hoàn thành toàn bộ {$ptc} task khả dụng.\n";
                    } elseif ($ptc === 0) {
                        echo FGd['YLW'] . " [PTC] Hiện tại không có task nào khả dụng.\n";
                    } else {
                        echo FGd['RED'] . " [PTC] ✗ Có lỗi xảy ra khi tải task.\n";
                    }
                }
            } else {
                echo "\n" . FGd['RED'] . " [✗] Đăng nhập THẤT BẠI.\n";
            }
            
            // Nghỉ 30 phút (1800 giây) trước khi kiểm tra lại
            echo "\n" . str_repeat("─", 60) . "\n";
            echo FGd['CYN'] . " [zZ] Nghỉ 30 phút trước khi kiểm tra lại...\n";
            echo str_repeat("─", 60) . "\n";
            sleep(1800); 
        }
    }
    
    // ==================== CHỨC NĂNG RÚT TIỀN ====================
    private function get_user_balance($ck): float {
        $res = $this->single_req("{$this->host}/api/auth/me", 'GET', null, $ck, "{$this->host}/withdraw", $this->ua, $this->proxy);
        $json = json_decode($res, true);
        if (is_array($json)) {
            $found = [];
            array_walk_recursive($json, function($v, $k) use (&$found) {
                if (stripos($k, 'balance') !== false && is_numeric($v)) $found[] = (float)$v;
            });
            if (!empty($found)) return max($found);
        }
        return 0;
    }

    private function perform_withdraw($ck) {
        $balance = $this->get_user_balance($ck);
        echo "\n" . FGd['CYN'] . " [*] Số dư hiện tại: {$balance} AC\n";
        
        if ($balance < 100) {
            echo FGd['YLW'] . " [-] Số dư chưa đủ 100 AC để rút → Bỏ qua.\n";
            return;
        }

        $withdraw_url = "{$this->host}/withdraw";
        echo FGd['YLW'] . " [\$] Chuẩn bị rút {$balance} AC qua {$this->withdraw_crypto}...\n";
        
        // Giải Cloudflare Turnstile
        $turnstile_token = $this->solve_turnstile($withdraw_url);
        if (!$turnstile_token) {
            echo FGd['RED'] . " [-] Không giải được Turnstile Captcha → Hủy rút tiền.\n";
            return;
        }
        
        // Gửi request rút tiền
        $payload = json_encode([
            'amount' => (int)$balance, 
            'crypto' => $this->withdraw_crypto, 
            'turnstileToken' => $turnstile_token
        ]);
        $headers = ['Content-Type: application/json', 'Origin: ' . $this->host, 'Referer: ' . $withdraw_url];
        $res = $this->single_req("{$this->host}/api/withdraw/request", 'POST', $payload, $ck, $withdraw_url, $this->ua, $this->proxy, $headers);
        $data = json_decode($res, true);
        
        if (isset($data['ok']) && $data['ok'] === true) {
            echo FGd['GRN'] . " [\$] RÚT TIỀN THÀNH CÔNG {$balance} AC → {$this->withdraw_crypto}!\n";
        } else {
            echo FGd['RED'] . " [-] Rút thất bại: " . ($data['message'] ?? $res) . "\n";
        }
    }

    private function solve_turnstile($page_url) {
        try {
            $extra = [
                'action' => 'withdraw' 
            ];
            if ($this->proxy) {
                $extra['proxy'] = $this->proxy;
            }

            list($method, $params) = Api::cfgTkn(\xevil::class, 'cft', $this->turnstile_sitekey, $page_url, $extra);
            
            echo FGd['YLW'] . " [Debug] Đang gửi yêu cầu giải Turnstile cho Xevil...\n";
            
            $token = Solve::tkn($this->api, $this->host, 'xevil', 'cft', $params);
            
            // Xử lý nếu Solve::tkn trả về chuỗi JSON
            if (is_string($token)) {
                $json = json_decode($token, true);
                if (is_array($json)) $token = $json;
            }

            // Lấy token từ mảng (ưu tiên key 'done' mà Xevil trả về)
            if (is_array($token)) {
                $token = $token['done'] ?? $token['token'] ?? $token['gRecaptchaResponse'] ?? $token[0] ?? null;
            }
            
            if (!empty($token) && is_string($token)) {
                echo FGd['GRN'] . " [Captcha] Giải Turnstile thành công! (Đã lấy được Token)\n";
                return $token;
            }
            
            echo FGd['RED'] . " [Debug] Không tìm thấy Token trong phản hồi.\n";
            return null;
        } catch (Exception $e) {
            echo "\n" . FGd['RED'] . " [DEBUG CAPTCHA] Lỗi giải Turnstile: " . $e->getMessage() . "\n";
            return null;
        }
    }
    
    // ==================== PTC YOUTUBE TASKS ====================
    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        $headers = [
            'accept: */*', 'referer: ' . $this->host . '/tasks',
            'user-agent: ' . $this->ua, 'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: same-origin'
        ];
        
        $this->single_req("{$this->host}/api/tasks/watch-videos", 'GET', null, $ck, "{$this->host}/tasks", $this->ua, $this->proxy, $headers);
        
        $apiKey = 'ak_5be8ce5def83090cdae560b82fd786e4ec0573a9';
        $apiEndpoint = 'https://aviso.bz/api/v1';
        $hash = 'bbf9f00626c118ff3ee9a6a5d7e381e82245739a31aed18fe427d9b6f49b0ab5';
        $userId = '25562';
        $userSig = 'c561797963230fe98fc4405daf9e0e326f8e2cd77058b9f5cf9a800ffc96d4a3';
        
        $identifyPayload = [
            "hash" => $hash, "ip" => null, "userAgent" => $this->ua,
            "fingerprint" => [
                "fp" => md5($this->mail), "hashFont" => md5(md5($this->mail) . 'font'),
                "langs" => "vi-VN, vi, fr-FR, fr, en-US, en", "timezone" => "Asia/Saigon",
                "platform" => "Linux armv81", "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen" => "360x806", "memory" => 4, "cpuCores" => 8
            ]
        ];
        $this->avisoPost("{$apiEndpoint}/youtube/tasks/identify", $identifyPayload, $apiKey, $ck);
        
        $aviso_res = $this->avisoGet("{$apiEndpoint}/youtube/tasks/available?hash={$hash}&platform=Linux+armv81", $apiKey, $ck);
        
        $taskIds = [];
        if (is_array($aviso_res)) {
            foreach (['ads', 'like', 'sub'] as $cat) {
                if (isset($aviso_res[$cat]) && is_array($aviso_res[$cat])) {
                    foreach ($aviso_res[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id' => $task['id'], 
                                'type' => $task['type'] ?? $cat, 
                                'duration' => (int)($task['duration'] ?? 10)
                            ];
                        }
                    }
                }
            }
        }
        
        if (empty($taskIds)) return 0;
        
        $total = count($taskIds);
        echo FGd['CYN'] . " [PTC] Aviso cung cấp {$total} task khả dụng.\n";
        $done = 0; $failCount = 0;
        
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration  = $taskData['duration'];
            if (microtime(true) + $duration + 5 > $deadline) break;
            
            $startPayload = [
                "taskId" => (int)$taskData['id'], "hash" => $hash, "type" => $taskData['type'],
                "platform" => "Linux armv81", "userId" => $userId, "userSig" => $userSig
            ];
            $startRes = $this->avisoPost("{$apiEndpoint}/youtube/tasks/start", $startPayload, $apiKey, $ck);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [PTC] Task {$num}/{$total} - Start fail (Aviso từ chối)\n";
                if (++$failCount >= 3) break;
                continue;
            }
            $failCount = 0; $attemptId = $startRes['attemptId'];
            
            $this->avisoPost("{$apiEndpoint}/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'start'], $apiKey, $ck);
            
            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [PTC] Task {$num}/{$total} - Chờ {$j}s...  " . RSET;
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";
            
            $this->avisoPost("{$apiEndpoint}/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $apiKey, $ck);
            $this->avisoPost("{$apiEndpoint}/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'check'], $apiKey, $ck);
            $completeRes = $this->avisoPost("{$apiEndpoint}/youtube/tasks/complete", ['attemptId' => $attemptId], $apiKey, $ck);
            
            if (isset($completeRes['earned']) || isset($completeRes['ok'])) {
                echo FGd['GRN'] . " [PTC] Task {$num}/{$total} - OK (+" . ($completeRes['earned'] ?? 'OK') . ")\n";
                $done++;
            } else {
                echo FGd['RED'] . " [PTC] Task {$num}/{$total} - Fail (Không nhận được thưởng)\n";
            }
            _sle(1);
        }
        return $done;
    }

    private function avisoGet($url, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', "origin: {$this->host}", "referer: {$this->host}/",
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa, 'x-api-key: ' . $apiKey
        ];
        return json_decode($this->single_req($url, 'GET', null, $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers), true) ?: ['error' => 'parse_fail'];
    }
    
    private function avisoPost($url, $payload, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', 'content-type: application/json',
            "origin: {$this->host}", "referer: {$this->host}/",
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa, 'x-api-key: ' . $apiKey
        ];
        return json_decode($this->single_req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers), true) ?: ['error' => 'parse_fail'];
    }
    
    private function single_req($url, $method, $payload, $ck, $ref, $ua, $proxy, $headers = null) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20); 
        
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