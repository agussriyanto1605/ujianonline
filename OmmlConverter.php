<?php
declare(strict_types=1);

/**
 * Konversi persamaan Word (OMML, <m:oMath>) menjadi LaTeX.
 * Dipakai oleh DocxImporter: rumus yang diketik dengan "Equation" di Word otomatis menjadi $...$ (atau $$...$$
 * untuk persamaan satu baris penuh) sehingga tampil rapi lewat KaTeX di soal, opsi, dan pembahasan.
 * Mendukung: pecahan, pangkat/indeks, akar, sigma/integral/produk (nary), kurung (delimiter), fungsi (sin, log, lim),
 * aksen (vektor, topi, garis atas), matriks, sistem persamaan (eqArr), limit atas/bawah, huruf Yunani & simbol.
 * Persamaan MathType (objek OLE/gambar) tidak dapat dibaca: gunakan Equation Word atau tulis LaTeX langsung.
 */
class OmmlConverter
{
    public const NS_M = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    private const SYMBOLS = [
        'α' => '\\alpha ', 'β' => '\\beta ', 'γ' => '\\gamma ', 'δ' => '\\delta ', 'ε' => '\\epsilon ', 'ϵ' => '\\epsilon ', 'ζ' => '\\zeta ',
        'η' => '\\eta ', 'θ' => '\\theta ', 'ϑ' => '\\vartheta ', 'ι' => '\\iota ', 'κ' => '\\kappa ', 'λ' => '\\lambda ', 'μ' => '\\mu ',
        'ν' => '\\nu ', 'ξ' => '\\xi ', 'π' => '\\pi ', 'ρ' => '\\rho ', 'σ' => '\\sigma ', 'ς' => '\\varsigma ', 'τ' => '\\tau ',
        'υ' => '\\upsilon ', 'φ' => '\\phi ', 'ϕ' => '\\varphi ', 'χ' => '\\chi ', 'ψ' => '\\psi ', 'ω' => '\\omega ',
        'Γ' => '\\Gamma ', 'Δ' => '\\Delta ', 'Θ' => '\\Theta ', 'Λ' => '\\Lambda ', 'Ξ' => '\\Xi ', 'Π' => '\\Pi ',
        'Σ' => '\\Sigma ', 'Υ' => '\\Upsilon ', 'Φ' => '\\Phi ', 'Ψ' => '\\Psi ', 'Ω' => '\\Omega ',
        '±' => '\\pm ', '∓' => '\\mp ', '×' => '\\times ', '÷' => '\\div ', '·' => '\\cdot ', '⋅' => '\\cdot ', '∙' => '\\cdot ', '∘' => '\\circ ',
        '≤' => '\\leq ', '≥' => '\\geq ', '≠' => '\\neq ', '≈' => '\\approx ', '≡' => '\\equiv ', '≅' => '\\cong ', '∼' => '\\sim ', '∝' => '\\propto ',
        '≪' => '\\ll ', '≫' => '\\gg ', '∞' => '\\infty ', '∂' => '\\partial ', '∇' => '\\nabla ', '∅' => '\\emptyset ',
        '∈' => '\\in ', '∉' => '\\notin ', '∋' => '\\ni ', '⊂' => '\\subset ', '⊃' => '\\supset ', '⊆' => '\\subseteq ', '⊇' => '\\supseteq ',
        '∪' => '\\cup ', '∩' => '\\cap ', '∧' => '\\wedge ', '∨' => '\\vee ', '¬' => '\\neg ', '∀' => '\\forall ', '∃' => '\\exists ',
        '→' => '\\rightarrow ', '←' => '\\leftarrow ', '↔' => '\\leftrightarrow ', '⇒' => '\\Rightarrow ', '⇐' => '\\Leftarrow ', '⇔' => '\\Leftrightarrow ',
        '↦' => '\\mapsto ', '…' => '\\ldots ', '⋯' => '\\cdots ', '⋮' => '\\vdots ', '⋱' => '\\ddots ', '′' => "'", '″' => "''",
        '°' => '^{\\circ}', '∠' => '\\angle ', '⊥' => '\\perp ', '∥' => '\\parallel ', '△' => '\\triangle ', '∴' => '\\therefore ', '∵' => '\\because ',
        'ℝ' => '\\mathbb{R}', 'ℕ' => '\\mathbb{N}', 'ℤ' => '\\mathbb{Z}', 'ℚ' => '\\mathbb{Q}', 'ℂ' => '\\mathbb{C}', 'ℓ' => '\\ell ', 'ℏ' => '\\hbar ',
        '−' => '-', '–' => '-', '‐' => '-', '∑' => '\\sum ', '∏' => '\\prod ', '∫' => '\\int ', '∬' => '\\iint ', '∭' => '\\iiint ', '∮' => '\\oint ',
        '√' => '\\sqrt{}', '⌊' => '\\lfloor ', '⌋' => '\\rfloor ', '⌈' => '\\lceil ', '⌉' => '\\rceil ', '⟨' => '\\langle ', '⟩' => '\\rangle ',
        '%' => '\\%', '&' => '\\&', '#' => '\\#', '$' => '\\$', '{' => '\\{', '}' => '\\}', '_' => '\\_', '~' => '\\sim ', "\u{00A0}" => '~',
    ];

