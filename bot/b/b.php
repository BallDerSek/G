<?php
if (!defined('ROOT')) {
    error_log("[cryptofuture] ROOT chưa được define – file phải được include từ runner.");
    die;
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
ini_set('memory_limit', '512M');
error_reporting(E_ALL);

return (new class {
    private $api;
    private $xevilObj;
    private string $host = 'https://cryptofuture.co.in';
    private array $ctx      = [];
    private array $accounts = [];
    private array $cookies  = [];
    private array $dirtyCookies = [];
    private string $jsonPath;
    private string $withdrawnPath;

    private string $xevilKey = 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX';
    private string $xevilMethod = 'teaserfast';

    private array $allowedWithdrawMethods = [1, 3, 4, 5, 6, 7, 8];
    private int $minWithdraw = 1000;

    private int $maxWithdrawsPerAccount = 0;
    private int $maxClaimsPerAccount;

    private array $totalClaims = [];
    private int $sleepSeconds = 0;
    private array $bannedAccounts = [];

    private int $loopWaitSeconds      = 0;
    private int $sequentialSleepSecs  = 0;

    public function __construct() {
        $this->_verifyDependencies();

        $this->api = onKeys();
        if ($this->api === null || $this->api === false) {
            throw new RuntimeException("onKeys() trả về rỗng – không thể vượt Cloudflare.");
        }

        $this->xevilObj = Api::use('xevil', $this->xevilKey);

        $envMail = getenv('mail');
        if (!empty($envMail)) {
            $envProxy = getenv('PROXY') ?: null;

            $safeName = md5($envMail);
            $this->jsonPath      = __DIR__ . "/mail_{$safeName}.json";
            $this->withdrawnPath = __DIR__ . "/withdrawn_{$safeName}.json";

            $this->accounts = [
                ['mail' => $envMail, 'proxy' => $envProxy, 'cookie' => '']
            ];
            file_put_contents($this->jsonPath, json_encode($this->accounts, JSON_PRETTY_PRINT));

            if (getenv('KEY_XEVIL')) {
                $this->xevilKey = getenv('KEY_XEVIL');
                $this->xevilObj = Api::use('xevil', $this->xevilKey);
            } elseif (getenv('KEY')) {
                $this->xevilKey = getenv('KEY');
                $this->xevilObj = Api::use('xevil', $this->xevilKey);
            }
        } else {
            $this->jsonPath      = __DIR__ . '/mail.json';
            $this->withdrawnPath = __DIR__ . '/withdrawn.json';
            if (file_exists($this->jsonPath)) {
                $this->accounts = json_decode(file_get_contents($this->jsonPath), true) ?? [];
            }
        }

        $this->_init();

        if (!is_dir(__DIR__ . '/debug_html')) mkdir(__DIR__ . '/debug_html', 0777, true);

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "CryptoFuture (Parallel Mode - 50 workers)");
        $b->task2('info', "total: ".count($this->ctx)." email");
        $b->task2('info', "Auto Withdraw: Random Coin (Except BTC) - Min: {$this->minWithdraw}");

        $wdLabel = $this->maxWithdrawsPerAccount > 0 ? $this->maxWithdrawsPerAccount : '∞';
        $b->task2('info', "Số lần rút / TK: {$wdLabel} (Multi-Withdraw)");

        $b->task2('info', "Max Claims/Account: {$this->maxClaimsPerAccount}");
        $b->task2('info', "Turnstile Solver: Xevil API");
        $b->task2('info', "Đã rút: {$this->_countDoneAccounts()}/" . count($this->ctx) . " tài khoản (từ withdrawn.json)");
    }

    private function _verifyDependencies(): void {
        $missing = [];
        foreach (['Banner','Proxy','Check','Config','Inf','Logger','Net','Scraper','Solve','SolveUtils','Api','Cloudflare'] as $cls) {
            if (!class_exists($cls)) $missing[] = "class {$cls}";
        }
        if ($missing) throw new RuntimeException("Thiếu dependency: ".implode(', ', $missing));
    }

    private function _init() {
        $this->maxClaimsPerAccount = rand(400, 460);

        if (file_exists($this->jsonPath) && empty($this->accounts)) {
            $this->accounts = json_decode(file_get_contents($this->jsonPath), true) ?? [];
        }
        foreach ($this->accounts as $acc) {
            if (!empty($acc['mail'])) {
                $m = $acc['mail'];
                $this->ctx[]           = ['mail' => $m, 'proxy' => $acc['proxy'] ?? null];
                $this->totalClaims[$m] = 0;
                $this->cookies[$m]     = $acc['cookie'] ?? '';
            }
        }
        if (empty($this->ctx)) die("Không tìm thấy tài khoản trong mail.json hoặc biến môi trường\n");
    }

    // ================= HELPER HEADERS (chống trùng header) =================
    private function cleanHeaders(array $base, array $override): array {
        $skip = [];
        foreach ($override as $line) {
            if (strpos($line, ':') !== false) {
                $name = strtolower(trim(explode(':', $line, 2)[0]));
                $skip[$name] = true;
            }
        }
        $result = [];
        foreach ($base as $k => $v) {
            $line = is_int($k) ? (string)$v : ($k . ': ' . $v);
            if (strpos($line, ':') !== false) {
                $name = strtolower(trim(explode(':', $line, 2)[0]));
                if (isset($skip[$name])) continue;
            }
            $result[] = $line;
        }
        return array_merge($result, $override);
    }
    // =======================================================================

    // ================= WITHDRAWN LOGIC =================
    private function _loadWithdrawnMap(): array {
        if (!file_exists($this->withdrawnPath)) return [];
        $fp = fopen($this->withdrawnPath, 'r');
        if (!$fp) return [];
        $data = [];
        if (flock($fp, LOCK_SH)) {
            $jsonStr = stream_get_contents($fp);
            $data = json_decode($jsonStr, true) ?: [];
            flock($fp, LOCK_UN);
        }
        fclose($fp);
        return $data;
    }

    private function getWithdrawCount(string $login): int {
        $data = $this->_loadWithdrawnMap();
        if (!isset($data[$login])) return 0;
        $v = $data[$login];
        return is_numeric($v) ? (int)$v : 1;
    }

    private function _countDoneAccounts(): int {
        $n = 0;
        foreach ($this->ctx as $acc) {
            if ($this->isWithdrawn($acc['mail'])) $n++;
        }
        return $n;
    }

    private function markWithdrawn(string $login): void {
        $fp = fopen($this->withdrawnPath, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            $jsonStr = stream_get_contents($fp);
            $data = json_decode($jsonStr, true) ?: [];
            $current = 0;
            if (isset($data[$login])) {
                $current = is_numeric($data[$login]) ? (int)$data[$login] : 1;
            }
            $data[$login] = $current + 1;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            fflush($fp);
            flock($fp, LOCK_UN);
        }
        if ($fp) fclose($fp);
    }

    private function isWithdrawn(string $login): bool {
        if ($this->maxWithdrawsPerAccount <= 0) return false;
        return $this->getWithdrawCount($login) >= $this->maxWithdrawsPerAccount;
    }

    private function allWithdrawn(): bool {
        if ($this->maxWithdrawsPerAccount <= 0) return false;
        if (empty($this->ctx)) return false;
        foreach ($this->ctx as $acc) {
            if (!$this->isWithdrawn($acc['mail'])) return false;
        }
        return true;
    }
    // ===================================================

    // ================== PERSIST WITH LOCK + MERGE ==================
    private function _persistMailJson() {
        if (empty($this->dirtyCookies)) return;

        $fp = fopen($this->jsonPath, 'c+');
        if (!$fp) return;
        if (!flock($fp, LOCK_EX)) { fclose($fp); return; }

        $content = stream_get_contents($fp);
        $current = json_decode($content, true) ?: [];

        foreach ($current as $i => $row) {
            $m = $row['mail'] ?? null;
            if ($m && isset($this->dirtyCookies[$m])) {
                $current[$i]['cookie'] = $this->dirtyCookies[$m];
            }
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        $this->dirtyCookies = [];
    }
    // ==============================================================

    private function loadCookieFromJson(string $login, string $cookieFile) {
        $domain = parse_url($this->host, PHP_URL_HOST) ?: 'cryptofuture.co.in';
        $cookie = $this->cookies[$login] ?? '';
        if ($cookie !== '' && stripos($cookie, $domain) !== false) {
            @file_put_contents($cookieFile, $cookie);
        } else {
            @file_put_contents($cookieFile, '');
            @unlink($cookieFile);
        }
    }

    private function saveCookieToJson(string $login, string $cookieFile) {
        if (!file_exists($cookieFile) || filesize($cookieFile) === 0) return;
        $content = @file_get_contents($cookieFile);
        if ($content === false || $content === '') return;
        $this->cookies[$login]      = $content;
        $this->dirtyCookies[$login] = $content;
        $this->_persistMailJson();
    }

    // ================= XEVIL TURNSTILE SOLVER =================
    private function extractXevilBaseUrl(): ?string {
        $urls = [];
        $collect = function($val, $depth = 0) use (&$collect, &$urls) {
            if ($depth > 5) return;
            if (is_string($val)) {
                if (preg_match('#https?://[^\s\'",\)\]]+#i', $val, $m)) {
                    $urls[] = $m[0];
                }
            } elseif (is_array($val)) {
                foreach ($val as $v) $collect($v, $depth + 1);
            } elseif (is_object($val)) {
                foreach ((array)$val as $v) $collect($v, $depth + 1);
                try {
                    $ref = new ReflectionObject($val);
                    foreach ($ref->getProperties() as $prop) {
                        $prop->setAccessible(true);
                        if ($prop->isInitialized($val)) {
                            $collect($prop->getValue($val), $depth + 1);
                        }
                    }
                } catch (Throwable $e) {}
                $str = print_r($val, true);
                if (preg_match_all('#https?://[^\s\'",\)\]]+#i', $str, $mm)) {
                    foreach ($mm[0] as $u) $urls[] = $u;
                }
            }
        };

        $collect($this->xevilObj);
        if (is_object($this->api)) {
            $str = print_r($this->api, true);
            if (preg_match_all('#https?://[^\s\'",\)\]]+#i', $str, $mm)) {
                foreach ($mm[0] as $u) $urls[] = $u;
            }
        }

        foreach ($urls as $u) {
            if (stripos($u, 'challenges.cloudflare.com') !== false) continue;
            if (stripos($u, 'cryptofuture.co.in') !== false) continue;
            if (stripos($u, 'googletagmanager') !== false) continue;
            return rtrim($u, '/');
        }
        return null;
    }

    private function xevilHttpRequest(string $url, array $post): string {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($post),
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => Inf::$uagent ?: 'Mozilla/5.0'
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        if ($resp === false || $resp === '') {
            throw new Exception("Không kết nối được Xevil API ({$url}). cURL: {$err}");
        }
        return trim((string)$resp);
    }

    private function parseXevilResponse(string $resp, bool $isPoll = false): ?string {
        $trim = trim($resp);
        $json = json_decode($trim, true);

        if (is_array($json)) {
            if (($json['status'] ?? 0) == 1 && isset($json['request']) && $json['request'] !== '') {
                return (string)$json['request'];
            }
            if (!empty($json['error_text'])) {
                throw new Exception("Xevil báo lỗi: " . $json['error_text']);
            }
            if (($json['request'] ?? '') === 'CAPCHA_NOT_READY') {
                return null;
            }
            throw new Exception("Xevil từ chối yêu cầu: " . $trim);
        }

        if (str_starts_with($trim, 'OK|')) {
            return substr($trim, 3);
        }
        if (stripos($trim, 'CAPCHA_NOT_READY') !== false) {
            return null;
        }
        throw new Exception("Xevil phản hồi không hợp lệ: " . $trim);
    }

    private function solveTurnstileDirect($sitekey, $pageurl, $action = null, $cdata = null) {
        $proxy = getenv('PROXY') ?: null;
        $ua = !empty(Inf::$uagent) ? Inf::$uagent : 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
        $tsAction = !empty($action) ? $action : 'login';

        foreach (['Solve', 'SolveUtils'] as $cls) {
            if (!class_exists($cls)) continue;
            $ref = new ReflectionClass($cls);
            foreach ($ref->getMethods(ReflectionMethod::IS_STATIC) as $rm) {
                $mname = strtolower($rm->getName());
                if (!preg_match('/turnstile|cloudflare|cf_|turn_|ts_|^cf$|^ts$/', $mname)) continue;

                $args = [];
                foreach ($rm->getParameters() as $param) {
                    $pname = strtolower($param->getName());
                    $ptype = $param->getType() ? (string)$param->getType() : '';
                    $arg = null;

                    if (str_contains($pname, 'obj') || str_contains($pname, 'api') || str_contains($pname, 'client') || stripos($ptype, 'Api') !== false) {
                        $arg = $this->xevilObj;
                    } elseif (str_contains($pname, 'sitekey') || str_contains($pname, 'site_key')) {
                        $arg = $sitekey;
                    } elseif (str_contains($pname, 'pageurl') || str_contains($pname, 'page_url') || str_contains($pname, 'url')) {
                        $arg = $pageurl;
                    } elseif (str_contains($pname, 'host')) {
                        $arg = $this->host;
                    } elseif (str_contains($pname, 'action')) {
                        $arg = $tsAction;
                    } elseif (str_contains($pname, 'cdata')) {
                        $arg = $cdata ?? '';
                    } elseif (str_contains($pname, 'proxy')) {
                        $arg = $proxy;
                    } elseif (str_contains($pname, 'ua') || str_contains($pname, 'useragent')) {
                        $arg = $ua;
                    } elseif ($param->isDefaultValueAvailable()) {
                        $arg = $param->getDefaultValue();
                    }

                    $args[] = $arg;
                }

                try {
                    $res = $rm->invokeArgs(null, $args);
                    if (is_string($res) && trim($res) !== '' && stripos($res, 'ERROR') === false) {
                        return trim($res);
                    }
                    if (is_array($res)) {
                        if (!empty($res['token'])) return (string)$res['token'];
                        if (!empty($res['request'])) return (string)$res['request'];
                        if (!empty($res['trouble'])) {
                            throw new Exception("Xevil/Solve lỗi: " . $res['trouble']);
                        }
                    }
                } catch (Throwable $e) {
                    if (stripos($e->getMessage(), 'ArgumentCountError') === false) {
                        throw new Exception("Lỗi giải Turnstile bằng Xevil: " . $e->getMessage());
                    }
                }
            }
        }

        if (is_object($this->xevilObj)) {
            foreach (['turnstile', 'solveTurnstile', 'cloudflare', 'solveCloudflare'] as $m) {
                if (method_exists($this->xevilObj, $m)) {
                    $res = $this->xevilObj->$m($sitekey, $pageurl, $tsAction, $cdata);
                    if (is_string($res) && trim($res) !== '') return trim($res);
                    if (is_array($res) && !empty($res['token'])) return (string)$res['token'];
                }
            }
        }

        $apiBase = $this->extractXevilBaseUrl();
        if (empty($apiBase) || preg_match('#https?://(127\.0\.0\.1|localhost)#i', $apiBase)) {
            throw new Exception("Chưa cấu hình URL Xevil API từ xa (hiện tại rỗng hoặc là localhost).");
        }

        if (str_ends_with($apiBase, '/in.php')) {
            $inUrl  = $apiBase;
            $resUrl = preg_replace('#/in\.php$#i', '/res.php', $apiBase);
        } elseif (str_ends_with($apiBase, '/res.php')) {
            $resUrl = $apiBase;
            $inUrl  = preg_replace('#/res\.php$#i', '/in.php', $apiBase);
        } else {
            $inUrl  = $apiBase . '/in.php';
            $resUrl = $apiBase . '/res.php';
        }

        $post = [
            'key'       => $this->xevilKey,
            'method'    => 'turnstile',
            'sitekey'   => $sitekey,
            'pageurl'   => $pageurl,
            'action'    => $tsAction,
            'userAgent' => $ua,
            'json'      => '1'
        ];
        if (!empty($cdata)) $post['cdata'] = $cdata;
        if (!empty($proxy)) {
            $parts = parse_url($proxy);
            if ($parts && isset($parts['host'], $parts['port'])) {
                $proxyStr = $parts['host'] . ':' . $parts['port'];
                if (isset($parts['user'], $parts['pass'])) {
                    $proxyStr = $parts['user'] . ':' . $parts['pass'] . '@' . $proxyStr;
                }
                $post['proxy']     = $proxyStr;
                $post['proxytype'] = strtoupper($parts['scheme'] ?? 'HTTP');
            }
        }

        $inResp = $this->xevilHttpRequest($inUrl, $post);
        $taskId = $this->parseXevilResponse($inResp, false);
        if (empty($taskId)) {
            throw new Exception("Xevil không trả về Task ID: " . $inResp);
        }

        $startTime = time();
        while (time() - $startTime < 300) {
            sleep(3);
            $pollPost = [
                'key'    => $this->xevilKey,
                'action' => 'get',
                'id'     => $taskId,
                'json'   => '1'
            ];
            $pollResp = $this->xevilHttpRequest($resUrl, $pollPost);
            $token = $this->parseXevilResponse($pollResp, true);
            if ($token !== null) return $token;
        }

        throw new Exception("Hết thời gian chờ Xevil giải Turnstile");
    }
    // ======================================================================

    private function rawLoginPost(string $url, string $postBody, string $cookieFile, array $headers, string $referer, string $ua): array {
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postBody,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => function($curl, $header) use (&$respHeaders) {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) == 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            }
        ]);
        $proxy = getenv('PROXY');
        if (!empty($proxy)) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);

        return [
            'code' => $code,
            'body' => $body,
            'headers' => $respHeaders,
            'error' => $err
        ];
    }

    private function buildClientHints(string $ua): array {
        if (preg_match('/Chrome\/(\d+)/i', $ua, $m)) {
            $v = $m[1];
            $mobile = stripos($ua, 'Mobile') !== false ? '?1' : '?0';
            $platform = stripos($ua, 'Android') !== false ? '"Android"' : (stripos($ua, 'iPhone') !== false ? '"iOS"' : '"Windows"');
            return [
                "Sec-CH-UA: \"Chromium\";v=\"{$v}\", \"Google Chrome\";v=\"{$v}\", \"Not;A=Brand\";v=\"99\"",
                "Sec-CH-UA-Mobile: {$mobile}",
                "Sec-CH-UA-Platform: {$platform}"
            ];
        }
        return [];
    }

    // ================== LOGIN ==================
    private function doLogin(string $login, string $cookieFile, array &$headersCF): bool {
        $maxAttempts = 3;

        for ($ret = 1; $ret <= $maxAttempts; $ret++) {
            $checkDash = Net::X($this->host . '/dashboard', 'GET', null, Inf::$cookie, $headersCF, $this->host . '/', Inf::$uagent, d: true);
            if (!empty($checkDash['body'])) {
                $cfDash = checkCF($this->host . '/dashboard', $this->api, $checkDash, $headersCF);
                if (!empty($cfDash['html'])) {
                    $headersCF = $cfDash['head'];
                    $checkDash['body'] = $cfDash['html'];
                }
                $isLoginPage = stripos($checkDash['body'], 'name="wallet"') !== false;
                if (!$isLoginPage && (stripos($checkDash['body'], 'logout') !== false || stripos($checkDash['body'], 'Dashboard') !== false)) {
                    Logger::X('ok', "[{$login}] Session còn sống, bỏ qua login.");
                    return true;
                }
            }

            $headerGet = $this->cleanHeaders((array)$headersCF, ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8']);
            $_0 = Net::X($this->host.'/', 'GET', null, Inf::$cookie, $headerGet, '', Inf::$uagent, d: true);
            if ($_0 === 99 || empty($_0['body'])) { _sle(2); continue; }

            $cfRes = checkCF($this->host.'/', $this->api, $_0, $headersCF);
            if (empty($cfRes['html'])) { _sle(2); continue; }
            $html = $cfRes['html'];
            if (!empty($cfRes['head'])) $headersCF = $cfRes['head'];

            $csrfToken = ''; $deviceToken = '';
            $domLogin = new DOMDocument();
            @$domLogin->loadHTML($html);
            $xpathLogin = new DOMXPath($domLogin);

            $loginFormNode = $xpathLogin->query('//input[@name="wallet"]/ancestor::form')->item(0);

            $csrfNodes = $loginFormNode
                ? $xpathLogin->query('.//input[@name="csrf_token_name"]', $loginFormNode)
                : $xpathLogin->query('//input[@name="csrf_token_name"]');
            if ($csrfNodes->length > 0) $csrfToken = $csrfNodes->item(0)->getAttribute('value');

            $deviceNodes = $loginFormNode
                ? $xpathLogin->query('.//input[@name="device_token"]', $loginFormNode)
                : $xpathLogin->query('//input[@name="device_token"]');
            if ($deviceNodes->length > 0) {
                $val = trim($deviceNodes->item(0)->getAttribute('value'));
                if ($val !== '') $deviceToken = $val;
            }

            if (empty($csrfToken)) { @unlink($cookieFile); _sle(2); continue; }

            $turnstileToken = ''; $sitekey = ''; $tsAction = ''; $tsCdata = '';
            $cfTurnstileNode = $loginFormNode
                ? $xpathLogin->query('.//div[contains(@class, "cf-turnstile")]', $loginFormNode)->item(0)
                : null;
            if (!$cfTurnstileNode) $cfTurnstileNode = $xpathLogin->query('//div[contains(@class, "cf-turnstile")]')->item(0);
            if ($cfTurnstileNode) {
                $sitekey  = $cfTurnstileNode->getAttribute('data-sitekey');
                $tsAction = $cfTurnstileNode->getAttribute('data-action');
                $tsCdata  = $cfTurnstileNode->getAttribute('data-cdata');
            }
            if (empty($sitekey)  && preg_match('/data-sitekey=["\']([^"\']+)["\']/i', $html, $m)) $sitekey = $m[1];
            if (empty($tsAction) && preg_match('/data-action=["\']([^"\']+)["\']/i', $html, $m))  $tsAction = $m[1];

            if (!empty($sitekey)) {
                try {
                    $turnstileToken = $this->solveTurnstileDirect($sitekey, $this->host . '/', $tsAction, $tsCdata);
                } catch (Exception $e) {
                    Logger::X('err', "[{$login}] Turnstile: " . $e->getMessage());
                    _sle(3); continue;
                }
            }

            $payloadLogin = [
                'wallet'                => $login,
                'csrf_token_name'       => $csrfToken,
                'cf-turnstile-response' => $turnstileToken
            ];
            if ($deviceToken !== '') $payloadLogin['device_token'] = $deviceToken;
            $postBody = http_build_query($payloadLogin);

            $chHeaders = $this->cleanHeaders((array)$headersCF, [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
                'Accept-Language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
                'Cache-Control: no-cache',
                'Pragma: no-cache',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: ' . $this->host,
                'Referer: ' . $this->host . '/',
                'Upgrade-Insecure-Requests: 1',
                'Sec-Fetch-Dest: document',
                'Sec-Fetch-Mode: navigate',
                'Sec-Fetch-Site: same-origin',
                'Sec-Fetch-User: ?1'
            ]);
            $chHeaders = array_merge($chHeaders, $this->buildClientHints(Inf::$uagent));

            $raw = $this->rawLoginPost($this->host . '/auth/login', $postBody, $cookieFile, $chHeaders, $this->host . '/', Inf::$uagent);

            $httpCode = $raw['code'];
            $location = $raw['headers']['location'] ?? '';
            $bodyPost = $raw['body'] ?? '';

            if (in_array($httpCode, [301,302,303,307,308]) && stripos($location, 'dashboard') !== false) {
                Logger::X('ok', "[{$login}] Đăng nhập thành công.");
                $this->saveCookieToJson($login, $cookieFile);
                return true;
            }
            if ($httpCode == 200 && stripos($bodyPost, 'name="wallet"') === false &&
                (stripos($bodyPost, 'logout') !== false || stripos($bodyPost, 'Dashboard') !== false)) {
                Logger::X('ok', "[{$login}] Đăng nhập thành công.");
                $this->saveCookieToJson($login, $cookieFile);
                return true;
            }

            @file_put_contents(__DIR__ . "/debug_html/login_fail_" . md5($login) . ".html", $bodyPost);
            Logger::X('warn', "[{$login}] Login thất bại ({$ret}/{$maxAttempts}) HTTP={$httpCode}");
            _sle(3);
        }
        return false;
    }
    // ==========================================================

    // ================== PROCESS 1 ACCOUNT ==================
    private function processAccount(array $account): void {
        $login = $account['mail'];
        $proxy = $account['proxy'] ?? null;

        if ($this->isWithdrawn($login)) return;

        putenv("PROXY=" . ($proxy ?? ''));
        Proxy::load();
        Check::Geo();

        $cookieFile = Config::cookie(md5($login));
        $this->loadCookieFromJson($login, $cookieFile);

        $c = Config::credential(['ua' => fn() => Config::uagent('mobile')]);
        Inf::setup($c['ua'], $cookieFile, null, false, $login);

        Logger::X('info', "[{$login}] === BẮT ĐẦU ===");

        $fa = $this->host . '/faucet';
        $reloginAttempts = 0;
        $maxRelogin = 3;

        while (true) {
            if ($this->totalClaims[$login] >= $this->maxClaimsPerAccount) {
                Logger::X('warn', "[{$login}] Đạt max claims ({$this->maxClaimsPerAccount})");
                return;
            }
            if ($this->isWithdrawn($login)) {
                Logger::X('info', "[{$login}] Đạt max withdraws, dừng.");
                return;
            }

            $headersCF = [];
            if (!$this->doLogin($login, $cookieFile, $headersCF)) {
                Logger::X('err', "[{$login}] Không login được, dừng.");
                return;
            }

            $needRelogin = false;
            while (true) {
                if ($this->totalClaims[$login] >= $this->maxClaimsPerAccount) {
                    Logger::X('warn', "[{$login}] Đạt max claims ({$this->maxClaimsPerAccount})");
                    return;
                }
                if ($this->isWithdrawn($login)) {
                    Logger::X('info', "[{$login}] Đạt max withdraws, dừng.");
                    return;
                }

                $claimOk = $this->doSingleClaim($fa, 'coin', $headersCF, $login, $cookieFile);

                if ($claimOk === true) {
                    $this->totalClaims[$login]++;
                } else {
                    if (!file_exists($cookieFile)) {
                        $needRelogin = true;
                        break;
                    }
                }

                if ($this->totalClaims[$login] >= $this->maxClaimsPerAccount) {
                    Logger::X('warn', "[{$login}] Đạt max claims");
                    return;
                }

                $this->doWithdraw($headersCF, $login, $cookieFile);

                if ($claimOk === true) {
                    _sle(rand(10, 11));
                } else {
                    _sle(2);
                }
            }

            if ($needRelogin) {
                $reloginAttempts++;
                if ($reloginAttempts > $maxRelogin) {
                    Logger::X('err', "[{$login}] Re-login quá nhiều lần, dừng.");
                    return;
                }
                Logger::X('warn', "[{$login}] Session invalid, re-login ({$reloginAttempts}/{$maxRelogin})");
                continue;
            }
        }
    }
    // ==========================================================

    // ================== DISPATCHER ==================
    public function exec() {
        if (function_exists('pcntl_fork') && function_exists('posix_getpid')) {
            return $this->execParallel();
        }
        Logger::X('warn', "pcntl_fork không khả dụng → chạy sequential.");
        return $this->execSequential();
    }

    private function execParallel() {
        $maxConcurrent = max(1, (int)(getenv('MAX_CONCURRENT') ?: 50));

        @ob_flush(); @flush();

        Logger::X('ok', "PARALLEL MODE | MAX_CONCURRENT = {$maxConcurrent}");

        $queue   = $this->ctx;
        $workers = [];

        while (!empty($queue) || !empty($workers)) {
            while (count($workers) < $maxConcurrent && !empty($queue)) {
                $account = array_shift($queue);
                $login   = $account['mail'];

                if ($this->isWithdrawn($login)) {
                    Logger::X('info', "Skip {$login} (đã rút đủ)");
                    continue;
                }

                @ob_flush(); @flush();

                $pid = pcntl_fork();
                if ($pid === -1) {
                    Logger::X('err', "Fork fail cho {$login} → trả lại queue");
                    array_unshift($queue, $account);
                    break;
                }
                if ($pid === 0) {
                    try {
                        $this->processAccount($account);
                    } catch (Throwable $e) {
                        Logger::X('err', "[{$login}] FATAL: " . $e->getMessage());
                    }
                    exit(0);
                }
                $workers[$pid] = $login;
                Logger::X('info', "Spawn PID={$pid} ({$login}) — workers=" . count($workers) . "/{$maxConcurrent}");
            }

            if (!empty($workers)) {
                $pid = pcntl_wait($status);
                if ($pid === -1) {
                    $workers = [];
                } elseif (isset($workers[$pid])) {
                    $login = $workers[$pid];
                    unset($workers[$pid]);
                    Logger::X('ok', "Worker xong PID={$pid} ({$login})");
                }
            }
        }

        Logger::X('ok', "TẤT CẢ WORKER ĐÃ KẾT THÚC");
        $this->_finish();
    }

    private function execSequential() {
        $round = 0;
        while (true) {
            if ($this->allWithdrawn()) $this->_finish();

            $activeCtx = array_values(array_filter($this->ctx, fn($acc) => !$this->isWithdrawn($acc['mail'])));
            if (empty($activeCtx)) $this->_finish();

            $round++;
            Logger::X('ok', "BẮT ĐẦU VÒNG {$round} (" . count($activeCtx) . " tài khoản).");

            foreach ($activeCtx as $account) {
                if ($this->isWithdrawn($account['mail'])) continue;
                if (in_array($account['mail'], $this->bannedAccounts, true)) continue;
                $this->processAccount($account);
                _sle($this->sequentialSleepSecs);
            }

            $this->ctx = array_values(array_filter($this->ctx, function ($acc) {
                return !in_array($acc['mail'], $this->bannedAccounts, true);
            }));

            if (empty($this->ctx)) {
                echo FGd['CYN'] . "\n[*] TẤT CẢ TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN HOẶC BỊ LỖI. DỪNG CHƯƠNG TRÌNH.\n";
                die();
            }

            if ($this->allWithdrawn()) $this->_finish();

            echo FGd['GRN'] . "\n[!] HOÀN THÀNH VÒNG {$round}.\n";
            _sle($this->loopWaitSeconds);
        }
    }

    private function _finish(): void {
        $total = count($this->ctx);
        $done  = $this->_countDoneAccounts();
        echo "\n" . str_repeat("=", 60) . "\n";
        echo FGd['GRN'] . " [***] HOÀN TẤT: {$done}/{$total} tài khoản đạt max withdraw.\n";
        echo FGd['GRN'] . " [***] SCRIPT KẾT THÚC.\n";
        echo str_repeat("=", 60) . "\n";
        @unlink($this->withdrawnPath);
        die(0);
    }

    // ================= RÚT TIỀN TỰ ĐỘNG =================
    private function doWithdraw(array &$headersCF, string $login, string $cookieFile): void {
        $withdrawUrl = $this->host . '/withdraw';
        $referer = $this->host . '/dashboard';

        $headers = $this->cleanHeaders((array)$headersCF, [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Referer: ' . $referer,
        ]);

        $req = Net::X($withdrawUrl, 'GET', null, Inf::$cookie, $headers, $referer, Inf::$uagent, d: true);
        if ($req === 99 || empty($req['body'])) return;

        $html = $req['body'];
        $cfRes = checkCF($withdrawUrl, $this->api, $req, $headersCF);
        if (!empty($cfRes['html'])) {
            $headersCF = $cfRes['head'];
            $html      = $cfRes['html'];
        }

        $cleanBalance = 0;
        if (preg_match('/Available Balance[\s\S]*?([\d,]+)\s*(?:Coins|<)/is', $html, $m)) {
            $cleanBalance = (int) str_replace(',', '', trim($m[1]));
        } elseif (preg_match('/<div[^>]*class="[^"]*bg-green[^"]*"[^>]*>[\s\S]*?([\d,]+)\s*(?:Coins|<\/)/is', $html, $m)) {
            $cleanBalance = (int) str_replace(',', '', trim($m[1]));
        } else {
            $dom = new DOMDocument();
            @$dom->loadHTML($html);
            $xpath = new DOMXPath($dom);
            foreach ($xpath->query('//*[contains(text(), "Coins")]') as $node) {
                if (preg_match('/([\d,]+)\s*Coins/i', $node->nodeValue, $m)) {
                    $cleanBalance = (int) str_replace(',', '', $m[1]);
                    break;
                }
            }
        }

        if ($cleanBalance < $this->minWithdraw) return;

        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);
        $csrfNode = $xpath->query('//input[@name="csrf_token_name"]')->item(0);
        $csrfToken = $csrfNode ? $csrfNode->getAttribute('value') : '';

        if (empty($csrfToken)) {
            Logger::X('err', "[{$login}] Không tìm thấy CSRF trên trang Withdraw.");
            return;
        }

        $randomMethod = $this->allowedWithdrawMethods[array_rand($this->allowedWithdrawMethods)];
        Logger::X('info', "[{$login}] Đủ điều kiện rút ({$cleanBalance} Coins). Gửi lệnh rút (Method: {$randomMethod})...");

        $processUrl = $this->host . '/withdraw/process';
        $payload = [
            'csrf_token_name' => $csrfToken,
            'method'          => $randomMethod
        ];
        $queryString = http_build_query($payload);

        $headersProcess = $this->cleanHeaders((array)$headersCF, [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Content-Type: application/x-www-form-urlencoded',
            'Origin: ' . $this->host,
            'Referer: ' . $withdrawUrl,
            'Upgrade-Insecure-Requests: 1'
        ]);

        $res = Net::X($processUrl, 'POST', $queryString, Inf::$cookie, $headersProcess, $withdrawUrl, Inf::$uagent, d: true);

        $httpCode = $res['http_code'] ?? 0;
        $responseBody = $res['body'] ?? '';

        $isSuccess = false;
        if (in_array($httpCode, [302, 303])) {
            $isSuccess = true;
        } elseif ($httpCode == 200 && (stripos($responseBody, 'success') !== false || stripos($responseBody, 'sent to your') !== false)) {
            $isSuccess = true;
        }

        if ($isSuccess) {
            Logger::M($login);
            Logger::X('ok', "wd ", false);
            Logger::G(false, "RÚT TIỀN THÀNH CÔNG! (Method: {$randomMethod})");
            $this->saveCookieToJson($login, $cookieFile);

            $this->markWithdrawn($login);
            $count = $this->getWithdrawCount($login);

            if ($this->maxWithdrawsPerAccount > 0) {
                $remain = max(0, $this->maxWithdrawsPerAccount - $count);
                Logger::X('ok', "[{$login}] Đã rút {$count}/{$this->maxWithdrawsPerAccount}. Còn {$remain}.");
            } else {
                Logger::X('ok', "[{$login}] Đã rút tổng cộng {$count} lần.");
            }
        } else {
            Logger::X('err', "[{$login}] Rút tiền thất bại. HTTP: {$httpCode}");
            @file_put_contents(__DIR__ . "/debug_withdraw_fail.html", $responseBody);
        }
    }
    // ==========================================================

    private function doSingleClaim(string $fa, string $coin, array &$headersCF, string $login, string $cookieFile): bool {
        $maxRetries = 3;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $referer = $this->host . '/dashboard';
            $headersFaucet = $this->cleanHeaders((array)$headersCF, [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Referer: ' . $referer,
            ]);

            $req = Net::X($fa, 'GET', null, Inf::$cookie, $headersFaucet, $referer, Inf::$uagent, d: true);
            if ($req === 99 || empty($req['body'])) { _sle(1); continue; }

            $html = $req['body'];
            $cfRes = checkCF($fa, $this->api, $req, $headersCF);
            if (!empty($cfRes['html'])) {
                $headersCF = $cfRes['head'];
                $html      = $cfRes['html'];
            }

            if (stripos($html, 'name="wallet"') !== false) {
                Logger::X('err', "[{$login}] Session hết hạn, bị đá về trang chủ.");
                @unlink($cookieFile);
                return false;
            }

            $dom = new DOMDocument();
            @$dom->loadHTML($html);
            $xpath = new DOMXPath($dom);

            $csrfToken = ''; $claimToken = '';
            $csrfNodes = $xpath->query('//input[@name="csrf_token_name"]');
            if ($csrfNodes->length > 0) $csrfToken = $csrfNodes->item(0)->getAttribute('value');

            $claimNodes = $xpath->query('//input[@name="claim_token"]');
            if ($claimNodes->length > 0) $claimToken = $claimNodes->item(0)->getAttribute('value');

            if (empty($csrfToken) || empty($claimToken)) {
                return false;
            }

            $payloadNoCap = [
                'csrf_token_name' => $csrfToken,
                'claim_token'     => $claimToken
            ];
            $queryNoCap = http_build_query($payloadNoCap);

            $headersSubmit = $this->cleanHeaders((array)$headersCF, [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: ' . $this->host,
                'Referer: ' . $fa,
                'Upgrade-Insecure-Requests: 1'
            ]);

            $verifyUrl = $this->host . '/faucet/verify';
            $resNoCap = Net::X($verifyUrl, 'POST', $queryNoCap, Inf::$cookie, $headersSubmit, $fa, Inf::$uagent, d: true);

            $httpCode = $resNoCap['http_code'] ?? 0;
            $bodyNoCap = $resNoCap['body'] ?? '';
            $nextCount = ($this->totalClaims[$login] ?? 0) + 1;

            if (in_array($httpCode, [302, 303]) || preg_match('/success|sent to your/i', $bodyNoCap)) {
                Logger::M($login);
                Logger::X('ok', "fct ", false);
                Logger::G(false, "Claim OK ({$nextCount}/{$this->maxClaimsPerAccount})");
                $this->saveCookieToJson($login, $cookieFile);
                return true;
            }

            if (stripos($bodyNoCap, 'Wait') !== false || stripos($bodyNoCap, 'Next claim') !== false || stripos($bodyNoCap, 'timer') !== false) {
                return false;
            }

            $needsCaptcha = (stripos($bodyNoCap, 'verification') !== false || stripos($bodyNoCap, 'captcha') !== false || stripos($bodyNoCap, 'Verify') !== false);

            if ($needsCaptcha) {
                // GET lại /faucet, có checkCF
                $headersReset = $this->cleanHeaders((array)$headersCF, [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                    'Referer: ' . $referer,
                ]);
                $reqReset = Net::X($fa, 'GET', null, Inf::$cookie, $headersReset, $referer, Inf::$uagent, d: true);
                if ($reqReset === 99 || empty($reqReset['body'])) { _sle(1); continue; }

                $htmlReset = $reqReset['body'];
                $cfReset = checkCF($fa, $this->api, $reqReset, $headersCF);
                if (!empty($cfReset['html'])) {
                    $headersCF = $cfReset['head'];
                    $htmlReset = $cfReset['html'];
                }

                $domReset = new DOMDocument();
                @$domReset->loadHTML($htmlReset);
                $xpathReset = new DOMXPath($domReset);

                $csrfNodeReset = $xpathReset->query('//input[@name="csrf_token_name"]')->item(0);
                $claimNodeReset = $xpathReset->query('//input[@name="claim_token"]')->item(0);

                if (!$csrfNodeReset || !$claimNodeReset) {
                    Logger::X('err', "[{$login}] Không lấy được CSRF/claim_token sau khi reset.");
                    _sle(1);
                    continue;
                }

                $csrfToken = $csrfNodeReset->getAttribute('value');
                $claimToken = $claimNodeReset->getAttribute('value');

                // 1) Ưu tiên phát hiện Cloudflare Turnstile trên /faucet
                $sitekey = ''; $tsAction = ''; $tsCdata = '';
                if (preg_match('/class=["\'][^"\']*cf-turnstile[^"\']*["\'][^>]*data-sitekey=["\']([^"\']+)["\']/i', $htmlReset, $m)) {
                    $sitekey = $m[1];
                } elseif (preg_match('/data-sitekey=["\']([^"\']+)["\']/i', $htmlReset, $m)) {
                    $sitekey = $m[1];
                }
                if (preg_match('/data-action=["\']([^"\']+)["\']/i', $htmlReset, $m)) $tsAction = $m[1];
                if (preg_match('/data-cdata=["\']([^"\']+)["\']/i', $htmlReset, $m)) $tsCdata = $m[1];

                if (!empty($sitekey)) {
                    Logger::X('info', "[{$login}] Phát hiện Turnstile trên /faucet (sitekey={$sitekey}). Đang giải...");
                    try {
                        $tsToken = $this->solveTurnstileDirect($sitekey, $fa, $tsAction, $tsCdata);
                    } catch (Exception $e) {
                        Logger::X('err', "[{$login}] Lỗi giải Turnstile /faucet: " . $e->getMessage());
                        _sle(2);
                        continue;
                    }

                    $finalPayload = [
                        'csrf_token_name'       => $csrfToken,
                        'claim_token'           => $claimToken,
                        'cf-turnstile-response' => $tsToken
                    ];
                    $queryFinal = http_build_query($finalPayload);

                    $finalRes = Net::X($verifyUrl, 'POST', $queryFinal, Inf::$cookie, $headersSubmit, $fa, Inf::$uagent, d: true);
                    $finalCode = $finalRes['http_code'] ?? 0;
                    $finalBody = $finalRes['body'] ?? '';

                    if (in_array($finalCode, [302, 303]) || preg_match('/success|sent to your/i', $finalBody)) {
                        Logger::M($login);
                        Logger::X('ok', "fct ", false);
                        Logger::G(false, "Claim OK ({$nextCount}/{$this->maxClaimsPerAccount})");
                        $this->saveCookieToJson($login, $cookieFile);
                        return true;
                    }

                    Logger::X('err', "[{$login}] Claim với Turnstile thất bại. HTTP: {$finalCode}");
                    _sle(1);
                    continue;
                }

                // 2) Fallback: captcha ảnh ghép qua /faucet/captcha
                $captchaUrl = $this->host . '/faucet/captcha';
                $payloadCaptcha = [
                    'csrf_token_name' => $csrfToken,
                    'claim_token'     => $claimToken
                ];

                $headersCaptcha = $this->cleanHeaders((array)$headersCF, [
                    'X-Requested-With: XMLHttpRequest',
                    'Accept: application/json, text/javascript, */*; q=0.01',
                    'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                    'Origin: ' . $this->host,
                    'Referer: ' . $fa
                ]);

                $captchaRes = Net::X($captchaUrl, 'POST', $payloadCaptcha, Inf::$cookie, $headersCaptcha, $fa, Inf::$uagent, d: true);
                $bodyCaptcha = $captchaRes['body'] ?? '';

                $captchaData = json_decode($bodyCaptcha, true);

                $imgData      = $captchaData['img'] ?? ($captchaData['image'] ?? '');
                $taskLabel    = $captchaData['label'] ?? ($captchaData['question'] ?? '');
                $captchaId    = $captchaData['id'] ?? ($captchaData['captcha_id'] ?? '');
                $tokensRaw    = $captchaData['tokens'] ?? ($captchaData['options'] ?? []);
                $newCsrfToken = $captchaData['csrf_hash'] ?? ($captchaData['csrf_token_name'] ?? $csrfToken);

                if (empty($captchaData) || empty($imgData) || empty($taskLabel)) {
                    $snippet = substr(preg_replace('/\s+/', ' ', strip_tags((string)$bodyCaptcha)), 0, 200);
                    Logger::X('err', "[{$login}] Không lấy được dữ liệu Captcha. Raw: {$snippet}");
                    _sle(1);
                    continue;
                }

                $base64Img = preg_replace('#^data:image/\w+;base64,#i', '', $imgData);
                $tokens = array_values((array)$tokensRaw);

                try {
                    $solution = Solve::img($this->xevilObj, $this->host, $this->xevilMethod, $base64Img, [
                        'ins' => $taskLabel
                    ]);
                } catch (Exception $e) {
                    Logger::X('err', "[{$login}] Lỗi giải Captcha: " . $e->getMessage());
                    _sle(1);
                    continue;
                }

                if (is_array($solution)) {
                    Logger::X('err', "[{$login}] Xevil giải thất bại: " . ($solution['trouble'] ?? 'UNKNOWN'));
                    _sle(1);
                    continue;
                }

                if (empty($solution) || !is_string($solution) || stripos($solution, 'ERROR') !== false) {
                    Logger::X('err', "[{$login}] Xevil không thể giải Captcha.");
                    _sle(1);
                    continue;
                }

                $indices = preg_split('/[,;]/', $solution);
                $solvedTokens = [];
                foreach ($indices as $idx) {
                    $arrIdx = (int)trim($idx) - 1;
                    if (isset($tokens[$arrIdx])) {
                        $solvedTokens[] = $tokens[$arrIdx];
                    }
                }

                if (empty($solvedTokens)) {
                    Logger::X('err', "[{$login}] Không map được vị trí Captcha.");
                    _sle(1);
                    continue;
                }

                $finalPayload = [
                    'csrf_token_name' => $newCsrfToken,
                    'claim_token'     => $claimToken,
                    'captcha_id'      => $captchaId,
                    'captcha_sel'     => $solvedTokens
                ];
                $queryFinal = http_build_query($finalPayload);

                $finalRes = Net::X($verifyUrl, 'POST', $queryFinal, Inf::$cookie, $headersSubmit, $fa, Inf::$uagent, d: true);

                if (in_array($finalRes['http_code'] ?? 0, [302, 303]) || preg_match('/success|sent to your/i', $finalRes['body'] ?? '')) {
                    Logger::M($login);
                    Logger::X('ok', "fct ", false);
                    Logger::G(false, "Claim OK ({$nextCount}/{$this->maxClaimsPerAccount})");
                    $this->saveCookieToJson($login, $cookieFile);
                    return true;
                } else {
                    Logger::X('err', "[{$login}] Claim với Captcha thất bại. HTTP: " . ($finalRes['http_code'] ?? 'N/A'));
                    _sle(1);
                }
            } else {
                Logger::X('err', "[{$login}] Claim thất bại. HTTP: " . $httpCode);
                _sle(1);
            }
        }

        return false;
    }
})->exec();

/* ================= CÁC HÀM BỔ TRỢ ================= */
function checkCF($url, $api, $body = null, $headersCF = []) {
    $html = $body['body'] ?? null;
    $code = $body['http_code'] ?? null;
    if (!$html || !$code) return [];

    $isCF = (stripos($html, 'Just a moment') !== false)
         || (stripos($html, 'Attention Required!') !== false)
         || (stripos($html, 'cf-browser-verification') !== false)
         || (stripos($html, 'cf_chl_opt') !== false);

    if (!$isCF) return ['html' => $html, 'head' => $headersCF];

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
                    return ['html' => $fix['body'], 'head' => $headersCF];
                }
            }
        }
    }
    return [];
}
?>
