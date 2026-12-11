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

    // [CẬP NHẬT] Đưa các biến đếm lên làm thuộc tính của Class để tránh lỗi Undefined
    private int $totalClaims = 0;
    private int $accountLimit;
    private int $globalClaimCount = 0;
    private int $maxClaimsPerCoin;
    private string $curr = '';
    private array $habis = [];
    private int $sessionFailCount = 0;
    private bool $firstRun = true;

    // [MỚI] Đếm số lần lỗi session YouTube liên tiếp
    private int $youtubeSessionFailCount = 0;
    
    // [MỚI] Đếm số chu kỳ đăng nhập thất bại (mỗi chu kỳ 3 lần thử)
    private int $loginCycleFailCount = 0;

    // [MỚI] Link referral hiển thị cho người dùng đăng ký
    private string $refUrl = 'https://onlyfaucet.com/?r=186008';

    public function __construct() {
        $this->api = onKeys();
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail = $this->acc['login'];
        $this->proxy = $this->acc['PROXY'] ?? null;

        $this->initDevice();

        // Khởi tạo giới hạn
        $this->accountLimit = rand(1000, 1150);
        $this->maxClaimsPerCoin = rand(20, 35);

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "OnlyFaucet (Single Account)");
        $b->task2('info', "Acc: " . $this->mail);
        
        $isIphone = (strpos($this->device['ua'], 'iPhone') !== false);
        $deviceType = $isIphone ? 'iPhone (iOS)' : 'Android';
        echo FGd['CYN'] . " [*] Thiết bị giả lập: {$deviceType}\n";
        echo FGd['CYN'] . " [*] User-Agent: " . $this->device['ua'] . "\n" . RSET;
        echo FGd['YLW'] . " [*] CHẾ ĐỘ: YOUTUBE-ONLY (Faucet đã tạm ẩn)\n" . RSET;
        
        // [MỚI] Hiển thị link referral cho người dùng đăng ký
        echo "\n";
        echo FGd['GRN'] . "=============================================================\n";
        echo FGd['GRN'] . " 💰 ĐĂNG KÝ TÀI KHOẢN MỚI QUA LINK GIỚI THIỆU:\n";
        echo FGd['CYN'] . "    " . $this->refUrl . "\n";
        echo FGd['GRN'] . " Cảm ơn bạn đã ủng hộ tác giả!\n";
        echo FGd['GRN'] . "=============================================================\n" . RSET;
        echo "\n";
    }

    // [MỚI] Hiển thị link referral – có thể gọi trước mỗi die() nếu muốn
    private function showReferral() {
        echo "\n" . FGd['GRN'] . " 💰 Nếu bạn muốn ủng hộ, hãy đăng ký tài khoản mới qua:\n";
        echo FGd['CYN'] . "    " . $this->refUrl . "\n" . RSET;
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

            $headersCF = [];
            $ret = 0;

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
                
                if ($ret >= 3) {
                    $this->loginCycleFailCount++;
                    @unlink(Inf::$cookie); 
                    
                    if ($this->loginCycleFailCount >= 3) {
                        Logger::X('err', "==================================================");
                        Logger::X('err', "-> TÀI KHOẢN {$this->mail} ĐĂNG NHẬP THẤT BẠI 3 CHU KỲ (9 LẦN). DỪNG TOOL!");
                        Logger::X('err', "==================================================");
                        
                        // Ghi email lỗi vào file để workflow tổng hợp
                        file_put_contents('failed_logins.txt', $this->mail . "\n", FILE_APPEND | LOCK_EX);
                        
                        $this->showReferral();
                        die(); 
                    }
                    
                    Logger::X('warn', "Đăng nhập thất bại 3 lần. Đợi 5 phút rồi thử lại... (Chu kỳ {$this->loginCycleFailCount}/3)");
                    _sle(300);
                    goto login; 
                }
                
                Logger::X('err', "Đang đăng nhập... (Lần {$ret}/3)"); 
                _sle(1); // Sửa lỗi Deprecated: float to int
                _clr();
                
                $_0 = Net::X($this->host . '/', 'GET', null, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), '', Inf::$uagent, d: true);
                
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
                    _sle(1); // Sửa lỗi Deprecated: float to int
                    Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), $this->host, Inf::$uagent);
                }
                
            } while (empty($dash));

            // =========================================================================
            // [TẠM THỜI DISABLED] TOÀN BỘ KHỐI FAUCET + STARTUP YOUTUBE
            // =========================================================================
            /*
            if ($this->firstRun) {
                echo "\n" . FGd['YLW'] . " [STARTUP] Bắt đầu làm YouTube ngẫu nhiên (5-10 task)..." . "\033[0m\n";
                $this->executeYouTubeTasks(5, 10, $headersCF);
                echo "\n" . FGd['GRN'] . " [STARTUP] Đã xử lý xong YouTube. Bắt đầu vào cày Faucet..." . "\033[0m\n";
                _sle(3);
                $this->firstRun = false; 
            }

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
                $this->showReferral();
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

                    $fauu = Net::X($fa, 'GET', null, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
                    
                    if ($fauu === 99) {
                        $ret99++;
                        Logger::X('warn', 'Proxy issue, wait 30s');
                        if ($ret99 >= 5) { 
                            Logger::X('err', "Proxy hỏng quá 5 lần. Dừng tool!");
                            $this->showReferral();
                            die();
                        }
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
                                $cap = onfCap($fau, $this->host, $fa, $this->api, array_merge($headersCF, $this->baseHeaders), $pa['claim_token'] ?? '');
                                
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
                                $this->showReferral();
                                die(); 
                            }

                            _sle(2); 
                            continue;
                        }
                        
                        if (!empty($po)) {
                            $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
                            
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
                                        $headersCF = $newHeadersCF;
                                        
                                        Logger::X('ok', "-> Giải Cloudflare thành công! Đang gửi lại POST...");
                                        _sle(2); 
                                        
                                        $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), $this->host, Inf::$uagent, d: true);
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
                                    $redirectRes = Net::X($loc, 'GET', null, Inf::$cookie, array_merge($headersCF, $this->baseHeaders), $this->host, Inf::$uagent);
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

                                if (preg_match('/youtube|limit|required|cap reached/i', $toastMsg)) {
                                    echo FGd['YLW'] . " [HỆ THỐNG] Web báo đã đạt giới hạn, chuyển sang làm YouTube..." . "\033[0m\n";
                                    $this->executeYouTubeTasks(5, 10, $headersCF);
                                    _sle(3);
                                    continue; 
                                }
                                
                                $this->totalClaims++;
                                $this->globalClaimCount++;
                                
                                Logger::X('ok', "-> Đã claim {$this->globalClaimCount}/{$this->maxClaimsPerCoin} (Chu kỳ) | {$this->totalClaims}/{$this->accountLimit} (Tổng)");

                                if ($this->totalClaims >= $this->accountLimit) {
                                    Logger::X('ok', "=== TÀI KHOẢN ĐÃ ĐẠT GIỚI HẠN TỔNG {$this->accountLimit} LẦN! DỪNG TOOL ===");
                                    @unlink(Inf::$cookie); 
                                    $this->showReferral();
                                    die(); 
                                }

                                if ($this->globalClaimCount >= $this->maxClaimsPerCoin) {
                                    echo "\n" . FGd['YLW'] . " [HỆ THỐNG] Đã đạt {$this->maxClaimsPerCoin} lần Faucet. Chuyển sang làm YouTube (5-10 task)..." . "\033[0m\n";
                                    
                                    $this->executeYouTubeTasks(5, 10, $headersCF);
                                    
                                    echo FGd['GRN'] . " [YOUTUBE] Đã xử lý xong task, quay lại Faucet..." . "\033[0m\n";
                                    
                                    // Reset chu kỳ Faucet
                                    $this->globalClaimCount = 0;
                                    $this->maxClaimsPerCoin = rand(20, 35); 
                                    $this->curr = ''; 
                                    _sle(3);
                                    goto login; 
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
            */
            // [END TẠM THỜI DISABLED FAUCET BLOCK]

            // =========================================================================
            // YOUTUBE ONLY MODE
            // - Xem TOÀN BỘ task YouTube hiện có
            // - Xong hết / không có task → sleep 45 phút → kiểm tra lại (lặp vô hạn)
            // - Chỉ đăng nhập lại khi session thực sự hỏng (count === -1)
            // =========================================================================
            echo "\n" . FGd['YLW'] . " [MODE] Đang chạy YOUTUBE-ONLY. Faucet đã tạm ẩn." . RSET . "\n";
            Logger::X('ok', "=== CHẾ ĐỘ YOUTUBE-ONLY: Xem toàn bộ task, xong đợi 45 phút rồi kiểm tra lại (lặp vô hạn) ===");

            while (true) {
                $count = $this->executeAllYouTubeTasks($headersCF);

                if ($count === -1) {
                    // [SESSION HỎNG] Lỗi tải trang / session hết hạn → đăng nhập lại
                    $this->youtubeSessionFailCount++;
                    Logger::X('err', "-> Lỗi tải trang YouTube hoặc session hết hạn. Đăng nhập lại... (Lần {$this->youtubeSessionFailCount}/3)");

                    if ($this->youtubeSessionFailCount >= 3) {
                        Logger::X('err', "=== TÀI KHOẢN BỊ LỖI SESSION YOUTUBE 3 LẦN LIÊN TIẾP! DỪNG TOOL ===");
                        @unlink(Inf::$cookie);
                        $this->showReferral();
                        die();
                    }

                    @unlink(Inf::$cookie);
                    _sle(5);
                    goto login;
                }

                // [OK] Lấy được thông tin thành công (kể cả khi 0 task) → reset bộ đếm lỗi
                $this->youtubeSessionFailCount = 0;

                if ($count === 0) {
                    Logger::X('warn', "-> Không có task YouTube khả dụng.");
                } else {
                    Logger::X('ok', "-> Đã xem xong toàn bộ {$count} task YouTube.");
                }

                // [MỚI] Sleep 45 phút rồi kiểm tra lại YouTube — KHÔNG đăng nhập lại, KHÔNG die
                $waitMin = 33;
                echo "\n" . FGd['YLW'] . " [SLEEP] Đợi {$waitMin} phút trước khi kiểm tra lại task YouTube..." . RSET . "\n";
                for ($i = $waitMin; $i > 0; $i--) {
                    echo "\r" . FGd['CYN'] . " [SLEEP] Còn {$i} phút..." . str_repeat(" ", 20) . RSET;
                    _sle(60);
                }
                echo "\r" . str_repeat(" ", 80) . "\r";
                echo FGd['GRN'] . " [SLEEP] Đã hết thời gian chờ. Kiểm tra lại task YouTube..." . RSET . "\n";
                _sle(1);

                // while (true) tự quay lại executeAllYouTubeTasks() với cookie cũ
            }
        }
    }

    // =========================================================================
    // YOUTUBE TASKS – Xem TOÀN BỘ task khả dụng
    // Return: -1 = lỗi (session/parse), 0 = không có task, >0 = số task đã xong
    // =========================================================================
    private function executeAllYouTubeTasks(array $headersCF = []): int {
        $headers = array_merge($headersCF, $this->baseHeaders);
        
        // [FIX] Gọi lấy cả HTTP Code và Body để kiểm tra Cloudflare
        $req = Net::X("{$this->host}/youtube", 'GET', null, Inf::$cookie, $headers, $this->host, Inf::$uagent, d: true);
        
        if ($req === 99) {
            Logger::X('warn', " [YOUTUBE] Proxy issue, chờ 30s...");
            _sle(30);
            return -1;
        }
        if (empty($req)) {
            echo FGd['RED'] . " [YOUTUBE] Không thể tải trang YouTube." . "\033[0m\n";
            return -1;
        }

        // [FIX] Tự động check và giải Cloudflare nếu có
        $html = $req['body'] ?? '';
        $cff = checkCF("{$this->host}/youtube", $this->api, $req, $headersCF);
        if (!empty($cff['html'])) {
            $headersCF = $cff['head'];
            $html = $cff['html'];
        } else {
            // Nếu HTML chứa dấu hiệu của CF -> Báo lỗi và bỏ qua (không giải được)
            if (stripos($html, 'Just a moment') !== false || stripos($html, 'Attention Required!') !== false) {
                echo FGd['RED'] . " [YOUTUBE] Bị chặn Cloudflare và không thể giải. Vui lòng đổi Proxy!" . "\033[0m\n";
                return -1;
            }
        }

        $apiKey = 'ak_76821a23e681a8c110a19418f960e60febb6de94'; 
        
        $hash = '';
        if (preg_match('/(?:data-user-hash|hash)["\']?\s*[:=]\s*["\']([a-f0-9]+)["\']/i', $html, $m)) $hash = $m[1];
        
        $userId = '';
        if (preg_match('/(?:data-user-id|userId)["\']?\s*[:=]\s*["\']?(\d+)["\']?/i', $html, $m)) $userId = $m[1];
        
        $userSig = '';
        if (preg_match('/(?:data-user-sig|userSig)["\']?\s*[:=]\s*["\']([a-f0-9]+)["\']/i', $html, $m)) $userSig = $m[1];
        
        if (preg_match('/(?:data-api-key|X-API-Key|apiKey)["\']?\s*[:=]\s*["\']?([a-zA-Z0-9_]+)["\']?/i', $html, $m)) $apiKey = $m[1];

        if (empty($hash) || empty($userId) || empty($userSig)) {
            echo FGd['RED'] . " [YOUTUBE] Không tìm thấy User Token (session có thể hết hạn)." . "\033[0m\n";
            file_put_contents(__DIR__ . '/debug_youtube.html', $html);
            return -1;
        }

        $fpSeed = md5($this->mail);
        $identifyPayload = [
            "hash" => $hash, 
            "ip" => null, 
            "userAgent" => $this->device['ua'],
            "fingerprint" => [
                "fp" => $fpSeed, 
                "hashFont" => md5($fpSeed . 'font'),
                "langs" => "vi-VN, vi, fr-FR, fr, en-US, en", 
                "timezone" => "Asia/Saigon", 
                "platform" => (strpos($this->device['ua'], 'iPhone') !== false ? 'iPhone' : 'Linux armv81'),
                "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)", 
                "screen" => "360x800", 
                "memory" => 4, 
                "cpuCores" => 8
            ]
        ];
        
        $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/identify', $identifyPayload, $apiKey, $headersCF);

        $availableUrl = "https://aviso.bz/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81";
        $res = $this->avisoGet($availableUrl, $apiKey, $headersCF);
        
        $taskIds = [];
        if (is_array($res)) {
            $categories = ['ads', 'like', 'sub'];
            foreach ($categories as $cat) {
                if (isset($res[$cat]) && is_array($res[$cat])) {
                    foreach ($res[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id' => $task['id'],
                                'type' => $task['type'] ?? $cat,
                                'duration' => isset($task['duration']) ? (int)$task['duration'] : 10
                            ];
                        }
                    }
                }
            }
        }

        if (empty($taskIds)) {
            echo FGd['YLW'] . " [YOUTUBE] Không có task nào khả dụng." . "\033[0m\n";
            return 0;
        }

        $total = count($taskIds);
        echo FGd['CYN'] . " [YOUTUBE] Tìm thấy {$total} task. Sẽ xem TOÀN BỘ..." . "\033[0m\n";

        $doneCount = 0;
        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $taskId = $taskData['id'];
            $taskType = $taskData['type'];
            $duration = $taskData['duration'] ?? 5;
            
            $startPayload = [
                "taskId" => (int)$taskId, 
                "hash" => $hash, 
                "type" => $taskType,
                "platform" => "Linux armv81",
                "userId" => (string)$userId, 
                "userSig" => $userSig
            ];
            $startRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/start', $startPayload, $apiKey, $headersCF);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$total} (ID: {$taskId}) - Lỗi Start (Bỏ qua)" . "\033[0m\n";
                continue; 
            }
            
            $attemptId = $startRes['attemptId'];
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status', ["attemptId" => $attemptId, "action" => "start"], $apiKey, $headersCF);

            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [YOUTUBE] Task {$num}/{$total} (ID: {$taskId}) - Đang chờ {$j}s...   " . "\033[0m";
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 80) . "\r";

            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status', ["attemptId" => $attemptId, "action" => "complete", "watchedTime" => $watchTime], $apiKey, $headersCF);
            $completeRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/complete', ["attemptId" => $attemptId], $apiKey, $headersCF);
            
            if (isset($completeRes['earned'])) {
                 echo FGd['GRN'] . " [YOUTUBE] Task {$num}/{$total} (ID: {$taskId}) - OK (+$" . $completeRes['earned'] . ")" . "\033[0m\n";
                 $doneCount++;
            } else {
                 echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$total} (ID: {$taskId}) - Lỗi Complete (Bỏ qua)" . "\033[0m\n";
            }
            _sle(1); 
        }
        
        return $doneCount;
    }

    private function avisoGet($url, $apiKey, $headersCF) {
        $headers = array_merge($headersCF, [
            'accept: */*', 'accept-language: en', 'origin: https://onlyfaucet.com', 'referer: https://onlyfaucet.com/',
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'x-api-key: ' . $apiKey
        ]);
        $res = Net::X($url, 'GET', null, Inf::$cookie, $headers, 'https://onlyfaucet.com/', Inf::$uagent);
        return json_decode($res, true) ?: ['error' => $res]; 
    }
    
    private function avisoPost($url, $payload, $apiKey, $headersCF) {
        $headers = array_merge($headersCF, [
            'accept: */*', 'accept-language: en', 'content-type: application/json', 'origin: https://onlyfaucet.com', 'referer: https://onlyfaucet.com/',
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'x-api-key: ' . $apiKey
        ]);
        $res = Net::X($url, 'POST', json_encode($payload), Inf::$cookie, $headers, 'https://onlyfaucet.com/', Inf::$uagent);
        return json_decode($res, true) ?: ['error' => $res]; 
    }

    // =========================================================================
    // TỰ ĐỘNG TỔ HỢP HÀNG TRĂM CẤU HÌNH THIẾT BỊ KHÁC NHAU
    // =========================================================================
    
    private function initDevice() {
        $deviceFile = __DIR__ . "/device_" . md5($this->mail) . ".json";
        
        if (file_exists($deviceFile)) {
            $this->device = json_decode(file_get_contents($deviceFile), true);
        } else {
            $this->device = $this->random_device();
            file_put_contents($deviceFile, json_encode($this->device));
        }
        
        $this->baseHeaders = $this->get_headers($this->device);
    }

    private function random_device() {
        $isAndroid = (rand(1, 100) <= 80);
        
        if (!$isAndroid) {
            $ios_versions = ['16_7', '17_1', '17_2', '17_3', '17_4'];
            $ios_ver = $ios_versions[array_rand($ios_versions)];
            $safari_ver = explode('_', $ios_ver)[0] . '.' . (explode('_', $ios_ver)[1] ?? '0');
            
            return [
                'ua' => "Mozilla/5.0 (iPhone; CPU iPhone OS {$ios_ver} like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/{$safari_ver} Mobile/15E148 Safari/604.1",
                'sec_ch_ua' => null, 
                'sec_ch_ua_mobile' => null,
                'sec_ch_ua_platform' => null
            ];
        }

        $android_versions = ['10', '11', '12', '13', '14'];
        $android_models = [
            'SM-S918B', 'SM-S911B', 'SM-A536B', 'SM-G991B',
            'Pixel 8 Pro', 'Pixel 8', 'Pixel 7', 'Pixel 6a',
            '2210132C', '2201117TG', 'M2012K11AG', 'M2101K7AG',
            'CPH2451', 'CPH2307', 'CPH2207',
            'V2207', 'V2109', 'V2045',
            'RMX3474', 'RMX3363', 'RMX3085',
            'OnePlus 11', 'LE2123', 'IN2013'
        ];
        $chrome_versions = ['114.0.0.0', '115.0.0.0', '116.0.0.0', '117.0.0.0', '118.0.0.0', '119.0.0.0', '120.0.0.0', '121.0.0.0'];

        $av = $android_versions[array_rand($android_versions)];
        $am = $android_models[array_rand($android_models)];
        $cv = $chrome_versions[array_rand($chrome_versions)];
        $cv_major = explode('.', $cv)[0];

        $ua = "Mozilla/5.0 (Linux; Android {$av}; {$am}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$cv} Mobile Safari/537.36";
        $sec_ch_ua = "\"Not_A Brand\";v=\"8\", \"Chromium\";v=\"{$cv_major}\", \"Google Chrome\";v=\"{$cv_major}\"";

        return [
            'ua' => $ua,
            'sec_ch_ua' => $sec_ch_ua,
            'sec_ch_ua_mobile' => '?1',
            'sec_ch_ua_platform' => '"Android"'
        ];
    }

    private function get_headers($device) {
        $headers = [
            'Accept-Language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
        ];
        
        if (!empty($device['sec_ch_ua'])) {
            $headers[] = 'Sec-CH-UA: ' . $device['sec_ch_ua'];
            $headers[] = 'Sec-CH-UA-Mobile: ' . $device['sec_ch_ua_mobile'];
            $headers[] = 'Sec-CH-UA-Platform: ' . $device['sec_ch_ua_platform'];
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