    private const FUNCS = ['sin', 'cos', 'tan', 'cot', 'sec', 'csc', 'arcsin', 'arccos', 'arctan', 'sinh', 'cosh', 'tanh', 'log', 'ln', 'lg', 'exp', 'lim', 'max', 'min', 'sup', 'inf', 'det', 'gcd', 'deg', 'dim', 'ker', 'arg', 'mod', 'Pr'];

    private const ACCENTS = [
        '̂' => '\\hat', '^' => '\\hat', '̃' => '\\tilde', '~' => '\\tilde', '̄' => '\\bar', '¯' => '\\bar', '̇' => '\\dot', '̈' => '\\ddot',
        '⃗' => '\\vec', '→' => '\\vec', '̆' => '\\breve', 'ˇ' => '\\check', '̌' => '\\check', '́' => '\\acute', '̀' => '\\grave',
    ];

    /** @return string LaTeX lengkap dengan pembatas $..$ / $$..$$ ('' bila kosong) */
    public static function convertMath(DOMElement $el): string
    {
        $display = $el->localName === 'oMathPara';
        $tex = '';
        if ($display) {
            $parts = [];
            foreach (self::kids($el, 'oMath') as $m) {
                $p = trim(self::seq($m));
                if ($p !== '') $parts[] = $p;
            }
            $tex = implode(' \\\\ ', $parts);
        } else {
            $tex = trim(self::seq($el));
        }
        $tex = trim((string) preg_replace('/\s+/', ' ', $tex));
        if ($tex === '') return '';
        return $display ? '$$' . $tex . '$$' : '$' . $tex . '$';
    }

