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

    // 🔧 PTC-ONLY mode
    private bool $youtube_enabled = true;
    private int $ptc_time_limit = 900;       // max 1 batch = 15 phút
    private int $ptc_check_interval = 240;   // nghỉ giữa 2 lần check

    // PTC counter
    private int $ptc_total_count = 0;
    private string $ptc_counter_file = '';

    private ?array $deviceProfile = null;
    private string $last_raw = '';

    public function __construct() {
        $this->api = onKeys();

        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;

        if ($this->mail === '') die("Không có tài khoản nào được cấu hình trong credential\n");

        // PTC counter dir (ENV → fallback __DIR__)
        $counterDir = getenv('PTC_COUNTER_DIR') ?: (__DIR__ . '/.ptc_counts');
        if (!is_dir($counterDir)) @mkdir($counterDir, 0777, true);
        $this->ptc_counter_file = rtrim($counterDir, '/') . '/' . md5($this->mail) . '.ptc_count';
        $this->loadPtcCounter();

        // Cho phép đổi interval qua ENV
        $envInterval = getenv('PTC_CHECK_INTERVAL');
        if ($envInterval !== false && is_numeric($envInterval) && (int)$envInterval > 0) {
            $this->ptc_check_interval = (int)$envInterval;
        }

        $profile = $this->getDeviceProfile();
        $this->ua = $profile['ua'];

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "LimeFaucet.com — YouTube PTC ONLY");
        $b->task2('info', "acc: {$this->mail}");
        $b->task2('info', "browser: {$profile['family']} | {$profile['platform']} | screen {$profile['screen']}");
        $b->task2('info', "PTC đã xem: {$this->ptc_total_count}");
        $b->task2('info', "Check interval: {$this->ptc_check_interval}s");
    }

    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        @unlink($ck);

        while (true) {
            // ─── Login ───
            echo "\n" . str_repeat("═", 60) . "\n";
            echo FGd['CYN'] . " [AUTH] Đăng nhập...\n";
            echo str_repeat("─", 60) . "\n";

            $login_ok = $this->login($ck);
            if (!$login_ok) {
                echo FGd['RED'] . " [✗] Đăng nhập THẤT BẠI, thử lại sau 60s...\n";
                sleep(60);
                continue;
            }

            // ─── Loop PTC ───
            while (true) {
                echo "\n" . str_repeat("═", 60) . "\n";
                echo FGd['CYN'] . " [PTC] Kiểm tra task YouTube...\n";
                echo str_repeat("─", 60) . "\n";

                $ptc_done = $this->executeAllYouTubeTasks($ck, $this->ptc_time_limit);

                if ($ptc_done === -1) {
                    // Lỗi auth / token → re-login
                    echo FGd['YLW'] . " [PTC] Lỗi xác thực — sẽ đăng nhập lại.\n";
                    break; // thoát inner loop → outer loop → login lại
                }

                if ($ptc_done > 0) {
                    $this->addPtcCount($ptc_done);
                    echo FGd['GRN'] . " [PTC] ✓ Hoàn thành {$ptc_done} task. (Tổng đã xem: {$this->ptc_total_count})\n";
                } elseif ($ptc_done === 0) {
                    echo FGd['YLW'] . " [PTC] Không có task khả dụng.\n";
                }

                // Nghỉ trước lần check kế tiếp
                echo FGd['CYN'] . " [zZ] Chờ {$this->ptc_check_interval}s rồi kiểm tra lại...\n";
                $end = time() + $this->ptc_check_interval;
                while (time() < $end) {
                    $left = $end - time();
                    echo "\r" . FGd['CYN'] . " [zZ] Còn {$left}s...   " . RSET;
                    sleep(min(30, $left));
                }
                echo "\r" . str_repeat(" ", 50) . "\r";
            }
        }
    }

    // ==========================================
    // PTC COUNTER
    // ==========================================

    private function loadPtcCounter(): void {
        if ($this->ptc_counter_file !== '' && is_file($this->ptc_counter_file)) {
            $raw = @file_get_contents($this->ptc_counter_file);
            if ($raw !== false) {
                $this->ptc_total_count = max(0, (int)trim($raw));
            }
        }
    }

    private function savePtcCounter(): void {
        if ($this->ptc_counter_file !== '') {
            @file_put_contents($this->ptc_counter_file, (string)$this->ptc_total_count);
        }
    }

    private function addPtcCount(int $n): void {
        if ($n > 0) {
            $this->ptc_total_count += $n;
            $this->savePtcCounter();
        }
    }

    // ==========================================
    // DEVICE / BROWSER PROFILE
    // ==========================================

    private function getDeviceProfile(): array {
        if ($this->deviceProfile !== null) return $this->deviceProfile;

        $seed = hash('sha256', $this->mail . '::limefaucet::device::v2');
        $h    = hexdec(substr($seed, 0, 12));

        $profiles = [
            ['family'=>'chrome_android',
             'ua'=>'Mozilla/5.0 (Linux; Android 11; SM-A525F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'412x915','viewport'=>'412x823','dpr'=>2.625,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Mali-G72 MP3, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>6,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'chrome_android',
             'ua'=>'Mozilla/5.0 (Linux; Android 12; Pixel 6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'412x892','viewport'=>'412x800','dpr'=>2.625,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Mali-G78 MP20, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>8,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'chrome_android',
             'ua'=>'Mozilla/5.0 (Linux; Android 13; Redmi Note 12) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Mobile Safari/537.36',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'393x873','viewport'=>'393x781','dpr'=>2.75,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Adreno 610, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>4,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'firefox_android',
             'ua'=>'Mozilla/5.0 (Android 13; Mobile; rv:120.0) Gecko/120.0 Firefox/120.0',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'393x873','viewport'=>'393x781','dpr'=>2.75,
             'webgl_vendor'=>'Mozilla','webgl_renderer'=>'Mozilla',
             'cores'=>8,'mem'=>4,'max_touch'=>5,'chrome_runtime'=>false,'plugins'=>3],

            ['family'=>'firefox_android',
             'ua'=>'Mozilla/5.0 (Android 12; Mobile; rv:119.0) Gecko/119.0 Firefox/119.0',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'412x915','viewport'=>'412x823','dpr'=>2.625,
             'webgl_vendor'=>'Mozilla','webgl_renderer'=>'Mozilla',
             'cores'=>8,'mem'=>6,'max_touch'=>5,'chrome_runtime'=>false,'plugins'=>3],

            ['family'=>'samsung_internet',
             'ua'=>'Mozilla/5.0 (Linux; Android 13; SM-S911B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/23.0 Chrome/115.0.0.0 Mobile Safari/537.36',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'393x852','viewport'=>'393x760','dpr'=>3.0,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Adreno 740, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>8,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'opera_android',
             'ua'=>'Mozilla/5.0 (Linux; Android 12; CPH2399) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Mobile Safari/537.36 OPR/79.0.2254.69226',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'412x919','viewport'=>'412x827','dpr'=>2.625,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Mali-G57 MC3, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>8,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'edge_android',
             'ua'=>'Mozilla/5.0 (Linux; Android 12; SM-G991B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36 EdgA/139.0.0.0',
             'platform'=>'Android','platform_js'=>'Linux armv81','ua_mobile'=>true,
             'screen'=>'360x800','viewport'=>'360x708','dpr'=>3.0,
             'webgl_vendor'=>'Google Inc. (ARM)','webgl_renderer'=>'ANGLE (ARM, Mali-G78 MP14, OpenGL ES 3.2)',
             'cores'=>8,'mem'=>8,'max_touch'=>5,'chrome_runtime'=>true,'plugins'=>5],

            ['family'=>'safari_ios',
             'ua'=>'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
             'platform'=>'iOS','platform_js'=>'iPhone','ua_mobile'=>true,
             'screen'=>'390x844','viewport'=>'390x752','dpr'=>3.0,
             'webgl_vendor'=>'Apple Inc.','webgl_renderer'=>'Apple GPU',
             'cores'=>6,'mem'=>4,'max_touch'=>5,'chrome_runtime'=>false,'plugins'=>0],

            ['family'=>'safari_ios',
             'ua'=>'Mozilla/5.0 (iPhone; CPU iPhone OS 16_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.6 Mobile/15E148 Safari/604.1',
             'platform'=>'iOS','platform_js'=>'iPhone','ua_mobile'=>true,
             'screen'=>'393x852','viewport'=>'393x760','dpr'=>3.0,
             'webgl_vendor'=>'Apple Inc.','webgl_renderer'=>'Apple GPU',
             'cores'=>6,'mem'=>6,'max_touch'=>5,'chrome_runtime'=>false,'plugins'=>0],

            ['family'=>'chrome_ios',
             'ua'=>'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/124.0.6367.88 Mobile/15E148 Safari/604.1',
             'platform'=>'iOS','platform_js'=>'iPhone','ua_mobile'=>true,
             'screen'=>'390x844','viewport'=>'390x752','dpr'=>3.0,
             'webgl_vendor'=>'Apple Inc.','webgl_renderer'=>'Apple GPU',
             'cores'=>6,'mem'=>4,'max_touch'=>5,'chrome_runtime'=>false,'plugins'=>0],
        ];

        $p = $profiles[$h % count($profiles)];
        $p['fp_seed']  = substr($seed, 12, 32);
        $p['timezone'] = ['Asia/Ho_Chi_Minh','Asia/Bangkok','Asia/Jakarta','Asia/Manila'][hexdec(substr($seed, 44, 2)) % 4];
        $p['langs']    = ['vi-VN,vi;q=0.9,en;q=0.8','en-US,en;q=0.9','vi-VN,vi;q=0.9','en-US,en;q=0.9,vi;q=0.8'][hexdec(substr($seed, 46, 2)) % 4];
        $p['langs_js'] = explode(',', $p['langs'])[0];

        $this->deviceProfile = $p;
        return $p;
    }

    private function chromeHeaders(): array {
        $p = $this->getDeviceProfile();
        if (!in_array($p['family'], ['chrome_android','chrome_ios','samsung_internet','opera_android','edge_android'])) {
            return [];
        }
        $brands = match($p['family']) {
            'edge_android'     => '"Microsoft Edge";v="139", "Chromium";v="139", "Not;A=Brand";v="99"',
            'opera_android'    => '"Opera";v="79", "Chromium";v="137", "Not;A=Brand";v="99"',
            'samsung_internet' => '"Samsung Internet";v="23", "Chromium";v="115", "Not;A=Brand";v="99"',
            'chrome_ios'       => '"CriOS";v="124", "Chromium";v="124", "Not;A=Brand";v="99"',
            default            => '"Chromium";v="139", "Not;A=Brand";v="99"',
        };
        return [
            "sec-ch-ua: {$brands}",
            'sec-ch-ua-mobile: ?' . ($p['ua_mobile'] ? '1' : '0'),
            'sec-ch-ua-platform: "' . $p['platform'] . '"',
        ];
    }

    // ==========================================
    // YOUTUBE TASKS
    // ==========================================

    private function executeAllYouTubeTasks(string $ck, int $max_seconds = 0): int {
        $deadline = $max_seconds > 0 ? microtime(true) + $max_seconds : PHP_INT_MAX;
        $p = $this->getDeviceProfile();

        $headers = array_merge([
            'accept: */*',
            'content-type: application/json',
            "origin: {$this->host}",
            "referer: {$this->host}/youtube",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin'
        ], $this->chromeHeaders());

        $id_res  = $this->single_req("{$this->host}/api/youtube/identity", 'GET', null, $ck, "{$this->host}/youtube", $this->ua, $this->proxy, $headers);

        if (stripos((string)$id_res, '<!DOCTYPE') !== false || stripos((string)$id_res, '<html') !== false) {
            echo FGd['YLW'] . " [PTC] Bỏ qua: API trả HTML (Cloudflare/WAF chặn).\n";
            return 0;
        }

        $id_data = json_decode($id_res, true);

        $hash    = $id_data['user_hash'] ?? $id_data['hash'] ?? $id_data['userHash'] ?? '';
        $userId  = $id_data['user_id'] ?? $id_data['userId'] ?? $id_data['uid'] ?? $id_data['id'] ?? '';
        $userSig = $id_data['user_sig'] ?? $id_data['userSig'] ?? $id_data['sig'] ?? $id_data['signature'] ?? '';
        $apiKey  = $id_data['api_key'] ?? $id_data['apiKey'] ?? '';

        if (empty($apiKey) && preg_match('/ak_[a-f0-9]{20,60}/i', (string)$id_res, $m)) {
            $apiKey = $m[0];
        }

        if (empty($hash) || empty($userId) || empty($userSig) || empty($apiKey)) {
            $offers_res = $this->single_req("{$this->host}/api/watch/offers", 'GET', null, $ck, "{$this->host}/youtube", $this->ua, $this->proxy, $headers);

            if (stripos((string)$offers_res, '<!DOCTYPE') !== false || stripos((string)$offers_res, '<html') !== false) {
                echo FGd['YLW'] . " [PTC] Bỏ qua: offers trả HTML (Cloudflare/WAF chặn).\n";
                return 0;
            }

            if (empty($hash) && preg_match('/"user_hash"\s*:\s*"([^"]+)"/i', (string)$offers_res, $m)) $hash = $m[1];
            if (empty($hash) && preg_match('/"hash"\s*:\s*"([^"]+)"/i', (string)$offers_res, $m)) $hash = $m[1];
            if (empty($userId) && preg_match('/"user_id"\s*:\s*"?(\d+)"?/i', (string)$offers_res, $m)) $userId = $m[1];
            if (empty($userId) && preg_match('/"userId"\s*:\s*"?(\d+)"?/i', (string)$offers_res, $m)) $userId = $m[1];
            if (empty($userSig) && preg_match('/"user_sig"\s*:\s*"([^"]+)"/i', (string)$offers_res, $m)) $userSig = $m[1];
            if (empty($userSig) && preg_match('/"userSig"\s*:\s*"([^"]+)"/i', (string)$offers_res, $m)) $userSig = $m[1];
            if (empty($apiKey) && preg_match('/ak_[a-f0-9]{20,60}/i', (string)$offers_res, $m)) $apiKey = $m[0];
        }

        if (empty($hash) || empty($userId) || empty($userSig) || empty($apiKey)) {
            $raw = substr((string)$this->last_raw, 0, 160);
            echo FGd['RED'] . " [PTC] Lỗi: Thiếu Token xác thực (hash/uid/sig/key)" . ($raw ? " | raw: {$raw}" : "") . "\n";
            return -1;
        }

        $identifyPayload = [
            "hash"        => $hash,
            "ip"          => null,
            "userAgent"   => $this->ua,
            "fingerprint" => [
                "fp"       => $p['fp_seed'],
                "hashFont" => md5($p['fp_seed'] . 'font'),
                "langs"    => $p['langs_js'],
                "timezone" => $p['timezone'],
                "platform" => $p['platform_js'],
                "gpu"      => "{$p['webgl_vendor']}~{$p['webgl_renderer']}",
                "screen"   => $p['screen'],
                "memory"   => $p['mem'],
                "cpuCores" => $p['cores'],
            ]
        ];
        $this->avisoPost("/api/v1/youtube/tasks/identify", $identifyPayload, $apiKey, $ck);

        $platformParam = urlencode($p['platform_js']);
        $res = $this->avisoGet("/api/v1/youtube/tasks/available?hash={$hash}&platform={$platformParam}", $apiKey, $ck);

        if (stripos((string)$this->last_raw, '<!DOCTYPE') !== false || stripos((string)$this->last_raw, '<html') !== false) {
            echo FGd['YLW'] . " [PTC] Bỏ qua: tasks/available trả HTML (Cloudflare/WAF chặn).\n";
            return 0;
        }

        $taskIds   = [];
        $tasksList = $res['tasks'] ?? $res;

        if (is_array($tasksList)) {
            foreach (['ads', 'like', 'sub'] as $cat) {
                if (isset($tasksList[$cat]) && is_array($tasksList[$cat])) {
                    foreach ($tasksList[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id'       => $task['id'],
                                'type'     => $task['type'] ?? $cat,
                                'duration' => (int)($task['duration'] ?? $task['timer'] ?? 5)
                            ];
                        }
                    }
                }
            }
        }

        if (empty($taskIds)) return 0;

        $total     = count($taskIds);
        echo FGd['CYN'] . " [PTC] Tìm thấy {$total} task khả dụng.\n";
        $done      = 0;
        $failCount = 0;

        foreach ($taskIds as $i => $taskData) {
            $num      = $i + 1;
            $duration = $taskData['duration'];

            if (microtime(true) + $duration + 5 > $deadline) break;

            echo FGd['CYN'] . " [PTC {$num}/{$total}] Đang làm task ID: {$taskData['id']}...\n";

            $startPayload = [
                "taskId"   => (int)$taskData['id'],
                "hash"     => $hash,
                "type"     => $taskData['type'],
                "platform" => $p['platform_js'],
                "userId"   => (string)$userId,
                "userSig"  => $userSig
            ];
            $startRes = $this->avisoPost("/api/v1/youtube/tasks/start", $startPayload, $apiKey, $ck);

            if (!isset($startRes['attemptId'])) {
                $raw = !empty($startRes) ? json_encode($startRes) : substr((string)$this->last_raw, 0, 200);
                echo FGd['RED'] . " [PTC] Task {$num} - Start thất bại (Response: {$raw})\n";
                if (stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<html') !== false) {
                    echo FGd['YLW'] . " [PTC] Dừng PTC do server trả HTML (WAF/Cloudflare).\n";
                    break;
                }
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
                $raw = !empty($completeRes) ? json_encode($completeRes) : substr((string)$this->last_raw, 0, 200);
                echo FGd['RED'] . " [PTC {$num}/{$total}] ✗ Lỗi chốt: {$raw}\n";
            }
            _sle(1);
        }

        return $done;
    }

    private function avisoGet($path, $apiKey, $ck) {
        $headers = array_merge([
            'accept: */*',
            'accept-language: en',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'x-api-key: ' . $apiKey
        ], $this->chromeHeaders());

        $res = $this->single_req($this->avisoHost . $path, 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode((string)$res, true) ?: [];
    }

    private function avisoPost($path, $payload, $apiKey, $ck) {
        $headers = array_merge([
            'accept: */*',
            'accept-language: en',
            'content-type: application/json',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'x-api-key: ' . $apiKey
        ], $this->chromeHeaders());

        $res = $this->single_req($this->avisoHost . $path, 'POST', json_encode($payload), $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode((string)$res, true) ?: [];
    }

    // ==========================================
    // AUTH
    // ==========================================

    private function login($ck): bool {
        // Lấy cookie ban đầu
        $this->single_req("{$this->host}/", 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy);

        $payload = json_encode(['email' => $this->mail, 'referral_code' => null]);
        $headers = array_merge([
            'accept: */*',
            'content-type: application/json',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin'
        ], $this->chromeHeaders());

        $this->single_req("{$this->host}/api/auth/login", 'POST', $payload, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);

        $me = $this->getProfile($ck);
        if ($me && !isset($me['error']) && !isset($me['message'])) {
            $email   = $me['email'] ?? ($me['user']['email'] ?? $this->mail);
            $balance = $me['balance'] ?? ($me['user']['balance'] ?? '0');
            echo FGd['GRN'] . " [✓] Đăng nhập thành công! (User: {$email} | Balance: {$balance})\n";
            return true;
        }
        return false;
    }

    private function getProfile($ck) {
        $headers = ['accept: */*', 'content-type: application/json', "referer: {$this->host}/"];
        $res = $this->single_req("{$this->host}/api/auth/me", 'GET', null, $ck, "{$this->host}/", $this->ua, $this->proxy, $headers);
        return json_decode((string)$res, true);
    }

    // ==========================================
    // HTTP
    // ==========================================

    private function single_req($url, $method, $payload, $ck, $ref, $ua, $proxy, $headers = null) {
        $this->last_raw = '';

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($ck) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $ck);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $ck);
        }
        if ($ua) curl_setopt($ch, CURLOPT_USERAGENT, $ua);
        if ($ref) curl_setopt($ch, CURLOPT_REFERER, $ref);

        if (!empty($proxy)) {
            $parsed = parse_url($proxy);
            if ($parsed && isset($parsed['host'])) {
                curl_setopt($ch, CURLOPT_PROXY, $parsed['host'] . ':' . ($parsed['port'] ?? 80));
                if (isset($parsed['user'])) {
                    curl_setopt($ch, CURLOPT_PROXYUSERPWD, $parsed['user'] . ':' . ($parsed['pass'] ?? ''));
                }
            }
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $res = curl_exec($ch);
        if ($res === false) {
            $this->last_raw = curl_error($ch);
        } else {
            $this->last_raw = (string)$res;
        }
        @curl_close($ch);
        return $res;
    }
})->exec();