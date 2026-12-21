<?php
/**
 * Content model: discovers editable fields from data-cms-* markup in the
 * site's HTML pages and writes edited values back into those pages.
 *
 * Markup:
 *   data-cms="key"            text (data-cms-type="line" | "text" (default) | "rich")
 *   data-cms-link="key"       <a>: link text + URL
 *   data-cms-img="key"        <img> or <picture>: image + alt text
 *   data-cms-toggle="key"     show/hide any element (uses the hidden attribute)
 *   data-cms-list="key"       repeatable list; children marked data-cms-item,
 *                             fields inside items use the same attributes
 *   data-cms-label / data-cms-help    friendly label / hint in the editor
 *   data-cms-group="Name"     on a section: groups its fields in the editor
 */
defined('BCMS') || exit;

final class BcmsContent
{
    const KINDS = ['data-cms' => 'text', 'data-cms-link' => 'link', 'data-cms-img' => 'img', 'data-cms-toggle' => 'toggle', 'data-cms-list' => 'list', 'data-cms-blocks' => 'blocks'];
    const KEY_RE = '/^[A-Za-z0-9_.\-]{1,64}$/';

    private $root; private $pages; private $protoDir; private $starterFile; private $defs = null; private $blockLink;

    public function __construct(string $siteRoot, array $pages, string $protoDir, string $starterFile = '', string $blockLink = '#contact')
    {
        $this->blockLink = $blockLink;
        $this->root = rtrim(str_replace('\\', '/', $siteRoot), '/');
        $this->pages = $pages;
        $this->protoDir = $protoDir;
        $this->starterFile = $starterFile;
    }

    /** Nearest ancestor that is a list or block zone. */
    public static function containerOf(BcmsHtml $doc, int $i): ?int
    {
        $p = $doc->els[$i]['parent'];
        while ($p !== null) {
            $a = $doc->els[$p]['attrs'];
            if (isset($a['data-cms-list']) || isset($a['data-cms-blocks'])) return $p;
            $p = $doc->els[$p]['parent'];
        }
        return null;
    }
    public static function inTemplate(BcmsHtml $doc, int $i): bool
    {
        $p = $i;
        while (($p = $doc->els[$p]['parent']) !== null) if ($doc->els[$p]['name'] === 'template') return true;
        return false;
    }

    /**
     * Block types: <template data-cms-block="name" data-cms-label="..."> in the starter
     * file and in the site's pages (a page's template overrides a starter one of the same name).
     */
    public function blockDefs(): array
    {
        if ($this->defs !== null) return $this->defs;
        $defs = [];
        $sources = [];
        if ($this->starterFile !== '' && is_file($this->starterFile)) {
            // starter buttons point at the site's own contact/quote section
            $sources['starter'] = str_replace('href="#contact"', 'href="' . BcmsHtml::escAttr($this->blockLink) . '"', file_get_contents($this->starterFile));
        }
        foreach ($this->pages as $p) if (is_file($this->pagePath($p))) $sources[$p] = file_get_contents($this->pagePath($p));
        foreach ($sources as $from => $src) {
            $d = new BcmsHtml($src);
            foreach ($d->els as $i => $el) {
                if ($el['name'] !== 'template' || !isset($el['attrs']['data-cms-block'])) continue;
                $name = trim($el['attrs']['data-cms-block']['v']);
                $html = trim($d->inner($i));
                if (!preg_match(self::KEY_RE, $name) || $html === '' || $html[0] !== '<') continue;
                [$schema, $proto] = self::readItem($html);
                $defs[$name] = [
                    'label' => $d->attr($i, 'data-cms-label') ?: self::humanize($name),
                    'help' => (string)$d->attr($i, 'data-cms-help'),
                    'html' => $html, 'schema' => $schema, 'proto' => $proto, 'from' => $from,
                ];
            }
        }
        return $this->defs = $defs;
    }

    /** Block instances directly inside zone $z. */
    public static function zoneItems(BcmsHtml $doc, int $z): array
    {
        $out = [];
        foreach ($doc->els as $i => $el) {
            if (isset($el['attrs']['data-cms-block-type']) && self::containerOf($doc, $i) === $z && $doc->ancestorWith($i, 'data-cms-block-type') === null) $out[] = $i;
        }
        return $out;
    }

    public function pages(): array { return $this->pages; }
    public function pagePath(string $page): string { return $this->root . '/' . $page; }