    // ---- util DOM ----
    /** @return DOMElement[] anak langsung ber-nama lokal $name */
    private static function kids(DOMNode $n, string $name): array
    {
        $out = [];
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $name && $c->namespaceURI === self::NS_M) $out[] = $c;
        }
        return $out;
    }

    private static function kid(DOMNode $n, string $name): ?DOMElement
    {
        return self::kids($n, $name)[0] ?? null;
    }

    private static function prop(?DOMElement $pr, string $name): ?string
    {
        if (!$pr) return null;
        $k = self::kid($pr, $name);
        if (!$k) return null;
        return $k->hasAttributeNS(self::NS_M, 'val') ? $k->getAttributeNS(self::NS_M, 'val') : '';
    }

    private static function flag(?DOMElement $pr, string $name): bool
    {
        $v = self::prop($pr, $name);
        return $v !== null && !in_array(strtolower($v), ['0', 'false', 'off'], true);
    }

    /** Konversi seluruh anak sebuah kontainer (m:e, m:num, m:oMath, ...) berurutan. */
    private static function seq(?DOMNode $n): string
    {
        if (!$n) return '';
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMElement && $c->namespaceURI === self::NS_M) $out .= self::node($c) . ' ';
        }
        return trim($out);
    }

    private static function arg(?DOMNode $n): string
    {
        $t = self::seq($n);
        return $t === '' ? '{}' : '{' . $t . '}';
    }

    // ---- elemen ----
    private static function node(DOMElement $e): string
    {
        switch ($e->localName) {
            case 'r': return self::run($e);
            case 'f': return self::fraction($e);
            case 'sSup': return self::base(self::kid($e, 'e')) . '^' . self::arg(self::kid($e, 'sup'));
            case 'sSub': return self::base(self::kid($e, 'e')) . '_' . self::arg(self::kid($e, 'sub'));
            case 'sSubSup': return self::base(self::kid($e, 'e')) . '_' . self::arg(self::kid($e, 'sub')) . '^' . self::arg(self::kid($e, 'sup'));
            case 'sPre': return '{}_' . self::arg(self::kid($e, 'sub')) . '^' . self::arg(self::kid($e, 'sup')) . ' ' . self::seq(self::kid($e, 'e'));
            case 'rad':
                $deg = trim(self::seq(self::kid($e, 'deg')));
                $hide = self::flag(self::kid($e, 'radPr'), 'degHide') || $deg === '';
                return ($hide ? '\\sqrt' : '\\sqrt[' . $deg . ']') . self::arg(self::kid($e, 'e'));
            case 'nary': return self::nary($e);
            case 'd': return self::delimiter($e);
            case 'func': return self::func($e);
            case 'acc': return self::accent($e);
            case 'bar':
                $pos = self::prop(self::kid($e, 'barPr'), 'pos');
                return ($pos === 'bot' ? '\\underline' : '\\overline') . self::arg(self::kid($e, 'e'));
            case 'groupChr':
                $pr = self::kid($e, 'groupChrPr');
                $chr = self::prop($pr, 'chr') ?? '⏟';
                $over = (self::prop($pr, 'pos') ?? 'bot') === 'top';
                if (in_array($chr, ['⏞', '︷'], true)) return '\\overbrace' . self::arg(self::kid($e, 'e'));
                if (in_array($chr, ['⏟', '︸'], true)) return '\\underbrace' . self::arg(self::kid($e, 'e'));
                return ($over ? '\\overset' : '\\underset') . '{' . self::sym($chr) . '}' . self::arg(self::kid($e, 'e'));
            case 'limLow': return '\\underset' . self::arg(self::kid($e, 'lim')) . self::arg(self::kid($e, 'e'));
            case 'limUpp': return '\\overset' . self::arg(self::kid($e, 'lim')) . self::arg(self::kid($e, 'e'));
            case 'm': return self::matrix($e);
            case 'eqArr':
                $rows = array_map(fn ($x) => self::seq($x), self::kids($e, 'e'));
                return '\\begin{aligned}' . implode(' \\\\ ', array_map(fn ($r) => str_replace('&', '&', $r), $rows)) . '\\end{aligned}';
            case 'box': case 'borderBox': case 'phant': case 'e': case 'oMath':
                $inner = self::seq($e);
                return $e->localName === 'borderBox' ? '\\boxed{' . $inner . '}' : $inner;
            default:
                return '';
        }
    }

    private static function base(?DOMElement $e): string
    {
        $t = self::seq($e);
        if ($t === '') return '{}';
        // Basis majemuk (lebih dari satu token) dibungkus kurung kurawal agar pangkat/indeks menempel benar.
        return preg_match('/^(\\\\[A-Za-z]+\s*|[A-Za-z0-9.])$/', $t) || preg_match('/^\{.*\}$/s', $t) || preg_match('/^\\\\left/', $t) ? $t : '{' . $t . '}';
    }

    private static function sym(string $chr): string
    {
        return self::SYMBOLS[$chr] ?? $chr;
    }

    private static function run(DOMElement $r): string
    {
        $pr = self::kid($r, 'rPr');
        $plain = self::flag($pr, 'nor');
        $sty = self::prop($pr, 'sty');
        $text = '';
        foreach (self::kids($r, 't') as $t) $text .= $t->textContent;
        if ($text === '') return '';
        if ($plain) {
            // Teks biasa (bukan variabel matematika): \text{...} agar spasi & huruf tegak terjaga. Mendukung bahasa lain.
            return '\\text{' . str_replace(['\\', '{', '}', '$', '%', '&', '#', '_', '^', '~'], ['\\textbackslash ', '\\{', '\\}', '\\$', '\\%', '\\&', '\\#', '\\_', '\\^{}', '\\~{}'], $text) . '}';
        }
        // Nama fungsi dikenal tanpa m:func (mis. diketik "sin" langsung) → operator tegak
        $trim = trim($text);
        if (in_array($trim, self::FUNCS, true)) return '\\' . ($trim === 'Pr' ? 'Pr' : $trim) . ' ';
        $out = '';
        $letters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $buf = '';
        foreach ($letters as $ch) {
            if (isset(self::SYMBOLS[$ch])) { $out .= $buf . self::SYMBOLS[$ch]; $buf = ''; continue; }
            if (preg_match('/^[\p{L}\p{N}]$/u', $ch) && !preg_match('/^[A-Za-z0-9]$/', $ch)) {
                // huruf non-Latin (Arab, Jepang, dst.) → \text{} supaya tampil benar di KaTeX
                $buf .= $ch; continue;
            }
            if ($buf !== '') { $out .= '\\text{' . $buf . '}'; $buf = ''; }
            $out .= $ch;
        }
        if ($buf !== '') $out .= '\\text{' . $buf . '}';
        if ($sty === 'p' && preg_match('/^[A-Za-z]{2,}$/', $trim)) return '\\mathrm{' . $trim . '}';
        if ($sty === 'b') return '\\mathbf{' . $out . '}';
        if ($sty === 'bi') return '\\boldsymbol{' . $out . '}';
        return $out;
    }

    private static function fraction(DOMElement $e): string
    {
        $type = self::prop(self::kid($e, 'fPr'), 'type');
        $num = self::arg(self::kid($e, 'num'));
        $den = self::arg(self::kid($e, 'den'));
        if ($type === 'noBar') return '\\binom' . $num . $den;
        if ($type === 'lin') return trim(self::seq(self::kid($e, 'num'))) . '/' . trim(self::seq(self::kid($e, 'den')));
        return '\\frac' . $num . $den;
    }

    private static function nary(DOMElement $e): string
    {
        $pr = self::kid($e, 'naryPr');
        $chr = self::prop($pr, 'chr');
        $op = $chr === null || $chr === '' ? '\\int ' : self::sym($chr);
        if ($chr !== null && $chr !== '' && !isset(self::SYMBOLS[$chr])) $op = $chr;
        $sub = self::flag($pr, 'subHide') ? '' : trim(self::seq(self::kid($e, 'sub')));
        $sup = self::flag($pr, 'supHide') ? '' : trim(self::seq(self::kid($e, 'sup')));
        $out = trim($op);
        if ($sub !== '') $out .= '_{' . $sub . '}';
        if ($sup !== '') $out .= '^{' . $sup . '}';
        return $out . ' ' . self::seq(self::kid($e, 'e'));
    }

    private static function delimiter(DOMElement $e): string
    {
        $pr = self::kid($e, 'dPr');
        $beg = self::prop($pr, 'begChr');
        $end = self::prop($pr, 'endChr');
        $sep = self::prop($pr, 'sepChr');
        $beg = $beg === null ? '(' : $beg;
        $end = $end === null ? ')' : $end;
        $sep = $sep === null ? '|' : $sep;
        $items = array_map(fn ($x) => self::seq($x), self::kids($e, 'e'));
        return '\\left' . self::delim($beg, true) . ' ' . implode(' ' . self::delim($sep, null) . ' ', $items) . ' \\right' . self::delim($end, false);
    }

    private static function delim(string $c, ?bool $open): string
    {
        return match ($c) {
            '' => $open === null ? '' : '.',
            '(' , ')', '[', ']', '|' => $c,
            '{' => '\\{', '}' => '\\}',
            '⟨', '〈' => '\\langle', '⟩', '〉' => '\\rangle',
            '⌊' => '\\lfloor', '⌋' => '\\rfloor', '⌈' => '\\lceil', '⌉' => '\\rceil',
            '‖', '∥' => '\\|', '/' => '/',
            default => $open === null ? $c : '.',
        };
    }

    private static function func(DOMElement $e): string
    {
        $name = trim(self::seq(self::kid($e, 'fName')));
        $name = preg_replace('/\s+/', '', $name) ?? $name;
        $arg = self::seq(self::kid($e, 'e'));
        if (preg_match('/^[A-Za-z]+$/', $name) && in_array($name, self::FUNCS, true)) $name = '\\' . $name;
        elseif (preg_match('/^\\\\(' . implode('|', self::FUNCS) . ')\b/', $name)) { /* sudah operator: lim_{x} dst. */ }
        elseif ($name !== '' && preg_match('/^[A-Za-z]{2,}$/', $name)) $name = '\\operatorname{' . $name . '}';
        return $name . ' ' . $arg;
    }

    private static function accent(DOMElement $e): string
    {
        $chr = self::prop(self::kid($e, 'accPr'), 'chr');
        $cmd = self::ACCENTS[$chr ?? '̂'] ?? '\\hat';
        return $cmd . self::arg(self::kid($e, 'e'));
    }

    private static function matrix(DOMElement $e): string
    {
        $rows = [];
        foreach (self::kids($e, 'mr') as $mr) {
            $cells = array_map(fn ($c) => self::seq($c), self::kids($mr, 'e'));
            $rows[] = implode(' & ', $cells);
        }
        return '\\begin{matrix}' . implode(' \\\\ ', $rows) . '\\end{matrix}';
    }

    /**
     * Ubah HTML hasil "Salin" dari Microsoft Word (clipboard text/html) menjadi teks biasa dengan rumus LaTeX.
     * Persamaan Word terkirim sebagai <!--[if gte msEquation 12]><m:oMath>…</m:oMath><![endif]--> (disertai gambar cadangan).
     * Paragraf menjadi baris baru; tag lain dibuang. Mengembalikan '' bila tidak ada persamaan.
     */
    public static function fromClipboardHtml(string $html): string
    {
        $eqs = [];
        $re = '/<!--\[if gte msEquation \d+\]>(.*?)<!\[endif\]-->(?:\s*<!\[if !msEquation\]>.*?<!\[endif\]>)?/si';
        $text = preg_replace_callback($re, function (array $m) use (&$eqs): string {
            $omml = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
            $omml = str_replace('&nbsp;', ' ', $omml);
            $doc = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $ok = $doc->loadXML('<r xmlns:m="' . self::NS_M . '" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $omml . '</r>');
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $latex = '';
            if ($ok) {
                foreach ($doc->documentElement->childNodes as $n) {
                    if ($n instanceof DOMElement && in_array($n->localName, ['oMath', 'oMathPara'], true)) $latex .= self::convertMath($n);
                }
            }
            if ($latex === '') return '';
            $eqs[] = $latex;
            return "\x01" . (count($eqs) - 1) . "\x02";
        }, $html);
        if (!$eqs) return '';
        $text = (string) preg_replace('~<(head|style|script|title|xml)\b.*?</\1>~si', '', (string) $text);
        $text = (string) preg_replace('/<!--.*?-->|<!\[[^\]]*\]>/s', '', $text);
        $text = (string) preg_replace('~</(p|div|li|tr|h[1-6])>|<br\s*/?>~i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = (string) preg_replace('/[ \t]+/', ' ', $text);
        $text = (string) preg_replace('/ *\n */', "\n", $text);
        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
        return (string) preg_replace_callback("/\x01(\d+)\x02/", fn (array $m) => $eqs[(int) $m[1]] ?? '', $text);
    }
}
