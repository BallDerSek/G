<?php
if (!defined('ROOT')) { die; }
#_die();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

return (new class {
    private $api;
    private string $host = 'https://onlyfaucet.com';
    private array $ctx = [];
    private string $jsonPath;
    
    private array $totalClaims = [];
    private array $accountLimits = [];
    private array $brokenAccounts = []; // [MỚI] Danh sách tài khoản bị lỗi session

    public function __construct() {
        $this->api = onKeys();
        $this->jsonPath = __DIR__ . '/mail.json';
        $this->_init();
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "OnlyFaucet (Multi-Account)");
        $b->task2('info', "total: ".count($this->ctx)." email");
    }

    public function exec() {
        while (!empty($this->ctx)) {
            
            // [MỚI] Nếu tất cả tài khoản đều bị lỗi session, dừng tool
            if (count($this->brokenAccounts) >= count($this->ctx)) {
                echo FGd['RED'] . "\n[!] TẤT CẢ TÀI KHOẢN ĐỀU BỊ LỖI SESSION HỎNG. TOOL DỪNG LẠI!\n";
                die();
            }

            foreach ($this->ctx as $idx => $account) {
                $login = $account['mail'];
                $proxy = $account['proxy'] ?? null;
                
                // [MỚI] Bỏ qua nếu tài khoản nằm trong danh sách đen
                if (in_array($login, $this->brokenAccounts)) {
                    continue;
                }

                // [MỚI] In danh sách tài khoản bị lỗi session trước khi chạy acc mới
                if (!empty($this->brokenAccounts)) {
                    echo "\n" . FGd['RED'] . " [!] CÁC TÀI KHOẢN ĐANG BỊ LỖI SESSION (TẠM BỎ QUA):\n";
                    foreach ($this->brokenAccounts as $bAcc) {
                        echo FGd['RED'] . "     - {$bAcc}\n";
                    }
                    echo RSET;
                }

                if ($this->totalClaims[$login] >= $this->accountLimits[$login]) {
                    Logger::X('ok', "[!] Tài khoản {$login} đã đạt giới hạn tổng {$this->accountLimits[$login]} lần. Xóa khỏi danh sách.");
                    unset($this->ctx[$idx]);
                    @unlink(Inf::$cookie); // [MỚI] Xóa cookie khi xong acc
                    continue;
                }

                echo "\n" . str_repeat("=", 60) . "\n";
                echo FGd['CYN'] . " [*] BẮT ĐẦU XỬ LÝ TÀI KHOẢN: {$login}\n";
                echo FGd['CYN'] . " [*] Tiến độ: {$this->totalClaims[$login]}/{$this->accountLimits[$login]} lần\n";
                echo str_repeat("=", 60) . "\n";

                putenv("PROXY=" . ($proxy ?? ''));

                $globalClaimCount = 0;
                // [CẬP NHẬT] Chu kỳ chọn coin mới từ 85 đến 130 lần
                $maxClaimsPerCoin = rand(85, 130); 
                $curr = ''; 
                $is_account_dead = false;
                $habis = []; 
                $sessionFailCount = 0; // [MỚI] Đếm số lần lỗi session

                login:
                $domain = parse_url($this->host, PHP_URL_HOST);
                $r = '/?r=14749';
                
                (function ($login, $host) {
                    Proxy::load();
                    Check::Geo();
                    $cookieFile = Config::cookie(md5($login)); 
                    $c = Config::credential(['ua' => fn() => Config::uagent('mobile')]);
                    $userAgent = $c['ua'];
                    Inf::setup($userAgent, $cookieFile, null, false, $login);
                })($login, $this->host);

                $headersCF = [];
                $ret = 0;
                $retry_login = false;

                // --- KHỐI ĐĂNG NHẬP ---
                do {
                    $ret++;
                    $l = Inf::check($this->host, $headersCF, '/auth/login');

                    if ($l['ok']) {
                        $dash = $l['html'];
                        Logger::X('info', "Đăng nhập thành công!"); 
                        _sle(1); _clr();
                        break;
                    }
                    if ($ret >= 5) {
                        Logger::X('warn', 'Đăng nhập thất bại 5 lần. Bỏ qua tài khoản này!');
                        $retry_login = true;
                        break; 
                    }
                    
                    Logger::X('err', "Đang đăng nhập..."); 
                    _sle(0.5); _clr();
                    $_0 = Net::X($this->host.$r, 'GET', null, Inf::$cookie, $headersCF, '', Inf::$uagent, d: true);
                    
                    if ($_0 === 99) { _sle(30); continue; }
                    if (empty($_0)) continue;
                    
                    $_0 = checkCF($this->host.$r, $this->api, $_0)['html'] ?? null;
                    
                    $f = Scraper::payload($_0, 'loginForm')[0] ?? null;
                    $po = null;
                    if (!empty($f)) {
                        $pa = $f['payload'];
                        $cre = ['wallet' => $login];
                        $cap = Solve::exec($_0, $this->host, $this->api, $pa);
                        
                        if (isset($cap['trouble'])) { _sle(10); continue; }
                        $cleanCap = array_filter((array)$cap, fn($v, $k) => $k !== 'nocaptcha', ARRAY_FILTER_USE_BOTH);
                        $po = array_merge($pa, $cleanCap, $cre);
                    }
                    
                    if (!empty($po)) {
                        _sle(0.5);
                        Net::X($f['url'], 'POST', $po, Inf::$cookie, $headersCF, $this->host.$r, Inf::$uagent);
                    }
                    
                } while (empty($dash));

                if ($retry_login) {
                    Logger::X('err', "Tài khoản {$login} lỗi đăng nhập. Chuyển sang tài khoản tiếp theo...");
                    @unlink(Inf::$cookie); // [MỚI] Xóa cookie khi lỗi
                    continue; 
                }

                // --- KHỐI CHỌN COIN & FAUCET ---
                $_fa = Scraper::_xP($dash, "//ul[@id='faucet']//a/@href");
                
                if (!empty($habis)) {
                    $_fa = array_values(array_filter($_fa, function($u) use ($habis) {
                        $c = basename(parse_url($u)['path']);
                        return !isset($habis[$c]);
                    }));
                }

                if (empty($_fa)) {
                    Logger::X('err', "-> Tất cả Faucet đã hết tiền đối với tài khoản này. Chuyển acc...");
                    @unlink(Inf::$cookie); // [MỚI] Xóa cookie
                    continue; 
                }

                if (empty($curr)) {
                    $randomFa = $_fa[array_rand($_fa)];
                    $curr = basename(parse_url($randomFa)['path']);
                    Logger::X('ok', "=== CHỌN COIN MỚI: " . strtoupper($curr) . " (Chu kỳ này: {$maxClaimsPerCoin} lần) ===");
                }

                foreach ($_fa as $fa) {
                    $_c = basename(parse_url($fa)['path']);
                    if (strtolower($_c) !== strtolower($curr)) continue; 
                    
                    print(FGd['CYN']." ".ITAL.'processing  ');
                    Logger::X('err', strtoupper($_c));
                    
                    $ret99 = 0;
                    $failCount = 0; 
                    
                    while (true) {
                        if ($failCount >= 3) {
                            Logger::X('err', "-> Quá 3 lần lỗi ở Faucet " . strtoupper($_c) . ". Bỏ qua acc này!");
                            $is_account_dead = true;
                            break 2; 
                        }

                        $fauu = Net::X($fa, 'GET', null, Inf::$cookie, $headersCF, $this->host, Inf::$uagent, d: true);
                        
                        if ($fauu === 99) {
                            $ret99++;
                            Logger::X('warn', 'Proxy issue, wait 30s');
                            if ($ret99 >= 5) { $is_account_dead = true; break 2; }
                            _sle(30);
                            continue;
                        }
                        $ret99 = 0; 
                        
                        $cff = checkCF($fa, $this->api, $fauu, $headersCF);
                        if (!empty($cff['html'])) {
                            $headersCF = $cff['head'];
                            $fau = $cff['html'];
                        } else {
                            $fau = $fauu['body'] ?? null;
                        }
                        
                        if (isset($habis[$fa])) {
                            Logger::X('warn', "-> Faucet " . strtoupper($curr) . " đã hết tiền. Chọn ngẫu nhiên coin khác để cày tiếp...");
                            $curr = ''; 
                            goto login; 
                        }
                        
                        if ($ban = isBan($fau)) {
                            Logger::X('err', " kena ban: " . $ban['ti']);
                            styler("waiting for unlocked {$ban['tmr']}", fn() => _sle($ban['sleep']));
                            continue;
                        }
                        
                        if (!empty($fau)) {
                            $po = null;
                            $f = extractFormDOM($fau);
                            
                            if (!empty($f)) {
                                $sessionFailCount = 0; // [MỚI] Reset đếm lỗi session nếu tìm thấy form
                                
                                $pa = $f['payload'];
                                $needCaptcha = (stripos($fau, 'Verification Required') !== false) || isset($pa['captcha_answer']);
                                
                                if ($needCaptcha) {
                                    Logger::X('info', "-> Có Captcha. Đang giải...");
                                    $cap = onfCap($fau, $this->host, $fa, $this->api, $headersCF, $pa['claim_token'] ?? '');
                                    
                                    if (isset($cap['trouble'])) {
                                        Logger::X('err', "-> Giải Captcha THẤT BẠI. Thử lại sau 2s.");
                                        $failCount++; 
                                        _sle(2); 
                                        continue;
                                    }
                                    Logger::X('ok', "-> GIẢI CAPTCHA THÀNH CÔNG!");
                                    unset($pa['captcha_answer']);
                                    $po = array_merge($pa, $cap);
                                } else {
                                    Logger::X('ok', "-> Lượt miễn phí! Không có Captcha.");
                                    $po = $pa;
                                }
                            } else {
                                // [MỚI] Xử lý lỗi không tìm thấy form (Session hỏng)
                                Logger::X('warn', "-> Không tìm thấy form (Session hỏng). Đợi 2s...");
                                $failCount++; 
                                $sessionFailCount++;
                                
                                if ($sessionFailCount >= 3) {
                                    Logger::X('err', "-> Lỗi session 3 lần liên tiếp. Thêm tài khoản {$login} vào danh sách đen!");
                                    $this->brokenAccounts[] = $login;
                                    @unlink(Inf::$cookie);
                                    break 2; // Thoát ra ngoài, bỏ qua acc này
                                }

                                _sle(2); 
                                continue;
                            }
                            
                            if (!empty($po)) {
                                $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, $headersCF, $this->host, Inf::$uagent, d: true);
                                
                                if ($cla === 99) { _sle(30); continue; }

                                $httpCode = $cla['http_code'] ?? 0;
                                $htmlBody = $cla['body'] ?? '';
                                
                                // ================= [CẬP NHẬT] XỬ LÝ 403 & CLOUDFLARE POST =================
                                if ($httpCode == 403) {
                                    Logger::X('err', "-> BỊ CHẶN (HTTP 403)! Đang kiểm tra...");
                                    
                                    // Kiểm tra xem có phải Cloudflare chặn POST không
                                    if (stripos($htmlBody, 'Just a moment') !== false || stripos($htmlBody, 'Attention Required!') !== false || stripos($htmlBody, 'cf-challenge') !== false || stripos($htmlBody, 'challenge-platform') !== false) {
                                        Logger::X('warn', "-> Phát hiện Cloudflare trên POST request. Đang giải...");
                                        
                                        // Gọi API giải CF
                                        $cf = Cloudflare::exec($this->api, $f['url'], Inf::$cookie, Inf::$uagent, ['html' => $htmlBody]);
                                        
                                        if ($cf) {
                                            [$newHeadersCF, $newUa] = $cf;
                                            Inf::setup($newUa, Inf::$cookie);
                                            $headersCF = $newHeadersCF;
                                            
                                            Logger::X('ok', "-> Giải Cloudflare thành công! Đang gửi lại POST...");
                                            _sle(2); // Đợi cookie mới ổn định
                                            
                                            // Gửi lại POST request với header mới
                                            $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, $headersCF, $this->host, Inf::$uagent, d: true);
                                            $httpCode = $cla['http_code'] ?? 0;
                                            $htmlBody = $cla['body'] ?? '';
                                            
                                            if ($httpCode == 200 || $httpCode == 302 || $httpCode == 303) {
                                                Logger::X('ok', "-> Gửi lại POST thành công (HTTP {$httpCode})!");
                                            } else {
                                                Logger::X('err', "-> Gửi lại POST vẫn thất bại (HTTP {$httpCode}).");
                                                @unlink(Inf::$cookie);
                                                _sle(5);
                                                goto login;
                                            }
                                        } else {
                                            Logger::X('err', "-> Giải Cloudflare THẤT BẠI. Có thể do API lỗi hoặc Proxy bẩn.");
                                            @unlink(Inf::$cookie);
                                            _sle(5);
                                            goto login;
                                        }
                                    } else {
                                        Logger::X('err', "-> BỊ CHẶN (HTTP 403) nhưng không phải Cloudflare.");
                                        @unlink(Inf::$cookie);
                                        _sle(5);
                                        goto login;
                                    }
                                }
                                // =============================================================================

                                $toastMsg = null;
                                $stt = 'success'; 
                                
                                if (preg_match("/Toast\.fire\(\s*\{.*?icon:\s*'([^']+)'.*?html:\s*'([^']+)'/s", $htmlBody, $m)) {
                                    $stt = $m[1]; $toastMsg = $m[2];
                                } elseif (preg_match("/(\d+\.\d+)\s+([A-Z]+)\s+has been sent to your/si", $htmlBody, $m)) {
                                    $toastMsg = $m[0]; $stt = 'success';
                                } elseif ($httpCode == 302 || $httpCode == 303) {
                                    $loc = $cla['headers']['location'][0] ?? null;
                                    if ($loc) {
                                        $redirectRes = Net::X($loc, 'GET', null, Inf::$cookie, $headersCF, $this->host, Inf::$uagent);
                                        if (preg_match("/Toast\.fire\(\s*\{.*?icon:\s*'([^']+)'.*?html:\s*'([^']+)'/s", $redirectRes, $m)) {
                                            $stt = $m[1]; $toastMsg = $m[2];
                                        } elseif (preg_match("/(\d+\.\d+)\s+([A-Z]+)\s+has been sent to your/si", $redirectRes, $m)) {
                                            $toastMsg = $m[0]; $stt = 'success';
                                        }
                                    }
                                }

                                if ($toastMsg) {
                                    $is_ok = (stripos($stt, 'success') !== false);
                                    Logger::M($login);
                                    Logger::X($is_ok ? 'ok' : 'err', "fct ", false);
                                    Logger::G(false, $toastMsg);
                                    
                                    $failCount = 0; 
                                    
                                    if (stripos($toastMsg, 'address is not allowed.')) {
                                        @unlink(Inf::$cookie);
                                        goto login;
                                    }
                                    if (preg_match('/sufficient|could not be processed/i', $toastMsg)) {
                                        $habis[$fa] = true;
                                        continue; 
                                    }
                                    
                                    $this->totalClaims[$login]++;
                                    $globalClaimCount++;
                                    
                                    Logger::X('ok', "-> Đã claim {$globalClaimCount}/{$maxClaimsPerCoin} (Chu kỳ) | {$this->totalClaims[$login]}/{$this->accountLimits[$login]} (Tổng)");

                                    if ($this->totalClaims[$login] >= $this->accountLimits[$login]) {
                                        Logger::X('ok', "=== TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN TỔNG {$this->accountLimits[$login]} LẦN! XÓA KHỎI DANH SÁCH ===");
                                        unset($this->ctx[$idx]);
                                        @unlink(Inf::$cookie); // [MỚI] Xóa cookie khi xong acc
                                        break 2; 
                                    }

                                    if ($globalClaimCount >= $maxClaimsPerCoin) {
                                        Logger::X('ok', "=== ĐÃ ĐẠT GIỚI HẠN {$maxClaimsPerCoin} LẦN CHU KỲ NÀY! CHUYỂN SANG TÀI KHOẢN KHÁC ===");
                                        @unlink(Inf::$cookie); // [MỚI] Xóa cookie khi đổi acc
                                        break 2; 
                                    }

                                    styler("waiting for next claim", fn() => _sle(10));
                                } else {
                                    Logger::X('warn', "-> Claim lỗi (Không thấy thông báo HTTP $httpCode). Đợi 2s...");
                                    $failCount++; 
                                    _sle(2); 
                                }
                            }
                        }
                    }
                }
                
                if ($is_account_dead) {
                    Logger::X('warn', "[!] Tài khoản {$login} đã xong chu kỳ. Đang chuyển acc...");
                }
            }
            
            $this->ctx = array_values($this->ctx);

            if (!empty($this->ctx)) {
                styler("Hoàn thành 1 vòng tất cả tài khoản. Chờ 1s...", fn() => _sle(1));
            } else {
                echo FGd['GRN'] . "\n[!] TẤT CẢ TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN. TOOL DỪNG LẠI!\n";
                die();
            }
        }
    }

    private function _init() {
        $accounts = [];
        if (file_exists($this->jsonPath)) {
            $accounts = json_decode(file_get_contents($this->jsonPath), true) ?? [];
        }
        
        foreach ($accounts as $acc) {
            if (!empty($acc['mail'])) {
                $mail = $acc['mail'];
                $this->ctx[] = ['mail' => $mail, 'proxy' => $acc['proxy'] ?? null];
                
                // [MỚI] Tăng giới hạn ngẫu nhiên lên 1000-1150
                $this->totalClaims[$mail] = 0;
                $this->accountLimits[$mail] = rand(1000, 1150);
            }
        }
        if (empty($this->ctx)) die("Không tìm thấy tài khoản trong file mail.json\n");
    }
})->exec();

