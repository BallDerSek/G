<?php

final class Api {
    public const PX_AUTH = '';
    public const PX_TYPE = '';
    public const PROXY = self::PX_TYPE . '://' . self::PX_AUTH;

    public const KEY = [
        'tertuyul' => ['ep' => 'http://tertuyul.my.id', 'cls' => tertuyul::class],
        'solverify' => ['ep' => 'https://solverify.net', 'cls' => solverify::class],
        'xevil' => ['ep' => 'Xevil_check_bot.t.me',  'cls' => xevil::class],
        'skibidixxx' => ['ep' => 'https://waryono.my.id', 'cls' => skibidixxx::class],
        'capsolver' => ['ep' => 'https://capsolver.com', 'cls' => capsolver::class],
        'multibot' => ['ep' => 'http://multibot.in', 'cls' => multibot::class],
        'gmxch' => ['ep' => 'gamamoch', 'cls' => gmxch::class],
        'glitch' => ['ep' => 'https://buxads.com/api-token', 'cls' => glitch::class], 
    ];

    public static function use($API, $KEY): Provider {
        $a = trim($API);
        $k   = strtolower($a);
        $cfg = self::KEY[$a] ?? self::KEY[$k] ?? null;
        
        if (!$cfg) {
            foreach (self::KEY as $r) {
                if (($r['ep'] ?? null) === $a) { $cfg = $r; break; }
            }
        }
        if (!$cfg) {
            throw new Exception("invalid $API");
        }
        $cls = $cfg['cls'];
        return new $cls($KEY);
    }

    public const TKN = [

        solverify::class => [
            'cft' => [
                'k'=>'websiteKey','url'=>'websiteURL','api'=>'turnstile'
                ],
        ],

        gmxch::class => [
            #'shortlink' => true,
            'cft' => [
                'k'=>'websiteKey','url'=>'websiteUrl','api'=>'CloudflareTask', 'defaults' => ['type' => 'turnstile']
                ],
            
            /*
            'rc2' => [
                'k'=>'websiteKey','url'=>'websiteUrl','api'=>'gRecaptchaTask', 'defaults' => ['type' => 'v2']
                ],
            */

            'pcc' => [
                'k'=>'websiteSrc','url'=>'domain','api'=>'VisualCaptchaTask', 'defaults' => ['type' => 'coinclix']
                ],
            'icc' => [
                'k'=>'websiteSrc','url'=>'domain','api'=>'VisualCaptchaTask', 'defaults' => ['type' => 'coinclix']
                ],
        ],

        tertuyul::class => [
            'shortlink' => true,
            '_proxy_format' => 'split',
            'cft' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'turnstile'
                ],
            'hc'  => [
                'k' => 'sitekey','url' =>'pageurl','api' => 'hcaptcha'
                ],
            'rc2' => [
                'k' => 'googlekey','url' => 'pageurl','api' => 'userrecaptcha'
                ],
            'rc3' => [
                'k' => 'googlekey','url' => 'pageurl','api' => 'userrecaptcha','need' => ['action'],
                'defaults' => ['version' => 'v3']
                ],
            'alc' => [
                'k' => 'sitekey', 'url' => 'pageurl', 'api' => 'adslab',
                'map' => ['sid' => 'subid']
                ],
        ],

