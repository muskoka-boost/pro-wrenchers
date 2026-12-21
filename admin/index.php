<?php
/**
 * Boost CMS: drop-in website editor for static sites on cPanel.
 * https://muskokadigitalboost.ca
 */
define('BCMS', 1);
require __DIR__ . '/lib/core.php';
require __DIR__ . '/lib/html.php';
require __DIR__ . '/lib/sanitize.php';
require __DIR__ . '/lib/content.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/files.php';
require __DIR__ . '/lib/views.php';

$cfg = bcms_config();
bcms_enforce_https();
bcms_headers();
if (!is_dir(BCMS_DATA) || !is_writable(BCMS_DATA)) bcms_fatal('The data folder is missing or not writable.');
bcms_session_start();

$action = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

/* ---------------- first-run setup ---------------- */
if (!BcmsAuth::user()) {
    $key = (string)$cfg['setup_key'];
    $keyOk = strlen($key) >= 20 && stripos($key, 'change') === false;
    if ($isPost && $action === 'setup' && $keyOk) {
        bcms_check_post();
        if (($wait = BcmsAuth::lockedFor()) > 0) { bcms_flash('Too many attempts. Try again in ' . ceil($wait / 60) . ' minute(s).', 'error'); bcms_redirect(); }
        $u = trim(BcmsSanitize::str($_POST['username'] ?? '', 60));
        $p = (string)($_POST['password'] ?? '');
        if (!hash_equals($key, (string)($_POST['setup_key'] ?? ''))) {
            BcmsAuth::attempt('(setup)', '');          // counts toward the lockout
            bcms_log('setup_bad_key');
            bcms_flash('That setup key is not correct.', 'error');
        } elseif (!preg_match('/^[A-Za-z0-9._@\-]{3,60}$/', $u)) {
            bcms_flash('Username: 3 to 60 letters, numbers, or . _ @ -', 'error');
        } elseif ($p !== (string)($_POST['password2'] ?? '')) {
            bcms_flash('The passwords don\'t match.', 'error');
        } elseif ($err = BcmsAuth::passwordProblem($p, $u)) {
            bcms_flash($err, 'error');
        } else {
            BcmsAuth::createUser($u, $p);
            bcms_log('setup_done', ['user' => $u]);
            bcms_flash('Login created. Please sign in.');
        }
        bcms_redirect();
    }
    bcms_view_setup($keyOk);
    exit;
}

/* ---------------- sign in ---------------- */
if ($action === 'login' && $isPost) {
    bcms_check_post();
    [$status, $wait] = BcmsAuth::attempt(BcmsSanitize::str($_POST['username'] ?? '', 60), (string)($_POST['password'] ?? ''));
    if ($status === 'ok') bcms_redirect();
    if ($status === 'locked') { bcms_view_login($wait); exit; }
    bcms_flash('That username and password don\'t match.', 'error');
    bcms_redirect();
}

$user = BcmsAuth::check();
if (!$user) {
    if ($action === 'save' && bcms_wants_json()) bcms_json(['ok' => false, 'expired' => true, 'message' => 'You were signed out, so nothing was saved. Your changes are still on this page: open the editor in a new tab, sign in, then come back here and press Save again.'], 401);
    bcms_view_login(BcmsAuth::lockedFor()); exit;
}

$content = new BcmsContent($cfg['site_root'], $cfg['pages'], BCMS_DATA . '/protos', BCMS_DIR . '/blocks/starter.html', (string)$cfg['block_button_link']);

