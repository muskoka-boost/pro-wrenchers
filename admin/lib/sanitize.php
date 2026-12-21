<?php
/** Input sanitising: rich text allowlist, URLs, plain strings. */
defined('BCMS') || exit;

final class BcmsSanitize
{
    const RICH_TAGS = ['strong','b','em','i','u','br','a','p','ul','ol','li'];
    const DROP_WITH_CONTENT = ['script','style','iframe','object','embed','noscript','template','svg','math','form','input','button','select','textarea','head','title','meta','link'];

    /** Strip control chars, keep newlines/tabs. */
    public static function str($v, int $max = 20000): string
    {
        if (!is_string($v)) return '';
        if (!preg_match('//u', $v)) $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
        return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
    }

    /** Safe href: http(s), mailto, tel, anchors and relative paths only. */
    public static function url($v): ?string
    {
        $v = trim(self::str($v, 2000));
        $v = preg_replace('/[\s\x00-\x1F]+/', '', $v);   // "java\nscript:" tricks
        if ($v === '') return '';
        $probe = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $probe = preg_replace('/[\s\x00-\x1F]+/', '', $probe);
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $probe, $m)) {
            if (!in_array(strtolower($m[1]), ['http','https','mailto','tel','sms'], true)) return null;
        }
        if (strpos($probe, '\\') !== false) return null;
        return $v;
    }

    /** Image src: relative path or http(s); no other schemes. */
    public static function imgSrc($v): ?string
    {
        $u = self::url($v);
        if ($u === null || $u === '') return null;
        if (preg_match('/^(mailto|tel|sms):/i', $u)) return null;
        return $u;
    }

    /** Allowlisted inline HTML from the rich-text editor. Output is rebuilt from scratch. */
    public static function rich($html): string
    {
        $html = self::str($html, 50000);
        if (trim($html) === '') return '';
        if (!class_exists('DOMDocument')) return BcmsHtml::fromText(BcmsHtml::toText($html));
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><html><body><div id="bcms-root">' . $html . '</div></body></html>', LIBXML_NONET);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $doc->getElementById('bcms-root');
        if (!$root) return '';
        $out = self::walk($root);
        $out = preg_replace('/(<br>\s*){3,}/', '<br><br>', $out);
        return trim($out);
    }

    private static function walk(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $c) {
            if ($c->nodeType === XML_TEXT_NODE || $c->nodeType === XML_CDATA_SECTION_NODE) {
                $out .= BcmsHtml::escText($c->nodeValue);
                continue;
            }
            if ($c->nodeType !== XML_ELEMENT_NODE) continue;
            $tag = strtolower($c->nodeName);
            if (in_array($tag, self::DROP_WITH_CONTENT, true)) continue;
            if ($tag === 'div') { $inner = self::walk($c); $out .= $inner === '' ? '' : $inner . '<br>'; continue; }
            if (!in_array($tag, self::RICH_TAGS, true)) { $out .= self::walk($c); continue; }
            if ($tag === 'br') { $out .= '<br>'; continue; }
            if ($tag === 'b') $tag = 'strong';
            if ($tag === 'i') $tag = 'em';
            $attrs = '';
            if ($tag === 'a') {
                $href = self::url($c->getAttribute('href'));
                if ($href === null || $href === '') { $out .= self::walk($c); continue; }
                $attrs = ' href="' . BcmsHtml::escAttr($href) . '"';
                if ($c->getAttribute('target') === '_blank' || preg_match('/^https?:/i', $href)) {
                    $attrs .= ' target="_blank" rel="noopener"';
                }
            }
            $out .= '<' . $tag . $attrs . '>' . self::walk($c) . '</' . $tag . '>';
        }
        return $out;
    }
}
