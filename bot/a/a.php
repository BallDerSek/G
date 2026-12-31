<?php
if (!defined('ROOT')) {
    error_log("[earnsolana] ROOT chưa được define – file phải được include từ runner.");
    die;
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
ini_set('memory_limit', '512M');
error_reporting(E_ALL);

return (new class {
    private $api; 
    private $xevilObj; 
    private string $host = 'https://earnsolana.xyz';
    private array $ctx      = [];
    private array $accounts = [];
    private array $cookies  = [];
    private string $jsonPath;
    private string $withdrawnPath;

    // === API KEY XEVIL (dùng cho cả ảnh và Turnstile) ===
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
        $b->task1('ok', "EarnSolana (Sequential Mode - Max Speed)");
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

    private function _persistMailJson() {
        foreach ($this->accounts as $i => $acc) {
            $m = $acc['mail'];
            if (isset($this->cookies[$m])) $this->accounts[$i]['cookie'] = $this->cookies[$m];
        }
        @file_put_contents($this->jsonPath, json_encode($this->accounts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function loadCookieFromJson(string $login, string $cookieFile) {
        $domain = parse_url($this->host, PHP_URL_HOST) ?: 'earnsolana.xyz';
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
        $this->cookies[$login] = $content;
        $this->_persistMailJson();
    }

    // ================= XEVIL TURNSTILE SOLVER =================
    private function solveTurnstileDirect($sitekey, $pageurl, $action = null, $cdata = null) {
        $proxy = getenv('PROXY') ?: null;

        // 1. Ưu tiên Solve::turnstile / Solve::cloudflare / Solve::cf của framework
        if (class_exists('Solve')) {
            foreach (['turnstile', 'cloudflare', 'cf'] as $fn) {
                if (method_exists('Solve', $fn)) {
                    try {
                        $rm = new ReflectionMethod('Solve', $fn);
                        $numParams = $rm->getNumberOfParameters();

                        if ($numParams >= 5) {
                            $res = Solve::$fn($this->xevilObj, $sitekey, $pageurl, $action ?? '', $cdata ?? '');
                        } elseif ($numParams == 4) {
                            $res = Solve::$fn($this->xevilObj, $sitekey, $pageurl, $action ?? '');
                        } elseif ($numParams == 3) {
                            $res = Solve::$fn($this->xevilObj, $sitekey, $pageurl);
                        } else {
                            $res = Solve::$fn($sitekey, $pageurl);
                        }

                        if (is_string($res) && trim($res) !== '' && stripos($res, 'ERROR') === false) {
                            return $res;
                        }
                        if (is_array($res)) {
                            if (!empty($res['token'])) return $res['token'];
                            if (!empty($res['request'])) return $res['request'];
                            if (!empty($res['trouble'])) {
                                throw new Exception("Xevil/Solve báo lỗi: " . $res['trouble']);
                            }
                        }
                    } catch (Throwable $e) {
                        // Nếu lỗi do thiếu tham số thì thử hàm tiếp theo, còn lỗi giải thì ném ra
                        if (stripos($e->getMessage(), 'ArgumentCountError') === false && stripos($e->getMessage(), 'Too few arguments') === false) {
                            throw new Exception($e->getMessage());
                        }
                    }
                }
            }
        }

        // 2. Thử method trực tiếp trên $this->xevilObj
        if (is_object($this->xevilObj)) {
            foreach (['turnstile', 'solveTurnstile', 'cloudflare'] as $m) {
                if (method_exists($this->xevilObj, $m)) {
                    $res = $this->xevilObj->$m($sitekey, $pageurl, $action, $cdata);
                    if (is_string($res) && $res !== '') return $res;
                    if (is_array($res) && !empty($res['token'])) return $res['token'];
                }
            }
        }

        // 3. Fallback: gọi HTTP API Xevil chuẩn (/in.php & /res.php)
        $apiBase = 'http://127.0.0.1:80';
        if (is_object($this->xevilObj)) {
            if (!empty($this->xevilObj->url))  $apiBase = rtrim($this->xevilObj->url, '/');
            elseif (!empty($this->xevilObj->host)) $apiBase = 'http://' . rtrim($this->xevilObj->host, '/');
        } elseif (is_string($this->xevilObj) && filter_var($this->xevilObj, FILTER_VALIDATE_URL)) {
            $apiBase = rtrim($this->xevilObj, '/');
        }

        $inUrl = $apiBase . '/in.php';
        $ua = !empty(Inf::$uagent) ? Inf::$uagent : 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';
        $post = [
            'key'       => $this->xevilKey,
            'method'    => 'turnstile',
            'sitekey'   => $sitekey,
            'pageurl'   => $pageurl,
            'json'      => '1',
            'userAgent' => $ua,
        ];
        if (!empty($action)) $post['action'] = $action;
        if (!empty($cdata))  $post['cdata']  = $cdata;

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

        $ch = curl_init($inUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($post),
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false
        ]);
        $resp = curl_exec($ch);

        $task = json_decode($resp, true);
        if (($task['status'] ?? 0) != 1) {
            throw new Exception("Xevil API lỗi gửi task Turnstile: " . $resp);
        }

        $taskId = $task['request'];
        $pollUrl = $apiBase . '/res.php';
        $startTime = time();

        while (time() - $startTime < 300) {
            sleep(3);
            $pollPost = [
                'key'    => $this->xevilKey,
                'action' => 'get',
                'id'     => $taskId,
                'json'   => '1'
            ];
            $ch = curl_init($pollUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($pollPost),
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_SSL_VERIFYPEER => false
            ]);
            $pollResp = curl_exec($ch);
            $res = json_decode($pollResp, true);

            if (($res['status'] ?? 0) == 1) {
                return $res['request'];
            }
            if (($res['request'] ?? '') === 'CAPCHA_NOT_READY') {
                continue;
            }
            throw new Exception("Xevil giải Turnstile thất bại: " . $pollResp);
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

    public function exec() {
        $round = 0;
        while (true) {
            
            if ($this->allWithdrawn()) {
                $this->_allDoneAndDie();
            }
            
            $activeCtx = array_values(array_filter($this->ctx, fn($acc) => !$this->isWithdrawn($acc['mail'])));
            
            if (empty($activeCtx)) {
                $this->_allDoneAndDie();
            }

            $round++;
            Logger::X('ok', "BẮT ĐẦU VÒNG {$round} (" . count($activeCtx) . " tài khoản).");

            foreach ($activeCtx as $account) {
                $login = $account['mail'];
                $proxy = $account['proxy'] ?? null;

                if ($this->isWithdrawn($login)) continue;

                if ($this->totalClaims[$login] >= $this->maxClaimsPerAccount) {
                    Logger::X('warn', "[*] {$login} đã đạt giới hạn {$this->maxClaimsPerAccount} claim. Loại bỏ.");
                    if (!in_array($login, $this->bannedAccounts, true)) {
                        $this->bannedAccounts[] = $login;
                    }
                    continue;
                }

                if (in_array($login, $this->bannedAccounts, true)) continue;

                $wdCount = $this->getWithdrawCount($login);

                echo "\n" . str_repeat("=", 60) . "\n";
                $wdLabel = $this->maxWithdrawsPerAccount > 0 ? $this->maxWithdrawsPerAccount : '∞';
                echo FGd['CYN'] . " [*] XỬ LÝ: {$login} (Claim: {$this->totalClaims[$login]}/{$this->maxClaimsPerAccount} | Rút: {$wdCount}/{$wdLabel})\n";
                echo str_repeat("=", 60) . "\n";

                putenv("PROXY=" . ($proxy ?? ''));
                Proxy::load();
                Check::Geo();

                $cookieFile = Config::cookie(md5($login));
                $this->loadCookieFromJson($login, $cookieFile);

                $c         = Config::credential(['ua' => fn() => Config::uagent('mobile')]);
                $userAgent = $c['ua'];
                Inf::setup($userAgent, $cookieFile, null, false, $login);

                $headersCF  = [];
                $dash       = '';
                $ret        = 0;
                $retryLogin = false;

                // ================= QUY TRÌNH ĐĂNG NHẬP =================
                do {
                    $ret++;
                    
                    $checkDash = Net::X($this->host . '/dashboard', 'GET', null, Inf::$cookie, $headersCF, $this->host . '/', Inf::$uagent, d: true);
                    
                    if (!empty($checkDash['body'])) {
                        $cfDash = checkCF($this->host . '/dashboard', $this->api, $checkDash, $headersCF);
                        if (!empty($cfDash['html'])) {
                            $headersCF = $cfDash['head'];
                            $checkDash['body'] = $cfDash['html'];
                        }
                        
                        $isLoginPage = stripos($checkDash['body'], 'name="wallet"') !== false;
                        if (!$isLoginPage && (stripos($checkDash['body'], 'logout') !== false || stripos($checkDash['body'], 'Dashboard') !== false)) {
                            $dash = $checkDash['body'];
                            break; 
                        }
                    }

                    if ($ret >= 3) {
                        @unlink($cookieFile);
                        $retryLogin = true;
                        break;
                    }

                    $headerGet = array_merge((array)$headersCF, ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8']);
                    $_0 = Net::X($this->host.'/', 'GET', null, Inf::$cookie, $headerGet, '', Inf::$uagent, d: true);

                    if ($_0 === 99 || empty($_0['body'])) { _sle($this->sleepSeconds); continue; }

                    $cfRes = checkCF($this->host.'/', $this->api, $_0, $headersCF);
                    if (empty($cfRes['html'])) {
                        $retryLogin = true; break;
                    }
                    $_0 = $cfRes['html'];
                    if (!empty($cfRes['head'])) $headersCF = $cfRes['head'];

                    $csrfToken = ''; $deviceToken = '';
                    $domLogin = new DOMDocument();
                    @$domLogin->loadHTML($_0);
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

                    if (empty($csrfToken)) {
                        @unlink($cookieFile); 
                        _sle(2);
                        continue; 
                    }

                    $turnstileToken = '';
                    $sitekey = ''; $tsAction = ''; $tsCdata = '';
                    
                    $cfTurnstileNode = null;
                    if ($loginFormNode) {
                        $cfTurnstileNode = $xpathLogin->query('.//div[contains(@class, "cf-turnstile")]', $loginFormNode)->item(0);
                    }
                    if (!$cfTurnstileNode) {
                        $cfTurnstileNode = $xpathLogin->query('//div[contains(@class, "cf-turnstile")]')->item(0);
                    }
                    if ($cfTurnstileNode) {
                        $sitekey  = $cfTurnstileNode->getAttribute('data-sitekey');
                        $tsAction = $cfTurnstileNode->getAttribute('data-action');
                        $tsCdata  = $cfTurnstileNode->getAttribute('data-cdata');
                    }
                    
                    if (empty($sitekey) && preg_match('/data-sitekey=["\']([^"\']+)["\']/i', $_0, $matches)) {
                        $sitekey = $matches[1];
                    }
                    if (empty($tsAction) && preg_match('/data-action=["\']([^"\']+)["\']/i', $_0, $matches)) {
                        $tsAction = $matches[1];
                    }

                    if (!empty($sitekey)) {
                        try {
                            $turnstileToken = $this->solveTurnstileDirect($sitekey, $this->host . '/', $tsAction, $tsCdata);
                        } catch (Exception $e) {
                            Logger::X('err', "Lỗi giải Turnstile bằng Xevil: " . $e->getMessage());
                            _sle(3);
                            continue;
                        }
                    }

                    $payloadLogin = [
                        'wallet'                => $login,
                        'csrf_token_name'       => $csrfToken,
                        'cf-turnstile-response' => $turnstileToken
                    ];
                    if ($deviceToken !== '') {
                        $payloadLogin['device_token'] = $deviceToken;
                    }
                    $postBody = http_build_query($payloadLogin);

                    $cleanCF = [];
                    foreach ((array)$headersCF as $k => $v) {
                        if (is_int($k)) {
                            $line = (string)$v;
                        } else {
                            $line = $k . ': ' . $v;
                        }
                        $lk = strtolower(trim(explode(':', $line, 2)[0]));
                        if (in_array($lk, ['cookie', 'content-type', 'content-length', 'host', 'user-agent'], true)) continue;
                        $cleanCF[] = $line;
                    }

                    $chHeaders = array_merge($cleanCF, [
                        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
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

                    $raw = $this->rawLoginPost(
                        $this->host . '/auth/login',
                        $postBody,
                        $cookieFile,
                        $chHeaders,
                        $this->host . '/',
                        Inf::$uagent
                    );

                    $httpCode = $raw['code'];
                    $location = $raw['headers']['location'] ?? '';
                    $bodyPost = $raw['body'] ?? '';

                    if (in_array($httpCode, [301, 302, 303, 307, 308]) && stripos($location, 'dashboard') !== false) {
                        Logger::X('ok', "-> Đăng nhập thành công.");
                        $this->saveCookieToJson($login, $cookieFile);
                        $dash = 'ok';
                        break;
                    }

                    if ($httpCode == 200 && stripos($bodyPost, 'name="wallet"') === false && (stripos($bodyPost, 'logout') !== false || stripos($bodyPost, 'Dashboard') !== false)) {
                        Logger::X('ok', "-> Đăng nhập thành công.");
                        $this->saveCookieToJson($login, $cookieFile);
                        $dash = $bodyPost;
                        break;
                    }

                    @file_put_contents(__DIR__ . "/debug_html/login_fail_" . md5($login) . ".html", $bodyPost);
                    Logger::X('warn', "-> Đăng nhập thất bại (Lần {$ret}/3). HTTP {$httpCode}");
                    _sle(3);
                    continue;
                } while (empty($dash));
                
                if ($retryLogin) { _sle($this->sleepSeconds); continue; }
                
                $this->saveCookieToJson($login, $cookieFile);
                // ==========================================================

                // ================= VÒNG LẶP CLAIM + WITHDRAW =================
                $fa = $this->host . '/faucet'; 
                $sessionInvalid = false;

                while (true) {
                    if (in_array($login, $this->bannedAccounts, true)) {
                        break;
                    }

                    $claimResult = $this->doSingleClaim($fa, 'sol', $headersCF, $login, $cookieFile);
                    
                    if (in_array($login, $this->bannedAccounts, true)) {
                        break;
                    }

                    if ($claimResult === true) {
                        $this->totalClaims[$login]++;
                    } else {
                        if (!file_exists($cookieFile)) {
                            $sessionInvalid = true;
                            break;
                        }
                    }

                    if ($this->totalClaims[$login] >= $this->maxClaimsPerAccount) {
                        Logger::X('warn', "[*] {$login} đã đạt giới hạn {$this->maxClaimsPerAccount} claim. Loại bỏ.");
                        $this->bannedAccounts[] = $login;
                        break;
                    }

                    $this->doWithdraw($headersCF, $login, $cookieFile);

                    if ($claimResult === true) {
                        $randSleep = rand(10, 11);
                        _sle($randSleep);
                    } else {
                        _sle(2);
                    }
                }

                if ($sessionInvalid) {
                    Logger::X('warn', "[*] Session của {$login} không hợp lệ. Sẽ thử lại ở vòng sau.");
                }
                // =======================================================================

                _sle($this->sequentialSleepSecs); 
            }

            $this->ctx = array_values(array_filter($this->ctx, function ($acc) {
                return !in_array($acc['mail'], $this->bannedAccounts, true);
            }));

            if (empty($this->ctx)) {
                echo FGd['CYN'] . "\n[*] TẤT CẢ TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN HOẶC BỊ LỖI. DỪNG CHƯƠNG TRÌNH.\n";
                die(); 
            }

            if ($this->allWithdrawn()) {
                $this->_allDoneAndDie();
            }

            echo FGd['GRN'] . "\n[!] HOÀN THÀNH VÒNG {$round}.\n";
            _sle($this->loopWaitSeconds);
        }
    }

    private function _allDoneAndDie(): void {
        $total = count($this->ctx);
        echo "\n" . str_repeat("=", 60) . "\n";
        echo FGd['GRN'] . " [***] TẤT CẢ {$total}/{$total} TÀI KHOẢN ĐÃ HOÀN THÀNH!\n";
        echo FGd['GRN'] . " [***] SCRIPT KẾT THÚC.\n";
        echo str_repeat("=", 60) . "\n";
        @unlink($this->withdrawnPath);
        die(0);
    }

    // ================= RÚT TIỀN TỰ ĐỘNG =================
    private function doWithdraw(array &$headersCF, string $login, string $cookieFile): void {
        $withdrawUrl = $this->host . '/withdraw';
        $referer = $this->host . '/dashboard';
        
        $headers = array_merge((array)$headersCF, [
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

        if ($cleanBalance < $this->minWithdraw) {
            return;
        }

        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new DOMXPath($dom);
        $csrfNode = $xpath->query('//input[@name="csrf_token_name"]')->item(0);
        $csrfToken = $csrfNode ? $csrfNode->getAttribute('value') : '';

        if (empty($csrfToken)) {
            Logger::X('err', "Không tìm thấy CSRF Token trên trang Withdraw.");
            return;
        }

        $randomMethod = $this->allowedWithdrawMethods[array_rand($this->allowedWithdrawMethods)];
        Logger::X('info', "Đủ điều kiện rút ({$cleanBalance} Coins). Đang gửi lệnh rút (Method: {$randomMethod})...");

        $processUrl = $this->host . '/withdraw/process';
        $payload = [
            'csrf_token_name' => $csrfToken,
            'method'          => $randomMethod
        ];
        $queryString = http_build_query($payload);

        $headersProcess = array_merge((array)$headersCF, [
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
            $count  = $this->getWithdrawCount($login);
            
            if ($this->maxWithdrawsPerAccount > 0) {
                $remain = max(0, $this->maxWithdrawsPerAccount - $count);
                Logger::X('ok', "-> {$login} đã rút {$count}/{$this->maxWithdrawsPerAccount} lần. Còn {$remain} lần.");
            } else {
                Logger::X('ok', "-> {$login} đã rút tổng cộng {$count} lần.");
            }
        } else {
            Logger::X('err', "Rút tiền thất bại. HTTP: {$httpCode}");
            @file_put_contents(__DIR__ . "/debug_withdraw_fail.html", $responseBody);
        }
    }
    // ==========================================================

    private function doSingleClaim(string $fa, string $coin, array &$headersCF, string $login, string $cookieFile): bool {
        $maxRetries = 3;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $referer = $this->host . '/dashboard';
            $headersFaucet = array_merge((array)$headersCF, [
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
                Logger::X('err', "-> Session hết hạn, bị đá về trang chủ.");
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
            
            $headersSubmit = array_merge((array)$headersCF, [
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
                Logger::G(false, "Claim thành công ({$nextCount}/{$this->maxClaimsPerAccount})");
                $this->saveCookieToJson($login, $cookieFile);
                return true; 
            }

            if (stripos($bodyNoCap, 'Wait') !== false || stripos($bodyNoCap, 'Next claim') !== false || stripos($bodyNoCap, 'timer') !== false) {
                return false; 
            }

            $needsCaptcha = (stripos($bodyNoCap, 'verification') !== false || stripos($bodyNoCap, 'captcha') !== false || stripos($bodyNoCap, 'Verify') !== false);

            if ($needsCaptcha) {
                $reqReset = Net::X($fa, 'GET', null, Inf::$cookie, $headersFaucet, $referer, Inf::$uagent, d: true);
                $htmlReset = $reqReset['body'] ?? '';
                
                $domReset = new DOMDocument();
                @$domReset->loadHTML($htmlReset);
                $xpathReset = new DOMXPath($domReset);
                
                $csrfToken = $xpathReset->query('//input[@name="csrf_token_name"]')->item(0)->getAttribute('value');
                $claimToken = $xpathReset->query('//input[@name="claim_token"]')->item(0)->getAttribute('value');

                $captchaUrl = $this->host . '/faucet/captcha';
                $payloadCaptcha = ['csrf_token_name' => $csrfToken];
                
                $headersCaptcha = array_merge($headersFaucet, [
                    'X-Requested-With: XMLHttpRequest',
                    'Accept: application/json, text/javascript, */*; q=0.01',
                    'Origin: ' . $this->host,
                    'Referer: ' . $fa
                ]);

                $captchaRes = Net::X($captchaUrl, 'POST', $payloadCaptcha, Inf::$cookie, $headersCaptcha, $fa, Inf::$uagent, d: true);
                $bodyCaptcha = $captchaRes['body'] ?? '';
                
                $captchaData = json_decode($bodyCaptcha, true);

                if (empty($captchaData) || empty($captchaData['img']) || empty($captchaData['label'])) {
                    Logger::X('err', "Không lấy được dữ liệu Captcha.");
                    _sle(1);
                    continue;
                }

                $base64Img = preg_replace('#^data:image/\w+;base64,#i', '', $captchaData['img']);
                $taskLabel = $captchaData['label'];
                $captchaId = $captchaData['id'];
                $tokens = array_values($captchaData['tokens']); 
                $newCsrfToken = $captchaData['csrf_hash'] ?? $csrfToken;

                try {
                    $solution = Solve::img($this->xevilObj, $this->host, $this->xevilMethod, $base64Img, [
                        'ins' => $taskLabel 
                    ]);
                } catch (Exception $e) {
                    Logger::X('err', "Lỗi giải Captcha: " . $e->getMessage());
                    _sle(1);
                    continue;
                }

                if (is_array($solution)) {
                    Logger::X('err', "Xevil giải thất bại: " . ($solution['trouble'] ?? 'UNKNOWN'));
                    _sle(1);
                    continue;
                }

                if (empty($solution) || !is_string($solution) || stripos($solution, 'ERROR') !== false) {
                    Logger::X('err', "Xevil không thể giải Captcha.");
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
                    Logger::X('err', "Không map được vị trí Captcha.");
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
                    Logger::G(false, "Claim thành công ({$nextCount}/{$this->maxClaimsPerAccount})");
                    $this->saveCookieToJson($login, $cookieFile);
                    return true;
                } else {
                    Logger::X('err', "Claim với Captcha thất bại. HTTP: " . ($finalRes['http_code'] ?? 'N/A'));
                    _sle(1);
                }
            } else {
                Logger::X('err', "Claim thất bại. HTTP: " . $httpCode);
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