/* ---------------- signed-in actions ---------------- */
switch ($action) {
    case 'logout':
        bcms_check_post();
        bcms_log('logout', ['user' => $user]);
        BcmsAuth::logout();
        bcms_session_start();
        bcms_flash('Signed out.', 'info');
        bcms_redirect();

    case 'password':
        if ($isPost) {
            bcms_check_post();
            $p = (string)($_POST['password'] ?? '');
            if (($wait = BcmsAuth::lockedFor()) > 0) {
                bcms_flash('Too many attempts. Try again in ' . ceil($wait / 60) . ' minute(s).', 'error');
            } elseif (!BcmsAuth::verifyCurrent((string)($_POST['current'] ?? ''))) {
                bcms_log('password_change_bad_current');
                BcmsAuth::attempt('(password-change)', '');   // counts toward the lockout
                bcms_flash('Your current password is not correct.', 'error');
            } elseif ($p !== (string)($_POST['password2'] ?? '')) {
                bcms_flash('The new passwords don\'t match.', 'error');
            } elseif ($err = BcmsAuth::passwordProblem($p, $user)) {
                bcms_flash($err, 'error');
            } else {
                BcmsAuth::setPassword($p);
                session_regenerate_id(true);
                bcms_log('password_changed', ['user' => $user]);
                bcms_flash('Password updated.');
                bcms_redirect();
            }
            bcms_redirect('a=password');
        }
        bcms_view_password();
        exit;

    case 'history':
        bcms_view_history(BcmsRevisions::all());
        exit;

    case 'restore':
        bcms_check_post();
        $rev = BcmsRevisions::load((string)($_POST['id'] ?? ''));
        if (!$rev) { bcms_flash('That version was not found.', 'error'); bcms_redirect('a=history'); }
        $current = [];
        foreach ($rev['files'] as $page => $html) {
            if (!in_array($page, $content->pages(), true)) continue;
            $current[$page] = is_file($content->pagePath($page)) ? file_get_contents($content->pagePath($page)) : '';
        }
        BcmsRevisions::snapshot($current, 'Before restoring ' . date('M j g:i a', (int)($rev['meta']['at'] ?? 0)));
        foreach ($current as $page => $_) bcms_write_atomic($content->pagePath($page), $rev['files'][$page]);
        bcms_log('restore', ['id' => $_POST['id'], 'pages' => array_keys($current)]);
        bcms_flash('Undone. The website now shows the earlier version.');
        bcms_redirect('a=history');

    case 'save':
        $json = bcms_wants_json();
        bcms_check_post();
        $done = function (string $msg, string $type) use ($json) {
            bcms_flash($msg, $type);
            if ($json) bcms_json(['ok' => true]);
            bcms_redirect();
        };
        try {
            $fields = $content->scan();
            $values = bcms_collect($fields);
            if (!$values) $done('No changes to save.', 'info');
            $changed = $content->write($values);
            if (!$changed) $done('No changes to save.', 'info');
            $labels = [];
            foreach (array_keys($values) as $k) $labels[] = $fields[$k]['label'];
            $old = []; foreach ($changed as $p => $c) $old[$p] = $c['old'];
            BcmsRevisions::snapshot($old, 'Edited ' . implode(', ', array_slice($labels, 0, 4)) . (count($labels) > 4 ? ' +' . (count($labels) - 4) . ' more' : ''));
            foreach ($changed as $p => $c) bcms_write_atomic($content->pagePath($p), $c['new']);
            bcms_log('save', ['user' => $user, 'fields' => array_keys($values), 'pages' => array_keys($changed)]);
            $done('Saved. Your changes are live on the website.', 'ok');
        } catch (BcmsUserError $ex) {
            // JSON: the page keeps everything typed so far; only the message is shown
            if ($json) bcms_json(['ok' => false, 'message' => $ex->getMessage() . ' Nothing was saved yet. Your changes are still here.', 'field' => $ex->field], 422);
            bcms_flash($ex->getMessage() . ' Nothing was saved.', 'error');
        } catch (Throwable $ex) {
            error_log('[site editor] ' . $ex);
            if ($json) bcms_json(['ok' => false, 'message' => 'Something went wrong and nothing was saved. Your changes are still here. Please contact your web designer.'], 500);
            bcms_flash('Something went wrong and nothing was saved. Please contact your web designer.', 'error');
        }
        bcms_redirect();

    default:
        bcms_view_editor($content->scan());
        exit;
}

/* ---------------- helpers ---------------- */

