<?php
if (!defined('ROOT')) { die; }
#_die();

// ===== FIX LỖI CLASS CASE-SENSITIVE TRÊN ANDROID/LINUX =====
if (!class_exists('inf')) {
    foreach (['Info', 'INF', 'Inf', 'info', 'iNf', 'inF', 'INf', 'InF'] as $_c) {
        if (class_exists($_c)) break;
    }
}
if (!class_exists('scraper')) {
    foreach (['Scraper', 'SCRAPER', 'scraper'] as $_c) {
        if (class_exists($_c)) break;
    }
}
if (!class_exists('solveUtils')) {
    foreach (['SolveUtils', 'solveUtils', 'Solveutils'] as $_c) {
        if (class_exists($_c)) break;
    }
}
if (!class_exists('inf')) {
    die("Fatal: Class 'inf'/'Info'/'INF' not found.");
}
// ==========================================================

$api = onKeys();

$acc = config::credential([], false, ['login', 'PROXY']);
$login = $acc['login'];
putenv("PROXY=".$acc['PROXY']);

login:
$host = 'https://onlyfaucet.com';
$domain = parse_url($host, PHP_URL_HOST);
$r = '/?r=';
$ip = null;

(function ($login, $ip, $host) {
    Proxy::load();
    Check::Geo();
    $cookieFile = config::cookie($login);
    $c = config::credential(['ua' => fn() => config::uagent('mobile')]);
    $userAgent = $c['ua'];

    inf::setup($userAgent, $cookieFile, $ip, false, $login);
    
    $b = Banner::getInstance();
    $b->show();
    $b->task1('ok', "$login");
    $b->task2('ok', "site: $host");
}) ($login, $ip, $host);

$headersCF = [];
$dash = null;

// ================= LOGIN =================
$ret = 0;
do {
    $ret++;
    $l = inf::check("$host", $headersCF, '/auth/login');

    if ($l['ok']) {
        $dash = $l['html'];
        logx('info', "logged in", false); 
        _sle(3); _clr();
        break;
    }
    if ($ret >= 10) {
        logx('warn', 'RETRY LIMIT REACHED');
        exit; 
    }

    logx('err', "logging in ", false); 
    _sle(3); _clr();
    $_0 = Net::X($host.$r, 'GET', null, inf::$cookie, $headersCF, '', inf::$uagent, d: true);
    if ($_0 === 99) {
        logx('warn', "proxy issue, warming up");
        _sle(60);
        continue;
    }
    if (empty($_0)) continue;
    $_0 = checkCF($host.$r, $api, $_0)['html'] ?? null;

    $f = scraper::payload($_0, 'loginForm')[0] ?? null;
    $po = null;
    if (!empty($f)) {
        $pa = $f['payload'];
        $cre = ['wallet' => $login];
        $cap = Solve::exec($_0, $host, $api, $pa);

        if (isset($cap['trouble'])) {
            $tro = $cap['trouble'];
            ($tro === 'proxy') ? _sle(30) : _sle(10);
            continue;
        }
        $cleanCap = array_filter((array)$cap, fn($v, $k) => $k !== 'nocaptcha', ARRAY_FILTER_USE_BOTH);
        $po = array_merge($pa, $cleanCap, $cre);
    }

    if (!empty($po)) {
        _sle(3);
        $ve = Net::X($f['url'], 'POST', $po, inf::$cookie, $headersCF, $host.$r, inf::$uagent);
    }
} while (empty($dash));

