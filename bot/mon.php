<?php
#_die();
return (new class {
    
    use Base;
    
    private $api;
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;
    
    private string $host = 'https://vaultfaucet.pro';
    private string $turnstile_sitekey = '0x4AAAAAAGSSq7Q-fdeERtco';
    
    // Chỉ rút SOL, LTC, DOGE (loại bỏ BTC), min rút 1000
    private array $allowed_cryptos = ['SOL', 'LTC', 'DOGE'];
    private int $min_withdraw = 1000;
    
    // Cấu hình Aviso / YouTube Tasks
    private string $aviso_api_key = 'ak_ccd0e0c614f417ef56d5d2a6e2c3ea456125bb89';
    private string $aviso_endpoint = 'https://aviso.bz/api/v1';
    private string $avisoUa = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
    
    private int $ptc_time_limit = 284770;
    
    private array $last_response_headers = [];
    private string $current_csrf = '';
    
    // Cache identity cho Aviso
    private string $cachedHash = '';
    private string $cachedUserSig = '';
    
    public function __construct() {
        $this->api = onKeys();
        
        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua    = $this->acc['ua'] ?? Config::uagent('mobile');
        
        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "VaultFaucet.pro (Login + Tasks + Withdraw)");
        $b->task2('info', "acc: {$this->mail}");
    }
    
    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);
        
        $login_data = $this->do_login($ck);
        
        $is_ok = is_array($login_data) && (
            ($login_data['ok'] ?? false) === true ||
            ($login_data['success'] ?? false) === true ||
            isset($login_data['user'])
        );
        
        if (!$is_ok) {
            $err = is_array($login_data) ? ($login_data['message'] ?? 'Không rõ nguyên nhân') : 'Response không hợp lệ';
            die(FGd['RED'] . " [✗] Đăng nhập thất bại: {$err}\n");
        }
        
        $loginId = $this->extract_id_from_login($login_data);
        
        $dash_html = $this->single_req(
            "{$this->host}/dashboard", 'GET', null, $ck,
            "{$this->host}/", $this->ua, $this->proxy, [
                'accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'upgrade-insecure-requests: 1'
            ]
        );
        
        $info = $this->extract_dashboard_info($dash_html);
        
        if (!$info['valid']) {
            die(FGd['RED'] . " [✗] Không xác minh được Dashboard.\n");
        }
        
        if ($info['balance'] <= 0) {
            $api_bal = $this->get_user_balance($ck);
            if ($api_bal > 0) $info['balance'] = $api_bal;
        }
        
        $userId  = $info['id'] > 0 ? $info['id'] : $loginId;
        $balance = $info['balance'];
        echo FGd['GRN'] . " [✓] Login OK | ID: #{$userId} | Balance: {$balance} Coins\n";
        
        // ==================== BƯỚC 1: NẾU ĐỦ MIN THÌ RÚT MAX TRƯỚC ====================
        if ($balance >= $this->min_withdraw) {
            echo FGd['CYN'] . " [\$] Balance {$balance} >= {$this->min_withdraw} → Rút tối đa trước...\n";
            $withdraw_ok = $this->perform_withdraw($ck, $balance);
            if ($withdraw_ok) {
                echo FGd['GRN'] . " [\$] Rút ban đầu thành công. Chuyển sang task YouTube...\n";
            } else {
                echo FGd['YLW'] . " [\$] Rút ban đầu thất bại. Chuyển sang task YouTube...\n";
            }
        } else {
            echo FGd['YLW'] . " [PTC] Số dư {$balance} < {$this->min_withdraw} → Làm task YouTube...\n";
        }
        
        // ==================== BƯỚC 2: LÀM TASK YOUTUBE ====================
        while (true) {
            $ptc_done = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit, $userId);
            
            if ($ptc_done > 0) {
                echo FGd['GRN'] . " [PTC] ✓ Hoàn thành {$ptc_done} task YouTube.\n";
                sleep(3);
                continue;
            } elseif ($ptc_done === 0) {
                echo FGd['YLW'] . " [PTC] Không có task YouTube nào khả dụng.\n";
                break;
            } else {
                echo FGd['RED'] . " [PTC] Lỗi khi lấy identity / tải task.\n";
                break;
            }
        }
        
        // ==================== BƯỚC 3: CHỜ 44 GIÂY ====================
        echo FGd['CYN'] . " [zZ] Chờ 44 giây...\n";
        sleep(20);
        
        // ==================== BƯỚC 4: KIỂM TRA LẠI LẦN CUỐI ====================
        $final_balance = $this->get_user_balance($ck);
        echo FGd['CYN'] . " [FINAL] Balance: {$final_balance} Coins\n";
        
        if ($final_balance >= $this->min_withdraw) {
            $withdraw_ok = $this->perform_withdraw($ck, $final_balance);
            
            if (!$withdraw_ok) {
                die(FGd['RED'] . " [END] Rút tiền thất bại với tất cả coin (SOL, LTC, DOGE).\n");
            }
            
            die(FGd['GRN'] . " [END] Rút tiền thành công. Dừng script.\n");
        } else {
            die(FGd['YLW'] . " [END] Số dư {$final_balance} < {$this->min_withdraw}. Dừng script.\n");
        }
    }
    
    // ==================== BÓC ID TỪ LOGIN JSON ====================
    private function extract_id_from_login(array $data): int {
        $found = 0;
        array_walk_recursive($data, function($v, $k) use (&$found) {
            if ($found > 0) return;
            if (in_array(strtolower((string)$k), ['id', 'userid', 'user_id', 'accountid', 'account_id'], true) && is_numeric($v)) {
                $found = (int)$v;
            }
        });
        return $found;
    }
    
    // ==================== BÓC ID & BALANCE TỪ DASHBOARD HTML ====================
    private function extract_dashboard_info(string $html): array {
        if (empty($html)) return ['valid' => false, 'id' => 0, 'balance' => 0.0];
        
        $valid = (stripos($html, 'ACCOUNT ID') !== false)
              || (stripos($html, 'BALANCE') !== false)
              || (stripos($html, 'Go to faucet') !== false)
              || (stripos($html, 'vaultfaucet.pro/dashboard') !== false);
              
        if (stripos($html, 'Log in') !== false && stripos($html, 'FaucetPay email') !== false && !$valid) {
            return ['valid' => false, 'id' => 0, 'balance' => 0.0];
        }
        
        $clean = preg_replace('/<!--.*?-->/s', ' ', $html);
        $clean = preg_replace('/<(script|style|noscript|template|svg)\b[^>]*>.*?<\/\1>/is', ' ', $clean);
        
        $plain = preg_replace('/<[^>]+>/', ' ', $clean);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace('/\s+/', ' ', $plain);
        
        $id = 0;
        if (preg_match('/ACCOUNT\s*ID\s*[#:\s]*(\d+)/i', $plain, $m)) {
            $id = (int)$m[1];
        }
        if ($id === 0 && preg_match('/[?&]r=(\d+)/i', $html, $m)) {
            $id = (int)$m[1];
        }
        if ($id === 0 && preg_match('/"(?:accountId|account_id|userId|user_id)"\s*:\s*"?(\d+)"?/i', $html, $m)) {
            $id = (int)$m[1];
        }
        
        $balance = 0.0;
        if (preg_match('/\bBALANCE\b\s*[:\-]?\s*([\d.,]+)\s*COINS?/i', $plain, $m)) {
            $balance = (float)str_replace(',', '', $m[1]);
        }
        if ($balance <= 0) {
            if (preg_match('/"(?:balance|coins|balance_coins|coin_balance)"\s*:\s*"?([\d.,]+)"?/i', $html, $m)) {
                $balance = (float)str_replace(',', '', $m[1]);
            }
        }
        if ($balance <= 0) {
            if (preg_match('/(?<!\+)\b([\d.,]+)\s*COINS?\b/i', $plain, $m)) {
                $candidate = (float)str_replace(',', '', $m[1]);
                if ($candidate != 50000 && $candidate != 25) {
                    $balance = $candidate;
                }
            }
        }
        
        $isValid = $valid && ($id > 0 || stripos($plain, 'COINS') !== false);
        
        return [
            'valid'   => $isValid,
            'id'      => $id,
            'balance' => $balance
        ];
    }
    
    // ==================== ĐĂNG NHẬP ====================
    private function do_login(string $ck): ?array {
        $home_html = $this->single_req("{$this->host}/", 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, [
            'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'upgrade-insecure-requests: 1'
        ]);
        
        if (empty($home_html)) return null;
        
        $csrf = $this->extract_csrf($home_html, false);
        if ($csrf === '') {
            $csrf = md5(uniqid('', true)) . md5(uniqid('', true));
        } else {
            $this->current_csrf = $csrf;
        }
        
        $ts_token = $this->solve_turnstile("{$this->host}/", 'login');
        if (!$ts_token) return null;
        
        $fpHash    = md5($this->mail . '|' . $this->ua . '|360x806');
        $telemetry = $this->build_telemetry_beacon('/');
        
        $payload = json_encode([
            'email'        => $this->mail,
            'password'     => '',
            'fpHash'       => $fpHash,
            'deviceId'     => '',
            'captchaType'  => 'turnstile',
            'captchaToken' => $ts_token
        ]);
        
        $headers = [
            'accept: */*',
            'content-type: application/json',
            'origin: ' . $this->host,
            'referer: ' . $this->host . '/',
            'x-csrf-token: ' . $csrf,
            'x-requested-with: XMLHttpRequest',
            'x-telemetry-beacon: ' . $telemetry,
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin'
        ];
        
        $res  = $this->single_req("{$this->host}/api/auth/login", 'POST', $payload, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        $data = json_decode($res, true);
        
        return is_array($data) ? $data : null;
    }
    
    private function extract_csrf(string $html, bool $strict = false): string {
        $csrf = $this->last_response_headers['x-csrf-token'] ?? '';
        if ($csrf !== '') return $csrf;
        
        if (preg_match('/"csrfToken"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) return $m[1];
        if (preg_match('/name=["\']csrf-token["\']\s+content=["\']([a-f0-9]{64})["\']/i', $html, $m)) return $m[1];
        if (preg_match('/x-csrf-token["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i', $html, $m)) return $m[1];
        
        if (!$strict && preg_match('/\b([a-f0-9]{64})\b/i', $html, $m)) return $m[1];
        
        return '';
    }
    
    private function build_telemetry_beacon(string $path = '/'): string {
        $now_ms = round(microtime(true) * 1000);
        $signals = [
            "userAgent"           => $this->ua,
            "platform"            => "Linux armv81",
            "language"            => "vi-VN",
            "hardwareConcurrency" => 8,
            "deviceMemory"        => 4,
            "webdriver"           => false,
            "cookieEnabled"       => true,
            "doNotTrack"          => "unspecified",
            "plugins"             => [],
            "screenWidth"         => 360,
            "screenHeight"        => 806,
            "colorDepth"          => 24,
            "canvasFingerprint"   => "-" . substr(md5($this->mail), 0, 8),
            "webglVendor"         => "Google Inc. (ARM)",
            "webglRenderer"       => "ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
            "timezoneOffset"      => -420,
            "timezone"            => "Asia/Saigon",
            "timestamp"           => $now_ms,
            "mouseMovements"      => rand(4, 12),
            "clickCount"          => rand(10, 18),
            "scrollDepth"         => 0,
            "touchEvents"         => rand(8, 16),
            "maxTouchPoints"      => 2,
            "languages"           => "vi-VN,vi,fr-FR,fr,en-US",
            "webrtcIps"           => "192.168.1.5,2402:800:6e12:46db:7c4c:f129:e809:dcfd,27.69.230.105"
        ];
        $beacon = [
            "v"       => "1.0",
            "ts"      => $now_ms - rand(100, 500),
            "url"     => $this->host . $path,
            "signals" => $signals
        ];
        return base64_encode(json_encode($beacon, JSON_UNESCAPED_UNICODE));
    }
    
    // ==================== BÓC HASH + userSig CHO AVISO ====================
    private function extract_aviso_identity(string $html, string $csrf = ''): array {
        $hash   = '';
        $userSig = '';
        
        if (preg_match('/"hash"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) {
            $hash = $m[1];
        } elseif (preg_match('/data-hash=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
            $hash = $m[1];
        } elseif (preg_match('/hash=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
            $hash = $m[1];
        }
        
        if (preg_match('/"userSig"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) {
            $userSig = $m[1];
        } elseif (preg_match('/"user_sig"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) {
            $userSig = $m[1];
        } elseif (preg_match('/"signature"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) {
            $userSig = $m[1];
        } elseif (preg_match('/data-user-sig=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
            $userSig = $m[1];
        }
        
        if ($hash === '' || $userSig === '') {
            $clean = $html;
            
            $ignore = [];
            if ($csrf !== '') $ignore[] = $csrf;
            if ($this->current_csrf !== '') $ignore[] = $this->current_csrf;
            
            if (preg_match('/name=["\']csrf-token["\']\s+content=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
                $ignore[] = $m[1];
            }
            if (preg_match('/"csrfToken"\s*:\s*"([a-f0-9]{64})"/i', $html, $m)) {
                $ignore[] = $m[1];
            }
            
            $ignore = array_values(array_unique(array_filter($ignore)));
            foreach ($ignore as $token) {
                $clean = str_replace($token, '', $clean);
            }
            
            if (preg_match_all('/[a-f0-9]{64}/i', $clean, $matches)) {
                $hex = array_values(array_diff(array_unique($matches[0]), $ignore));
                
                if ($hash === '' && isset($hex[0])) {
                    $hash = $hex[0];
                }
                if ($userSig === '') {
                    foreach ($hex as $candidate) {
                        if ($candidate !== $hash) {
                            $userSig = $candidate;
                            break;
                        }
                    }
                }
            }
        }
        
        return [$hash, $userSig];
    }
    
    // ==================== YOUTUBE TASKS (AVISO) ====================
    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0, int $userId = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        
        $hash    = $this->cachedHash;
        $userSig = $this->cachedUserSig;
        
        if ($hash === '' || $userSig === '') {
            $identity_endpoints = [
                '/api/youtube/config',
                '/api/youtube/session',
                '/api/youtube/identity',
                '/api/tasks/identity',
                '/api/task/identity',
                '/api/aviso/config',
                '/api/aviso/identity'
            ];
            
            $id_headers = [
                'accept: application/json, */*',
                'referer: ' . $this->host . '/youtube',
                'user-agent: ' . $this->ua,
                'x-requested-with: XMLHttpRequest',
                'sec-fetch-dest: empty',
                'sec-fetch-mode: cors',
                'sec-fetch-site: same-origin'
            ];
            
            foreach ($identity_endpoints as $ep) {
                $res = $this->single_req("{$this->host}{$ep}", 'GET', null, $ck, "{$this->host}/youtube", $this->ua, $this->proxy, $id_headers);
                if (empty($res) || $res === 'null' || stripos($res, 'not found') !== false || stripos($res, '<html') !== false) {
                    continue;
                }
                $data = json_decode($res, true);
                if (is_array($data)) {
                    if (isset($data['data']) && is_array($data['data'])) $data = $data['data'];
                    
                    if (!empty($data['hash']) && preg_match('/^[a-f0-9]{64}$/i', $data['hash'])) {
                        $hash = $data['hash'];
                    } elseif (!empty($data['userHash']) && preg_match('/^[a-f0-9]{64}$/i', $data['userHash'])) {
                        $hash = $data['userHash'];
                    }
                    
                    foreach (['userSig', 'user_sig', 'sig', 'signature'] as $k) {
                        if (!empty($data[$k]) && preg_match('/^[a-f0-9]{64}$/i', $data[$k])) {
                            $userSig = $data[$k];
                            break;
                        }
                    }
                    
                    if (!empty($data['userId']) && $userId === 0) $userId = (int)$data['userId'];
                    if ($hash !== '' && $userSig !== '') break;
                }
            }
            
            // Thử lấy từ trang /youtube tối đa 2 lần nếu chưa đủ cặp hash/userSig
            for ($try = 0; $try < 2 && ($hash === '' || $userSig === ''); $try++) {
                $yt_html = $this->single_req("{$this->host}/youtube", 'GET', null, $ck, "{$this->host}/dashboard", $this->ua, $this->proxy, [
                    'accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'upgrade-insecure-requests: 1'
                ]);
                
                $yt_csrf = $this->last_response_headers['x-csrf-token'] ?? $this->current_csrf;
                
                if (!empty($yt_html)) {
                    [$h, $s] = $this->extract_aviso_identity($yt_html, $yt_csrf);
                    if ($h !== '') $hash = $h;
                    if ($s !== '') $userSig = $s;
                }
                
                if ($hash === '' || $userSig === '') sleep(2);
            }
            
            if ($hash === '' || $userSig === '') {
                return -1;
            }
            
            $this->cachedHash    = $hash;
            $this->cachedUserSig = $userSig;
        }
        
        $identifyPayload = [
            "hash"        => $hash,
            "ip"          => null,
            "userAgent"   => $this->ua,
            "fingerprint" => [
                "fp"       => md5($this->mail),
                "hashFont" => md5(md5($this->mail) . 'font'),
                "langs"    => "vi-VN, vi, fr-FR, fr, en-US, en",
                "timezone" => "Asia/Saigon",
                "platform" => "Linux armv81",
                "gpu"      => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen"   => "360x806",
                "memory"   => 4,
                "cpuCores" => 8
            ]
        ];
        $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/identify", $identifyPayload, $ck);
        
        $this->avisoGet("{$this->aviso_endpoint}/youtube/tasks/counters?hash={$hash}&platform=Linux+armv81", $ck);
        
        $aviso_res = $this->avisoGet("{$this->aviso_endpoint}/youtube/tasks/available?hash={$hash}&platform=Linux+armv81", $ck);
        
        $taskIds = [];
        if (is_array($aviso_res)) {
            foreach (['ads', 'like', 'sub'] as $cat) {
                if (isset($aviso_res[$cat]) && is_array($aviso_res[$cat])) {
                    foreach ($aviso_res[$cat] as $task) {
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
            if (empty($taskIds)) {
                foreach (['items', 'tasks', 'data'] as $key) {
                    if (isset($aviso_res[$key]) && is_array($aviso_res[$key])) {
                        foreach ($aviso_res[$key] as $task) {
                            if (isset($task['id'])) {
                                $taskIds[] = [
                                    'id'       => $task['id'],
                                    'type'     => $task['type'] ?? 'ads',
                                    'duration' => (int)($task['duration'] ?? 10)
                                ];
                            }
                        }
                    }
                }
            }
        }
        
        if (empty($taskIds)) {
            return 0;
        }
        
        $total = count($taskIds);
        echo FGd['GRN'] . " [PTC] Tìm thấy {$total} task YouTube.\n";
        
        $done = 0;
        $failCount = 0;
        
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration = $taskData['duration'];
            
            if (microtime(true) + $duration + 5 > $deadline) {
                break;
            }
            
            $startPayload = [
                "taskId"   => (int)$taskData['id'],
                "hash"     => $hash,
                "type"     => $taskData['type'],
                "platform" => "Linux armv81",
                "userId"   => (string)$userId,
                "userSig"  => (string)$userSig
            ];
            $startRes = $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/start", $startPayload, $ck);
            
            if (!isset($startRes['attemptId'])) {
                $errMsg = $startRes['error'] ?? $startRes['message'] ?? json_encode($startRes);
                if (stripos($errMsg, 'invalid_identity_signature') !== false) {
                    $this->cachedHash    = '';
                    $this->cachedUserSig = '';
                }
                if (++$failCount >= 3) break;
                continue;
            }
            $failCount = 0;
            $attemptId = $startRes['attemptId'];
            
            $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/timer-status", [
                'attemptId' => $attemptId,
                'action'    => 'start'
            ], $ck);
            
            $watchTime = $duration + 1;
            _sle($watchTime);
            
            $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/timer-status", [
                'attemptId'   => $attemptId,
                'action'      => 'complete',
                'watchedTime' => $watchTime
            ], $ck);
            
            _sle(1);
            
            $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/timer-status", [
                'attemptId' => $attemptId,
                'action'    => 'check'
            ], $ck);
            
            $completeRes = $this->avisoPost("{$this->aviso_endpoint}/youtube/tasks/complete", [
                'attemptId' => $attemptId
            ], $ck);
            
            if (isset($completeRes['earned']) || isset($completeRes['ok']) || (($completeRes['success'] ?? false) === true)) {
                echo FGd['GRN'] . " [PTC] Task {$num}/{$total} - OK (+" . ($completeRes['earned'] ?? 'OK') . ")\n";
                $done++;
            } else {
                echo FGd['RED'] . " [PTC] Task {$num}/{$total} - Fail\n";
            }
            _sle(1);
        }
        
        return $done;
    }
    
    private function avisoGet($url, $ck) {
        $headers = [
            'accept: */*',
            'accept-language: en',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $this->aviso_api_key
        ];
        return json_decode($this->single_req($url, 'GET', null, $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers), true) ?: ['error' => 'parse_fail'];
    }
    
    private function avisoPost($url, $payload, $ck) {
        $headers = [
            'accept: */*',
            'accept-language: en',
            'content-type: application/json',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->avisoUa,
            'x-api-key: ' . $this->aviso_api_key
        ];
        return json_decode($this->single_req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->avisoUa, $this->proxy, $headers), true) ?: ['error' => 'parse_fail'];
    }
    
    // ==================== LẤY BALANCE ====================
    private function get_user_balance($ck): float {
        $dash = $this->single_req("{$this->host}/dashboard", 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy);
        $info = $this->extract_dashboard_info($dash);
        if ($info['balance'] > 0) return $info['balance'];
        
        $endpoints = ['/api/auth/me', '/api/user/me', '/api/user', '/api/dashboard', '/api/me', '/api/profile', '/api/balance'];
        foreach ($endpoints as $ep) {
            $res = $this->single_req("{$this->host}{$ep}", 'GET', null, $ck, "{$this->host}/dashboard", $this->ua, $this->proxy, [
                'accept: application/json, */*',
                'x-requested-with: XMLHttpRequest'
            ]);
            $json = json_decode($res, true);
            if (!is_array($json)) continue;
            
            $found = null;
            array_walk_recursive($json, function($v, $k) use (&$found) {
                $kl = strtolower((string)$k);
                if ($found !== null) return;
                if (in_array($kl, ['balance', 'coins', 'balance_coins', 'coin_balance'], true) && is_numeric($v)) {
                    $found = (float)$v;
                } elseif (stripos($kl, 'balance') !== false && stripos($kl, 'today') === false && is_numeric($v)) {
                    $found = (float)$v;
                }
            });
            if ($found !== null && $found > 0) return $found;
        }
        
        return 0.0;
    }

    // ==================== RÚT TIỀN (MIN 1000, RÚT MAX, RANDOM SOL/LTC/DOGE) ====================
    private function perform_withdraw($ck, float $balance = 0): bool {
        if ($balance <= 0) {
            $balance = $this->get_user_balance($ck);
        }
        
        if ($balance < $this->min_withdraw) {
            return false;
        }

        $withdraw_amount = (int)floor($balance);
        
        $coins = $this->allowed_cryptos;
        shuffle($coins);

        foreach ($coins as $crypto) {
            echo FGd['CYN'] . " [\$] Thử rút {$withdraw_amount} Coins qua {$crypto}...\n";
            $withdraw_url = "{$this->host}/withdraw";
            
            $withdraw_html = $this->single_req($withdraw_url, 'GET', null, $ck, "{$this->host}/dashboard", $this->ua, $this->proxy, [
                'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
                'upgrade-insecure-requests: 1'
            ]);
            
            $csrf = $this->extract_csrf((string)$withdraw_html, true);
            if ($csrf === '') {
                $csrf = $this->current_csrf;
            } else {
                $this->current_csrf = $csrf;
            }
            
            $turnstile_token = $this->solve_turnstile($withdraw_url, '');
            if (!$turnstile_token) {
                echo FGd['RED'] . " [-] Không giải được Captcha cho {$crypto}.\n";
                continue;
            }
            
            $payload = json_encode([
                'coin'         => $crypto,
                'amount'       => (string)$withdraw_amount,
                'captchaType'  => 'turnstile',
                'captchaToken' => $turnstile_token
            ]);
            
            $telemetry = $this->build_telemetry_beacon('/withdraw');
            $headers = [
                'accept: */*',
                'content-type: application/json',
                'origin: ' . $this->host,
                'referer: ' . $withdraw_url,
                'x-csrf-token: ' . $csrf,
                'x-requested-with: XMLHttpRequest',
                'x-telemetry-beacon: ' . $telemetry,
                'sec-fetch-dest: empty',
                'sec-fetch-mode: cors',
                'sec-fetch-site: same-origin'
            ];
            
            $res  = $this->single_req("{$this->host}/api/withdraw", 'POST', $payload, $ck, $withdraw_url, $this->ua, $this->proxy, $headers);
            $data = json_decode($res, true);
            
            $has_error = is_array($data) && isset($data['error']) && $data['error'] !== '' && $data['error'] !== false;
            $is_success = is_array($data) && !$has_error && (
                ($data['ok'] ?? false) === true ||
                ($data['success'] ?? false) === true ||
                isset($data['payout_status']) ||
                isset($data['message'])
            );
            
            if ($is_success) {
                echo FGd['GRN'] . " [\$] RÚT TIỀN THÀNH CÔNG {$withdraw_amount} Coins → {$crypto}!\n";
                return true;
            } else {
                $err = is_array($data) ? ($data['error'] ?? $data['message'] ?? json_encode($data, JSON_UNESCAPED_UNICODE)) : substr((string)$res, 0, 120);
                echo FGd['RED'] . " [-] Rút qua {$crypto} thất bại: {$err}\n";
            }
            
            sleep(2);
        }

        return false;
    }

    // ==================== TURNSTILE ====================
    private function solve_turnstile($page_url, string $action = 'login') {
        try {
            $extra = [];
            if ($action !== '') $extra['action'] = $action;
            if ($this->proxy) $extra['proxy'] = $this->proxy;

            list($method, $params) = Api::cfgTkn(\xevil::class, 'cft', $this->turnstile_sitekey, $page_url, $extra);
            $token = Solve::tkn($this->api, $this->host, 'xevil', 'cft', $params);
            
            if (is_string($token)) {
                $json = json_decode($token, true);
                if (is_array($json)) $token = $json;
            }
            if (is_array($token)) {
                $token = $token['done'] ?? $token['token'] ?? $token['gRecaptchaResponse'] ?? $token[0] ?? null;
            }
            
            if (!empty($token) && is_string($token)) {
                return $token;
            }
            return null;
        } catch (Exception $e) {
            return null;
        }
    }
    
    // ==================== HTTP REQUEST ====================
    private function single_req($url, $method, $payload, $ck, $ref, $ua, $proxy, $headers = null) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        
        $this->last_response_headers = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $header) {
            $len = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $this->last_response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        });
        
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