// ================= CÁC HÀM BỔ TRỢ (Giữ nguyên) =================
function extractFormDOM($html) {
    if (empty($html)) return null;
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $formNode = $xpath->query('//form[starts-with(@id, "fm_")]')->item(0);
    if (!$formNode) return null;
    
    $action = $formNode->getAttribute('action');
    $payload = [];
    foreach ($xpath->query('.//input[@type="hidden"]', $formNode) as $input) {
        $name = $input->getAttribute('name');
        if ($name) $payload[$name] = $input->getAttribute('value');
    }
    return ['url' => $action, 'payload' => $payload];
}

function onfCap($html, $host, $reff, $api, $headersCF, $claim_token = '') {
    $setCAP = microtime(true);
    $url = $host . '/faucet/captcha_image?_t=' . (time() * 1000);
    if ($claim_token) $url .= '&claim_token=' . urlencode($claim_token);
    
    $ajaxHeaders = array_merge((array)$headersCF, [
        'Accept: application/json',
        'X-Requested-With: XMLHttpRequest'
    ]);
    
    $req = Net::X($url, 'GET', null, Inf::$cookie, $ajaxHeaders, $reff, Inf::$uagent, d: true);
    if (empty($req) || $req === 99) return ['trouble' => 'reload'];
    
    $json = json_decode($req['body'], true);
    if (!$json || empty($json['scene']) || empty($json['ref'])) return ['trouble' => 'reload'];
    
    $prompt = "";
    foreach (($json['q'] ?? []) as $part) {
        if (is_array($part)) $prompt .= $part[0];
        else $prompt .= $part;
    }
    $prompt = str_ireplace(['Same parts as this one.', 'Colour and face don\'t count.', 'Color and face don\'t count.'], '', $prompt);
    $prompt = trim(preg_replace('/\s+/', ' ', $prompt)); 
    
    $count = 1;
    if (preg_match('/tap the (\d+)/i', $prompt, $m)) $count = (int)$m[1];
    if (preg_match('/tap its (\d+)/i', $prompt, $m)) $count = (int)$m[1];
    
    $img = base64_encode(json_encode(['scene' => $json['scene'], 'ref' => $json['ref']]));
    $solution = Solve::img($api, $host, 'onlyfaucet_click', $img, ['ins' => $prompt]);
    
    if (isset($solution['trouble'])) return ['trouble' => 'reload'];
    
    $solution = trim($solution);
    $matches = [];
    if (stripos($solution, 'x') !== false) {
        preg_match_all('/x[=:\s]*(\d+)[,\s]*y[=:\s]*(\d+)/i', $solution, $matches, PREG_SET_ORDER);
    } else {
        foreach (explode(';', $solution) as $part) {
            $xy = explode(',', trim($part));
            if (count($xy) == 2 && is_numeric($xy[0])) $matches[] = [$part, $xy[0], $xy[1]];
        }
    }
    
    if (count($matches) < $count) return ['trouble' => 'reload'];
    
    $ANS = [];
    $mdt = [];
    $setCLK = microtime(true);
    
    foreach (array_slice($matches, 0, $count) as $match) {
        usleep(mt_rand(400000, 700000));
        $current = (microtime(true) - $setCLK) * 1000;
        $x = (int)max(0, min(449, $match[1]));
        $y = (int)max(0, min(279, $match[2]));
        $ANS[] = "$x,$y";
        $mdt[] = ['x' => $x, 'y' => $y, 't' => (int)$current];
    }
    
    $waktu = (int)((microtime(true) - $setCAP) * 1000);
    $bfp = onfFPS(Inf::$uagent, $mdt, $waktu);
    
    $powRes = ['nonce' => 0];
    if (isset($req['headers']['x-pow-salt'][0])) {
         $powRes = SolveUtils::Pow($req['headers']['x-pow-salt'][0], (int)($req['headers']['x-pow-difficulty'][0] ?? 2));
    }
    
    return [
        'pow_nonce' => $powRes['nonce'] ?? 0,
        'captcha_answer' => implode(';', $ANS),
        'browser_fingerprint' => $bfp
    ];
}

