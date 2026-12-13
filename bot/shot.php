<?php

return (new class {
    
    use Base;
    
    private $apiXevil; 
    private $apiTertuyul;
    private $acc;
    private $banner;
    
    private array $headersCF = []; 
    
    private string $host = 'https://spaceshooter.net';
    private string $avisoHost = 'https://aviso.bz';
    private string $r = '/?r=1197';
    private string $ip = '';
    private string $domain;
    
    private string $mail, $pass;
    private ?string $proxy = null;
    private string $ua;
    
    // === API KEYS HARDCODED ===
    private string $xevilKey    = 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX'; 
    private string $tertuyulKey = 'a99dd5e22beff844bb9e503e285245b6';
    
    // === AVISO CONFIG ===
    private string $avisoPlatform = 'Linux armv81';
    private string $avisoApiKey   = 'ak_98e22d5d6ff4ddb8aaa644d8f0dd7202ed4a0688';

    public function __construct() {
        $this->apiXevil    = Api::use('xevil', $this->xevilKey);
        $this->apiTertuyul = Api::use('tertuyul', $this->tertuyulKey);
        
        $this->domain = parse_url($this->host, PHP_URL_HOST);
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;
        $this->ua = $this->acc['ua'] ?? Config::uagent('mobile');
        
        if ($this->proxy) putenv("PROXY=" . $this->proxy);
        
        Proxy::load();
        Check::Geo();
        
        Inf::setup(
            $this->ua,
            Config::cookie($this->mail),
            $this->ip,
            false, 
            $this->mail
        );
        
        $b = $this->banner = Banner::getInstance();
        $b->show();
        $b->task1('ok', $this->mail);
        $b->task2('ok', "site: " . $this->host);
    }
    
    private function getCaptchaApi($html) {
        if (stripos($html, 'cf-turnstile') !== false || stripos($html, 'turnstile') !== false || stripos($html, 'challenges.cloudflare.com') !== false) {
            return $this->apiXevil;
        } 
        if (stripos($html, 'h-captcha') !== false || stripos($html, 'hcaptcha') !== false) {
            return $this->apiTertuyul;
        }
        return $this->apiXevil; 
    }
    
    public function exec() {
        
        login:
            Proxy::load();
            Check::Geo();
            
            $dash = null;
            $ret = 0;
            
            // QUÁ TRÌNH ĐĂNG NHẬP
            do {
                $ret++;
                $l = Inf::check("{$this->host}/dashboard", $this->headersCF, '/auth/login');
                
                if ($l['ok']) {
                    $dash = $l['html'];
                    logx('Info', "logged in", false); 
                    _sle(3); _clr();
                    break;
                }
                
                if ($ret >= 10) $this->logger('err', "can't login", 'RETRY LIMIT REACHED, CHECK BROWSER', true);
                
                Logger::X('err', "logging in", false); 
                _sle(3); _clr();
                $po = null;
                
                $_0 = Net::X($this->host.$this->r, 'GET', null, Inf::$cookie, $this->headersCF, '', Inf::$uagent, d: true);
                $_0 = checkCF($this->host, $this->apiXevil, $_0, $this->headersCF);
                
                if (!empty($_0) && $_0 !== 99) {
                    $f = Scraper::payload($_0)[0] ?? null;
                    
                    if (!empty($f)) {
                        $pa = $f['payload'];
                        $cre = ['uf' => md5($this->mail), 'ls' => LANGUAGE(), 'utt' => TIMEZONE(), 'email' => $this->mail];
                        
                        $apiObj = $this->getCaptchaApi($_0);
                        $cap = Solve::exec($_0, $this->host, $apiObj, $pa);
                        
                        if (isset($cap['trouble'])) continue;
                        $po = array_merge($pa, $cap, $cre);
                    }
                }
                
                if ($po) {
                    $ve = Net::X($f['url'], 'POST', $po, Inf::$cookie, $this->headersCF, $this->host.$this->r, Inf::$uagent);
                    
                    $msg_d = Scraper::_jP($ve, "/Swal\.fire\(\s*\{.*?title:\s*'([^']+)'.*?text:\s*'([^']+)'.*?icon:\s*'([^']+)'/s")[2][0] ?? Scraper::_xP($ve, "//div[contains(@class, 'alert-danger')]")[0] ?? null;
                    if (!empty($msg_d)) {
                        if (stripos($msg_d, 'nvalid Captcha')) continue;
                        $this->logger('err', '', $msg_d, 1);
                    }
                }
                
            } while (empty($dash));

            // ==========================================
            // VÒNG LẶP CHỈ CHẠY YOUTUBE TASKS
            // ==========================================
            while (true) {
                
                echo "\n" . FGd['CYN'] . " [PTC] Bắt đầu quét Task YouTube (FEY)...\n";
                
                // Chạy Task (giới hạn thời gian 900s ~ 15 phút cho mỗi lượt)
                $tasks_done = $this->executeAllYouTubeTasks(Config::cookie($this->mail), 900);
                
                // Nếu có lỗi xác thực (mất session), quay lại đăng nhập
                if ($tasks_done === -1) {
                    echo FGd['RED'] . " [✗] Mất Session hoặc lỗi Token, tiến hành đăng nhập lại...\n";
                    _sle(3);
                    goto login;
                }

                echo FGd['YLW'] . " [PTC] Đã duyệt xong (hoặc không có task).\n";
                
                // ĐẾM NGƯỢC 2 PHÚT (120 GIÂY)
                echo FGd['CYN'] . " [zZ] Bắt đầu nghỉ 2 phút trước khi check lại...\n";
                for ($i = 120; $i > 0; $i--) {
                    echo "\r" . FGd['CYN'] . " [zZ] Đang chờ... {$i}s   " . RSET;
                    _sle(1);
                }
                echo "\r" . str_repeat(" ", 60) . "\r";
                echo FGd['GRN'] . " [✓] Hết 2 phút, kiểm tra lại trạng thái đăng nhập...\n";
                
                // Kiểm tra xem session còn sống không sau 2 phút
                $check = Net::X("{$this->host}/dashboard", 'GET', null, Inf::$cookie, $this->headersCF, $this->host, Inf::$uagent, d: true);
                $body = is_array($check) ? ($check['body'] ?? '') : $check;
                if (empty($body) || strpos($body, 'auth/login') !== false || $body === 99) {
                    echo FGd['RED'] . " [✗] Session đã hết hạn trong lúc chờ. Đăng nhập lại...\n";
                    goto login;
                }
            }
    }
    
    // ==========================================
    // HÀM XỬ LÝ YOUTUBE
    // ==========================================
    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        
        $hash = '';
        $userId = '';
        $userSig = '';
        
        // 1. Giả lập chuyển từ USDT sang FEY
        $noCacheHeaders = ['Cache-Control: no-cache', 'Pragma: no-cache'];
        $this->single_req("{$this->host}/social/usdt?p=aviso", 'GET', null, $ck, "{$this->host}/dashboard", $this->ua, $this->proxy, $noCacheHeaders);
        _sle(1);
        $socialHtml = $this->single_req("{$this->host}/social/fey?p=aviso", 'GET', null, $ck, "{$this->host}/social/usdt?p=aviso", $this->ua, $this->proxy, $noCacheHeaders);
        
        if (empty($socialHtml) || (strpos($socialHtml, 'auth/login') !== false)) {
            return -1;
        }

        // 2. Bóc tách từ HTML (Dùng Regex bao quát nhất)
        if (preg_match('/(?:user_)?hash["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i', $socialHtml, $m)) {
            $hash = $m[1];
        }
        if (preg_match('/"userId"\s*:\s*"([^"]+)"/i', $socialHtml, $m)) {
            $userId = $m[1];
        }
        if (preg_match('/"userSig"\s*:\s*"([^"]+)"/i', $socialHtml, $m)) {
            $userSig = $m[1];
        }

        // 3. Lớp bảo vệ 1: Tự tạo Token FEY từ Cookie (accountValidate)
        if (empty($userId) || strpos(base64_decode($userId), '|FEY') === false) {
            $cookieData = '';
            if (file_exists($ck)) {
                $cookieData .= @file_get_contents($ck);
            }
            if (isset(Inf::$cookie)) {
                $cookieData .= "\n" . (is_array(Inf::$cookie) ? implode("\n", Inf::$cookie) : (string)Inf::$cookie);
            }
            
            // Tìm accountValidate
            if (preg_match('/accountValidate\s+(\d+)/', $cookieData, $m) || preg_match('/accountValidate=(\d+)/', $cookieData, $m)) {
                $userId = base64_encode($m[1] . '|FEY');
                echo FGd['CYN'] . " [i] Đã trích xuất accountValidate từ Cookie: " . $m[1] . "|FEY\n";
            } 
            // Nếu tìm thấy userId nhưng là USDT, tự đổi đuôi sang FEY
            elseif (!empty($userId) && strpos(base64_decode($userId), '|') !== false) {
                $parts = explode('|', base64_decode($userId));
                $userId = base64_encode($parts[0] . '|FEY');
                echo FGd['CYN'] . " [i] Đã chuyển đổi userId từ HTML sang FEY: " . $parts[0] . "|FEY\n";
            }
        }

        // 4. Lớp bảo vệ 2: Nếu thiếu hash hoặc userSig, quét tất cả các chuỗi 64 ký tự
        if (empty($hash) || empty($userSig)) {
            if (preg_match_all('/\b([a-f0-9]{64})\b/i', $socialHtml, $matches)) {
                foreach ($matches[1] as $hex) {
                    if (empty($hash)) {
                        $hash = $hex;
                    } elseif (empty($userSig) && $hex !== $hash) {
                        $userSig = $hex;
                    }
                }
            }
        }

        // 5. Kiểm tra nghiêm ngặt lần cuối
        if (empty($hash) || empty($userId) || empty($userSig)) {
            echo FGd['RED'] . " [✗] Lỗi: Không thể lấy đủ Token.\n";
            echo FGd['YLW'] . " [i] Debug: Hash=" . ($hash ?: 'TRỐNG') . " | UserId=" . ($userId ?: 'TRỐNG') . " | Sig=" . ($userSig ?: 'TRỐNG') . "\n";
            return -1; 
        }
        
        echo FGd['GRN'] . " [✓] Đã khóa mục tiêu FEY (User: " . base64_decode($userId) . ")\n";

        // 6. Identify với Aviso
        $identifyPayload = [
            "hash" => $hash, "ip" => null, "userAgent" => $this->ua,
            "fingerprint" => [
                "fp" => "73d60d0c290e9cab472438ac7ca921cf", 
                "hashFont" => "2f48d5374924fd0ce9bb54863fb00708", 
                "langs" => "vi-VN, vi, fr-FR, fr, en-US, en", 
                "timezone" => "Asia/Saigon",
                "platform" => $this->avisoPlatform, 
                "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen" => "360x806", "memory" => 4, "cpuCores" => 8
            ]
        ];
        $this->avisoPost("/api/v1/youtube/tasks/identify", $identifyPayload, $this->avisoApiKey, $ck);
        
        // 7. Lấy danh sách Task
        $res = $this->avisoGet("/api/v1/youtube/tasks/available?hash={$hash}&platform=" . urlencode($this->avisoPlatform), $this->avisoApiKey, $ck);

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
        
        if (empty($taskIds)) {
            return 0;
        }
        
        $total = count($taskIds);
        echo FGd['CYN'] . " [PTC] Tìm thấy {$total} task khả dụng.\n";
        $done = 0; 
        $failCount = 0;
        
        // 8. Xử lý từng task
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration = $taskData['duration'];
            
            if (microtime(true) + $duration + 5 > $deadline) break;
            
            echo FGd['CYN'] . " [PTC {$num}/{$total}] Đang làm task ID: {$taskData['id']}...\n";
            
            $startPayload = [
                "taskId" => (int)$taskData['id'], "hash" => $hash, "type" => $taskData['type'],
                "platform" => $this->avisoPlatform, "userId" => (string)$userId, "userSig" => $userSig
            ];
            $startRes = $this->avisoPost("/api/v1/youtube/tasks/start", $startPayload, $this->avisoApiKey, $ck);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [PTC] Task {$num} - Start thất bại (Response: " . json_encode($startRes) . ")\n";
                if (++$failCount >= 3) break;
                continue;
            }
            $failCount = 0; 
            $attemptId = $startRes['attemptId'];
            
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'start'], $this->avisoApiKey, $ck);
            
            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [PTC {$num}/{$total}] Đang xem... chờ {$j}s...  " . RSET;
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";
            
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $this->avisoApiKey, $ck);
            $this->avisoPost("/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'check'], $this->avisoApiKey, $ck);
            
            $completeRes = $this->avisoPost("/api/v1/youtube/tasks/complete", ['attemptId' => $attemptId], $this->avisoApiKey, $ck);
            
            if (isset($completeRes['earned']) || isset($completeRes['ok']) || isset($completeRes['success']) || (isset($completeRes['status']) && $completeRes['status'] == 'success') || isset($completeRes['amount'])) {
                echo FGd['GRN'] . " [PTC {$num}/{$total}] ✓ Thành công! Nhận được: " . ($completeRes['amount'] ?? $completeRes['earned'] ?? 'OK') . "\n";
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
            'accept: */*', 'accept-language: en', 
            "origin: {$this->host}", 
            "referer: {$this->host}/", 
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site', 'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($this->avisoHost . $path, 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode($res, true) ?: [];
    }
    
    private function avisoPost($path, $payload, $apiKey, $ck) {
        $headers = [
            'accept: */*', 'accept-language: en', 'content-type: application/json', 
            "origin: {$this->host}", 
            "referer: {$this->host}/", 
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site', 'x-api-key: ' . $apiKey
        ];
        $res = $this->single_req($this->avisoHost . $path, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode($res, true) ?: [];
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


/* ================= HÀM CHECK CLOUDFLARE TOÀN CỤC ================= */
function checkCF($url, $api, $body = null, &$headersCF = []) {
    $html = is_array($body) ? ($body['body'] ?? '') : $body;
    if (empty($html)) return $html;

    $isCF = (stripos($html, 'Just a moment') !== false) || (stripos($html, 'Attention Required!') !== false) || (stripos($html, 'challenges.cloudflare.com') !== false);
    if (!$isCF) return $html; 

    $currentProxy = getenv("PROXY");
    $cf = Cloudflare::exec($api, $url, Inf::$cookie, Inf::$uagent, ['html' => $html, 'proxy' => $currentProxy]);

    if ($cf) {
        [$newHeaders, $newUa] = $cf;
        $headersCF = array_merge((array)$headersCF, (array)$newHeaders);
        Inf::setup($newUa, Inf::$cookie);
        $headersCF['User-Agent'] = $newUa;

        for ($try = 1; $try <= 3; $try++) {
            _sle(2);
            $fix = Net::X($url, 'GET', null, Inf::$cookie, $headersCF, $url, $newUa, d: true);
            if (!empty($fix) && isset($fix['http_code'])) {
                if ($fix['http_code'] === 200 && stripos($fix['body'], 'Just a moment') === false) {
                    Config::credential()['ua'] = $newUa;
                    return $fix['body']; 
                }
            }
        }
    }
    return $html;
}