// ================= MAIN LOOP =================
while (true) {
    logx('info', 'checking youtube tasks');
    $ytHtml = null;
    $retry = 0;
    while (true) {
        $yp = Net::X($host.'/youtube', 'GET', null, inf::$cookie, $headersCF, $host, inf::$uagent, d: true);
        if ($yp === 99) {
            $retry++;
            logx('warn', 'proxy issue, wait 30s');
            if ($retry >= 7) goto login;
            _sle(30);
            continue;
        }
        $retry = 0;

        $cff = checkCF($host.'/youtube', $api, $yp, $headersCF);
        if (!empty($cff['html'])) {
            $headersCF = $cff['head'];
            $ytHtml = $cff['html'];
        } else {
            $ytHtml = $yp['body'] ?? null;
        }
        break;
    }

    if (empty($ytHtml)) {
        logx('err', 'Failed to fetch /youtube');
        styler("sleeping 30 minutes", fn() => _sle(1800));
        continue;
    }

    // Extract config
    $ytAPIKey  = null;
    $ytHash    = null;
    $ytUserId  = null;
    $ytUserSig = null;
    $platform  = 'Linux armv81';

    if (preg_match('/ak_[a-f0-9]{40}/i', $ytHtml, $m)) $ytAPIKey = $m[0];
    foreach ([
        '/["\']?hash["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
        '/data-hash=["\']([a-f0-9]{64})["\']/i',
        '/["\'](?:widget|user|aviso)Hash["\']\s*:\s*["\']([a-f0-9]{64})["\']/i',
    ] as $p) {
        if (preg_match($p, $ytHtml, $m)) { $ytHash = $m[1]; break; }
    }
    foreach ([
        '/["\']?userId["\']?\s*[:=]\s*["\']?(\d+)["\']?/i',
        '/["\']?user_id["\']?\s*[:=]\s*["\']?(\d+)["\']?/i',
        '/data-user(?:-id)?=["\'](\d+)["\']/i',
    ] as $p) {
        if (preg_match($p, $ytHtml, $m)) { $ytUserId = $m[1]; break; }
    }
    foreach ([
        '/["\']?userSig["\']?\s*[:=]\s*["\']([a-f0-9]{32,128})["\']/i',
        '/["\']?user_sig["\']?\s*[:=]\s*["\']([a-f0-9]{32,128})["\']/i',
    ] as $p) {
        if (preg_match($p, $ytHtml, $m)) { $ytUserSig = $m[1]; break; }
    }
    if (preg_match('/["\']?platform["\']?\s*[:=]\s*["\']([^"\']+)["\']/i', $ytHtml, $m)) {
        $platform = $m[1];
    }

    if (empty($ytAPIKey)) $ytAPIKey = 'ak_76821a23e681a8c110a19418f960e60febb6de94';
    if (empty($ytHash) || empty($ytUserId) || empty($ytUserSig)) {
        logx('warn', 'session expired / config missing, re-login...');
        goto login;
    }

    $fingerprint = [
        'fp'       => md5(inf::$uagent . $login),
        'hashFont' => '2f48d5374924fd0ce9bb54863fb00708',
        'langs'    => 'vi-VN, vi, fr-FR, fr, en-US, en',
        'timezone' => 'Asia/Saigon',
        'platform' => $platform,
        'gpu'      => 'Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)',
        'screen'   => '360x806',
        'memory'   => 4,
        'cpuCores' => 8,
    ];

    $apiHeaders = [
        'X-API-Key: '.$ytAPIKey,
        'Origin: https://onlyfaucet.com',
        'Accept: */*',
        'Accept-Language: en',
    ];

    // Identify (silent)
    avisoCall('https://aviso.bz/api/v1/youtube/tasks/identify', 'POST', [
        'hash'        => $ytHash,
        'ip'          => null,
        'userAgent'   => inf::$uagent,
        'fingerprint' => $fingerprint,
    ], $apiHeaders);

    // Get available tasks
    $availUrl  = 'https://aviso.bz/api/v1/youtube/tasks/available?widgetVersion=1&widgetSource=official&hash='.urlencode($ytHash).'&platform='.urlencode($platform);
    $availBody = avisoCall($availUrl, 'GET', null, $apiHeaders);
    $availJson = json_decode($availBody, true) ?: [];

    $adsTasks  = $availJson['ads']  ?? [];
    $likeTasks = $availJson['like'] ?? [];
    $subTasks  = $availJson['sub']  ?? [];
    $allTasks  = array_merge($adsTasks, $likeTasks, $subTasks);
    $taskCount = count($allTasks);

    if ($taskCount === 0) {
        logx('info', "no youtube tasks available");
    } else {
        logx('info', "found $taskCount tasks (ads=".count($adsTasks).", like=".count($likeTasks).", sub=".count($subTasks).")");
        $claimed = 0;
        $failed  = 0;

        foreach ($allTasks as $idx => $task) {
            $taskId = $task['id'] ?? null;
            $type   = $task['type'] ?? 'ads';
            $dur    = (int)($task['duration'] ?? 5);
            if ($dur <= 0) $dur = 5;
            if (!$taskId) continue;

            if (!empty($task['inProgress']) && !empty($task['secondsLeft'])) {
                styler("waiting active task", fn() => _sle((int)$task['secondsLeft'] + 2));
            }

            $no = $idx + 1;
            logx('info', "[$no/$taskCount] task #$taskId ({$type}, {$dur}s)");

            // Start
            $startRaw = avisoCall('https://aviso.bz/api/v1/youtube/tasks/start?widgetVersion=1&widgetSource=official', 'POST', [
                'taskId'   => (int)$taskId,
                'type'     => $type,
                'hash'     => $ytHash,
                'userId'   => (string)$ytUserId,
                'userSig'  => (string)$ytUserSig,
                'platform' => $platform,
            ], $apiHeaders);
            $startJson = json_decode($startRaw, true) ?: [];
            $attemptId = $startJson['attemptId']
                ?? $startJson['attempt_id']
                ?? $startJson['data']['attemptId']
                ?? $startJson['data']['attempt_id']
                ?? $startJson['result']['attemptId']
                ?? $startJson['id']
                ?? null;

            if (!$attemptId) {
                logx('err', "  start failed");
                $failed++;
                _sle(2);
                continue;
            }

            // Timer start
            avisoCall('https://aviso.bz/api/v1/youtube/tasks/timer-status', 'POST', [
                'attemptId' => $attemptId,
                'action'    => 'start',
            ], $apiHeaders);

            // Watch
            styler("watching {$dur}s", fn() => _sle($dur + mt_rand(1, 2)));

            // Timer complete
            avisoCall('https://aviso.bz/api/v1/youtube/tasks/timer-status', 'POST', [
                'attemptId'   => $attemptId,
                'action'      => 'complete',
                'watchedTime' => $dur,
            ], $apiHeaders);

            // Timer check
            avisoCall('https://aviso.bz/api/v1/youtube/tasks/timer-status', 'POST', [
                'attemptId' => $attemptId,
                'action'    => 'check',
            ], $apiHeaders);

            // Complete
            $completeRaw  = avisoCall('https://aviso.bz/api/v1/youtube/tasks/complete', 'POST', [
                'attemptId' => $attemptId,
            ], $apiHeaders);
            $completeJson = json_decode($completeRaw, true) ?: [];

            $earned = $completeJson['earned'] ?? ($task['amount'] ?? 0);
            $curr   = $completeJson['currency'] ?? 'usd';
            $isOk   = isset($completeJson['earned']) || (isset($completeJson['success']) && $completeJson['success'] === true) || isset($completeJson['attemptId']);

            if ($isOk) {
                $claimed++;
                Logger::M($login);
                Logger::X('ok', "YT claim ", false);
                logg(false, "task #$taskId +{$earned} {$curr}");
            } else {
                $failed++;
                logx('err', "  claim failed");
            }

            _sle(mt_rand(2, 4));
        }

        Logger::M($login);
        Logger::X('ok', "cycle done ", false);
        logg(false, "claimed=$claimed failed=$failed");
    }

    // Sleep 30 phút trước khi kiểm tra lại
    styler("sleeping 30 minutes", fn() => _sle(1800));
    _clr();
}