function onfFPS($ua, array $mouse, int $waktu) {
    $isMobile = (strpos($ua, 'Mobile') !== false || strpos($ua, 'Android') !== false || strpos($ua, 'iPhone') !== false);
    $gl = $isMobile ? 'ANGLE (ARM, Mali-G57, OpenGL ES 3.2)' : 'ANGLE (NVIDIA, NVIDIA GeForce RTX 3060, OpenGL 4.5)';
    $raw = [
        'iw'  => $isMobile ? 360 : 1920, 'ih'  => $isMobile ? 664 : 1080,
        'gl'  => $gl, 'sw'  => $isMobile ? 360 : 1920,
        'sh'  => $isMobile ? 800 : 1080, 'wd'  => false, 'chr' => true, 'ua'  => $ua
    ];
    $hwDetails = ['gl'  => $raw['gl'], 'sw'  => $raw['sw'], 'sh'  => $raw['sh'], 'wd'  => $raw['wd'], 'chr' => $raw['chr'], 'ua'  => $raw['ua']];
    $jsonString = json_encode($hwDetails, JSON_UNESCAPED_SLASHES); 
    $hardwareHash = djb2($jsonString); 
    $payload = ['solve_time_ms' => $waktu, 'hardware_hash' => $hardwareHash, 'webdriver' => 0, 'mouse_data' => array_values($mouse), 'raw' => $raw];
    return base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
}