/** Read one uploaded file out of PHP's nested $_FILES layout. */
function bcms_file(string $root, array $path): ?array
{
    if (empty($_FILES[$root])) return null;
    $out = [];
    foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $prop) {
        $v = $_FILES[$root][$prop] ?? null;
        foreach ($path as $p) { if (!is_array($v) || !array_key_exists($p, $v)) return null; $v = $v[$p]; }
        if (is_array($v)) return null;
        $out[$prop] = $v;
    }
    return ($out['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? null : $out;
}

function bcms_norm_text($v): string { return trim(str_replace(["\r\n", "\r"], "\n", BcmsSanitize::str($v))); }

/** Build a sanitised value for one field from POST input. */
function bcms_value(string $type, $in, ?array $upload, string $label, array $allowedSrcs, $current, string $name = '', string $upName = '')
{
    switch ($type) {
        case 'line': case 'text': return bcms_norm_text(is_string($in) ? $in : '');
        case 'rich':
            $v = is_string($in) ? str_replace(["\r\n", "\r"], "\n", BcmsSanitize::str($in, 50000)) : '';
            // untouched original markup is kept as-is; anything new goes through the allowlist
            return in_array($v, $allowedSrcs, true) ? $v : BcmsSanitize::rich($v);
        case 'toggle': return is_string($in) && $in === '1';
        case 'link':
            $in = is_array($in) ? $in : [];
            $href = BcmsSanitize::url($in['href'] ?? '');
            if ($href === null) throw new BcmsUserError('The link address for "' . $label . '" isn\'t allowed. Use a web address, tel: or mailto: link.', $name . '[href]');
            return ['text' => bcms_norm_text($in['text'] ?? ''), 'href' => $href];
        case 'img':
            $in = is_array($in) ? $in : [];
            $alt = trim(preg_replace('/\s+/', ' ', BcmsSanitize::str($in['alt'] ?? '', 300)));
            if ($upload) {
                try { return ['src' => BcmsUpload::store($upload), 'alt' => $alt]; }
                catch (BcmsUserError $ex) { throw new BcmsUserError($ex->getMessage(), $upName); }
            }
            $src = BcmsSanitize::imgSrc($in['src'] ?? '');
            $up = trim(bcms_config()['upload_dir'], '/') . '/';
            $ok = $src !== null && (in_array($src, $allowedSrcs, true) || (strpos($src, $up) === 0 && strpos($src, '..') === false));
            if (!$ok) $src = $current['src'] ?? '';
            return ['src' => $src, 'alt' => $alt];
    }
    return null;
}

/** Collect only the fields the user actually changed. */
function bcms_collect(array $fields): array
{
    $vals = [];
    $f = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
    $l = is_array($_POST['l'] ?? null) ? $_POST['l'] : [];
    $oh = is_array($_POST['oh'] ?? null) ? $_POST['oh'] : [];
    foreach ($fields as $k => $def) {
        if (!isset($oh[$k])) continue;                           // field wasn't on the form
        if ($def['type'] === 'blocks') {
            if (empty($_POST['bp'][$k])) continue;
            $b = is_array($_POST['b'][$k] ?? null) ? $_POST['b'][$k] : [];
            $allowed = [];
            foreach ($def['value'] as $it) foreach ($it['v'] as $v) { if (is_array($v) && isset($v['src'])) $allowed[] = $v['src']; elseif (is_string($v)) $allowed[] = $v; }
            foreach ($def['protos'] as $p) foreach ($p as $v) { if (is_array($v) && isset($v['src'])) $allowed[] = $v['src']; elseif (is_string($v)) $allowed[] = $v; }
            $existingTypes = array_column($def['value'], 'type');
            $items = []; $hasUpload = false;
            foreach (array_slice($b, 0, 60, true) as $idx => $item) {
                if (!is_array($item)) continue;
                $t = is_string($item['__type'] ?? null) ? $item['__type'] : '';
                if (!isset($def['schemas'][$t]) || (!in_array($t, $def['allow'], true) && !in_array($t, $existingTypes, true))) continue;
                $on = ($item['__on'] ?? '') === '1';
                $row = [];
                foreach ($def['schemas'][$t] as $fk => $s) {
                    $up = $s['type'] === 'img' ? bcms_file('bu', [$k, $idx, $fk]) : null;
                    if ($up) $hasUpload = true;
                    $row[$fk] = bcms_value($s['type'], $item[$fk] ?? null, $up, $s['label'] ?: $fk, $allowed, $def['protos'][$t][$fk] ?? null, "b[$k][$idx][$fk]", "bu[$k][$idx][$fk]");
                    if ($on && $s['type'] === 'img' && strpos($row[$fk]['src'], 'data:') === 0) {
                        throw new BcmsUserError('Please choose a photo for the "' . ($def['labels'][$t] ?? $t) . '" block, or switch that block off.', "bu[$k][$idx][$fk]");
                    }
                }
                $items[] = ['type' => $t, 'on' => $on, 'v' => $row];
            }
            if ($hasUpload || bcms_hash($items) !== $oh[$k]) $vals[$k] = $items;
            continue;
        }
        if ($def['type'] === 'list') {
            if (empty($_POST['lp'][$k])) continue;
            $allowed = [];
            foreach (array_merge($def['value'], [$def['proto']]) as $it) foreach ($it as $v) {
                if (is_array($v) && isset($v['src'])) $allowed[] = $v['src'];
                elseif (is_string($v)) $allowed[] = $v;     // original rich text: kept as-is only if unchanged
            }
            $items = [];
            foreach (array_slice(is_array($l[$k] ?? null) ? $l[$k] : [], 0, 200, true) as $idx => $item) {
                if (!is_array($item)) continue;
                $row = [];
                foreach ($def['schema'] as $fk => $s) {
                    $row[$fk] = bcms_value($s['type'], $item[$fk] ?? null, $s['type'] === 'img' ? bcms_file('lu', [$k, $idx, $fk]) : null, $s['label'] ?: $fk, $allowed, $def['proto'][$fk] ?? null, "l[$k][$idx][$fk]", "lu[$k][$idx][$fk]");
                }
                $items[] = $row;
            }
            $hasUpload = false;
            foreach ($items as $it) foreach ($it as $v) if (is_array($v) && isset($v['src']) && !in_array($v['src'], $allowed, true)) $hasUpload = true;
            if ($hasUpload || bcms_hash($items) !== $oh[$k]) $vals[$k] = $items;
            continue;
        }
        $upload = $def['type'] === 'img' ? bcms_file('up', [$k]) : null;
        $known = $def['type'] === 'img' ? [$def['value']['src'] ?? ''] : ($def['type'] === 'rich' ? [$def['value']] : []);
        $v = bcms_value($def['type'], $f[$k] ?? null, $upload, $def['label'], $known, $def['value'], "f[$k]", "up[$k]");
        if ($upload || bcms_hash($v) !== $oh[$k]) $vals[$k] = $v;
    }
    return $vals;
}
