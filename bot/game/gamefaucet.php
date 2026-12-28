<?php

return (new class {
    
    use Base;
    
    private $api;
    private $api_sl;                 // === MỚI: provider riêng cho shortlink (tertuyul) ===
    private $acc;
    private $banner;
    private array $ctx;
    private array $hcf;
    
    private string $host = 'https://gamefaucet.fun';
    private string $r = '/?r=10275';
    private string $ip = '';
    private string $domain;
    
    private string $mail, $pass;
    
    private bool $claim = true;
    private bool $SLDONE = false;
    private bool $ADDONE = false;
    private array $headersCF = [];
    
    // ===== THÊM MỚI: bộ đếm faucet & chọn coin =====
    private int $claimCount = 0;
    private int $maxClaims;
    private ?string $currentCoin = null;
    private array $drainedCoins = [];
    // ==============================================
    
    public function __construct() {
        
        // ===== MỚI: hardcoded API keys — vẫn thông qua Api::use() (api.php) =====
        $api_cf    = Api::use('xevil',    'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX');
        $api_other = Api::use('tertuyul', 'a99dd5e22beff844bb9e503e285245b6');
        
        // Shortlinks luôn giao cho tertuyul (có cờ 'shortlink' => true trong Api::TKN)
        $this->api_sl = $api_other;
        
        // Router Provider:
        //  - cft / interstitial (Cloudflare / Turnstile)  -> CHỈ xevil
        //  - hc / rc2 / rc3 / alc / base64 / atb          -> tertuyul
        //  - fallback mọi loại khác                      -> tertuyul
        $this->api = new class($api_cf, $api_other) extends Provider {
            public function __construct(
                private Provider $cf,
                private Provider $other
            ) {
                parent::__construct('router');
            }
            
            // Bắt buộc phải implement 2 abstract method của Provider (protected)
            protected function get_api($method, array $params) {
                throw new Exception("Direct get_api on router is not supported");
            }
            
            protected function res_api($jobId) {
                throw new Exception("Direct res_api on router is not supported");
            }
            
            // Captcha dạng token (cft, hc, rc2, rc3, alc...)
            public function token($siteKey, $siteUrl, $type, array $extraParams = []) {
                $t = strtolower((string)$type);
                if (in_array($t, ['cft', 'turnstile', 'cf', 'cloudflare'], true)) {
                    return $this->cf->token($siteKey, $siteUrl, $type, $extraParams);
                }
                return $this->other->token($siteKey, $siteUrl, $type, $extraParams);
            }
            
            // Captcha dạng access / interstitial (Cloudflare challenge...)
            public function access($siteUrl, $type, array $extraParams = []) {
                $t = strtolower((string)$type);
                if (in_array($t, ['interstitial', 'cft', 'cf', 'cloudflare'], true)) {
                    return $this->cf->access($siteUrl, $type, $extraParams);
                }
                return $this->other->access($siteUrl, $type, $extraParams);
            }
            
            // Captcha dạng ảnh (OCR, upside, icon...) -> tertuyul
            public function base64($img, $type = 'ocr', array $extra = []) {
                return $this->other->base64($img, $type, $extra);
            }
            
            // Anti-bot -> tertuyul
            public function atb(array $data) {
                return $this->other->atb($data);
            }
        };
        // =====================================================================
        
        $this->domain = parse_url($this->host, PHP_URL_HOST);
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        putenv("PROXY=" . $this->acc['PROXY']);
        
        Proxy::load();
        Check::Geo();
        
        $this->mail = $this->acc['login'];
        
        Inf::setup(
            $this->acc['ua'],
            Config::cookie($this->mail),
            $this->ip,
            false, 
            $this->mail
        );
        
        $b = $this->banner = Banner::getInstance();
        $b->show();
        $b->task1('ok', $this->mail);
        $b->task2('ok', "site: " . $this->host);
        
        // ===== THÊM MỚI: random số lượt faucet 370-432 =====
        $this->maxClaims = rand(370, 432);
        // ==================================================
    }
    
    public function exec() {
        
        $habis = [];
        $curr = '';
        $skipped = [];
        
        // ===== THÊM MỚI: log giới hạn phiên =====
        logx('Info', "faucet limit this session: {$this->maxClaims}");
        // ========================================
        
        login:
            Proxy::load();
            Check::Geo();
        
        while (true) {
            $dash = null;
            $ret = 0;
            
            do {
                $ret++;
                $l = Inf::check("{$this->host}/dashboard", $this->headersCF, '/auth/login', true);
                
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
                $_0 = $this->checkCF($this->headersCF, $this->host, $_0);
                
                if (!empty($_0) && $_0 !== 99) {
                    $f = Scraper::payload($_0)[0] ?? null;
                    
                    if (!empty($f)) {
                        $pa = $f['payload'];
                        $cre = ['uf' => md5($this->mail), 'ls' => LANGUAGE(), 'utt' => TIMEZONE(), 'email' => $this->mail];
                        $cap = Solve::exec($_0, $this->host, $this->api, $pa);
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
            
            $_fa = Scraper::_xP($dash, "//div[contains(normalize-space(), 'Faucets')]/following-sibling::div[@class='sub-menu-two']/a/@href");
            
            // ===== THÊM MỚI: chọn coin ngẫu nhiên nếu chưa có =====
            if ($this->currentCoin === null) {
                $available = [];
                foreach ($_fa as $fa) {
                    $_c = basename(parse_url($fa)['path']);
                    if (!in_array($_c, $this->drainedCoins)) {
                        $available[] = $_c;
                    }
                }
                if (empty($available)) {
                    if (empty($_fa)) {
                        $this->logger('err', '', 'no faucet links found on dashboard', 1);
                    }
                    $this->logger('ok', '', 'all coins drained, stopping', 1);
                }
                $this->currentCoin = $available[array_rand($available)];
                logx('Info', "selected coin: {$this->currentCoin}");
                _sle(2);
            }
            // ========================================================
            
            if ($this->claim) {
                
                foreach ($_fa as $fa) {
                    
                    $_c = basename(parse_url($fa)['path']);
                    if (!empty($curr) && !str_contains($_c, $curr)) continue;
                    
                    // ===== THÊM MỚI: chỉ xử lý coin đang chọn =====
                    if ($this->currentCoin !== null && $_c !== $this->currentCoin) continue;
                    // ================================================
                    
                    if (isset($habis[$fa])) {
                        $curr = '';
                        continue;
                    }
                    
                    print(FGd['CYN']." ".ITAL.'processing  ');
                    Logger::X('err', $_c);
                    
                    $ret99 = 0;
                    while (true) {
                        $ret99++;
                        $fau = Net::C($fa, 'GET', null, Inf::$cookie, $this->headersCF, $this->host, Inf::$uagent, d: true);
                        
                        if ($fau === 99) {
                            if ($ret99 >= 5) goto login;
                            continue;
                        }
                        $ret99 = 0;
                        
                        $fau = $this->checkCF($this->headersCF, $fa, $fau);
                        
                        $po = null;
                        if (!empty($fau) && $fau !== 99) {
                            $setF = microtime(1);
                            $f = Scraper::payload($fau)[0] ?? null;
                            
                            if (!empty($f)) {
                                $pa = $f['payload'];
                                $cre = ['uf' => md5($this->mail), 'ls' => LANGUAGE(), 'utt' => TIMEZONE(), 'wallet' => $this->mail];
                                
                                $cap = Solve::exec($fau, $this->host, $this->api, $pa);
                                if (isset($cap['trouble'])) continue;
                                $po = array_merge($pa, $cap, $cre);
                                
                            } else {
                                if (stripos($fau, 'complete atleast 1')) {
                                    if ($this->SLDONE) die;
                                    $curr = $_c;
                                    break 2;
                                }
                            }
                        }
                        
                        if (!empty($po)) {
                            
                            // ===== THÊM MỚI: kiểm tra giới hạn faucet trước khi claim =====
                            if ($this->claimCount >= $this->maxClaims) {
                                $this->logger('ok', '', "faucet limit reached ({$this->maxClaims}), stopping script", 1);
                            }
                            $this->claimCount++;
                            logx('Info', "faucet #{$this->claimCount}/{$this->maxClaims} [{$_c}]");
                            // ==========================================================
                            
                            if (isset($po['bh_dwell'])) {
                                $endF = microtime(1);
                                $dwell = (int)(($endF - $setF) * 1000);
                                $dwell += rand(-500, 500);
                                $po['bh_dwell'] = $dwell;
                                $po['bh_interacted'] = 1;
                                $po['bh_gesture'] = 1;
                            }
                            
                            $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, $this->headersCF, $this->host, Inf::$uagent);
                            
                            if (empty($cla) || ($cla === 99)) continue;
                            
                            $mf = Scraper::_jP($cla, "/Swal\.fire\(\s*\{.*?title:\s*'([^']+)'.*?text:\s*'([^']+)'.*?icon:\s*'([^']+)'/s") ?? [];
                            
                            if (!empty($mf[2][0])) {
                                
                                $stt = $mf[1][0];
                                $msg = $mf[2][0];
                                $this->logger($stt, 'fct', $msg);
                                
                                if (preg_match('/sufficient|could not be processed/i', $msg)) {
                                    // ===== THÊM MỚI: coin rỗng -> đánh dấu & đổi coin khác =====
                                    $drainedCoin = $this->currentCoin;
                                    $this->drainedCoins[] = $drainedCoin;
                                    logx('Info', "coin {$drainedCoin} is empty, switching to another random coin...");
                                    $this->currentCoin = null;
                                    $curr = '';
                                    $habis[$fa] = true;
                                    break 2;
                                    // ==========================================================
                                }
                                
                                if (preg_match('/blacklist|flagged|banned|nti fraud/i', $msg)) die;
                                
                                if (stripos($msg, 'Shortlink')) {
                                    if ($this->SLDONE) die;
                                    $curr = $_c;
                                    break 2;
                                }
                                
                            }
                            
                            $lf = Scraper::_xP($cla, "//div[contains(@class, 'alert-danger')]")[0] ?? null;
                            if (!empty($lf)) {
                                if (str_contains($lf, 'too many wrong captcha')) break;
                                $this->logger('err', 'fct', $lf);
                            }
                            
                        }
                        styler("waiting for next claim", fn() => _sle(10));
                        
                    }
                    
                }
            }
            
            if (count($habis) === count($_fa)) $this->logger('ok', '', 'beres', 1);
            
            $_sl = Scraper::_xP($dash, "//div[contains(normalize-space(), 'Shortlinks')]/following-sibling::div[@class='sub-menu-two']/a/@href");
            foreach ($_sl as $sl) {
                
                // ===== THÊM MỚI: không có coin đang chọn thì bỏ qua shortlink =====
                if ($this->currentCoin === null) break;
                // =================================================================
                
                $_c = basename($sl);
                if (!empty($curr) && !str_contains($_c, $curr)) continue;
                
                // ===== THÊM MỚI: chỉ xử lý shortlink của coin đang chọn =====
                if ($_c !== $this->currentCoin) continue;
                // ============================================================
                
                $up = ['earnow','shortano', 'shortino', 'fc-lc', 'coinclix'];
                $ret99 = 0;
                
                do {
                    $ret99++;
                    $sho = null;
                    $sho = Net::X($sl, 'GET', null, Inf::$cookie, $this->headersCF, '', Inf::$uagent);
                    if ($sho === 99) {
                        if ($ret99 >= 5) goto login;
                        continue;
                    }
                    $ret99 = 0;
                    
                    $short = Shortlinks::extract($sho);
                    if (empty($short)) continue 3;
                    
                    $success_in_page = false;
                    $found_one = false;
                    
                    foreach ($short as $links => [$idd, $lmt]) {
                        if (!Shortlinks::limit($lmt) || isset($skipped[$idd])) continue;
                        
                        $found_one = true;
                        $ud = str_replace("/$_c", "/go/$idd/$_c", $sl);
                        $loc = $this->parseShortL($ud, $sl);
                        
                        if (!$loc) {
                            $skipped[$idd] = true; 
                            continue;
                        }
                        
                        $loc_u = parse_url($loc)['host'];
                        $is_bl = false;
                        foreach ($up as $blacklisted) {
                            if (str_contains($loc_u, $blacklisted)) {
                                logx('warn', "Domain $blacklisted Skipping..");
                                $skipped[$idd] = true;
                                $is_bl = true;
                                break; 
                            }
                        }
                        if ($is_bl) continue;
                        
                        $start = microtime(true);
                        
                        // ===== SỬA: shortlink dùng api_sl (tertuyul), KHÔNG phải $this->api =====
                        $bakk = Shortlinks::exec($this->api_sl, $loc);
                        // =====================================================================
                        
                        $wait = 130 - (int)(microtime(true) - $start);
                        
                        if (!$bakk) {
                            $skipped[$idd] = true; 
                            continue;
                        }
                        
                        if ($wait > 0) styler("waiting {$wait}.s for SL", fn() => _sle((int)ceil($wait)));
                        
                        $retVer = 0;
                        while ($retVer <= 3) {
                            $retVer++;
                            $ver = Net::C($bakk, 'GET', null, Inf::$cookie, $this->headersCF, $loc, Inf::$uagent);
                            
                            if (!empty($ver) && $ver !== 99) {
                                
                                $msh = Scraper::_jP($ver, "/Swal\.fire\(\s*\{.*?title:\s*'([^']+)'.*?text:\s*'([^']+)'.*?icon:\s*'([^']+)'/s") ?? [];
                                if (!empty($msh[2][0])) {
                                    
                                    $stt = $msh[1][0];
                                    $msg = $msh[2][0];
                                    $this->logger($stt, 'sho', $msg);
                                    
                                    if (preg_match('/sufficient|could not be processed/i', $msg)) {
                                        $sidx = array_search($sl, $_sl);
                                        
                                        if ($sidx !== false && isset($_sl[$sidx + 1])) $curr = basename($_sl[$sidx + 1]);
                                            
                                        else $curr = '';
                                        
                                    }
                                    
                                    break 3;
                                }
                                
                                if (stripos($ver, 'has been sent to your')) $success_in_page = true;
                                
                                break 2;
                            }
                            
                        }
                        
                    }
                    if (!$found_one) {
                        $this->logger('err', 'sho', 'SL habis atau sisa blacklist');
                        $this->SLDONE = true;
                        break; 
                    }
                    
                } while (!$success_in_page);
                
                if ($success_in_page || $curr === "") break; 
                
            }
            
            
        }
        
        
    }
    
    private function parseShortL($ud, $sl) {
        
        $getLok = 0;
        while ($getLok <= 3) {
            $getLok++;
            $lok = Net::X($ud, 'GET', null, Inf::$cookie, $this->headersCF, $sl, Inf::$uagent);
            if (!empty($lok) && $lok !== 99) {
                $f = Scraper::payload($lok)[0] ?? [];
                if (!empty($f)) {
                    $pa = $f['payload'];
                    #$cap = $this->_cp($lok);
                    // parseShortL dùng $this->api (router): captcha ở trang shortlink có thể là
                    // cloudflare (xevil) hoặc hcaptcha/recaptcha (tertuyul) → router tự chọn
                    $cap = Solve::exec($lok, $this->host, $this->api, $pa);
                    if (isset($cap['trouble'])) continue;
                    $po = array_merge($pa, $cap);
                }
            }
            
            if (!empty($po)) {
                $get = Net::C($f['url'], 'POST', $po, Inf::$cookie, $this->headersCF, $sl, Inf::$uagent, foll: false);
                return Scraper::_pP($get, 'location.href')[0] ?? null;
                
            }
            
        }
        
        return null;
        
    }
    
})->exec();