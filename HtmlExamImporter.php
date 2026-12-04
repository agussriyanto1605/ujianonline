<?php
declare(strict_types=1);

/**
 * Impor soal dari berkas Word "ekspor HTML" (mis. template bank soal e-learning/CBT lain: Word yang isinya <altChunk> .mht).
 * Struktur yang dikenali (lima tabel, judul bagian "I. Soal Pilihan Ganda", dst.):
 *   NO | SOAL | JENIS | OPSI | JAWABAN | KUNCI      JENIS 1 = Pilihan Ganda, 2 = PG Kompleks (kunci tanda v/x/✓ pada opsi benar)
 *   NO | SOAL | JENIS | BARIS | KOLOM | KUNCI ...   JENIS 3 = Menjodohkan / pernyataan x kolom (diperlakukan sebagai soal kategori)
 *   NO | SOAL | JENIS | JAWABAN BENAR               JENIS 4 = Isian singkat (alternatif dipisah |), 5 = Uraian
 * Baris soal memakai rowspan: baris pertama membawa NO/SOAL/JENIS, baris berikutnya hanya opsi.
 */
class HtmlExamImporter
{
    /** Isi HTML dari altChunk (.mht/.html) di dalam .docx, atau null bila bukan berkas jenis ini. */
    public static function readHtml(string $docxPath): ?string
    {
        if (!class_exists('ZipArchive')) return null;
        $zip = new ZipArchive();
        if ($zip->open($docxPath) !== true) return null;
        try {
            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            if ($rels === false || !preg_match('/aFChunk/i', $rels)) return null;
            if (!preg_match_all('/<Relationship\b[^>]*>/i', $rels, $all)) return null;
            foreach ($all[0] as $tag) {
                if (!preg_match('/aFChunk/i', $tag) || !preg_match('/Target="([^"]+)"/i', $tag, $t)) continue;
                $name = ltrim(preg_replace('~^/?(word/)?~', '', $t[1]) ?? '', '/');
                $raw = $zip->getFromName('word/' . $name);
                if ($raw === false) continue;
                $html = self::decodeMime($raw);
                if ($html !== null && stripos($html, '<table') !== false) return $html;
            }
        } finally {
            $zip->close();
        }
        return null;
    }

    private static function decodeMime(string $raw): ?string
    {
        if (!preg_match('/^\s*(MIME-Version|Content-Type)\s*:/i', $raw)) return $raw; // HTML polos
        if (!preg_match('/boundary="?([^"\r\n;]+)"?/i', $raw, $b)) return null;
        foreach (explode('--' . $b[1], $raw) as $part) {
            $split = preg_split('/\r?\n\r?\n/', $part, 2);
            if (count($split) < 2 || !preg_match('/Content-Type\s*:\s*text\/html/i', $split[0])) continue;
            $body = $split[1];
            if (preg_match('/Content-Transfer-Encoding\s*:\s*quoted-printable/i', $split[0])) $body = quoted_printable_decode($body);
            elseif (preg_match('/Content-Transfer-Encoding\s*:\s*base64/i', $split[0])) $body = (string) base64_decode($body);
            return $body;
        }
        return null;
    }

    public static function looksLike(string $docxPath): bool
    {
        $html = self::readHtml($docxPath);
        return $html !== null && preg_match('/>\s*JENIS\s*</i', $html) === 1 && preg_match('/>\s*SOAL\s*</i', $html) === 1;
    }

