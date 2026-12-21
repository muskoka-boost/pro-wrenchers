<?php
/**
 * Lossless HTML scanner/editor.
 * Finds elements and their byte offsets without re-serialising the document,
 * so edits only touch the exact bytes we change. The rest of the file stays
 * byte-for-byte identical.
 */
defined('BCMS') || exit;

final class BcmsHtml
{
    const VOID = ['area','base','br','col','embed','hr','img','input','link','meta','source','track','wbr','param','keygen'];
    const RAW  = ['script','style','textarea','title','xmp'];
    const OPEN_RE = '/<([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/A';
    const ATTR_RE = '/\s+([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';

    /** @var string */ public $src;
    /** @var array  */ public $els = [];

    public function __construct(string $src)
    {
        $this->src = $src;
        $this->parse();
    }

    private function parse(): void
    {
        $s = $this->src; $n = strlen($s); $i = 0; $stack = [];
        while (($lt = strpos($s, '<', $i)) !== false) {
            $next = $s[$lt + 1] ?? '';
            if (substr($s, $lt, 4) === '<!--') {
                $e = strpos($s, '-->', $lt + 4);
                $i = $e === false ? $n : $e + 3; continue;
            }
            if ($next === '!' || $next === '?') {
                $e = strpos($s, '>', $lt);
                $i = $e === false ? $n : $e + 1; continue;
            }
            if ($next === '/') {
                if (preg_match('/<\/([a-zA-Z][a-zA-Z0-9:-]*)\s*>/A', $s, $m, 0, $lt)) {
                    $name = strtolower($m[1]);
                    for ($k = count($stack) - 1; $k >= 0; $k--) {
                        if ($this->els[$stack[$k]]['name'] === $name) break;
                    }
                    if ($k >= 0) {
                        while (count($stack) - 1 > $k) {          // implicitly closed children
                            $idx = array_pop($stack);
                            $this->els[$idx]['innerEnd'] = $lt;
                            $this->els[$idx]['end'] = $lt;
                        }
                        $idx = array_pop($stack);
                        $this->els[$idx]['innerEnd'] = $lt;
                        $this->els[$idx]['end'] = $lt + strlen($m[0]);
                    }
                    $i = $lt + strlen($m[0]); continue;
                }
                $i = $lt + 1; continue;
            }
            if (!preg_match(self::OPEN_RE, $s, $m, 0, $lt)) { $i = $lt + 1; continue; }

            $name = strtolower($m[1]);
            $openEnd = $lt + strlen($m[0]);
            $attrs = [];
            $attrBase = $lt + 1 + strlen($m[1]);
            if ($m[2] !== '' && preg_match_all(self::ATTR_RE, $m[2], $am, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($am as $a) {
                    $an = strtolower($a[1][0]);
                    if (isset($attrs[$an])) continue;
                    $raw = null;
                    foreach ([2, 3, 4] as $g) { if (isset($a[$g]) && $a[$g][1] >= 0) { $raw = $a[$g][0]; break; } }
                    $attrs[$an] = [
                        'v' => $raw === null ? '' : html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'bool' => $raw === null,
                        's' => $attrBase + $a[0][1],
                        'e' => $attrBase + $a[0][1] + strlen($a[0][0]),
                    ];
                }
            }
            $el = [
                'name' => $name, 'start' => $lt, 'openEnd' => $openEnd,
                'innerStart' => $openEnd, 'innerEnd' => $openEnd, 'end' => $openEnd,
                'attrs' => $attrs, 'parent' => $stack ? end($stack) : null,
            ];
            $idx = count($this->els);
            $this->els[] = $el;

            if (in_array($name, self::VOID, true) || $m[3] === '/') { $i = $openEnd; continue; }
            if (in_array($name, self::RAW, true)) {
                if (preg_match('/<\/' . preg_quote($name, '/') . '\s*>/i', $s, $cm, PREG_OFFSET_CAPTURE, $openEnd)) {
                    $this->els[$idx]['innerEnd'] = $cm[0][1];
                    $this->els[$idx]['end'] = $cm[0][1] + strlen($cm[0][0]);
                    $i = $this->els[$idx]['end'];
                } else {
                    $this->els[$idx]['innerEnd'] = $this->els[$idx]['end'] = $n; $i = $n;
                }
                continue;
            }
            $stack[] = $idx;
            $i = $openEnd;
        }
        foreach ($stack as $idx) { $this->els[$idx]['innerEnd'] = $n; $this->els[$idx]['end'] = $n; }
    }

    public function attr(int $idx, string $name): ?string
    {
        $a = $this->els[$idx]['attrs'][strtolower($name)] ?? null;
        return $a === null ? null : $a['v'];
    }
    public function has(int $idx, string $name): bool { return isset($this->els[$idx]['attrs'][strtolower($name)]); }
    public function inner(int $idx): string
    {
        $e = $this->els[$idx];
        return substr($this->src, $e['innerStart'], $e['innerEnd'] - $e['innerStart']);
    }
    public function outer(int $idx): string
    {
        $e = $this->els[$idx];
        return substr($this->src, $e['start'], $e['end'] - $e['start']);
    }

    /** Nearest ancestor (excluding self) that has attribute $attr. */
    public function ancestorWith(int $idx, string $attr): ?int
    {
        $p = $this->els[$idx]['parent'];
        while ($p !== null) {
            if ($this->has($p, $attr)) return $p;
            $p = $this->els[$p]['parent'];
        }
        return null;
    }
    public function isDescendant(int $idx, int $of): bool
    {
        $p = $this->els[$idx]['parent'];
        while ($p !== null) { if ($p === $of) return true; $p = $this->els[$p]['parent']; }
        return false;
    }
    /** First descendant element with tag $name. */
    public function findDescendant(int $idx, string $name): ?int
    {
        $e = $this->els[$idx];
        foreach ($this->els as $j => $c) {
            if ($c['start'] > $e['start'] && $c['end'] <= $e['end'] && $c['name'] === $name) return $j;
        }
        return null;
    }

    /**
     * Rebuild an element's opening tag with attribute changes.
     * $changes: name => string (set), true (boolean attr), null (remove).
     * Returns an edit [start, end, replacement].
     */
    public function openTagEdit(int $idx, array $changes): array
    {
        $e = $this->els[$idx];
        $tag = substr($this->src, $e['start'], $e['openEnd'] - $e['start']);
        $base = $e['start'];
        $spans = [];
        $append = '';
        foreach ($changes as $name => $val) {
            $name = strtolower($name);
            $new = $val === null ? '' : ($val === true ? ' ' . $name : ' ' . $name . '="' . self::escAttr((string)$val) . '"');
            if (isset($e['attrs'][$name])) {
                $a = $e['attrs'][$name];
                $spans[] = [$a['s'] - $base, $a['e'] - $base, $new];
            } elseif ($val !== null) {
                $append .= $new;
            }
        }
        usort($spans, function ($x, $y) { return $y[0] <=> $x[0]; });
        foreach ($spans as $sp) $tag = substr($tag, 0, $sp[0]) . $sp[2] . substr($tag, $sp[1]);
        if ($append !== '') {
            if (preg_match('/\s*\/?>$/', $tag, $mm, PREG_OFFSET_CAPTURE)) {
                $tag = substr($tag, 0, $mm[0][1]) . $append . $mm[0][0];
            }
        }
        return [$e['start'], $e['openEnd'], $tag];
    }

    public function innerEdit(int $idx, string $html): array
    {
        $e = $this->els[$idx];
        return [$e['innerStart'], $e['innerEnd'], $html];
    }

    /** Apply non-overlapping edits and return the new source. */
    public static function apply(string $src, array $edits): string
    {
        usort($edits, function ($a, $b) { return $b[0] <=> $a[0]; });
        $lastStart = PHP_INT_MAX;
        foreach ($edits as $ed) {
            if ($ed[1] > $lastStart) throw new RuntimeException('Overlapping edits');
            $src = substr($src, 0, $ed[0]) . $ed[2] . substr($src, $ed[1]);
            $lastStart = $ed[0];
        }
        return $src;
    }

    public static function escAttr(string $v): string { return htmlspecialchars($v, ENT_COMPAT | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'); }
    public static function escText(string $v): string { return htmlspecialchars($v, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'); }

    /** Inner HTML -> plain text (br => newline, whitespace collapsed). */
    public static function toText(string $html): string
    {
        $t = preg_replace('/<br\s*\/?>/i', "\x01", $html);
        $t = preg_replace('/<!--.*?-->/s', '', $t);
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/[ \t\r\n\f]+/u', ' ', $t);
        $t = preg_replace('/ ?\x01 ?/', "\n", $t);
        return trim($t);
    }
    /** Plain text -> safe inner HTML. */
    public static function fromText(string $text, bool $multiline = true): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text));
        if (!$multiline) $text = preg_replace('/\s*\n\s*/', ' ', $text);
        $parts = array_map([self::class, 'escText'], explode("\n", $text));
        return implode('<br>', $parts);
    }
}
