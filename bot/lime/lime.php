<?php
#_die();
return (new class {

    use Base;

    private $api;
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;

    private string $host   = 'https://nobitafc.com';
    private string $ahHost = 'https://ahproxy.com';
    private string $ahKey  = 'pg_uas32gtfxndm71jtpvjea73a';

    private string $avisoHost     = 'https://aviso.bz';
    private string $avisoKey      = 'ak_81359f81da81bb5caba5601c5aad889f738d9d3a';
    private string $avisoPlatform = 'Linux armv81';

    private bool $debug = false;
    private string $last_raw = '';
    private array $last_headers = [];
    private array $last_response_headers = [];
    private string $current_csrf = '';

    private string $cachedHash = '';
    private string $cachedUserSig = '';
    private int $cachedUserId = 0;

    private string $lastDashboardHtml = '';
    private string $lastYoutubeHtml = '';

    private int $wait_seconds = 2740; // 35 phút

    public function __construct() {
        $this->api = onKeys();

        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;

        if ($this->mail === '') {
            die("Không có tài khoản nào được cấu hình trong credential\n");
        }

        $this->ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', 'NobitaFC.com (AH Captcha + Login + YouTube Tasks)');
        $b->task2('info', "acc: {$this->mail}");
    }

    private function dbg(string $msg): void {
        if ($this->debug) echo FGd['CYN'] . " [DEBUG] {$msg}\n";
    }

    // =========================================================
    // TERTUYUL KEY
    // =========================================================

    private function findKeyRecursive($data): ?string {
        if (is_string($data)) {
            $s = trim($data);
            if (preg_match('/^[a-f0-9]{32}$/i', $s)) return $s;
            if (preg_match('/(?:key|token)=([a-f0-9]{32})/i', $s, $m)) return $m[1];
            return null;
        }
        if (is_object($data)) $data = (array)$data;
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                if (stripos((string)$k, 'tertuyul') !== false) {
                    $r = $this->findKeyRecursive($v);
                    if ($r !== null) return $r;
                }
            }
            foreach ($data as $v) {
                $r = $this->findKeyRecursive($v);
                if ($r !== null) return $r;
            }
        }
        return null;
    }

    private function getTertuyulKey(): string {
        $k = $this->findKeyRecursive($this->api);
        if ($k !== null) return $k;
        if (is_array($this->api) && !empty($this->api['tertuyul'])) return trim((string)$this->api['tertuyul']);
        if (is_object($this->api) && !empty($this->api->tertuyul)) return trim((string)$this->api->tertuyul);
        throw new Exception("Không tìm thấy API key tertuyul trong onKeys()");
    }

    // =========================================================
    // HTTP
    // =========================================================

    private function req(
        string $url,
        string $method,
        $payload,
        string $ck,
        ?string $referer = null,
        array $headers = [],
        bool $useProxy = true
    ): string {
        $this->last_raw = '';
        $this->last_headers = [];
        $this->last_response_headers = [];

        $ch = curl_init($url);
        $h = $headers;
        $h[] = 'Expect:';

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_USERAGENT      => $this->ua,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                $len = strlen($line);
                $trim = trim($line);
                if ($trim !== '') {
                    $this->last_headers[] = $trim;
                    if (strpos($trim, ':') !== false) {
                        [$k, $v] = explode(':', $trim, 2);
                        $this->last_response_headers[strtolower(trim($k))] = trim($v);
                    }
                }
                return $len;
            },
        ]);

        if ($referer) curl_setopt($ch, CURLOPT_REFERER, $referer);

        if ($ck !== '') {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $ck);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $ck);
        }

        if ($useProxy && !empty($this->proxy)) {
            $p = parse_url($this->proxy);
            if ($p && !empty($p['host'])) {
                curl_setopt($ch, CURLOPT_PROXY, $p['host'] . ':' . ($p['port'] ?? 80));
                if (!empty($p['user'])) {
                    curl_setopt($ch, CURLOPT_PROXYUSERPWD, $p['user'] . ':' . ($p['pass'] ?? ''));
                }
            }
        }

        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $res  = curl_exec($ch);
        $err  = curl_error($ch);

        if ($res === false) {
            $this->last_raw = "CURL_ERROR: {$err}";
            $this->dbg("HTTP {$method} {$url} -> ERR {$err}");
            if (PHP_VERSION_ID < 80000) @curl_close($ch);
            return '';
        }

        $this->last_raw = (string)$res;
        if (PHP_VERSION_ID < 80000) @curl_close($ch);
        return $this->last_raw;
    }

    private function chromeHeadersMobile(): array {
        return [
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1',
            'sec-ch-ua-platform: "Android"',
        ];
    }

    private function ahStartHeaders(): array {
        return array_merge([
            'accept: */*',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'content-type: text/plain',
            'origin: https://nobitafc.com',
            'pragma: no-cache',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
        ], $this->chromeHeadersMobile());
    }

    private function ahImgHeaders(): array {
        return array_merge([
            'accept: image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'pragma: no-cache',
            'sec-fetch-dest: image',
            'sec-fetch-mode: no-cors',
            'sec-fetch-site: cross-site',
        ], $this->chromeHeadersMobile());
    }

    private function nobitaHeaders(): array {
        return array_merge([
            'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'pragma: no-cache',
            'sec-fetch-dest: document',
            'sec-fetch-mode: navigate',
            'sec-fetch-site: same-origin',
            'sec-fetch-user: ?1',
            'upgrade-insecure-requests: 1',
        ], $this->chromeHeadersMobile());
    }

    // =========================================================
    // CSRF
    // =========================================================

    private function extractCsrf(string $html, array $headers = []): string {
        foreach ($headers as $h) {
            if (stripos($h, 'x-csrf:') === 0) {
                $v = trim(substr($h, 7));
                if ($v !== '') return $v;
            }
        }
        if (!empty($this->last_response_headers['x-csrf-token'])) {
            return $this->last_response_headers['x-csrf-token'];
        }

        $patterns = [
            '/<meta[^>]+name=["\']csrf-token["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+name=["\']csrf["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/name=["\']_token["\'][^>]*value=["\']([^"\']+)["\']/i',
            '/name=["\']csrf_token["\'][^>]*value=["\']([^"\']+)["\']/i',
            '/name=["\']csrf["\'][^>]*value=["\']([^"\']+)["\']/i',
            '/csrf_token\s*[:=]\s*["\']([^"\']+)["\']/i',
            '/["\']csrf["\']\s*:\s*["\']([^"\']+)["\']/i',
            '/["\']_token["\']\s*:\s*["\']([^"\']+)["\']/i',
            '/csrfToken\s*[:=]\s*["\']([^"\']+)["\']/i',
            '/x-csrf["\']?\s*[:=]\s*["\']([^"\']+)["\']/i',
        ];

        foreach ($patterns as $pat) {
            if (preg_match($pat, $html, $m)) return $m[1];
        }
        return '';
    }

    // =========================================================
    // AH CAPTCHA
    // =========================================================

    private function isValidImg(string $raw): bool {
        if (strlen($raw) < 200) return false;
        $head = substr($raw, 0, 300);
        if (stripos($head, '<!DOCTYPE') !== false || stripos($head, '<html') !== false) return false;
        return @getimagesizefromstring($raw) !== false;
    }

    private function imgToPngBase64(string $raw): ?string {
        $info = @getimagesizefromstring($raw);
        if (!$info) return null;

        $mime = $info['mime'] ?? '';
        if ($mime === 'image/png' || $mime === 'image/jpeg') {
            return base64_encode($raw);
        }

        if (!function_exists('imagecreatefromstring')) return base64_encode($raw);

        $im = @imagecreatefromstring($raw);
        if (!$im) return null;

        $w = imagesx($im);
        $h = imagesy($im);
        $bg = imagecreatetruecolor($w, $h);
        imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
        imagecopy($bg, $im, 0, 0, 0, 0, $w, $h);

        ob_start();
        imagepng($bg);
        $png = ob_get_clean();

        @imagedestroy($im);
        @imagedestroy($bg);

        return $png !== false ? base64_encode($png) : null;
    }

    private function tertuyulSend(array $post): string {
        $endpoint = 'http://api.tertuyul.my.id/in.php';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $post,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER     => ['Expect:'],
        ]);

        $res = curl_exec($ch);
        if (PHP_VERSION_ID < 80000) @curl_close($ch);
        return (string)$res;
    }

    private function tertuyulPoll(string $apiKey, string $taskId): ?string {
        $endpoint = 'http://api.tertuyul.my.id/res.php';

        for ($i = 0; $i < 40; $i++) {
            sleep(3);

            $post = [
                'key'    => $apiKey,
                'action' => 'get',
                'id'     => $taskId,
                'json'   => '1',
            ];

            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $post,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTPHEADER     => ['Expect:'],
            ]);

            $res = curl_exec($ch);
            if (PHP_VERSION_ID < 80000) @curl_close($ch);

            $d = json_decode((string)$res, true);

            if (is_array($d) && (int)($d['status'] ?? 0) === 1 && isset($d['request'])) {
                return (string)$d['request'];
            }

            $msg = is_array($d) ? (string)($d['request'] ?? '') : (string)$res;
            if (stripos($msg, 'NOT_READY') !== false || stripos($msg, 'CAPCHA_NOT_READY') !== false) {
                continue;
            }

            return null;
        }

        return null;
    }

    private function tertuyulPicmatchBatch(string $mainB64, array $threeB64): ?int {
        $apiKey = $this->getTertuyulKey();

        $post = [
            'key'    => $apiKey,
            'method' => 'picmatch',
            'main'   => $mainB64,
            '1'      => $threeB64[0],
            '2'      => $threeB64[1],
            '3'      => $threeB64[2],
            'json'   => '1',
        ];

        $raw = $this->tertuyulSend($post);
        $d   = json_decode($raw, true);

        if (!is_array($d) || (int)($d['status'] ?? 0) !== 1 || empty($d['request'])) {
            return null;
        }

        $ans = $this->tertuyulPoll($apiKey, (string)$d['request']);
        if ($ans === null) return null;

        if (!preg_match('/(\d+)/', $ans, $m)) return null;
        $idx = (int)$m[1];

        if ($idx < 1 || $idx > 3) return null;
        return $idx - 1;
    }

    private function solvePicmatch6(string $targetB64, array $candB64): ?int {
        $i1 = $this->tertuyulPicmatchBatch($targetB64, [$candB64[0], $candB64[1], $candB64[2]]);
        if ($i1 !== null) return $i1;

        $i2 = $this->tertuyulPicmatchBatch($targetB64, [$candB64[3], $candB64[4], $candB64[5]]);
        if ($i2 !== null) return 3 + $i2;

        return null;
    }

    private function solveAhCaptcha(): ?string {
        $referer = "{$this->host}/";

        $fingerprint = [
            'ua'    => $this->ua,
            'wd'    => false,
            'lang'  => 5,
            'langs' => 'vi-VN,vi,fr-FR,fr,en-US',
            'plug'  => 0,
            'hc'    => 8,
            'tp'    => 2,
            'mob'   => true,
            'sw'    => 360,
            'sh'    => 806,
            'iw'    => 360,
            'ih'    => 666,
            'ow'    => 360,
            'oh'    => 666,
            'tz'    => 'Asia/Saigon',
            'tzo'   => -420,
            'gl'    => '',
            'chr'   => true,
            'hl'    => false,
        ];

        $startBody = json_encode([
            'k' => $this->ahKey,
            's' => $fingerprint,
            'p' => $referer,
        ]);

        $startRes = $this->req(
            "{$this->ahHost}/api/v1/captcha/start",
            'POST',
            $startBody,
            '',
            $referer,
            $this->ahStartHeaders(),
            true
        );

        $start = json_decode($startRes, true);
        if (!is_array($start) || ($start['status'] ?? '') !== 'challenge') {
            return null;
        }

        $cid    = (string)($start['c'] ?? '');
        $target = (string)($start['target'] ?? '');
        $imgs   = $start['imgs'] ?? [];

        if ($cid === '' || $target === '' || count($imgs) < 6) {
            return null;
        }

        $targetRaw = $this->req($target, 'GET', null, '', $referer, $this->ahImgHeaders(), true);
        if (!$this->isValidImg($targetRaw)) return null;

        $targetB64 = $this->imgToPngBase64($targetRaw);
        if ($targetB64 === null) return null;

        $candB64 = [];
        foreach (array_slice($imgs, 0, 6) as $url) {
            $raw = $this->req($url, 'GET', null, '', $referer, $this->ahImgHeaders(), true);
            if (!$this->isValidImg($raw)) return null;

            $b64 = $this->imgToPngBase64($raw);
            if ($b64 === null) return null;
            $candB64[] = $b64;
        }

        $ansIdx = $this->solvePicmatch6($targetB64, $candB64);
        if ($ansIdx === null) return null;

        $answerBody = json_encode([
            'c' => $cid,
            'i' => $ansIdx,
            'p' => $referer,
        ]);

        $answerRes = $this->req(
            "{$this->ahHost}/api/v1/captcha/answer",
            'POST',
            $answerBody,
            '',
            $referer,
            $this->ahStartHeaders(),
            true
        );

        $ans = json_decode($answerRes, true);
        if (!is_array($ans) || ($ans['status'] ?? '') !== 'ok' || empty($ans['token'])) {
            return null;
        }

        return (string)$ans['token'];
    }

    // =========================================================
    // LOGIN NOBITAfC
    // =========================================================

    private function login(string $ck): bool {
        $home = $this->req("{$this->host}/", 'GET', null, $ck, "{$this->host}/", $this->nobitaHeaders(), true);
        $csrf = $this->extractCsrf($home, $this->last_headers);

        if ($csrf === '') return false;

        $this->current_csrf = $csrf;

        $token = $this->solveAhCaptcha();
        if ($token === null) return false;

        $fp = bin2hex(random_bytes(32));
        $ot = (string)rand(100000, 999999);

        $form = http_build_query([
            'email'   => $this->mail,
            'cap'     => $token,
            'fp'      => $fp,
            'website' => '',
            'bt'      => '',
            'ot'      => $ot,
            'csrf'    => $csrf,
        ]);

        $loginHeaders = array_merge([
            'accept: */*',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'content-type: application/x-www-form-urlencoded',
            'origin: https://nobitafc.com',
            'pragma: no-cache',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin',
            "x-csrf: {$csrf}",
            'x-requested-with: fetch',
        ], $this->chromeHeadersMobile());

        $this->req(
            "{$this->host}/ajax/login",
            'POST',
            $form,
            $ck,
            "{$this->host}/",
            $loginHeaders,
            true
        );

        $dash = $this->req(
            "{$this->host}/dashboard",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->nobitaHeaders(),
            true
        );

        $this->lastDashboardHtml = $dash;
        @file_put_contents(Config::cookie('dashboard_' . md5($this->mail) . '.html'), $dash);

        if ($this->isDashboardValid($dash)) {
            echo FGd['GRN'] . " [✓] Đăng nhập thành công: {$this->mail}\n";
            return true;
        }

        return false;
    }

    private function isDashboardValid(string $dash): bool {
        return stripos($dash, 'logout') !== false || stripos($dash, 'dashboard') !== false || stripos($dash, 'balance') !== false;
    }

    private function isSessionValid(string $ck): bool {
        $dash = $this->req(
            "{$this->host}/dashboard",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->nobitaHeaders(),
            true
        );
        if ($this->isDashboardValid($dash)) {
            $this->lastDashboardHtml = $dash;
            return true;
        }
        return false;
    }

    // =========================================================
    // AVISO IDENTITY
    // =========================================================

    private function extract_aviso_identity(string $html, string $csrf = ''): array {
        $hash = '';
        $userSig = '';
        $userId = 0;

        foreach ([
            '/"(?:userId|user_id)"\s*:\s*"?(\d+)"?/i',
            '/data-user-?id=["\'](\d+)["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) {
                $userId = (int)$m[1];
                break;
            }
        }

        foreach ([
            '/"(?:hash|userHash|avisoHash|clientHash)"\s*:\s*"([a-f0-9]{64})"/i',
            '/data-(?:aviso-)?hash=["\']([a-f0-9]{64})["\']/i',
            '/\bhash=["\']([a-f0-9]{64})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) {
                $hash = $m[1];
                break;
            }
        }

        foreach ([
            '/"(?:userSig|user_sig|sig|signature)"\s*:\s*"([a-f0-9]{64})"/i',
            '/data-(?:user-)?sig(?:nature)?=["\']([a-f0-9]{64})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) {
                $userSig = $m[1];
                break;
            }
        }

        if ($hash === '' || $userSig === '') {
            $clean = $html;
            $ignore = [];
            if ($csrf !== '') $ignore[] = $csrf;
            if ($this->current_csrf !== '') $ignore[] = $this->current_csrf;
            if (isset($this->last_response_headers['x-csrf-token'])) $ignore[] = $this->last_response_headers['x-csrf-token'];

            foreach ($ignore as $token) {
                if ($token !== '') $clean = str_replace($token, '', $clean);
            }

            if (preg_match_all('/[a-f0-9]{64}/i', $clean, $matches)) {
                $hex = array_values(array_diff(array_unique($matches[0]), $ignore));

                if ($userSig !== '' && $hash === '') {
                    foreach ($hex as $candidate) {
                        if ($candidate !== $userSig) {
                            $hash = $candidate;
                            break;
                        }
                    }
                } elseif ($hash !== '' && $userSig === '') {
                    foreach ($hex as $candidate) {
                        if ($candidate !== $hash) {
                            $userSig = $candidate;
                            break;
                        }
                    }
                } elseif ($hash === '' && $userSig === '') {
                    if (isset($hex[0])) $hash = $hex[0];
                    if (isset($hex[1])) $userSig = $hex[1];
                }
            }
        }

        return [$hash, $userSig, $userId];
    }

    private function fetchAvisoIdentity(string $ck, int &$userId): array {
        $hash = '';
        $userSig = '';

        $identity_endpoints = [
            '/api/youtube/config',
            '/api/youtube/session',
            '/api/youtube/identity',
            '/api/tasks/identity',
            '/api/task/identity',
            '/api/aviso/config',
            '/api/aviso/identity',
        ];

        $id_headers = [
            'accept: application/json, */*',
            'referer: ' . $this->host . '/youtube',
            'user-agent: ' . $this->ua,
            'x-requested-with: XMLHttpRequest',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin',
        ];

        foreach ($identity_endpoints as $ep) {
            $res = $this->req("{$this->host}{$ep}", 'GET', null, $ck, "{$this->host}/youtube", $id_headers, true);
            if (empty($res) || $res === 'null' || stripos($res, 'not found') !== false || stripos($res, '<html') !== false) {
                continue;
            }

            $data = json_decode($res, true);
            if (!is_array($data)) continue;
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

            foreach (['userId', 'user_id', 'uid'] as $k) {
                if (!empty($data[$k]) && is_numeric($data[$k]) && $userId === 0) {
                    $userId = (int)$data[$k];
                    break;
                }
            }

            if ($hash !== '' && $userSig !== '') {
                return [$hash, $userSig];
            }
        }

        for ($try = 0; $try < 2 && ($hash === '' || $userSig === ''); $try++) {
            $page = $try === 0 ? "{$this->host}/youtube" : "{$this->host}/dashboard";
            $html = $this->req($page, 'GET', null, $ck, "{$this->host}/dashboard", $this->nobitaHeaders(), true);
            if ($try === 0) $this->lastYoutubeHtml = $html;

            $csrf = $this->last_response_headers['x-csrf-token'] ?? $this->current_csrf;
            if (!empty($html)) {
                [$h, $s, $u] = $this->extract_aviso_identity($html, $csrf);
                if ($h !== '') $hash = $h;
                if ($s !== '') $userSig = $s;
                if ($u > 0 && $userId === 0) $userId = $u;
            }

            if ($hash === '' || $userSig === '') sleep(2);
        }

        return [$hash, $userSig];
    }

    // =========================================================
    // AVISO API + YOUTUBE TASKS
    // =========================================================

    private function avisoGet($url, string $ck) {
        $headers = [
            'accept: */*',
            'accept-language: en',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->ua,
            'x-api-key: ' . $this->avisoKey,
        ];
        return json_decode($this->req($url, 'GET', null, $ck, "{$this->host}/", $headers, true), true) ?: ['error' => 'parse_fail'];
    }

    private function avisoPost($url, $payload, string $ck) {
        $headers = [
            'accept: */*',
            'accept-language: en',
            'content-type: application/json',
            "origin: {$this->host}",
            "referer: {$this->host}/",
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'user-agent: ' . $this->ua,
            'x-api-key: ' . $this->avisoKey,
        ];
        return json_decode($this->req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $headers, true), true) ?: ['error' => 'parse_fail'];
    }

    private function parseAvisoTasks($aviso_res): array {
        $taskIds = [];
        if (!is_array($aviso_res)) return $taskIds;

        foreach (['ads', 'like', 'sub'] as $cat) {
            if (isset($aviso_res[$cat]) && is_array($aviso_res[$cat])) {
                foreach ($aviso_res[$cat] as $task) {
                    if (isset($task['id'])) {
                        $taskIds[] = [
                            'id' => $task['id'],
                            'type' => $task['type'] ?? $cat,
                            'duration' => (int)($task['duration'] ?? 10),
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
                                'id' => $task['id'],
                                'type' => $task['type'] ?? 'ads',
                                'duration' => (int)($task['duration'] ?? 10),
                            ];
                        }
                    }
                }
            }
        }
        return $taskIds;
    }

    private function runYoutubeTasks(string $ck, int $userId): void {
        $hash = '';
        $userSig = '';

        if ($this->cachedHash !== '' && $this->cachedUserSig !== '') {
            $hash = $this->cachedHash;
            $userSig = $this->cachedUserSig;
        } else {
            [$hash, $userSig] = $this->fetchAvisoIdentity($ck, $userId);
            if ($hash === '' || $userSig === '') {
                echo FGd['RED'] . " [YOUTUBE] Không lấy được identity.\n";
                return;
            }
            $this->cachedHash = $hash;
            $this->cachedUserSig = $userSig;
            $this->cachedUserId = $userId;
        }

        $mh = md5($this->mail);
        $mem = (hexdec(substr($mh, 0, 2)) % 2 === 0) ? 4 : 8;
        $cores = (hexdec(substr($mh, 2, 2)) % 2 === 0) ? 8 : 4;

        $identifyPayload = [
            "hash" => $hash,
            "ip" => null,
            "userAgent" => $this->ua,
            "fingerprint" => [
                "fp" => md5($this->mail),
                "hashFont" => md5(md5($this->mail) . 'font'),
                "langs" => "vi-VN, vi, fr-FR, fr, en-US, en",
                "timezone" => "Asia/Saigon",
                "platform" => "Linux armv81",
                "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)",
                "screen" => "360x806",
                "memory" => $mem,
                "cpuCores" => $cores,
            ],
        ];

        $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/identify", $identifyPayload, $ck);
        $this->avisoGet("{$this->avisoHost}/api/v1/youtube/tasks/counters?hash={$hash}&platform=Linux+armv81", $ck);

        $aviso_res = $this->avisoGet("{$this->avisoHost}/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81", $ck);
        $taskIds = $this->parseAvisoTasks($aviso_res);

        if (empty($taskIds)) {
            echo FGd['YLW'] . " [YOUTUBE] Không có task khả dụng.\n";
            return;
        }

        $total = count($taskIds);
        echo FGd['GRN'] . " [YOUTUBE] Đang có {$total} task khả dụng.\n";

        $done = 0;
        $failCount = 0;

        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration = $taskData['duration'];

            $startPayload = [
                "taskId" => (int)$taskData['id'],
                "hash" => $hash,
                "type" => $taskData['type'],
                "platform" => "Linux armv81",
                "userId" => (string)$userId,
                "userSig" => (string)$userSig,
            ];

            $startRes = $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/start", $startPayload, $ck);

            if (!isset($startRes['attemptId'])) {
                $errMsg = $startRes['error'] ?? $startRes['message'] ?? 'unknown';

                if (stripos($errMsg, 'invalid_identity_signature') !== false || stripos($errMsg, 'identity_signature_required') !== false) {
                    $this->cachedHash = '';
                    $this->cachedUserSig = '';

                    [$newHash, $newSig] = $this->fetchAvisoIdentity($ck, $userId);
                    if ($newHash !== '' && $newSig !== '') {
                        $hash = $newHash;
                        $userSig = $newSig;
                        $this->cachedHash = $hash;
                        $this->cachedUserSig = $userSig;

                        $startPayload['hash'] = $hash;
                        $startPayload['userSig'] = $userSig;
                        $startRes = $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/start", $startPayload, $ck);
                    }
                }

                if (!isset($startRes['attemptId'])) {
                    echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$total} lỗi start: {$errMsg}\n";
                    if (++$failCount >= 3) break;
                    continue;
                }
            }

            $failCount = 0;
            $attemptId = $startRes['attemptId'];

            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'start'], $ck);

            $watchTime = $duration + 1;
            echo FGd['YLW'] . " [YOUTUBE] Đang xem task {$num}/{$total} ({$watchTime}s)...\n";
            sleep($watchTime);

            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $ck);
            sleep(1);
            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'check'], $ck);

            $completeRes = $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/complete", ['attemptId' => $attemptId], $ck);

            if (isset($completeRes['earned']) || isset($completeRes['ok']) || (($completeRes['success'] ?? false) === true)) {
                echo FGd['GRN'] . " [YOUTUBE] ✓ Task {$num}/{$total} xem và nhận thưởng thành công (+" . ($completeRes['earned'] ?? 'OK') . ")\n";
                $done++;
            } else {
                echo FGd['RED'] . " [YOUTUBE] ✗ Task {$num}/{$total} không nhận được thưởng.\n";
            }

            sleep(1);
        }

        echo FGd['CYN'] . " [YOUTUBE] Hoàn tất {$done}/{$total} task.\n";
    }

    // =========================================================
    // WAIT
    // =========================================================

    private function wait35Minutes(): void {
        $minutes = (int)round($this->wait_seconds / 60);
        echo FGd['CYN'] . " [WAIT] Chờ {$minutes} phút trước khi kiểm tra task tiếp theo...\n";

        $end = time() + $this->wait_seconds;
        while (time() < $end) {
            $rem = $end - time();
            sleep(min(10, max(1, $rem)));
        }

        echo FGd['CYN'] . " [WAIT] Đã hết thời gian chờ, kiểm tra task...\n";
    }

    // =========================================================
    // EXEC
    // =========================================================

    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        $loggedIn = false;

        while (true) {
            if (!$loggedIn) {
                @unlink($ck);
                $this->cachedHash = '';
                $this->cachedUserSig = '';
                $this->cachedUserId = 0;

                $ok = $this->login($ck);

                if (!$ok) {
                    echo FGd['RED'] . " [✗] Đăng nhập thất bại, thử lại sau 30s...\n";
                    sleep(30);
                    continue;
                }

                $loggedIn = true;

                if ($this->cachedUserId === 0) {
                    [$h0, $s0, $u0] = $this->extract_aviso_identity($this->lastDashboardHtml, $this->current_csrf);
                    if ($u0 > 0) $this->cachedUserId = $u0;
                }
            }

            // 1. Kiểm tra & xem task YouTube
            $this->runYoutubeTasks($ck, $this->cachedUserId);

            // 2. Chờ 35 phút
            $this->wait35Minutes();

            // 3. Kiểm tra session sau khi chờ (không đăng nhập lại nếu còn sống)
            if (!$this->isSessionValid($ck)) {
                echo FGd['YLW'] . " [AUTH] Session hết hạn, tiến hành đăng nhập lại...\n";
                $loggedIn = false;
                continue;
            }

            // Còn session -> vòng lặp quay lại kiểm tra task luôn, không login lại
        }
    }

})->exec();