    /** @return array{questions: array<int,array>, passages: array} */
    public static function parse(string $docxPath): array
    {
        $html = self::readHtml($docxPath);
        if ($html === null) throw new RuntimeException('Isi HTML di dalam berkas Word tidak ditemukan.');
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $questions = [];
        $auto = 0;
        foreach ($doc->getElementsByTagName('table') as $table) {
            $headers = [];
            foreach ($table->getElementsByTagName('th') as $th) $headers[] = self::plain($th);
            $joined = ' ' . strtoupper(implode('|', $headers)) . ' ';
            if (!str_contains($joined, 'JENIS') || !str_contains($joined, 'SOAL')) continue;
            $hasOpsi = in_array('OPSI', array_map('strtoupper', $headers), true);
            $hasBaris = str_contains($joined, 'BARIS');

            $rows = [];
            foreach ($table->getElementsByTagName('tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $c) if ($c instanceof DOMElement && strtolower($c->tagName) === 'td') $cells[] = $c;
                if ($cells) $rows[] = $cells;
            }

            if ($hasOpsi) {
                $cur = null;
                $flush = function () use (&$cur, &$questions) { if ($cur !== null) $questions[] = $cur; $cur = null; };
                foreach ($rows as $cells) {
                    if (count($cells) >= 6) { // baris awal soal: NO, SOAL, JENIS, OPSI, JAWABAN, KUNCI
                        $flush();
                        $auto++;
                        $type = (int) preg_replace('/\D+/', '', self::plain($cells[2]));
                        $cur = self::blank((int) preg_replace('/\D+/', '', self::plain($cells[0])) ?: $auto, self::rich($cells[1]), $type === 2 ? 'pg kompleks' : 'pg');
                        $opt = array_slice($cells, 3, 3);
                    } elseif ($cur !== null && count($cells) >= 3) {
                        $opt = array_slice($cells, 0, 3);
                    } else continue;
                    $label = strtoupper(trim(preg_replace('/[^A-Za-z]/', '', self::plain($opt[0])) ?? ''));
                    $text = self::plain($opt[1]);
                    if ($label === '' || $text === '') continue;
                    $label = $label[0];
                    $cur['options'][$label] = $text;
                    if (preg_match('/^(v|x|✓|✔|√|1|benar|true|ya)$/iu', self::plain($opt[2]))) $cur['_keys'][] = $label;
                }
                $flush();
                foreach ($questions as &$q) {
                    if (isset($q['_keys'])) { $q['answer_raw'] = implode(',', array_unique($q['_keys'])); $q['answer_text'] = $q['answer_raw']; unset($q['_keys']); }
                }
                unset($q);
            } elseif ($hasBaris) { // pernyataan x kolom -> soal kategori
                $cur = null; $cats = [];
                $flush = function () use (&$cur, &$cats, &$questions) {
                    if ($cur !== null && count($cur['options']) >= 1) {
                        $cur['categories'] = $cats ? implode('|', array_values(array_unique($cats))) : 'Benar|Salah';
                        $questions[] = $cur;
                    }
                    $cur = null; $cats = [];
                };
                foreach ($rows as $cells) {
                    if (count($cells) >= 9) {
                        $flush();
                        $auto++;
                        $cur = self::blank((int) preg_replace('/\D+/', '', self::plain($cells[0])) ?: $auto, self::rich($cells[1]), 'kategori');
                        $sub = array_slice($cells, 3);
                    } elseif ($cur !== null && count($cells) >= 3) {
                        $sub = $cells;
                    } else continue;
                    $statement = trim(self::plain($sub[0]), " \t\n\r\0\x0B\xC2\xA0");
                    $column = trim(self::plain($sub[1] ?? null));
                    $key = trim(self::plain($sub[2] ?? null));
                    if ($column !== '') $cats[] = $column;
                    if ($statement === '') continue;
                    $l = chr(65 + count($cur['options']));
                    if ($l > 'H') continue;
                    $cur['options'][$l] = $statement;
                    if ($key !== '') $cur['category_pairs'][$l] = $key;
                }
                $flush();
            } else { // isian / uraian: satu baris = satu soal
                foreach ($rows as $cells) {
                    if (count($cells) < 4) continue;
                    $text = self::rich($cells[1]);
                    if ($text === '') continue;
                    $auto++;
                    $type = (int) preg_replace('/\D+/', '', self::plain($cells[2]));
                    $ans = trim(self::plain($cells[3]));
                    $q = self::blank((int) preg_replace('/\D+/', '', self::plain($cells[0])) ?: $auto, $text, $type === 5 ? 'uraian' : 'isian');
                    if ($type === 5) {
                        if ($ans !== '') $q['explanation'] = 'Pedoman jawaban: ' . $ans;
                    } else {
                        $q['answer_text'] = $ans;
                    }
                    $questions[] = $q;
                }
            }
        }
        $questions = array_values(array_filter($questions, fn ($q) => trim(strip_tags((string) $q['text'], '<img>')) !== ''));
        foreach ($questions as $i => &$q) $q['number'] = $i + 1;
        unset($q);
        if (!$questions) throw new RuntimeException('Tidak ada soal terisi di berkas (kolom SOAL kosong). Isi dulu kolom SOAL, OPSI/JAWABAN, dan KUNCI pada template.');
        return ['questions' => $questions, 'passages' => []];
    }

    private static function blank(int $num, string $text, string $hint): array
    {
        return [
            'number' => $num, 'text' => $text, 'material' => '', 'weight' => '', 'type_hint' => $hint, 'explanation' => '', 'indicator' => '',
            'cognitive_level' => '', 'options' => [], 'answer_raw' => '', 'answer_text' => '', 'question_images' => [], 'option_images' => [],
            'left' => [], 'right' => [], 'answer_pairs' => [], 'categories' => '', 'category_pairs' => [], 'passage' => null, 'section' => '',
        ];
    }

    private static function plain(?DOMNode $n): string
    {
        if (!$n) return '';
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $n->textContent)));
    }

    /** Teks soal: paragraf jadi baris baru; tag aman (img, b, i, sub, sup, ...) dipertahankan, disaring lagi oleh RichText saat disimpan. */
    private static function rich(DOMElement $cell): string
    {
        $html = '';
        foreach ($cell->childNodes as $c) $html .= $cell->ownerDocument->saveHTML($c);
        $html = (string) preg_replace('~</p>\s*<p[^>]*>~i', "\n", $html);
        $html = (string) preg_replace('~</?p[^>]*>|<br\s*/?>~i', "\n", $html);
        $html = html_entity_decode((string) preg_replace('~<(?!/?(?:img|b|strong|i|em|u|sub|sup|ruby|rt|rp|span|bdi)\b)[^>]*>~i', '', $html), ENT_QUOTES, 'UTF-8');
        // karakter < > yang tersisa dari entitas harus aman: tag yang dipertahankan sudah dibatasi di atas.
        $html = str_replace("\xC2\xA0", ' ', $html);
        $html = (string) preg_replace('/[ \t]+/u', ' ', $html);
        $html = (string) preg_replace('/ *\n */', "\n", $html);
        return trim((string) preg_replace('/\n{3,}/', "\n\n", $html));
    }

    private static function plainKeepImg(DOMElement $cell): string
    {
        return self::rich($cell);
    }
}