// ================= HELPERS =================

function avisoCall($url, $method, $payload, $headers, $retryMax = 3) {
    $body = is_array($payload) ? json_encode($payload) : $payload;
    $hdrs = $headers;
    if (strtoupper($method) === 'POST') {
        $hdrs[] = 'Content-Type: application/json';
    }
    for ($i = 1; $i <= $retryMax; $i++) {
        $res = Net::X($url, $method, $body, '', $hdrs, 'https://onlyfaucet.com/', inf::$uagent, d: true);
        if ($res === 99) {
            _sle(15);
            continue;
        }
        return is_array($res) ? ($res['body'] ?? '') : (is_string($res) ? $res : '');
    }
    return '';
}

function checkCF($url, $api, $body = null, $headersCF = []) {
    $html = $body['body'] ?? null;
    $code = $body['http_code'] ?? null;
    if (!$html || !$code) return [];

    if ($code !== 200 && (stripos($html, 'Just a moment') !== false || stripos($html, 'Attention Required!') !== false)) {
        $cf = Cloudflare::exec($api, $url, inf::$cookie, inf::$uagent, ['html' => $html]);
        if ($cf) {
            [$headersCF, $ua] = $cf;
            inf::setup($ua, inf::$cookie);
            if (!empty($headersCF)) {
                for ($try = 1; $try <= 3; $try++) {
                    _sle(3);
                    $fix = Net::X($url, 'GET', null, inf::$cookie, $headersCF, $url, inf::$uagent, d: true);
                    if (!empty($fix) && isset($fix['http_code'])) {
                        if ($fix['http_code'] === 200 && stripos($fix['body'], 'Just a moment') === false && stripos($fix['body'], 'Attention Required!') === false) {
                            config::credential()['ua'] = $ua;
                            return ['html' => $fix['body'], 'head' => $headersCF];
                        }
                    }
                }
            }
        }
    } else {
        return ['html' => $html, 'head' => $headersCF];
    }
    return [];
}

function isBan($html) {
    if (!$html) return false;
    if (stripos($html, 'account has been banned')) {
        logx('err', 'Akun Banned Permanen!');
        exit;
    }
    if (!stripos($html, 'Temporarily Blocked') && !stripos($html, 'Temporary Ban') && !stripos($html, 'temporarily locked')) return false;

    $countdownText = Scraper::_xP($html, "//*[@id='block-countdown']")[0] ?? '';
    $m = 0; $s = 0;
    if (preg_match('/(\d+)\s*minute/', $countdownText, $matchM)) $m = (int)$matchM[1];
    if (preg_match('/(\d+)\s*second/', $countdownText, $matchS)) $s = (int)$matchS[1];
    $r = Scraper::_xP($html, "//div[contains(@class, 'alert-danger')]//p[1]")[0] ?? 'CAPTCHA failed';
    return ['ti' => trim($r), 'tmr' => sprintf('%02d:%02d', $m, $s), 'sleep' => ($m * 60) + $s + 5];
}