function djb2($str) {
    $hash = 5381;
    for ($i = (strlen($str) - 1); $i >= 0; $i--) $hash = ((($hash * 33) & 0xFFFFFFFF) ^ ord($str[$i])) & 0xFFFFFFFF;
    return base_convert(sprintf('%u', $hash & 0xFFFFFFFF), 10, 16);
}

function checkCF($url, $api, $body = null, $headersCF = []) {
    $html = $body['body'] ?? null; $code = $body['http_code'] ?? null;
    if (!$html || !$code) return [];
    if ($code !== 200 && (stripos($html, 'Just a moment') !== false || stripos($html, 'Attention Required!') !== false)) {
        $cf = Cloudflare::exec($api, $url, Inf::$cookie, Inf::$uagent, ['html' => $html]);
        if ($cf) {
            [$headersCF, $ua] = $cf; Inf::setup($ua, Inf::$cookie);
            if (!empty($headersCF)) {
                for ($try = 1; $try <= 3; $try++) {
                    _sle(3);
                    $fix = Net::X($url, 'GET', null, Inf::$cookie, $headersCF, $url, Inf::$uagent, d: true);
                    if (!empty($fix) && isset($fix['http_code']) && $fix['http_code'] === 200 && stripos($fix['body'], 'Just a moment') === false) {
                        Config::credential()['ua'] = $ua;
                        return ['html' => $fix['body'], 'head' => $headersCF];
                    }
                }
            }
        }
    } else return ['html' => $html, 'head' => $headersCF];
    return [];
}

function isBan($html) {
    if (!$html) return false;
    if (stripos($html, 'account has been banned')) { Logger::X('err', 'Tài khoản bị Banned!'); return false; }
    if (!stripos($html, 'Temporarily Blocked') && !stripos($html, 'Temporary Ban')) return false;
    $countdownText = Scraper::_xP($html, "//*[@id='block-countdown']")[0] ?? '';
    $m = 0; $s = 0;
    if (preg_match('/(\d+)\s*minute/', $countdownText, $matchM)) $m = (int)$matchM[1];
    if (preg_match('/(\d+)\s*second/', $countdownText, $matchS)) $s = (int)$matchS[1];
    $r = Scraper::_xP($html, "//div[contains(@class, 'alert-danger')]//p[1]")[0] ?? 'CAPTCHA failed';
    return ['ti' => trim($r), 'tmr' => sprintf('%02d:%02d', $m, $s), 'sleep' => ($m * 60) + $s + 5];
}