    /** Hash of all page files, to detect edits made outside the editor between load and save. */
    public function stateHash(): string
    {
        $h = '';
        foreach ($this->pages as $p) { $f = $this->pagePath($p); $h .= $p . ':' . (is_file($f) ? sha1_file($f) : '-') . ';'; }
        return sha1($h);
    }

    /** Fields inside $doc whose nearest list ancestor is $scope (null = top level). */
    public static function fieldsIn(BcmsHtml $doc, ?int $scope = null): array
    {
        $out = [];
        foreach ($doc->els as $i => $el) {
            foreach (self::KINDS as $attr => $kind) {
                if (!isset($el['attrs'][$attr])) continue;
                $key = trim($el['attrs'][$attr]['v']);
                if ($key === '' || !preg_match(self::KEY_RE, $key)) continue;
                if (self::containerOf($doc, $i) !== $scope) continue;
                if (self::inTemplate($doc, $i)) continue;              // block definitions are not live fields
                if ($scope !== null && !$doc->isDescendant($i, $scope)) continue;
                $type = $kind;
                if ($kind === 'text') {
                    $t = strtolower((string)$doc->attr($i, 'data-cms-type'));
                    $type = in_array($t, ['line', 'text', 'rich'], true) ? $t : (preg_match('/^h[1-6]$|^(span|a|button|strong|em|label|small|b|summary|dt|th|caption|figcaption)$/', $el['name']) ? 'line' : 'text');
                }
                $out[] = ['key' => $key, 'type' => $type, 'idx' => $i];
            }
        }
        return $out;
    }

    public static function readField(BcmsHtml $doc, array $f)
    {
        $i = $f['idx'];
        switch ($f['type']) {
            case 'line': case 'text': return BcmsHtml::toText($doc->inner($i));
            case 'rich': return trim(str_replace(["\r\n", "\r"], "\n", $doc->inner($i)));
            case 'link': return ['text' => BcmsHtml::toText($doc->inner($i)), 'href' => (string)$doc->attr($i, 'href')];
            case 'toggle': return !$doc->has($i, 'hidden');
            case 'img':
                $img = $doc->els[$i]['name'] === 'img' ? $i : $doc->findDescendant($i, 'img');
                return ['src' => $img === null ? '' : (string)$doc->attr($img, 'src'), 'alt' => $img === null ? '' : (string)$doc->attr($img, 'alt')];
        }
        return null;
    }

    /** Edits that write $value into field $f. Values must already be sanitised. */
    public static function fieldEdits(BcmsHtml $doc, array $f, $value): array
    {
        $i = $f['idx'];
        switch ($f['type']) {
            case 'line': return [$doc->innerEdit($i, BcmsHtml::fromText((string)$value, false))];
            case 'text': return [$doc->innerEdit($i, BcmsHtml::fromText((string)$value, true))];
            case 'rich': return [$doc->innerEdit($i, (string)$value)];
            case 'toggle': return [$doc->openTagEdit($i, ['hidden' => $value ? null : true])];
            case 'link':
                return [
                    $doc->openTagEdit($i, ['href' => $value['href']]),
                    $doc->innerEdit($i, BcmsHtml::fromText($value['text'], false)),
                ];
            case 'img':
                $el = $doc->els[$i];
                // Only drop srcset/sizes/<source> alternates when the photo itself changes,
                // so an alt-text-only edit keeps the responsive image sizes.
                $srcChanged = $value['src'] !== self::readField($doc, $f)['src'];
                $attrs = ['src' => $value['src'], 'alt' => $value['alt']];
                if ($srcChanged) { $attrs['srcset'] = null; $attrs['sizes'] = null; }
                if ($el['name'] === 'img') {
                    return [$doc->openTagEdit($i, $attrs)];
                }
                $img = $doc->findDescendant($i, 'img');
                if ($img === null) return [];
                $edits = [$doc->openTagEdit($img, $attrs)];
                // <picture>: drop <source> alternates so the new image is what shows everywhere
                if ($srcChanged) {
                    foreach ($doc->els as $j => $c) {
                        if ($c['name'] === 'source' && $c['parent'] === $i) $edits[] = [$c['start'], $c['end'], ''];
                    }
                }
                return $edits;
        }
        return [];
    }

