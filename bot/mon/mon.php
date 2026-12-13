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
                $userId = (int)($login_data['userId'] ?? 0);
                echo "\n" . FGd['GRN'] . " [✓] Đăng nhập THÀNH CÔNG! (ID: {$userId})\n";
                
                $this->perform_withdraw($ck);

                if ($this->youtube_enabled) {
                    echo "\n" . str_repeat("═", 60) . "\n";
                    echo FGd['CYN'] . " [PTC] Bắt đầu kiểm tra và xem task YouTube...\n";
                    
                    $ptc = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit, $userId);
                    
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
        
        if ($balance < 400) {
            echo FGd['YLW'] . " [-] Số dư chưa đủ 400 AC để rút → Bỏ qua.\n";
            return;
        }

        $withdraw_url = "{$this->host}/withdraw";
        echo FGd['YLW'] . " [\$] Chuẩn bị rút {$balance} AC qua {$this->withdraw_crypto}...\n";
        
        $turnstile_token = $this->solve_turnstile($withdraw_url);
        if (!$turnstile_token) {
            echo FGd['RED'] . " [-] Không giải được Turnstile Captcha → Hủy rút tiền.\n";
            return;
        }
        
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
            $extra = ['action' => 'withdraw'];
            if ($this->proxy) $extra['proxy'] = $this->proxy;

            list($method, $params) = Api::cfgTkn(\xevil::class, 'cft', $this->turnstile_sitekey, $page_url, $extra);
            
            echo FGd['YLW'] . " [Debug] Đang gửi yêu cầu giải Turnstile cho Xevil...\n";
            $token = Solve::tkn($this->api, $this->host, 'xevil', 'cft', $params);
            
            if (is_string($token)) {
                $json = json_decode($token, true);
                if (is_array($json)) $token = $json;
            }
            if (is_array($token)) {
                $token = $token['done'] ?? $token['token'] ?? $token['gRecaptchaResponse'] ?? $token[0] ?? null;
            }
            
            if (!empty($token) && is_string($token)) {
                echo FGd['GRN'] . " [Captcha] Giải Turnstile thành công!\n";
                return $token;
            }
            return null;
        } catch (Exception $e) {
            return null;
        }
    }
    
    // ==================== PTC YOUTUBE TASKS ====================
    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0, int $userId = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        
        // GỌI API /api/tasks/identity ĐỂ LẤY HASH VÀ USERSIG
        echo FGd['CYN'] . " [Debug] Đang lấy hash & userSig từ API /api/tasks/identity...\n";
        $id_headers = [
            'accept: */*', 'referer: ' . $this->host . '/tasks',
            'user-agent: ' . $this->ua, 'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: same-origin'
        ];
        $id_res = $this->single_req("{$this->host}/api/tasks/identity", 'GET', null, $ck, "{$this->host}/tasks", $this->ua, $this->proxy, $id_headers);
        $id_data = json_decode($id_res, true);
        
        $hash = '';
        $userSig = '';
        
        // Bóc tách dữ liệu từ JSON trả về
        if (is_array($id_data)) {
            $hash = $id_data['hash'] ?? $id_data['userHash'] ?? '';
            $userSig = $id_data['userSig'] ?? $id_data['sig'] ?? $id_data['signature'] ?? '';
            if (isset($id_data['userId'])) {
                $userId = (int)$id_data['userId'];
            }
        }
        
        // Fallback: Nếu API không trả về key rõ ràng, dùng Regex quét các mã Hex 64 ký tự
        if (empty($hash) || empty($userSig)) {
            echo FGd['YLW'] . " [Debug] Cấu trúc JSON lạ, đang quét Regex mã Hex...\n";
            if (preg_match_all('/[a-f0-9]{64}/i', $id_res, $matches)) {
                $hex = array_values(array_unique($matches[0]));
                if (count($hex) >= 2) {
                    $hash = $hex[0];
                    $userSig = $hex[1];
                }
            }
        }
        
        if (empty($hash) || empty($userSig)) {
            echo FGd['RED'] . " [PTC] Không lấy được hash/userSig. Hủy PTC.\n";
            return -1;
        }
        
        echo FGd['GRN'] . " [Debug] Đã lấy thành công hash & userSig cho ID {$userId}!\n";

        $apiKey = 'ak_5be8ce5def83090cdae560b82fd786e4ec0573a9';
        $apiEndpoint = 'https://aviso.bz/api/v1';
        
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
                "platform" => "Linux armv81", "userId" => (string)$userId, "userSig" => $userSig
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