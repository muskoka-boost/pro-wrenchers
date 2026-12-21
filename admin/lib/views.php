<?php
/** HTML views for the editor. Everything printed goes through e(). */
defined('BCMS') || exit;

function bcms_layout(string $title, string $body, bool $authed = false): void
{
    $cfg = bcms_config();
    $flash = '';
    foreach (bcms_flash() as [$type, $msg]) $flash .= '<div class="flash flash--' . e($type) . '" role="status">' . e($msg) . '</div>';
    $nav = '';
    if ($authed) {
        $nav = '<nav class="top__nav">'
            . '<a href="./">Edit content</a>'
            . '<a href="./?a=history">History</a>'
            . '<a href="./?a=password">Password</a>'
            . '<a href="' . e($cfg['site_url']) . '" target="_blank" rel="noopener">View site ↗</a>'
            . '<form method="post" action="./?a=logout"><input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '"><button class="linkbtn" type="submit">Sign out</button></form>'
            . '</nav>';
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . e($title) . ' · ' . e($cfg['site_name']) . '</title>'
        . '<link rel="stylesheet" href="assets/admin.css?v=' . BCMS_VERSION . '"></head><body class="' . ($authed ? 'is-authed' : 'is-guest') . '">'
        . '<header class="top"><div class="top__brand"><span class="top__dot"></span><span><strong>' . e($cfg['site_name']) . '</strong><small>Website editor</small></span></div>' . $nav . '</header>'
        . '<main class="wrap">' . $flash . $body . '</main>'
        . '<footer class="foot">Site editor by <a href="https://muskokadigitalboost.ca" target="_blank" rel="noopener">Muskoka Digital Boost</a></footer>'
        . '<script src="assets/admin.js?v=' . BCMS_VERSION . '"></script></body></html>';
}

function bcms_view_login(int $lockedFor = 0): void
{
    $msg = $lockedFor > 0 ? '<p class="note note--warn">Too many attempts. Sign-in is locked for about ' . e((string)max(1, (int)ceil($lockedFor / 60))) . ' minute(s).</p>' : '';
    bcms_layout('Sign in', '<section class="card card--narrow"><h1>Sign in</h1>' . $msg
        . '<form method="post" action="./?a=login" class="stack" autocomplete="on">'
        . '<input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '">'
        . '<label>Username<input name="username" autocomplete="username" required maxlength="60" autofocus></label>'
        . '<label>Password<input type="password" name="password" autocomplete="current-password" required maxlength="200"></label>'
        . '<button class="btn" type="submit">Sign in</button></form></section>');
}

function bcms_view_setup(bool $keyConfigured, array $old = []): void
{
    if (!$keyConfigured) {
        bcms_layout('Set up', '<section class="card card--narrow"><h1>Finish installing</h1><p>Open <code>config.php</code> in this folder and set <code>setup_key</code> to a long random value (at least 20 characters). Then reload this page.</p></section>');
        return;
    }
    bcms_layout('Set up', '<section class="card card--narrow"><h1>Create the editor login</h1><p class="muted">This runs once. Only one account can sign in to this editor.</p>'
        . '<form method="post" action="./?a=setup" class="stack" autocomplete="off">'
        . '<input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '">'
        . '<label>Setup key <small>(from config.php)</small><input type="password" name="setup_key" required></label>'
        . '<label>Username<input name="username" required maxlength="60" pattern="[A-Za-z0-9._@\-]{3,60}" value="' . e($old['username'] ?? '') . '" autocomplete="username"></label>'
        . '<label>Password <small>(10+ characters)</small><input type="password" name="password" required minlength="10" maxlength="200" autocomplete="new-password"></label>'
        . '<label>Confirm password<input type="password" name="password2" required minlength="10" maxlength="200" autocomplete="new-password"></label>'
        . '<button class="btn" type="submit">Create login</button></form></section>');
}

function bcms_view_password(): void
{
    bcms_layout('Password', '<section class="card card--narrow"><h1>Change password</h1>'
        . '<form method="post" action="./?a=password" class="stack">'
        . '<input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '">'
        . '<label>Current password<input type="password" name="current" required autocomplete="current-password"></label>'
        . '<label>New password <small>(10+ characters)</small><input type="password" name="password" required minlength="10" maxlength="200" autocomplete="new-password"></label>'
        . '<label>Confirm new password<input type="password" name="password2" required minlength="10" maxlength="200" autocomplete="new-password"></label>'
        . '<button class="btn" type="submit">Update password</button></form>'
        . '<p class="muted small">Changing your password signs out every other device.</p></section>', true);
}

function bcms_view_history(array $revs): void
{
    $rows = '';
    foreach ($revs as $r) {
        $rows .= '<li class="rev"><div><strong>' . e(date('M j, Y · g:i a', (int)($r['at'] ?? 0))) . '</strong>'
            . '<span class="muted"> · ' . e($r['note'] ?? '') . ' · ' . e(implode(', ', $r['pages'] ?? [])) . '</span></div>'
            . '<form method="post" action="./?a=restore" data-confirm="Put the page back to how it was before this save? The current version is kept in History first.">'
            . '<input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '"><input type="hidden" name="id" value="' . e($r['id']) . '">'
            . '<button class="btn btn--ghost btn--sm" type="submit">Undo this save</button></form></li>';
    }
    if ($rows === '') $rows = '<li class="muted">No changes yet.</li>';
    bcms_layout('History', '<section class="card"><h1>History</h1><p class="muted">Every save is listed here. <strong>Undo</strong> puts the page back to how it was just before that save (the current version is kept here too, so you can always undo the undo).</p><ul class="revs">' . $rows . '</ul></section>', true);
}

/* ---------- editor ---------- */

function bcms_img_preview(string $src): string
{
    if ($src === '') return '';
    if (preg_match('#^([a-z][a-z0-9+.\-]*:|//|/)#i', $src)) return $src;
    return rtrim(bcms_config()['site_url'], '/') . '/' . $src;
}

/** One field input. $name = base input name, $up = upload input name. */
function bcms_field_input(string $type, string $label, string $help, $value, string $name, string $up, string $id, string $ph = ''): string
{
    $pha = $ph !== '' ? ' placeholder="' . e($ph) . '"' : '';
    $h = '<div class="field field--' . e($type) . '">';
    $lab = '<span class="field__label">' . e($label) . '</span>' . ($help !== '' ? '<span class="field__help">' . e($help) . '</span>' : '');
    switch ($type) {
        case 'line':
            if (strpos((string)$value, "\n") === false) {
                $h .= '<label for="' . e($id) . '">' . $lab . '</label><input id="' . e($id) . '" name="' . e($name) . '" value="' . e($value) . '" maxlength="500"' . $pha . '>';
                break;
            }
            // falls through to textarea when the heading has line breaks
        case 'text':
            $rows = max(2, min(12, (int)ceil(mb_strlen((string)$value) / 70) + substr_count((string)$value, "\n")));
            $h .= '<label for="' . e($id) . '">' . $lab . '</label><textarea id="' . e($id) . '" name="' . e($name) . '" rows="' . $rows . '"' . $pha . '>' . e($value) . '</textarea>';
            break;
        case 'rich':
            $h .= '<span class="field__label" id="' . e($id) . '-l">' . e($label) . '</span>' . ($help !== '' ? '<span class="field__help">' . e($help) . '</span>' : '')
                . '<div class="rich"><div class="rich__bar" role="toolbar"><button type="button" data-cmd="bold" title="Bold"><b>B</b></button><button type="button" data-cmd="italic" title="Italic"><i>I</i></button><button type="button" data-cmd="insertUnorderedList" title="Bullet list">• List</button><button type="button" data-cmd="createLink" title="Add link">Link</button><button type="button" data-cmd="unlink" title="Remove link">Unlink</button></div>'
                . '<div class="rich__area" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="' . e($id) . '-l"' . ($ph !== '' ? ' data-placeholder="' . e($ph) . '"' : '') . '>' . BcmsSanitize::rich((string)$value) . '</div>'
                . '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '"></div>';
            break;
        case 'link':
            $h .= '<span class="field__label">' . e($label) . '</span>' . ($help !== '' ? '<span class="field__help">' . e($help) . '</span>' : '')
                . '<div class="pair"><label>Text<input name="' . e($name) . '[text]" value="' . e($value['text'] ?? '') . '" maxlength="300"' . $pha . '></label>'
                . '<label>Goes to (web address, tel:, mailto:)<input name="' . e($name) . '[href]" value="' . e($value['href'] ?? '') . '" maxlength="2000"></label></div>';
            break;
        case 'toggle':
            $h .= '<label class="switch"><input type="hidden" name="' . e($name) . '" value="0"><input type="checkbox" name="' . e($name) . '" value="1"' . (!empty($value) ? ' checked' : '') . '><span class="switch__ui"></span><span>' . $lab . '<span class="switch__state" data-on="Showing on the site" data-off="Hidden"></span></span></label>';
            break;
        case 'img':
            $src = (string)($value['src'] ?? '');
            $h .= '<span class="field__label">' . e($label) . '</span>' . ($help !== '' ? '<span class="field__help">' . e($help) . '</span>' : '')
                . '<div class="img"><div class="img__preview">' . ($src !== '' ? '<img src="' . e(bcms_img_preview($src)) . '" alt="">' : '<span class="muted">No image</span>') . '</div>'
                . '<div class="img__ctl"><label class="btn btn--ghost btn--sm file">Choose new image<input type="file" name="' . e($up) . '" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
                . '<input type="hidden" name="' . e($name) . '[src]" value="' . e($src) . '">'
                . '<label>Description for screen readers &amp; Google (alt text)<input name="' . e($name) . '[alt]" value="' . e($value['alt'] ?? '') . '" maxlength="300"></label></div></div>';
            break;
    }
    return $h . '</div>';
}

function bcms_hash($v): string { return sha1(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }

function bcms_view_editor(array $fields): void
{
    $groups = [];
    foreach ($fields as $k => $f) $groups[$f['group']][$k] = $f;
    $n = 0;
    $body = '<form method="post" action="./?a=save" enctype="multipart/form-data" class="editor" id="editor">'
        . '<input type="hidden" name="csrf" value="' . e(bcms_csrf()) . '">';
    if (!$fields) $body .= '<section class="card"><h1>Nothing to edit yet</h1><p>No editable areas were found. Add <code>data-cms</code> attributes to the site\'s HTML (see README).</p></section>';
    $toc = '';
    foreach ($groups as $g => $gf) {
        $gid = 'g-' . (++$n);
        $toc .= '<a href="#' . $gid . '">' . e($g) . '</a>';
        $body .= '<section class="card" id="' . $gid . '"><h2>' . e($g) . '</h2>';
        foreach ($gf as $k => $f) {
            $body .= '<input type="hidden" name="oh[' . e($k) . ']" value="' . e(bcms_hash($f['value'])) . '">';
            if ($f['type'] === 'list') { $body .= bcms_list_input($k, $f); continue; }
            if ($f['type'] === 'blocks') { $body .= bcms_blocks_input($k, $f); continue; }
            $body .= bcms_field_input($f['type'], $f['label'], $f['help'], $f['value'], 'f[' . $k . ']', 'up[' . $k . ']', 'f-' . (++$n));
        }
        $body .= '</section>';
    }
    $body .= '<div class="savebar"><span class="savebar__msg" data-dirty-msg>All changes saved</span><button class="btn" type="submit">Save &amp; publish</button></div></form>';
    if (count($groups) > 2) $body = '<nav class="toc">' . $toc . '</nav>' . $body;
    bcms_layout('Edit content', $body, true);
}

function bcms_list_input(string $k, array $f): string
{
    $h = '<div class="list" data-list><div class="list__head"><span class="field__label">' . e($f['label']) . '</span>'
        . ($f['help'] !== '' ? '<span class="field__help">' . e($f['help']) . '</span>' : '') . '</div>'
        . '<input type="hidden" name="lp[' . e($k) . ']" value="1"><div class="list__items">';
    $i = 0;
    foreach ($f['value'] as $item) $h .= bcms_list_item($k, $f['schema'], $item, (string)($i++));
    $h .= '</div>';
    if ($f['schema']) {
        $blank = [];
        foreach ($f['schema'] as $fk => $s) {
            $pv = $f['proto'][$fk] ?? null;
            $blank[$fk] = $s['type'] === 'img' ? ['src' => $pv['src'] ?? '', 'alt' => ''] : ($s['type'] === 'link' ? ['text' => '', 'href' => ''] : ($s['type'] === 'toggle' ? true : ''));
        }
        $h .= '<template>' . bcms_list_item($k, $f['schema'], $blank, '__i__') . '</template>'
            . '<button type="button" class="btn btn--ghost btn--sm" data-add>+ Add ' . e(strtolower(rtrim($f['label'], 's'))) . '</button>';
    }
    return $h . '</div>';
}

function bcms_list_item(string $k, array $schema, array $item, string $i): string
{
    $h = '<fieldset class="item"><div class="item__bar"><span class="item__num"></span>'
        . '<button type="button" data-up title="Move up">↑</button><button type="button" data-down title="Move down">↓</button>'
        . '<button type="button" data-remove class="danger" title="Remove">Remove</button></div>';
    foreach ($schema as $fk => $s) {
        $lab = $s['label'] ?: BcmsContent::humanize($fk);
        $h .= bcms_field_input($s['type'], $lab, (string)($s['help'] ?? ''), $item[$fk] ?? '', 'l[' . $k . '][' . $i . '][' . $fk . ']', 'lu[' . $k . '][' . $i . '][' . $fk . ']', 'l-' . md5($k . $i . $fk));
    }
    return $h . '</fieldset>';
}

/* ---------- content blocks ---------- */

function bcms_blocks_input(string $k, array $f): string
{
    $h = '<div class="list blocks" data-list data-blocks><div class="list__head"><span class="field__label">' . e($f['label']) . '</span>'
        . '<span class="field__help">' . e($f['help'] !== '' ? $f['help'] : 'Add sales, notices, photos or extra info here. Switch a block off to hide it without deleting it.') . '</span></div>'
        . '<input type="hidden" name="bp[' . e($k) . ']" value="1"><div class="list__items">';
    $i = 0;
    foreach ($f['value'] as $b) $h .= bcms_block_item($k, $b['type'], $f['labels'][$b['type']] ?? $b['type'], $f['schemas'][$b['type']] ?? [], $b['v'], $b['on'], (string)($i++));
    $h .= '</div>';
    if ($f['allow']) {
        $opts = '';
        foreach ($f['allow'] as $t) {
            $h .= '<template data-type="' . e($t) . '">' . bcms_block_item($k, $t, $f['labels'][$t], $f['schemas'][$t], $f['protos'][$t], true, '__i__') . '</template>';
            $opts .= '<option value="' . e($t) . '">' . e($f['labels'][$t]) . '</option>';
        }
        $h .= '<div class="blocks__add"><label class="blocks__pick">Add a block<select data-block-type>' . $opts . '</select></label>'
            . '<button type="button" class="btn btn--ghost btn--sm" data-add-block>+ Add block</button></div>';
    }
    return $h . '</div>';
}

function bcms_block_item(string $k, string $type, string $label, array $schema, array $vals, bool $on, string $i): string
{
    $base = 'b[' . $k . '][' . $i . ']';
    $h = '<fieldset class="item block' . ($on ? '' : ' is-off') . '"><div class="item__bar"><span class="block__type">' . e($label) . '</span>'
        . '<label class="switch switch--sm"><input type="hidden" name="' . e($base) . '[__on]" value="0"><input type="checkbox" name="' . e($base) . '[__on]" value="1"' . ($on ? ' checked' : '') . ' data-block-on><span class="switch__ui"></span><span class="switch__state" data-on="Showing" data-off="Hidden"></span></label>'
        . '<button type="button" data-up title="Move up">↑</button><button type="button" data-down title="Move down">↓</button>'
        . '<button type="button" data-remove class="danger" title="Remove">Remove</button></div>'
        . '<input type="hidden" name="' . e($base) . '[__type]" value="' . e($type) . '">';
    foreach ($schema as $fk => $s) {
        $v = $vals[$fk] ?? ($s['type'] === 'link' ? ['text' => '', 'href' => ''] : ($s['type'] === 'img' ? ['src' => '', 'alt' => ''] : ''));
        $ph = '';
        if ($i === '__i__') {                      // new block: sample text becomes a placeholder, not content
            if (in_array($s['type'], ['line', 'text'], true)) { $ph = (string)$v; $v = ''; }
            elseif ($s['type'] === 'rich') { $ph = BcmsHtml::toText((string)$v); $v = ''; }
            elseif ($s['type'] === 'link') { $ph = (string)($v['text'] ?? ''); $v['text'] = ''; }
            elseif ($s['type'] === 'img') $v['alt'] = '';
        }
        $h .= bcms_field_input($s['type'], $s['label'] ?: BcmsContent::humanize($fk), (string)($s['help'] ?? ''), $v, $base . '[' . $fk . ']', 'bu[' . $k . '][' . $i . '][' . $fk . ']', 'b-' . md5($k . $i . $fk), $ph);
    }
    return $h . '</fieldset>';
}
