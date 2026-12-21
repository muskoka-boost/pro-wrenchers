<?php
/** Image uploads and page revisions. */
defined('BCMS') || exit;

class BcmsUserError extends RuntimeException
{
    /** Form input name the error is about, so the editor can point at it. */
    public $field = '';
    public function __construct(string $msg, string $field = '')
    {
        parent::__construct($msg);
        $this->field = $field;
    }
}

final class BcmsUpload
{
    const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    /** Make sure the upload folder exists and can never execute scripts. */
    public static function ensureDir(): string
    {
        $cfg = bcms_config();
        $rel = trim(str_replace('\\', '/', $cfg['upload_dir']), '/');
        if (!preg_match('#^[A-Za-z0-9_\-/]+$#', $rel) || strpos($rel, '..') !== false) throw new RuntimeException('Bad upload_dir');
        $dir = $cfg['site_root'] . '/' . $rel;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new BcmsUserError('The upload folder could not be created. Check folder permissions.');
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "# Site editor uploads: images only, never run code\nOptions -Indexes -ExecCGI\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .pl .py .cgi .shtml\nRemoveType .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n<FilesMatch \"(?i)\\.(php\\d?|phtml|phar|pl|py|cgi|sh|shtml|htaccess|svg|html?|js)$\">\n  Require all denied\n</FilesMatch>\n<IfModule mod_headers.c>\n  Header set X-Content-Type-Options nosniff\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
        return $rel;
    }

    /** @return string site-root-relative path of the stored image */
    public static function store(array $f): string
    {
        $cfg = bcms_config();
        $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new BcmsUserError('That image is too large. Please use one under ' . $cfg['max_upload_mb'] . ' MB.');
        if ($err !== UPLOAD_ERR_OK) throw new BcmsUserError('The image didn\'t upload (error ' . (int)$err . '). Please try again.');
        if (!is_uploaded_file($f['tmp_name'])) throw new BcmsUserError('Upload rejected.');
        if ($f['size'] > $cfg['max_upload_mb'] * 1048576) throw new BcmsUserError('That image is too large. Please use one under ' . $cfg['max_upload_mb'] . ' MB.');

        $info = @getimagesize($f['tmp_name']);
        $mime = $info['mime'] ?? '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            $real = finfo_file($fi, $f['tmp_name']);
            finfo_close($fi);
            if ($real !== $mime) $mime = '';
        }
        if (!isset(self::TYPES[$mime]) || !$info || $info[0] < 1 || $info[1] < 1) throw new BcmsUserError('Please upload a JPG, PNG, WebP or GIF image.');
        if ($info[0] * $info[1] > 50000000) throw new BcmsUserError('That image has too many pixels. Please resize it first.');
        $ext = self::TYPES[$mime];

        $rel = self::ensureDir();
        $base = strtolower(pathinfo((string)($f['name'] ?? 'image'), PATHINFO_FILENAME));
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        $base = substr($base !== '' ? $base : 'image', 0, 40);
        $name = $base . '-' . date('Ymd') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
        $dest = $cfg['site_root'] . '/' . $rel . '/' . $name;

        if (!self::reencode($f['tmp_name'], $dest, $mime, (int)$cfg['max_image_px'])) {
            if ($mime !== 'image/gif' && extension_loaded('gd')) throw new BcmsUserError('That image could not be processed. Try saving it as a JPG.');
            if (!move_uploaded_file($f['tmp_name'], $dest)) throw new BcmsUserError('Could not save the image. Check folder permissions.');
        }
        @chmod($dest, 0644);
        bcms_log('upload', ['file' => $rel . '/' . $name]);
        return $rel . '/' . $name;
    }

    /** Re-encode with GD: strips metadata/payloads, fixes rotation, limits size. */
    private static function reencode(string $src, string $dest, string $mime, int $maxPx): bool
    {
        if (!extension_loaded('gd') || $mime === 'image/gif') return false;
        @ini_set('memory_limit', '512M');
        switch ($mime) {
            case 'image/jpeg': $im = @imagecreatefromjpeg($src); break;
            case 'image/png':  $im = @imagecreatefrompng($src); break;
            case 'image/webp': $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
            default: $im = false;
        }
        if (!$im) return false;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int)(@exif_read_data($src)['Orientation'] ?? 1);
            $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($rot) { $r = imagerotate($im, $rot, 0); if ($r) { imagedestroy($im); $im = $r; } }
        }
        $w = imagesx($im); $h = imagesy($im);
        if ($maxPx > 0 && max($w, $h) > $maxPx) {
            $s = $maxPx / max($w, $h);
            $nw = max(1, (int)round($w * $s)); $nh = max(1, (int)round($h * $s));
            $r = imagecreatetruecolor($nw, $nh);
            if ($mime !== 'image/jpeg') { imagealphablending($r, false); imagesavealpha($r, true); imagefill($r, 0, 0, imagecolorallocatealpha($r, 0, 0, 0, 127)); }
            imagecopyresampled($r, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($im); $im = $r;
        } elseif ($mime !== 'image/jpeg') { imagealphablending($im, false); imagesavealpha($im, true); }
        $ok = false;
        if ($mime === 'image/jpeg') { imageinterlace($im, true); $ok = imagejpeg($im, $dest, 84); }
        elseif ($mime === 'image/png') $ok = imagepng($im, $dest, 7);
        elseif ($mime === 'image/webp' && function_exists('imagewebp')) $ok = imagewebp($im, $dest, 84);
        imagedestroy($im);
        return (bool)$ok;
    }
}

final class BcmsRevisions
{
    private static function dir(): string { return BCMS_DATA . '/revisions'; }

    /** Snapshot the given pages' current contents. $files: page => contents */
    public static function snapshot(array $files, string $note): string
    {
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $d = self::dir() . '/' . $id;
        foreach ($files as $page => $content) bcms_write_atomic($d . '/' . $page . '.php', "<?php http_response_code(404); exit; ?>\n" . $content);
        bcms_write_atomic($d . '/meta.php', "<?php http_response_code(404); exit; ?>\n" . json_encode(['note' => $note, 'pages' => array_keys($files), 'at' => time(), 'by' => $_SESSION['uid'] ?? '']));
        self::prune();
        return $id;
    }

    public static function all(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*/meta.php') ?: [] as $m) {
            $raw = file_get_contents($m);
            $meta = json_decode(substr($raw, strpos($raw, "\n") + 1), true) ?: [];
            $meta['id'] = basename(dirname($m));
            $out[] = $meta;
        }
        usort($out, function ($a, $b) { return strcmp($b['id'], $a['id']); });
        return $out;
    }

    public static function load(string $id): ?array
    {
        if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/', $id)) return null;
        $d = self::dir() . '/' . $id;
        if (!is_file($d . '/meta.php')) return null;
        $raw = file_get_contents($d . '/meta.php');
        $meta = json_decode(substr($raw, strpos($raw, "\n") + 1), true) ?: [];
        $files = [];
        foreach ($meta['pages'] ?? [] as $p) {
            $f = $d . '/' . $p . '.php';
            if (is_file($f)) { $c = file_get_contents($f); $files[$p] = substr($c, strpos($c, "\n") + 1); }
        }
        return ['meta' => $meta, 'files' => $files];
    }

    private static function prune(): void
    {
        $keep = max(5, (int)bcms_config()['revisions_keep']);
        $all = self::all();
        foreach (array_slice($all, $keep) as $r) self::rrmdir(self::dir() . '/' . $r['id']);
    }
    private static function rrmdir(string $d): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }
}
