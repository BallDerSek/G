<?php
if (!defined('ROOT')) { die; }
#_die();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

return (new class {
    private $api;
    private $acc;
    private string $host = 'https://onlyfaucet.com';
    private string $mail;
    private ?string $proxy;
    private array $device;
    private array $baseHeaders;

    private int $totalClaims = 0;
    private int $accountLimit;
    private int $globalClaimCount = 0;
    private int $maxClaimsPerCoin;
    private string $curr = '';
    private array $habis = [];
    private int $sessionFailCount = 0;
    private array $headersCF = [];

    public function __construct() {
        $this->api = Api::use('xevil', 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX');
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail = $this->acc['login'];
        $this->proxy = $this->acc['PROXY'] ?? null;

        $this->initDevice();

        $this->accountLimit = rand(1000, 1150);
        $this->maxClaimsPerCoin = rand(70, 150);

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "OnlyFaucet (Faucet Only)");
        $b->task2('info', "Acc: " . $this->mail);
        
        $isIphone = (strpos($this->device['ua'], 'iPhone') !== false);
        $deviceType = $isIphone ? 'iPhone (iOS)' : 'Android';
        echo FGd['CYN'] . " [*] Thiết bị giả lập: {$deviceType}\n";
        echo FGd['CYN'] . " [*] User-Agent: " . $this->device['ua'] . "\n" . RSET;
    }

    public function exec() {
        $login = $this->mail;
        $proxy = $this->proxy;

        putenv("PROXY=" . ($proxy ?? ''));

        while (true) {
            login:
            $domain = parse_url($this->host, PHP_URL_HOST);
            
            (function ($login, $host, $ua, $headers) {
                Proxy::load();
                Check::Geo();
                $cookieFile = Config::cookie(md5($login)); 
                Inf::setup($ua, $cookieFile, null, false, $login);
            })($login, $this->host, $this->device['ua'], $this->baseHeaders);

            $this->headersCF = [];
            $ret = 0;

            // --- KHỐI ĐĂNG NHẬP ---
            do {
                $ret++;
                $l = Inf::check($this->host, $this->headersCF, '/auth/login');

                if ($l['ok']) {
                    $dash = $l['html'];
                    Logger::X('info', "Đăng nhập thành công!"); 
                    _sle(1); _clr();
                    break;
                }
                
                if ($ret >= 3) {
                    Logger::X('warn', "Đăng nhập thất bại 3 lần. Đợi 5 phút rồi thử lại...");
                    @unlink(Inf::$cookie); 
                    _sle(300);
                    goto login; 
                }
                
                Logger::X('err', "Đang đăng nhập... (Lần {$ret}/3)"); 
                _sle(0.5); _clr();
                
                $_0 = Net::X($this->host . '/', 'GET', null, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), '', Inf::$uagent, d: true);
                
                if ($_0 === 99) { _sle(30); continue; }
                if (empty($_0)) continue;
                
                $_0 = checkCF($this->host . '/', $this->api, $_0)['html'] ?? null;
                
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
                    Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), $this->host, Inf::$uagent);
                }
                
            } while (empty($dash));

            // --- KHỐI CHỌN COIN & FAUCET ---
            $_fa = Scraper::_xP($dash, "//ul[@id='faucet']//a/@href");
            
            if (!empty($this->habis)) {
                $_fa = array_values(array_filter($_fa, function($u) {
                    $c = basename(parse_url($u)['path']);
                    return !isset($this->habis[$c]);
                }));
            }

            if (empty($_fa)) {
                Logger::X('err', "-> Tất cả Faucet đã hết tiền. Dừng tool!");
                @unlink(Inf::$cookie);
                die(); 
            }

            if (empty($this->curr)) {
                $randomFa = $_fa[array_rand($_fa)];
                $this->curr = basename(parse_url($randomFa)['path']);
                Logger::X('ok', "=== CHỌN COIN MỚI: " . strtoupper($this->curr) . " (Chu kỳ này: {$this->maxClaimsPerCoin} lần) ===");
            }

            foreach ($_fa as $fa) {
                $_c = basename(parse_url($fa)['path']);
                if (strtolower($_c) !== strtolower($this->curr)) continue; 
                
                print(FGd['CYN']." ".ITAL.'processing  ');
                Logger::X('err', strtoupper($_c));
                
                $ret99 = 0;
                $failCount = 0; 
                
                while (true) {
                    if ($failCount >= 3) {
                        Logger::X('err', "-> Quá 3 lần lỗi ở Faucet " . strtoupper($_c) . ". Bỏ qua coin này!");
                        $this->curr = '';
                        goto login; 
                    }

                    $fauu = Net::X($fa, 'GET', null, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
                    
                    if ($fauu === 99) {
                        $ret99++;
                        Logger::X('warn', 'Proxy issue, wait 30s');
                        if ($ret99 >= 5) { 
                            Logger::X('err', "Proxy hỏng quá 5 lần. Dừng tool!");
                            die();
                        }
                        _sle(30);
                        continue;
                    }
                    $ret99 = 0; 
                    
                    $cff = checkCF($fa, $this->api, $fauu, $this->headersCF);
                    if (!empty($cff['html'])) {
                        $this->headersCF = $cff['head'];
                        $fau = $cff['html'];
                    } else {
                        $fau = $fauu['body'] ?? null;
                    }
                    
                    if (isset($this->habis[$fa])) {
                        Logger::X('warn', "-> Faucet " . strtoupper($this->curr) . " đã hết tiền. Chọn coin khác...");
                        $this->curr = ''; 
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
                            $this->sessionFailCount = 0; 
                            
                            $pa = $f['payload'];
                            $needCaptcha = (stripos($fau, 'Verification Required') !== false) || isset($pa['captcha_answer']);
                            
                            if ($needCaptcha) {
                                Logger::X('info', "-> Có Captcha. Đang giải...");
                                $cap = onfCap($fau, $this->host, $fa, $this->api, array_merge($this->headersCF, $this->baseHeaders), $pa['claim_token'] ?? '');
                                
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
                            Logger::X('warn', "-> Không tìm thấy form (Session hỏng). Đợi 2s...");
                            $failCount++; 
                            $this->sessionFailCount++;
                            
                            if ($this->sessionFailCount >= 3) {
                                Logger::X('err', "-> Lỗi session 3 lần liên tiếp. Dừng tool!");
                                @unlink(Inf::$cookie);
                                die(); 
                            }

                            _sle(2); 
                            continue;
                        }
                        
                        if (!empty($po)) {
                            $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
                            
                            if ($cla === 99) { _sle(30); continue; }

                            $httpCode = $cla['http_code'] ?? 0;
                            $htmlBody = $cla['body'] ?? '';
                            
                            if ($httpCode == 403) {
                                Logger::X('err', "-> BỊ CHẶN (HTTP 403)! Đang kiểm tra...");
                                
                                if (stripos($htmlBody, 'Just a moment') !== false || stripos($htmlBody, 'Attention Required!') !== false || stripos($htmlBody, 'cf-challenge') !== false || stripos($htmlBody, 'challenge-platform') !== false) {
                                    Logger::X('warn', "-> Phát hiện Cloudflare trên POST request. Đang giải...");
                                    
                                    $cf = Cloudflare::exec($this->api, $f['url'], Inf::$cookie, Inf::$uagent, ['html' => $htmlBody]);
                                    
                                    if ($cf) {
                                        [$newHeadersCF, $newUa] = $cf;
                                        Inf::setup($newUa, Inf::$cookie);
                                        $this->headersCF = $newHeadersCF;
                                        
                                        Logger::X('ok', "-> Giải Cloudflare thành công! Đang gửi lại POST...");
                                        _sle(2); 
                                        
                                        $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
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

                            $toastMsg = null;
                            $stt = 'success'; 
                            
                            if (preg_match("/Toast\.fire\(\s*\{.*?icon:\s*'([^']+)'.*?html:\s*'([^']+)'/s", $htmlBody, $m)) {
                                $stt = $m[1]; $toastMsg = $m[2];
                            } elseif (preg_match("/(\d+\.\d+)\s+([A-Z]+)\s+has been sent to your/si", $htmlBody, $m)) {
                                $toastMsg = $m[0]; $stt = 'success';
                            } elseif ($httpCode == 302 || $httpCode == 303) {
                                $loc = $cla['headers']['location'][0] ?? null;
                                if ($loc) {
                                    $redirectRes = Net::X($loc, 'GET', null, Inf::$cookie, array_merge($this->headersCF, $this->baseHeaders), $this->host, Inf::$uagent);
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
                                    $this->habis[$fa] = true;
                                    continue; 
                                }

                                if (preg_match('/youtube|shortlink|limit|required|cap reached/i', $toastMsg)) {
                                    Logger::X('warn', "-> Web yêu cầu làm Youtube/Shortlink để reset. Tạm bỏ qua coin này!");
                                    $this->habis[$fa] = true;
                                    $this->curr = '';
                                    goto login;
                                }
                                
                                $this->totalClaims++;
                                $this->globalClaimCount++;
                                
                                Logger::X('ok', "-> Đã claim {$this->globalClaimCount}/{$this->maxClaimsPerCoin} (Chu kỳ) | {$this->totalClaims}/{$this->accountLimit} (Tổng)");

                                if ($this->totalClaims >= $this->accountLimit) {
                                    Logger::X('ok', "=== TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN TỔNG {$this->accountLimit} LẦN! DỪNG TOOL ===");
                                    @unlink(Inf::$cookie); 
                                    die(); 
                                }

                                if ($this->globalClaimCount >= $this->maxClaimsPerCoin) {
                                    echo "\n" . FGd['YLW'] . " [HỆ THỐNG] Đã đạt {$this->maxClaimsPerCoin} lần Faucet. Đổi coin mới..." . "\033[0m\n";
                                    
                                    $this->globalClaimCount = 0;
                                    $this->maxClaimsPerCoin = rand(70, 150); 
                                    $this->curr = ''; 
                                    _sle(3);
                                    goto login; 
                                }

                                // [CẬP NHẬT] Sleep ngẫu nhiên từ 10-23 giây
                                $sleep_time = rand(10, 23);
                                styler("waiting for next claim ({$sleep_time}s)", fn() => _sle($sleep_time));
                            } else {
                                Logger::X('warn', "-> Claim lỗi (Không thấy thông báo HTTP $httpCode). Đợi 2s...");
                                $failCount++; 
                                _sle(2); 
                            }
                        }
                    }
                }
            }
        }
    }

    private function initDevice() {
        // Thêm Date vào tên file để mỗi ngày nó sẽ tự động tạo mới thiết bị 1 lần
        // Nếu bạn muốn đổi thiết bị ngay lập tức, hãy xóa các file device_*.json cũ
        $deviceFile = __DIR__ . "/device_" . md5($this->mail . date('Ymd')) . ".json";
        
        if (file_exists($deviceFile)) {
            $this->device = json_decode(file_get_contents($deviceFile), true);
        } else {
            $this->device = $this->random_device();
            file_put_contents($deviceFile, json_encode($this->device));
        }
        
        $this->baseHeaders = $this->get_headers($this->device);
    }

    // =========================================================================
    // [NÂNG CẤP] KHO THIẾT BỊ ĐA DẠNG TỪ 2018 - 2026 (HƠN 48.000 TỔ HỢP)
    // =========================================================================
    private function random_device() {
        $isAndroid = (rand(1, 100) <= 70); // 70% Android, 30% iOS
        
        if (!$isAndroid) {
            // --- KHO iPHONE ---
            $ios_versions = ['12_1', '12_4', '13_3', '13_7', '14_2', '14_8', '15_5', '15_7', '16_6', '16_7', '17_4', '17_5', '18_0', '18_1'];
            $ios_ver = $ios_versions[array_rand($ios_versions)];
            
            // Safari iOS (Chiếm 70%)
            if (rand(1, 100) <= 70) {
                $safari_ver = str_replace('_', '.', $ios_ver);
                return [
                    'ua' => "Mozilla/5.0 (iPhone; CPU iPhone OS {$ios_ver} like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/{$safari_ver} Mobile/15E148 Safari/604.1",
                    'sec_ch_ua' => null, 'sec_ch_ua_mobile' => null, 'sec_ch_ua_platform' => null
                ];
            } else { // Chrome iOS (Chiếm 30%)
                $cv = rand(80, 124) . '.0.0.0';
                return [
                    'ua' => "Mozilla/5.0 (iPhone; CPU iPhone OS {$ios_ver} like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/{$cv} Mobile/15E148 Safari/604.1",
                    'sec_ch_ua' => null, 'sec_ch_ua_mobile' => null, 'sec_ch_ua_platform' => null
                ];
            }
        } else {
            // --- KHO ANDROID ---
            $av_pool = ['8.1.0', '9.0.0', '10.0.0', '11.0.0', '12.0.0', '12.1.0', '13.0.0', '14.0.0'];
            $av = $av_pool[array_rand($av_pool)];
            
            $am_pool = [
                // Cũ (2018-2019)
                'SM-G960F', 'SM-G965F', 'SM-A505F', 'SM-A705F', 'SM-G973F', 'SM-G975F', 'SM-A515F', 'CLT-L29', 'ELE-L29', 'Mi 8', 'ONEPLUS A6013', 'CPH1919',
                // Trung bình (2020-2021)
                'SM-G981B', 'SM-N986B', 'SM-A525F', 'SM-G991B', 'SM-G998B', 'Pixel 5', 'Pixel 5a', 'IN2023', 'LE2123', 'Mi 10', 'M2012K11AG', 'CPH2069', 'CPH2207',
                // Mới (2022-2026)
                'SM-S908B', 'SM-S918B', 'SM-S928B', 'SM-S921B', 'Pixel 6', 'Pixel 7', 'Pixel 8', 'Pixel 8 Pro', 'Pixel 9', 'NE2213', 'CPH2449', 'CPH2451', 'CPH2307', 'M2101K7AG', '2201117TG', '2210132C', 'V2109', 'V2207', 'V2309', 'RMX3474', 'RMX3363', 'RMX3085'
            ];
            $am = $am_pool[array_rand($am_pool)];
            
            $browser_type = rand(1, 100);
            
            if ($browser_type <= 60) { 
                // 60% Chrome (Phiên bản từ 70 đến 124)
                $cv = rand(70, 124) . '.0.0.0';
                $cv_major = explode('.', $cv)[0];
                $ua = "Mozilla/5.0 (Linux; Android {$av}; {$am}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$cv} Mobile Safari/537.36";
                return [
                    'ua' => $ua,
                    'sec_ch_ua' => "\"Google Chrome\";v=\"{$cv_major}\", \"Chromium\";v=\"{$cv_major}\", \"Not;A=Brand\";v=\"99\"",
                    'sec_ch_ua_mobile' => '?1', 'sec_ch_ua_platform' => '"Android"',
                    'sec_ch_ua_model' => "\"{$am}\"", 'sec_ch_ua_platform_version' => "\"{$av}\"",
                    'sec_ch_ua_full_version' => "\"{$cv}\"",
                    'sec_ch_ua_full_version_list' => "\"Google Chrome\";v=\"{$cv}\", \"Chromium\";v=\"{$cv}\", \"Not;A=Brand\";v=\"99.0.0.0\""
                ];
            } elseif ($browser_type <= 75) { 
                // 15% Samsung Internet
                $cv = rand(80, 124) . '.0.0.0';
                $cv_major = explode('.', $cv)[0];
                $sbv = rand(10, 24) . '.0';
                $sbv_major = explode('.', $sbv)[0];
                $ua = "Mozilla/5.0 (Linux; Android {$av}; {$am}) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/{$sbv} Chrome/{$cv} Mobile Safari/537.36";
                return [
                    'ua' => $ua,
                    'sec_ch_ua' => "\"Samsung Internet\";v=\"{$sbv_major}\", \"Chromium\";v=\"{$cv_major}\", \"Not;A=Brand\";v=\"99\"",
                    'sec_ch_ua_mobile' => '?1', 'sec_ch_ua_platform' => '"Android"',
                    'sec_ch_ua_model' => "\"{$am}\"", 'sec_ch_ua_platform_version' => "\"{$av}\"",
                    'sec_ch_ua_full_version' => "\"{$cv}\"",
                    'sec_ch_ua_full_version_list' => "\"Samsung Internet\";v=\"{$sbv}\", \"Chromium\";v=\"{$cv}\", \"Not;A=Brand\";v=\"99.0.0.0\""
                ];
            } elseif ($browser_type <= 85) { 
                // 10% Edge
                $cv = rand(80, 124) . '.0.0.0';
                $cv_major = explode('.', $cv)[0];
                $ev = rand(80, 124) . '.0.0.0';
                $ev_major = explode('.', $ev)[0];
                $ua = "Mozilla/5.0 (Linux; Android {$av}; {$am}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$cv} Mobile Safari/537.36 EdgA/{$ev}";
                return [
                    'ua' => $ua,
                    'sec_ch_ua' => "\"Microsoft Edge\";v=\"{$ev_major}\", \"Chromium\";v=\"{$cv_major}\", \"Not;A=Brand\";v=\"99\"",
                    'sec_ch_ua_mobile' => '?1', 'sec_ch_ua_platform' => '"Android"',
                    'sec_ch_ua_model' => "\"{$am}\"", 'sec_ch_ua_platform_version' => "\"{$av}\"",
                    'sec_ch_ua_full_version' => "\"{$cv}\"",
                    'sec_ch_ua_full_version_list' => "\"Microsoft Edge\";v=\"{$ev}\", \"Chromium\";v=\"{$cv}\", \"Not;A=Brand\";v=\"99.0.0.0\""
                ];
            } else { 
                // 15% Firefox (Không có Sec-CH-UA)
                $fv = rand(68, 126) . '.0';
                $ua = "Mozilla/5.0 (Android {$av}; Mobile; rv:{$fv}) Gecko/{$fv} Firefox/{$fv}";
                return [
                    'ua' => $ua,
                    'sec_ch_ua' => null, 'sec_ch_ua_mobile' => null, 'sec_ch_ua_platform' => null
                ];
            }
        }
    }

    private function get_headers($device) {
        $headers = [
            'Accept-Language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
        ];
        
        if (!empty($device['sec_ch_ua'])) {
            $headers[] = 'Sec-CH-UA: ' . $device['sec_ch_ua'];
            $headers[] = 'Sec-CH-UA-Mobile: ' . $device['sec_ch_ua_mobile'];
            $headers[] = 'Sec-CH-UA-Platform: ' . $device['sec_ch_ua_platform'];
            $headers[] = 'Sec-CH-UA-Arch: ""';
            $headers[] = 'Sec-CH-UA-Bitness: ""';
            $headers[] = 'Sec-CH-UA-Model: ' . $device['sec_ch_ua_model'];
            $headers[] = 'Sec-CH-UA-Platform-Version: ' . $device['sec_ch_ua_platform_version'];
            $headers[] = 'Sec-CH-UA-Full-Version: ' . $device['sec_ch_ua_full_version'];
            $headers[] = 'Sec-CH-UA-Full-Version-List: ' . $device['sec_ch_ua_full_version_list'];
        }
        
        return $headers;
    }
})->exec();

// ================= CÁC HÀM BỔ TRỢ =================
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
