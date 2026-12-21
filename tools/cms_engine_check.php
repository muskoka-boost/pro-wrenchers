<?php
// Site-specific CMS engine checks for Pro Wrenchers: php tools/cms_engine_check.php
define('BCMS', 1);
$lib = __DIR__ . '/../admin/lib';
require $lib . '/core.php'; require $lib . '/html.php'; require $lib . '/sanitize.php'; require $lib . '/content.php';
$root = realpath(__DIR__ . '/..');
$proto = sys_get_temp_dir() . '/pw-proto-' . getmypid(); @mkdir($proto);
$c = new BcmsContent($root, ['index.html'], $proto);
$fails = 0;
function ok($cond, $msg) { global $fails; echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n"; if (!$cond) $fails++; }
$f = $c->scan();
ok(count($f) >= 30, 'found ' . count($f) . ' editable fields');
ok($f['banner_on']['value'] === false, 'announcement banner hidden by default');
ok($f['faqs']['type'] === 'list' && count($f['faqs']['value']) === 4, '4 FAQ items read');
ok($f['services']['type'] === 'list' && count($f['services']['value']) === 4, '4 service items read');
ok($f['hours']['value'][0]['days'] === 'Monday – Friday', 'hours list read');
ok($f['hero_photo']['value']['src'] === 'assets/img/hero-shop-2000.webp?v=2', 'hero picture read');
ok(isset($f['main']) && $f['main']['type'] === 'blocks', 'content-blocks zone present');
ok(strpos($f['phone']['value']['href'], 'tel:+1705') === 0, 'phone link read');
$orig = file_get_contents("$root/index.html");
$same = []; foreach ($f as $k => $v) $same[$k] = $v['value'];
$ch = $c->write($same);
$identical = !$ch || $ch['index.html']['new'] === $orig;
if (!$identical) {
  $a = explode("\n", $orig); $b = explode("\n", $ch['index.html']['new']);
  foreach ($a as $i => $line) if (($b[$i] ?? null) !== $line) { echo "  line " . ($i+1) . " differs\n  OLD: " . substr($line, 0, 300) . "\n  NEW: " . substr($b[$i] ?? '', 0, 300) . "\n"; }
}
ok($identical, 'saving unchanged values leaves the page byte-identical');
$edit = $same; $edit['hero_title'] = 'Test <script>x</script> & title';
$ch = $c->write($edit); $new = $ch['index.html']['new'] ?? '';
ok(strpos($new, '<script>x</script>') === false && strpos($new, '&lt;script&gt;') !== false, 'edited text is escaped');
ok(substr_count($new, 'data-cms="hero_title"') === 1 && strlen($new) - strlen($orig) < 200, 'only the edited field changed');
$swap = $same; $swap['hero_photo'] = ['src' => 'uploads/cms/new.jpg', 'alt' => 'New photo'];
$ch = $c->write($swap); $new = $ch['index.html']['new'] ?? '';
ok(strpos($new, 'uploads/cms/new.jpg') !== false && strpos($new, 'hero-shop-800.webp') === false, 'swapping the hero photo drops the old srcset');
$alt = $same; $alt['hero_photo'] = ['src' => $same['hero_photo']['src'], 'alt' => 'Edited alt'];
$ch = $c->write($alt); $new = $ch['index.html']['new'] ?? '';
ok(strpos($new, 'Edited alt') !== false && strpos($new, 'hero-shop-800.webp') !== false, 'alt-only edit keeps the responsive srcset');
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit($fails ? 1 : 0);