        xevil::class => [
            '_proxy_format' => 'split',
            'cft' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'turnstile'
                ],
            'hc'  => [
                'k' => 'sitekey','url' =>'pageurl','api' => 'hcaptcha'
                ],
            'rc2' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'userrecaptcha'
                ],
            'alc' => [
                'k' => 'sitekey', 'url' => 'pageurl', 'api' => 'adslab',
    'map' => ['sid' => 'subid']
],    
            'rc3' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'userrecaptcha','need' => ['action'], 
                'defaults' => ['version' => 'v3']
                ],
        ],

        multibot::class => [
            '_proxy_format' => 'uri',
            'cft' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'turnstile', 'map' => ['cdata' => 'data']
                ],
            'hc'  => [
                'k' => 'sitekey','url' =>'pageurl','api' => 'hcaptcha',
                'map' => [
                    'invisible' => 'isInvisible'
                ]
                ],
            'rc2' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'userrecaptcha',
                'defaults' => ['version' => 'v2'],
                'map' => [
                    'invisible' => 'isInvisible'
                ]
                ],
            'rc3' => [
                'k' => 'sitekey','url' => 'pageurl','api' => 'userrecaptcha','need' => ['action'], 
                'defaults' => ['version' => 'v3']
                ],
        ],

        skibidixxx::class => [
            #'shortlink' => true,
            'cft' => [
                'k' => 'sitekey', 'url' => 'domain', 'api' => 'turnstile'
                ],
            'hc' => [
                'k' => 'sitekey', 'url' => 'domain', 'api' => 'hcaptcha'
                ],
            'rc2' => [
                'k' => 'sitekey', 'url' => 'domain', 'api' => 'userrecaptcha',
                'defaults' => ['version' => '2']
                ],
            'rc3' => [
                'k' => 'sitekey', 'url' => 'domain', 'api' => 'userrecaptcha',
                'defaults' => ['version' => '3']
                ],
            'alc' => [
                'k' => 'sitekey', 'url' => 'domain', 'api' => 'adslab',
                'map' => ['sid' => 'subid']
                ],
        ],

        glitch::class => [
            'shortlink' => true,
            'cft' => [
                'k' => 'siteKey', 'url' => 'domain', 'api' => 'turnstile'
                ],
            'hc' => [
                'k' => 'siteKey', 'url' => 'domain', 'api' => 'hcaptcha'
                ],
            'rc2' => [
                'k' => 'siteKey', 'url' => 'domain', 'api' => 'recaptchav2'
                ],
            'rc3' => [
                'k' => 'siteKey', 'url' => 'domain', 'api' => 'recaptchav3'
                ],
        ],

        capsolver::class => [
            'cft' => [
                'k'=>'websiteKey','url'=>'websiteURL','api'=>'turnstile'
                ],
            'rc2' => [
                'k'=>'websiteKey','url'=>'websiteURL','api'=>'recaptchav2',
                ],
            'rc3' => [
                'k'=>'websiteKey','url'=>'websiteURL','api'=>'recaptcha3', 'need'=>['action'], 
                ],
        ],
    ];
    
    public static function cfgTkn($c, $t, $siteKey, $siteUrl, array $extra = []): array {
        
        $cfg = self::TKN[$c][$t] ?? null;
        
        if (!is_array($cfg) || empty($cfg['api']) || empty($cfg['k']) || empty($cfg['url'])) {
            throw new Exception("invalid method, change providers");
        }
        foreach (($cfg['need'] ?? []) as $k) {
            if (!array_key_exists($k, $extra)) {
                throw new Exception("missing arg: $k");
            }
        }
        
        $params = array_merge([
            $cfg['k']   => $siteKey,
            $cfg['url'] => $siteUrl
        ], ($cfg['defaults'] ?? []), $extra);
        
        $providerCfg = self::TKN[$c];
        $fmt = $providerCfg['_proxy_format'] ?? null;
        if (isset($params['proxy']) && ($params['proxy'] === 'empty' || $params['proxy'] === '')) {
            unset($params['proxy'], $params['proxytype']);
        }
        
        $px = $params['proxy'] ?? ($fmt && !isset($params['proxy']) ? self::PROXY : null);
        if ($px && $fmt) {
            $u = parse_url($px);
            if ($u && !empty($u['host']) && !empty($u['port'])) {
                $scheme = strtolower($u['scheme'] ?? self::PX_TYPE ?? 'http');
                $auth = !empty($u['user']) ? "{$u['user']}:".($u['pass'] ?? '')."@{$u['host']}:{$u['port']}" : "{$u['host']}:{$u['port']}";
                if ($fmt === 'uri') {
                    unset($params['proxytype']);
                    $params['proxy'] = "{$scheme}://{$auth}";
                }
                if ($fmt === 'split') {
                    $params['proxy'] = $auth;
                    $params['proxytype'] = $scheme;
                }
            }
        }
        
        if (!empty($cfg['map'])) {
            foreach ($cfg['map'] as $from => $to) {
                if (array_key_exists($from, $params)) {
                    $params[$to] = $params[$from];
                    unset($params[$from]);
                }
            }
        }
        return [$cfg['api'], $params];
    }

    public const B64 = [

    tertuyul::class => [
        'bitcotask' => true,
        'antibot' => true,

        'ocr' => ['api' => 'universal', 'img' => 'body'],
        'rs_upside' => [
            'api' => 'upside',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'upside' => [
            'api' => 'upside',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'vie_upside' => [
            'api' => 'upside',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'fa_icon' => [
            'api' => 'hunter',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'icon_up' => [
            'api' => 'iconflip',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'rs_icon' => [
            'api' => 'rscaptcha',
            'img' => 'body',
            'defaults' => [
                'request' => 'iconcaptcha',
            ],
        ],
        'iconorder' => [
            'api' => 'iconorder', 
            'img' => 'body',
            'defaults' => [
                'request' => 'iconorder',
            ],
        ],
        'gridvision' => [
            'api' => 'gridvision',
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ],
        ],
// --- CẬP NHẬT CHUYỂN SANG NECAPTCHAV2 ---
'onlyfaucet_click' => [
    'api' => 'necaptchav2', // Đã đổi thành necaptchav2
    'img' => 'main',
    'defaults' => ['json' => 1],
],
// === LIME FAUCET ROTATION CAPTCHA (TERTUYUL) ===
// Theo gợi ý admin tertuyul:
// POST http://api.tertuyul.my.id/in.php
// key=<API_KEY>
// method=roundcaptcha
// main=<base64 ảnh nền>
// task=<base64 ảnh mảnh ghép>
// json=1// Trong Api.php -> B64[tertuyul::class]
'ttround' => [
    'api'      => 'roundcaptcha',   // method gửi lên server
    'img'      => 'main',           // ảnh nền (base64)
    'need'     => ['task'],         // bắt buộc truyền ảnh mảnh ghép
    'defaults' => ['json' => '1'],  // trả về JSON
],
      'picmatch' => [
    'api'      => 'picmatch',
    'img'      => 'main',
    'need'     => ['1', '2', '3'], // không phải 1..6
    'defaults' => ['json' => '1'],
],
    ], // <-- ĐÓNG NGOẶC CỦA tertuyul::class (Lưu ý chỉ 1 dấu ], ở đây thôi)
    
    glitch::class => [
        'antibot' => true,
        'ocr' => ['api' => 'textcaptcha', 'img' => 'image_base64'],
        'rs_upside' => ['api' => 'rsv2', 'img' => 'image_base64'],
        'rs_icon' => ['api' => 'rsv2', 'img' => 'image_base64'],
    ],

    xevil::class => [
        'antibot' => true,
        'ocr' => ['api' => 'base64', 'img' => 'body'],
        'upside' => ['api' => 'viefaucet', 'img' => 'body'],
        'rs_upside'  => ['api' => 'viefaucet', 'img' => 'body'],
        'vie_upside' => ['api' => 'viefaucet', 'img' => 'body'],
        'icon_up' => ['api' => 'iconupfinder', 'img' => 'body'],
        'rs_icon' => ['api' => 'rscaptcha', 'img' => 'body'],
        'onlyfans' => [
            'api' => 'necaptcha',
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ],
        ],
        'kaptcha_wog' => [
            'api' => 'surfebe',
            'img' => 'body',
        ],
        'bfcj_click' => [
            'api' => 'surfebe',
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ]
        ],
        'teaserfast' => [
            'api' => 'teaserfast',
            'img' => 'main_photo',
            'defaults' => [
                'task' => '',
            ],
            'map' => [
                'ins' => 'task'
            ],
        ],
        'crypto_click' => [
            'api' => 'viefaucet', 
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ]
        ],
        'surfebe' => [
            'api' => 'surfebe',
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ]
        ],
// === ROTATE CAPTCHA (TTROUND) ===
// POST: method=ttround, mainimg=<b64_nền>, task=<b64_mảnh_ghép>
'ttround' => [
    'api'  => 'ttround',           // method gửi lên server
    'img'  => 'mainimg',           // ảnh nền (nhận từ $b64)
    'need' => ['task'],            // bắt buộc phải truyền $extra['task'] = ảnh mảnh ghép
],
'rotate' => [
    'api'  => 'rotate',
    'img'  => 'mainimg',
    'need' => ['task'],
],
        'bitcotask' => [
        'api' => 'bicotasks',
        'img' => 'main',
        'need' => ['1'], 
    ],
    
    // Dành cho method: geetest (như đoạn code PHP thứ hai của bạn)
    'geetest_bitco' => [
        'api' => 'geetest',
        'img' => 'body',
    ],
    
    // --- KẾT THÚC THÊM CẤU HÌNH ---

        'onlyfaucet_click' => [
            'api' => 'necaptcha',
            'img' => 'body',
            'map' => [
                'ins' => 'textinstructions'
            ],
        ],
    ],
        
    multibot::class => [
        'antibot' => true,
        'ocr' => ['api' => 'universal', 'img' => 'body'],
        'least' => ['api' => 'iconfinder', 'img' => 'body'],
        'rs_upside'  => ['api' => 'upside', 'img' => 'body'],
        'upside' => ['api' => 'upside', 'img' => 'body'],
        'vie_upside' => ['api' => 'upside', 'img' => 'body'],
        'icon_up' => ['api' => 'rscaptcha', 'img' => 'body'],
        'rs_icon' => ['api' => 'rscaptcha', 'img' => 'body'],
    ],

    skibidixxx::class => [
        'antibot' => true,
        'fa_icon' => ['api' => 'bitcocaptcha', 'img' => 'base64_str'],
        'rs_upside'  => ['api' => 'upsidedown_2', 'img' => 'image'],
        'rs_icon' => ['api' => 'rsicon', 'img' => 'image'],
        'ocr' => ['api' => 'image-to-text','img' => 'image'],
        'least' => ['api' => 'least-icons',  'img' => 'base64_str'],
        'upside' => ['api' => 'upsidedown_3', 'img' => 'base64_str'],
        'vie_upside' => ['api' => 'upsidedown_3', 'img' => 'image'],
    ],

    capsolver::class => [
        'ocr' => [
            'api' => 'ImageToTextTask',
            'img' => 'body',
        ],
    ],

    gmxch::class => [
        'bitcotask' => true,
        'antibot' => true,
        'zercaptcha' => true,
        
        'fa_icon' => [
            'api' => 'VisualCaptchaTask',
            'img' => 'websiteImg',
            'defaults' => [
                'type' => 'fontawesome',
            ],
            'map' => [
                'opt' => 'optionsList',
            ],
        ],
        'upside' => [
            'api' => 'VisualCaptchaTask',
            'img' => 'websiteImg',
            'defaults' => [
                'type' => 'upside',
            ],
        ],
        'vie_upside' => [
            'api' => 'VisualCaptchaTask',
            'img' => 'websiteImg',
            'defaults' => [
                'type' => 'upside',
            ],
        ],
        'rs_icon' => [
            'api' => 'VisualCaptchaTask',
            'img' => 'websiteImg',
            'defaults' => [
                'type' => 'rscaptcha',
            ],
            'map' => [
                'html' => 'websiteSrc',
                'ua' => 'user_agent',
            ],
        ],
        'rs_upside' => [
            'api' => 'VisualCaptchaTask',
            'img' => 'websiteImg',
            'defaults' => [
                'type' => 'rscaptcha',
            ],
            'map' => [
                'html' => 'websiteSrc',
                'ua' => 'user_agent',
            ],
        ],
    ],

    solverify::class => [
        'ocr' => [
            'api' => 'ocr',
            'img' => 'body',
        ],
    ],

]; // <-- ĐÓNG NGOẶC CỦA public const B64
    
    public static function cfgB64($c, $t, $b64, array $extra = []): array {
    
        $cfg = self::B64[$c][$t] ?? null;
    
        if (!$cfg && in_array($t, ['math', '4num'])) {
            $cfg = self::B64[$c]['ocr'] ?? null;
        }
    
        if (!is_array($cfg) || empty($cfg['api']) || empty($cfg['img'])) {
            throw new Exception("invalid method, change providers");
        }
    
        foreach (($cfg['need'] ?? []) as $k) {
            if (!array_key_exists($k, $extra)) {
                throw new Exception("missing arg: $k");
            }
        }
    
        $params = array_merge([$cfg['img'] => $b64], $cfg['defaults'] ?? []);
foreach ($extra as $k => $v) {
    $params[$k] = $v;
}
    
        if (!empty($cfg['map'])) {
            foreach ($cfg['map'] as $from => $to) {
                if (array_key_exists($from, $params)) {
                    $params[$to] = $params[$from];
                    unset($params[$from]);
                }
            }
        }
    
        return [$cfg['api'], $params];
    }

    public const ACC = [
        
        solverify::class => [
            'interstitial' => [
                'api' => 'interstitial','url' => 'websiteURL', 'need' => ['proxy'], 
                
            ],
        ],
        
        gmxch::class => [
            '_proxy_format' => 'uri',
            'interstitial' => [
                'api' => 'CloudflareTask','url' => 'websiteUrl', 'defaults' => ['type' => 'interstitial'], 'map' => ['body' => 'websiteSrc', ]
            ],
        ],
        
        tertuyul::class => [
            '_proxy_format' => 'split',
            'interstitial' => [
                'api' => 'cloudflare','url' => 'pageurl', 'need' => ['proxy'], 
            ],
        ],
        
        skibidixxx::class => [
            '_proxy_format' => 'uri',
            'interstitial' => [
                'api' => 'cf-uam','url' => 'domain', 'need' => ['proxy'], 
            ],
        ],
        
        glitch::class => [
            '_proxy_format' => 'object',
            'interstitial' => [
                'api' => 'iuam','url' => 'domain', 'need' => ['proxy'], 
            ],
        ],
        
        capsolver::class => [
            'interstitial' => [
                'api' => 'AntiCloudflareTask','url' => 'domain', 'need' => ['proxy'], 
            ],
        ],

        xevil::class => [
            '_proxy_format' => 'split',
            'interstitial' => [
                'api' => 'turnstile','url' => 'pageurl',
                'defaults' => ['sitekey' => 'jschallenge']
            ],
        ],
        
        multibot::class => [
            '_proxy_format' => 'split',
            'interstitial' => [
                'api' => 'turnstile','url' => 'pageurl',
                'defaults' => ['cf_clearance' => 1],
                'need' => ['body'] 
            ],
        ],
        
    ];
    
    public static function cfgAcc($c, $t, $siteUrl, array $extra = []): array {
        
        $cfg = self::ACC[$c][$t] ?? null;
        if (!$cfg) throw new Exception("invalid method, change providers");

        $params = array_merge([$cfg['url'] => $siteUrl], ($cfg['defaults'] ?? []), $extra);

        $fmt = self::ACC[$c]['_proxy_format'] ?? null;

        if (isset($params['proxy'])) {
            if ($params['proxy'] === 'empty' || $params['proxy'] === '') {
                unset($params['proxy'], $params['proxytype']);
            } elseif ($fmt) {
                $px = $params['proxy'];
                $u = parse_url($px);
                
                if ($u && !empty($u['host'])) {
                    $host = $u['host'];
                    $port = $u['port'] ?? 80;
                    $user = $u['user'] ?? '';
                    $pass = $u['pass'] ?? '';
                    $scheme = strtolower($u['scheme'] ?? self::PX_TYPE ?? 'http');

                    if ($fmt === 'uri') {
                        unset($params['proxytype']);
                        $auth = $user ? "{$user}:{$pass}@" : "";
                        $params['proxy'] = "{$scheme}://{$auth}{$host}:{$port}";
                    } elseif ($fmt === 'split') {
                        if (strpos(strtolower($c), 'xevil') !== false) {
                            $params['proxytype'] = $scheme;
                            $params['proxy'] = $user ? "{$host}:{$port}:{$user}:{$pass}" : "{$host}:{$port}";
                        } else {
                            unset($params['proxytype']); 
                            $auth = $user ? "{$user}:{$pass}@" : "";
                            $params['proxy'] = "{$auth}{$host}:{$port}";
                        }
                    } elseif ($fmt === 'object') {
                        $params['proxy'] = [
                            'hostname' => $host,
                            'port' => (int)$port,
                            'scheme'   => $scheme,
                            'username' => $user,
                            'password' => $pass
                        ];
                        unset($params['proxytype']);
                    }
                }
            }
        }

        if (!empty($cfg['map'])) {
            foreach ($cfg['map'] as $from => $to) {
                if (array_key_exists($from, $params)) {
                    $params[$to] = $params[$from];
                    unset($params[$from]);
                }
            }
        }
        
        #print_r($params);
        return [$cfg['api'], $params];
        
    }
    
    public const ERR = [

        'fail' => [ 
            'ERROR_CAPTCHA_UNSOLVABLE',
            "ERROR_CAPTCHA_SOLVE_FAILED",
            'ERROR_TASK_FAILED',
            'ERROR_CAPTCHA_TIMEOUT',
            'ERROR_TIMEOUT',
            'ERROR_TASK_TIMEOUT',
            'WRONG_RESULT',
            'TOTALLY_FAILED',
            'ERROR_NO_NODES_AVAILABLE',
            'ERROR_NO_SLOT_CONNECTION',
            'ERROR_NO_SLOT_AVAILABLE',
            'ERROR_INVALID_RESPONSE1',
            'ERROR_SOLVER_RESPONSE',
            'TASK_NOT_FOUND',
            'ERR_EMPTY_RESPONSE',
            'failed to respond',
            'INVALID_PARAMETERS',
            'SERVICE_BUSY',
            'NO_QUEUE_AVAILABLE',
            ],

        'ret' => [ 
            'ERROR_UNKNOWN_STATUS',
            'ERROR_REQUEST_COOLDOWN',
            'CAPTCHA_NOT_READY',
            'CAPCHA_NOT_READY',
            'ERROR_RATE_LIMIT',
            'ERROR_TOO_MANY_REQUESTS',
            'ERROR_INTERNAL_SERVER',
            'processing',
            'pending',
        ],

        'con' => [
            'ERROR_INTERNAL',
            'ERROR_BANNED',
            'ERROR_TASK_CREATION_FAILED',
            "ERROR_SOLVER_RESPONSE",
            'INTENAL_SERVER_ERROR',
            'INTERNAL_SERVER_ERROR',
            'ERROR_PROXY_CONNECTION_FAILED',
            'ERROR_CAPTCHA_SERVER_OFFLINE',
            'ERROR_SERVICE_UNAVALIABLE',
            'ERROR_SERVICE_UNAVAILABLE',
            'ERROR_PROXY_BANNED',
            'INTERNAL_SERVER_ERROR',
            'INTERNAL_SOLVER_ERROR',
        ],

        'err' => [
            'ERROR_IP_BANNED',
            'ERROR_TASK_TYPE_NOT_FOUND',
            'ERROR_PENDING_LIMIT_EXCEEDED',
            'ERROR_THREAD_LIMIT_EXCEEDED',
            'ERROR_TASK_NOT_FOUND',
            'WRONG_CAPTCHA_ID',
            'ERROR_WRONG_PAGEURL',
            'ERROR_SITEKEY_IS_INCORRECT',
            'SITEKEY_IS_INCORRECT',
            'ERROR_SITEKEY',
            'ERROR_INVALID_IMAGE',
            'ERROR_WRONG_DATA',
            'ERROR_INVALID_METHOD',
            'ERROR_METHOD_DOES_NOT_EXIST',
            'WRONG_METHOD',
            'ERROR_BAD_DATA',
            'ERROR_WRONG_ID_FORMAT',
            'ERROR_WRONG_CAPTCHA_ID',
            'ERROR_EMPTY_ACTION',
            'ERROR_INVALID_TASK_DATA',
            'ERROR_BAD_REQUEST',
            'ERROR_TASKID_INVALID',
            'ERROR_TASK_NOT_SUPPORTED',
            'ERROR_UNKNOWN_QUESTION',
            'ERROR_PARSE_IMAGE_FAIL',
            'WRONG_REQUESTS_LINK',
            'WRONG_LOAD_PAGEURL',
            'WRONG_COUNT_IMG',
            'TURNSTILE_NOT_FOUND',
            'HCAPTCHA_NOT_FOUND',
            'Missing domain',
            'Missing siteKey',
            'invalid mode',
            'Missing mode or action',
            'MISSING_FIELDS',
            'ERROR_INVALID_REQUEST',
            'NODE_UNREACHABLE',
            'ERROR_TASK_NOT_FOUND',
            'INVALID_URL',
        ],

        'key' => [
            'ERROR_BILLING_EXPIRED',
            'ERROR_USER_NOT_FOUND',
            'ERROR_INVALID_KEY',
            'ERROR_KEY_EXPIRED',
            'ERROR_INSUFFICIENT_BALANCE',
            'ERROR_WRONG_USER_KEY',
            'ERROR_EMPTY_USER_KEY',
            'ERROR_KEY_DOES_NOT_EXIST',
            'ERROR_ZERO_BALANCE',
            'ERROR_KEY_TEMP_BLOCKED',
            'ERROR_SETTLEMENT_FAILED',
            'ERROR_KEY_DENIED_ACCESS',
            'Insufficient token balance',
            'Invalid API key',
            'missing Key',
            'UNAUTHORIZED',
            'INVALID_KEY',
        ],

    ];

    public static function errType($msgOrCode) {
        $msg = trim($msgOrCode);
        if (empty($msg) || $msg === 'unknown') return 'ret';
        foreach (self::ERR as $type => $codes) {
            foreach ($codes as $c) {
                if (stripos($msg, $c) !== false) return $type;
            }
        }
        return false;
    }
    
} 