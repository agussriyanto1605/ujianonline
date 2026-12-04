<?php
declare(strict_types=1);

/**
 * Sanitizer HTML ringkas untuk kotak soal/materi. Bukan port baris-per-baris dari
 * utils/rich_text.py (HTMLParser custom Python), tetapi memakai DOMDocument dengan
 * whitelist tag/atribut yang setara secara fungsional.
 */
class RichText
{
    private const ALLOWED_TAGS = [
        'p', 'div', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike',
        'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr',
        'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'img',
        'table', 'thead', 'tbody', 'tr', 'th', 'td',
        'video', 'audio', 'source',
        // Multi-bahasa: furigana (Jepang), span ber-lang/dir (Arab RTL, Mandarin, Korea, dll), sub/sup, penanda.
        'ruby', 'rt', 'rp', 'rb', 'span', 'sub', 'sup', 'small', 'mark', 'bdi', 'bdo', 'abbr',
    ];
    private const GLOBAL_ATTRS = ['lang', 'dir'];
    private const ALLOWED_ATTRS = [
        'a' => ['href'], 'img' => ['src', 'alt'],
        'video' => ['controls'], 'audio' => ['controls'],
        'source' => ['src', 'type'], 'div' => ['style'], 'p' => ['style'],
    ];

    /**
     * Rumus LaTeX ($..$, $$..$$, \(..\), \[..\]) dilindungi dari parser HTML dan nl2br:
     * tanda < > & di dalam rumus (mis. $a<b$) tidak dianggap tag, dan baris baru di dalam rumus tidak diubah.
     * Teks rumus di-escape saat dikembalikan; KaTeX di browser membacanya sebagai teks biasa.
     */
    private const MATH_RE = '/\$\$(.+?)\$\$|\x5C\[(.+?)\x5C\]|\x5C\((.+?)\x5C\)|(?<![\x5C$])\$(?![\s$])((?:[^$\x5C\n]|\x5C.)+?)(?<![\s\x5C])\$(?!\d)/su';

    /** @return array{0:string,1:array<int,string>} */
    private static function protectMath(string $value): array
    {
        $store = [];
        $out = preg_replace_callback(self::MATH_RE, function (array $m) use (&$store): string {
            $store[] = $m[0];
            return 'RZQMATHPH' . (count($store) - 1) . 'XEND';
        }, $value);
        return [$out ?? $value, $store];
    }

    private static function restoreMath(string $html, array $store): string
    {
        if (!$store) return $html;
        return preg_replace_callback('/RZQMATHPH(\d+)XEND/', fn (array $m) => e(html_entity_decode($store[(int) $m[1]] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')), $html) ?? $html;
    }

    /** Teks polos untuk ringkasan/daftar/ekspor: tag dibuang dan entitas (&amp; &lt; ...) didekode. Bungkus dengan e() saat ditampilkan. */
    public static function plain(?string $html): string
    {
        return html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function sanitize(?string $raw): string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return '';
        }
        [$value, $mathStore] = self::protectMath($value);
        if (!preg_match('/<\/?[A-Za-z][^>]*>/', $value)) {
            // Teks yang sudah pernah disanitasi (tersimpan sebagai &amp; dst.) didekode dulu agar tidak ter-escape dua kali.
            return self::restoreMath(nl2br(e(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')), false), $mathStore);
        }

        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="__root">' . $value . '</div>');
        libxml_clear_errors();
        $root = $doc->getElementById('__root');
        if (!$root) {
            return '';
        }
        $out = self::restoreMath(self::renderChildren($root), $mathStore);
        return trim($out) === '' ? '' : $out;
    }

    private static function renderChildren(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::renderNode($child);
        }
        return $out;
    }

    private static function renderNode(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return e($node->textContent);
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }
        /** @var DOMElement $node */
        $tag = strtolower($node->tagName);
        if (!in_array($tag, self::ALLOWED_TAGS, true)) {
            return self::renderChildren($node); // buang tag berbahaya, simpan isinya
        }
        $attrs = '';
        foreach (self::ALLOWED_ATTRS[$tag] ?? [] as $name) {
            if ($node->hasAttribute($name)) {
                $value = $node->getAttribute($name);
                if ($name === 'href') {
                    $value = self::safeHref($value);
                    if ($value === null) continue;
                }
                if ($name === 'src') {
                    $value = self::safeSrc($value);
                    if ($value === null) continue;
                }
                $attrs .= ' ' . $name . '="' . e($value) . '"';
            }
        }
        foreach (self::GLOBAL_ATTRS as $g) {
            if (!$node->hasAttribute($g)) continue;
            $gv = trim($node->getAttribute($g));
            if ($g === 'dir' && in_array(strtolower($gv), ['ltr', 'rtl', 'auto'], true)) $attrs .= ' dir="' . strtolower($gv) . '"';
            if ($g === 'lang' && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $gv)) $attrs .= ' lang="' . e($gv) . '"';
        }
        $void = in_array($tag, ['br', 'hr', 'img', 'source'], true);
        if ($void) {
            return "<{$tag}{$attrs}>";
        }
        return "<{$tag}{$attrs}>" . self::renderChildren($node) . "</{$tag}>";
    }

    private static function safeHref(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match('#^(/|#|mailto:)#i', $value)) return $value;
        if (preg_match('#^https?://#i', $value)) return $value;
        return null;
    }

    private static function safeSrc(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        // gambar/inline media selalu dari upload aplikasi sendiri (path relatif) atau http(s).
        if (preg_match('#^(/|https?://)#i', $value)) return $value;
        return null;
    }
}