    /** Items of list container $c: [idx, ...] */
    public static function listItems(BcmsHtml $doc, int $c): array
    {
        $items = [];
        foreach ($doc->els as $i => $el) {
            if (isset($el['attrs']['data-cms-item']) && self::containerOf($doc, $i) === $c && $doc->ancestorWith($i, 'data-cms-item') === null) $items[] = $i;
        }
        return $items;
    }

    private function protoFile(string $key): string { return $this->protoDir . '/list-' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.html.php'; }

    private function saveProto(string $key, string $html): void
    {
        $f = $this->protoFile($key);
        $data = "<?php exit; ?>\n" . $html;
        if (!is_file($f) || file_get_contents($f) !== $data) bcms_write_atomic($f, $data);
    }
    private function loadProto(string $key): ?string
    {
        $f = $this->protoFile($key);
        if (!is_file($f)) return null;
        $d = file_get_contents($f);
        return substr($d, strpos($d, "\n") + 1);
    }

    /** Parse a list item snippet into [schema, values]. */
    private static function readItem(string $html): array
    {
        $d = new BcmsHtml($html);
        $schema = []; $vals = [];
        foreach (self::fieldsIn($d, null) as $f) {
            if (isset($schema[$f['key']])) continue;
            $schema[$f['key']] = ['type' => $f['type'], 'label' => $d->attr($f['idx'], 'data-cms-label'), 'help' => $d->attr($f['idx'], 'data-cms-help')];
            $vals[$f['key']] = self::readField($d, $f);
        }
        return [$schema, $vals];
    }

    /**
     * Discover every field across all pages.
     * Returns ordered map key => [type,label,help,group,pages[],value, (list) schema,items]
     */
    public function scan(): array
    {
        $fields = [];
        foreach ($this->pages as $page) {
            $file = $this->pagePath($page);
            if (!is_file($file)) continue;
            $doc = new BcmsHtml(file_get_contents($file));
            foreach (self::fieldsIn($doc, null) as $f) {
                $k = $f['key'];
                if (isset($fields[$k])) {
                    if (!in_array($page, $fields[$k]['pages'], true)) $fields[$k]['pages'][] = $page;
                    continue;
                }
                $i = $f['idx'];
                $grpIdx = $doc->has($i, 'data-cms-group') ? $i : $doc->ancestorWith($i, 'data-cms-group');
                $group = $grpIdx !== null ? $doc->attr($grpIdx, 'data-cms-group') : null;
                if ($group === null) {
                    $p = $doc->els[$i]['parent'];
                    while ($p !== null && !in_array($doc->els[$p]['name'], ['section','header','footer','nav','main','aside'], true)) $p = $doc->els[$p]['parent'];
                    $group = $p !== null ? self::humanize((string)($doc->attr($p, 'id') ?: $doc->els[$p]['name'])) : 'General';
                }
                $entry = [
                    'type' => $f['type'],
                    'label' => $doc->attr($i, 'data-cms-label') ?: self::humanize($k),
                    'help' => (string)$doc->attr($i, 'data-cms-help'),
                    'group' => $group,
                    'pages' => [$page],
                    'page' => $page,
                ];
                if ($f['type'] === 'list') {
                    $items = self::listItems($doc, $i);
                    $proto = $items ? $doc->outer($items[0]) : $this->loadProto($k);
                    if ($items) $this->saveProto($k, $proto);
                    $entry['schema'] = $proto ? self::readItem($proto)[0] : [];
                    $entry['proto'] = $proto ? self::readItem($proto)[1] : [];
                    $entry['value'] = [];
                    foreach ($items as $it) $entry['value'][] = self::readItem($doc->outer($it))[1];
                } elseif ($f['type'] === 'blocks') {
                    $defs = $this->blockDefs();
                    $allow = array_values(array_filter(array_map('trim', explode(',', (string)$doc->attr($i, 'data-cms-allow')))));
                    $entry['allow'] = $allow ? array_values(array_intersect($allow, array_keys($defs))) : array_keys($defs);
                    $entry['schemas'] = []; $entry['labels'] = []; $entry['protos'] = [];
                    foreach ($entry['allow'] as $t) { $entry['schemas'][$t] = $defs[$t]['schema']; $entry['labels'][$t] = $defs[$t]['label']; $entry['protos'][$t] = $defs[$t]['proto']; }
                    $entry['value'] = [];
                    foreach (self::zoneItems($doc, $i) as $it) {
                        $t = (string)$doc->attr($it, 'data-cms-block-type');
                        [$schema, $vals] = self::readItem($doc->outer($it));
                        if (!isset($entry['schemas'][$t])) {       // template gone or not allowed: still editable from its own markup
                            $entry['schemas'][$t] = $defs[$t]['schema'] ?? $schema;
                            $entry['labels'][$t] = $defs[$t]['label'] ?? self::humanize($t);
                            $entry['protos'][$t] = $defs[$t]['proto'] ?? $vals;
                            if (!isset($defs[$t])) $this->saveProto('block-' . $t, $doc->outer($it));
                        }
                        foreach ($vals as $vk => $vv) if (is_array($vv) && isset($vv['src'])) $vals[$vk]['src'] = self::toRootRel($page, $vv['src']);
                        $entry['value'][] = ['type' => $t, 'on' => !$doc->has($it, 'hidden'), 'v' => $vals];
                    }
                } else {
                    $entry['value'] = self::readField($doc, $f);
                    if ($f['type'] === 'img') $entry['value']['src'] = self::toRootRel($page, $entry['value']['src']);
                }
                $fields[$k] = $entry;
            }
        }
        return $fields;
    }

    /** Write all values into the pages. Returns [changedPages => originalContents]. */
    public function write(array $values): array
    {
        $changed = [];
        foreach ($this->pages as $page) {
            $file = $this->pagePath($page);
            if (!is_file($file)) continue;
            $orig = file_get_contents($file);
            $doc = new BcmsHtml($orig);
            $edits = [];
            foreach (self::fieldsIn($doc, null) as $f) {
                if (!array_key_exists($f['key'], $values)) continue;
                $v = $values[$f['key']];
                if ($f['type'] === 'list') {
                    $edits[] = $this->listEdit($doc, $f['idx'], $f['key'], $v, $page);
                    continue;
                }
                if ($f['type'] === 'blocks') {
                    $edits[] = $this->blocksEdit($doc, $f['idx'], $v, $page);
                    continue;
                }
                if ($f['type'] === 'img') $v['src'] = self::fromRootRel($page, $v['src']);
                foreach (self::fieldEdits($doc, $f, $v) as $e) $edits[] = $e;
            }
            if (!$edits) continue;
            $new = BcmsHtml::apply($orig, $edits);
            if ($new !== $orig) $changed[$page] = ['old' => $orig, 'new' => $new];
        }
        return $changed;
    }

    /** Whitespace around/between existing children, so rebuilt containers keep their indentation. */
    private static function spacing(BcmsHtml $doc, int $c, array $its): array
    {
        $cont = $doc->els[$c];
        if ($its) {
            $first = $doc->els[$its[0]]; $last = $doc->els[end($its)];
            $lead = substr($doc->src, $cont['innerStart'], $first['start'] - $cont['innerStart']);
            $tail = substr($doc->src, $last['end'], $cont['innerEnd'] - $last['end']);
            $sep = count($its) > 1 ? substr($doc->src, $first['end'], $doc->els[$its[1]]['start'] - $first['end']) : $lead;
            if (trim(strip_tags($sep)) !== '' || preg_match('/<(?!!--)/', $sep)) $sep = $lead;
        } else {
            $inner = $doc->inner($c);
            $nl = strrpos(substr($doc->src, 0, $cont['start']), "\n");
            $indent = $nl === false ? '' : preg_replace('/\S.*$/s', '', substr($doc->src, $nl + 1, $cont['start'] - $nl - 1));
            if (trim($inner) === '') return ["\n" . $indent . '  ', "\n" . $indent . '  ', "\n" . $indent];
            $lead = preg_match('/^\s*/', $inner, $m) ? $m[0] : "\n";
            if ($lead === '') $lead = "\n";
            $sep = $lead;
            $tail = preg_match('/\s*$/', $inner, $m) ? $m[0] : '';
        }
        if (preg_match('/[^\s]/', $lead)) $lead = preg_match('/\s*$/', $lead, $m) ? $m[0] : '';
        return [$lead, $sep, $tail];
    }

    /** Fill a snippet's fields with values. */
    private static function render(string $proto, array $vals, string $page): string
    {
        $d = new BcmsHtml($proto);
        $edits = [];
        foreach (self::fieldsIn($d, null) as $f) {
            if (!array_key_exists($f['key'], $vals)) continue;
            $v = $vals[$f['key']];
            if ($f['type'] === 'img') $v['src'] = self::fromRootRel($page, $v['src']);
            foreach (self::fieldEdits($d, $f, $v) as $e) $edits[] = $e;
        }
        return BcmsHtml::apply($proto, $edits);
    }

    private function listEdit(BcmsHtml $doc, int $c, string $key, array $items, string $page): array
    {
        $cont = $doc->els[$c];
        $its = self::listItems($doc, $c);
        $proto = $its ? $doc->outer($its[0]) : $this->loadProto($key);
        if ($proto === null) return [$cont['innerStart'], $cont['innerStart'], ''];
        [$lead, $sep, $tail] = self::spacing($doc, $c, $its);
        $parts = [];
        foreach ($items as $vals) $parts[] = self::render($proto, $vals, $page);
        $html = $parts ? $lead . implode($sep, $parts) . $tail : ($tail !== '' ? $tail : "\n");
        return [$cont['innerStart'], $cont['innerEnd'], $html];
    }

    /** Re-indent a template snippet (lines 2..n) to sit under $indent. */
    private static function reindent(string $html, string $indent): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $html));
        if (count($lines) < 2) return $html;
        $min = null;
        foreach (array_slice($lines, 1) as $l) {
            if (trim($l) === '') continue;
            $w = strlen($l) - strlen(ltrim($l, " \t"));
            $min = $min === null ? $w : min($min, $w);
        }
        // the closing line of the root usually has the smallest indent; it should line up with the opening tag
        foreach ($lines as $n => $l) if ($n > 0) $lines[$n] = $indent . substr($l, min((int)$min, strlen($l) - strlen(ltrim($l, " \t"))));
        return implode("\n", $lines);
    }

    /** Rebuild a block zone. $items: [['type'=>, 'on'=>bool, 'v'=>[...]], ...] */
    private function blocksEdit(BcmsHtml $doc, int $z, array $items, string $page): array
    {
        $cont = $doc->els[$z];
        $its = self::zoneItems($doc, $z);
        $existing = [];
        foreach ($its as $it) { $t = (string)$doc->attr($it, 'data-cms-block-type'); if (!isset($existing[$t])) $existing[$t] = $doc->outer($it); }
        $defs = $this->blockDefs();
        [$lead, $sep, $tail] = self::spacing($doc, $z, $its);
        $parts = [];
        foreach ($items as $b) {
            $t = $b['type'];
            $proto = $defs[$t]['html'] ?? ($existing[$t] ?? $this->loadProto('block-' . $t));
            if ($proto === null) continue;
            $pd = new BcmsHtml($proto);
            $root = null;
            foreach ($pd->els as $j => $el) if ($el['parent'] === null) { $root = $j; break; }
            if ($root === null) continue;
            $proto = BcmsHtml::apply($proto, [$pd->openTagEdit($root, ['data-cms-block-type' => $t, 'hidden' => $b['on'] ? null : true])]);
            $proto = self::reindent($proto, (string)substr($lead, strrpos("\n" . $lead, "\n")));
            $parts[] = self::render($proto, $b['v'], $page);
        }
        $html = $parts ? $lead . implode($sep, $parts) . $tail : '';
        return [$cont['innerStart'], $cont['innerEnd'], $html];
    }

    /* ---- path helpers: images are stored site-root-relative internally ---- */
    private static function isAbs(string $u): bool { return (bool)preg_match('#^([a-z][a-z0-9+.\-]*:|//|/)#i', $u); }
    public static function toRootRel(string $page, string $src): string
    {
        if ($src === '' || self::isAbs($src)) return $src;
        $dir = trim(str_replace('\\', '/', dirname($page)), './');
        return self::normalize(($dir === '' ? '' : $dir . '/') . $src);
    }
    public static function fromRootRel(string $page, string $src): string
    {
        if ($src === '' || self::isAbs($src)) return $src;
        $dir = trim(str_replace('\\', '/', dirname($page)), './');
        if ($dir === '') return $src;
        return str_repeat('../', substr_count($dir, '/') + 1) . $src;
    }
    private static function normalize(string $p): string
    {
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') { array_pop($out); continue; }
            $out[] = $seg;
        }
        return implode('/', $out);
    }
    public static function humanize(string $k): string
    {
        $k = trim(preg_replace('/[_\-.]+/', ' ', $k));
        return $k === '' ? 'Untitled' : ucfirst($k);
    }
}
