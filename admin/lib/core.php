<?php
/** Core helpers: config, storage, session, CSRF, headers, logging. */
defined('BCMS') || exit;

define('BCMS_VERSION', '1.2.0');
define('BCMS_DIR', dirname(__DIR__));
define('BCMS_DATA', BCMS_DIR . '/data');

function bcms_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $file = BCMS_DIR . '/config.php';
    if (!is_file($file)) bcms_fatal('Missing config.php. Copy config.sample.php to config.php and edit it.');
    $c = require $file;
    $defaults = [
        'site_name' => 'Website',
        'site_root' => dirname(BCMS_DIR),
        'site_url' => '../',
        'pages' => 'auto',
        'upload_dir' => 'uploads/cms',
        'max_upload_mb' => 10,
        'max_image_px' => 2200,
        'setup_key' => '',
        'notify_email' => '',
        'mail_from' => '',
        'force_https' => true,
        'session_idle_minutes' => 30,
        'session_max_hours' => 12,
        'ip_max_fails' => 5,
        'ip_lock_minutes' => 15,
        'account_max_fails' => 20,
        'account_lock_minutes' => 15,
        'revisions_keep' => 30,
        'trusted_proxy_header' => '',
        'timezone' => 'America/Toronto',
        'block_button_link' => '#contact',
    ];
    $cfg = array_merge($defaults, is_array($c) ? $c : []);
    $cfg['site_root'] = rtrim(str_replace('\\', '/', realpath($cfg['site_root']) ?: $cfg['site_root']), '/');
    if ($cfg['pages'] === 'auto') {
        $cfg['pages'] = [];
        foreach (glob($cfg['site_root'] . '/*.html') ?: [] as $f) $cfg['pages'][] = basename($f);
        sort($cfg['pages']);
    }
    // Only allow plain .html/.htm files inside the site root
    $cfg['pages'] = array_values(array_filter((array)$cfg['pages'], function ($p) {
        return is_string($p) && preg_match('#^[A-Za-z0-9_\-/]+\.html?$#', $p) && strpos($p, '..') === false;
    }));
    date_default_timezone_set($cfg['timezone']);
    return $cfg;
}

function bcms_fatal(string $msg): void
{
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Site editor: " . $msg;
    exit;
}

/* ---------- storage ---------- */
function bcms_write_atomic(string $file, string $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) throw new RuntimeException('Cannot create ' . $dir);
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($tmp, $data, LOCK_EX) === false) throw new RuntimeException('Cannot write ' . $file);
    @chmod($tmp, is_file($file) ? (fileperms($file) & 0777) : 0640);
    if (!@rename($tmp, $file)) {           // Windows fallback
        @unlink($file);
        if (!@rename($tmp, $file)) { @unlink($tmp); throw new RuntimeException('Cannot replace ' . $file); }
    }
}

/** Data files are PHP files that exit immediately, so they can never be read over HTTP. */
function bcms_data_get(string $name, $default = [])
{
    $f = BCMS_DATA . '/' . $name . '.php';
    if (!is_file($f)) return $default;
    $raw = file_get_contents($f);
    $json = substr($raw, strpos($raw, "\n") + 1);
    $v = json_decode($json, true);
    return $v === null ? $default : $v;
}
function bcms_data_put(string $name, $value): void
{
    bcms_write_atomic(BCMS_DATA . '/' . $name . '.php', "<?php http_response_code(404); exit; ?>\n" . json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}
/** Locked read-modify-write. */
function bcms_data_update(string $name, callable $fn)
{
    $lock = fopen(BCMS_DATA . '/.lock-' . $name, 'c');
    flock($lock, LOCK_EX);
    try {
        $v = bcms_data_get($name, []);
        $r = $fn($v);
        bcms_data_put($name, $v);
        return $r;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function bcms_log(string $event, array $ctx = []): void
{
    $line = date('Y-m-d H:i:s') . "\t" . bcms_ip() . "\t" . $event . ($ctx ? "\t" . json_encode($ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '') . "\n";
    $f = BCMS_DATA . '/activity.log.php';
    if (!is_file($f)) @file_put_contents($f, "<?php http_response_code(404); exit; ?>\n");
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
}

function bcms_ip(): string
{
    $h = bcms_config()['trusted_proxy_header'];
    if ($h) {
        $k = 'HTTP_' . strtoupper(str_replace('-', '_', $h));
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', $_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/* ---------- transport / headers ---------- */
function bcms_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && bcms_config()['trusted_proxy_header']);
}
function bcms_is_local(): bool
{
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

function bcms_headers(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, max-age=0');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (bcms_is_https()) header('Strict-Transport-Security: max-age=31536000');
}

function bcms_enforce_https(): void
{
    if (!bcms_config()['force_https'] || bcms_is_https() || bcms_is_local()) return;
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? '');
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}

/* ---------- session ---------- */
function bcms_base_path(): string
{
    $p = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($p, '/') . '/';
}

function bcms_session_start(): void
{
    $dir = BCMS_DATA . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string)(bcms_config()['session_max_hours'] * 3600));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '50');
    if (PHP_VERSION_ID < 80400) {           // deprecated (and already strong) in 8.4+
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
    }
    session_name(bcms_is_https() ? '__Host-bcms' : 'bcms');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => bcms_is_https() ? '/' : bcms_base_path(),   // __Host- prefix requires path=/
        'secure' => bcms_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function bcms_csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function bcms_wants_json(): bool { return strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false; }
function bcms_json(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bcms_check_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('Method not allowed'); }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== 'null') {
        $oh = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
        if (strcasecmp($oh, $_SERVER['HTTP_HOST'] ?? '') !== 0) { http_response_code(403); exit('Bad origin'); }
    }
    $t = $_POST['csrf'] ?? '';
    if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        if (bcms_wants_json()) bcms_json(['ok' => false, 'expired' => true, 'message' => 'Your session expired, so nothing was saved. Your changes are still on this page: open the editor in a new tab, sign in, then come back here and press Save again.'], 403);
        http_response_code(403);
        bcms_flash('Your session expired. Please try again.', 'error');
        header('Location: ./'); exit;
    }
}

function bcms_flash(?string $msg = null, string $type = 'ok')
{
    if ($msg !== null) { $_SESSION['flash'][] = [$type, $msg]; return null; }
    $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f;
}

function bcms_redirect(string $q = ''): void
{
    header('Location: ./' . ($q !== '' ? '?' . $q : ''), true, 303);
    exit;
}

if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); }
}
if (!function_exists('mb_convert_encoding')) {
    function mb_convert_encoding($s, $to, $from = null) { return function_exists('iconv') ? (string)@iconv('UTF-8', 'UTF-8//IGNORE', $s) : $s; }
}

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'); }
