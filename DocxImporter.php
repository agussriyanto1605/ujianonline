<?php
declare(strict_types=1);

/**
 * Parser ringan untuk file .docx "format daftar sederhana":
 *
 *   Pilihan ganda / PG kompleks / benar-salah
 *     1. Pertanyaan ... [gambar opsional]
 *     Materi: ...            (opsional)
 *     a. Pilihan A [gambar opsional]
 *     b. Pilihan B ... (sampai e.)
 *     answer: a              (PG kompleks: answer: a,c,d)
 *     Pembahasan: ...        (opsional)
 *
 *   Menjodohkan
 *     61. Jodohkan konsep pada Kolom A dengan Kolom B.
 *     Kolom A
 *     1) Bunga tunggal
 *     2) Bunga majemuk
 *     Kolom B
 *     A. definisi pertama
 *     B. definisi kedua
 *     answer: 1-A,2-B
 *
 *   Kategori (PG kompleks kategori, model TKA)
 *     8. Tentukan benar atau salah setiap pernyataan berikut.
 *     Jenis Soal: kategori
 *     Kategori: Benar | Salah           (2-4 kategori, pisahkan dengan | ; kosong = Benar | Salah)
 *     a. pernyataan pertama
 *     b. pernyataan kedua ... (sampai h.)
 *     answer: a-Benar, b-Salah, c-Benar
 *
 *   Isian singkat : soal tanpa pilihan + "answer: kunci1|kunci2"
 *   Uraian        : soal tanpa pilihan & tanpa answer (atau "Jenis Soal: essay")
 *
 *   Wacana bersama (TKA literasi/numerasi, TOEFL Reading/Listening) dan Bagian soal
 *     Bagian: Reading                    (Listening | Structure | Reading | Literasi | Numerasi | bebas; berlaku untuk soal berikutnya)
 *     Wacana: Judul wacana               (opsi jenis: "Wacana (listening): Judul"; jenis: reading | listening | stimulus)
 *     ...teks wacana, boleh banyak paragraf dan gambar...
 *     Akhir Wacana                       (wajib menutup teks wacana)
 *     1. Soal yang memakai wacana di atas ...   (semua soal berikutnya memakai wacana ini)
 *     Tanpa Wacana                       (soal berikutnya tidak lagi memakai wacana)
 *   Audio untuk wacana listening diunggah setelah impor (menu Wacana & Bagian).
 *
 * Baris opsional per soal: Materi, Indikator, Level (C1..C6), Bobot, Jenis Soal, Pembahasan.
 * Baris "Materi/Bobot/Jenis Soal" sebelum soal pertama menjadi nilai bawaan seluruh soal.
 *
 * Membaca XML docx langsung (ZipArchive + DOMDocument) tanpa dependensi eksternal.
 * Gambar yang ditempel Word (DrawingML <a:blip>) diambil dari word/media/... dan
 * dikaitkan ke soal/opsi terdekat.
 */
class DocxImporter
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_M = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    private const QUESTION_RE = '/^\s*(\d+)\s*[.\)]\s*(.+?)\s*$/';
    private const OPTION_RE = '/^\s*([a-hA-H])\s*[.\)]\s*(.*?)\s*$/';
    private const CATEGORY_PAIR_RE = '/^\s*([a-hA-H1-8])\s*(?:[-=:>\x{2192}\x{2013}]+|\))\s*(.+?)\s*$/u';
    private const ANSWER_RE = '/^\s*(?:answer|jawaban|kunci(?:\s+jawaban)?)\s*:\s*(.+?)\s*$/i';
    private const META_RE = '/^\s*(materi|kompetensi|bobot|weight|jenis\s*soal|type|pembahasan|indikator|level(?:\s*kognitif)?|kategori(?:\s*jawaban)?)\s*:\s*(.*?)\s*$/i';
    private const PASSAGE_RE = '/^\s*(?:wacana|passage|bacaan|stimulus)\s*(?:\(\s*([a-z]+)\s*\))?\s*:\s*(.*?)\s*$/i';
    private const PASSAGE_END_RE = '/^\s*(?:akhir|selesai|end)\s*(?:of\s*)?(?:wacana|passage|bacaan|stimulus)\s*\.?\s*$/i';
    private const NO_PASSAGE_RE = '/^\s*(?:tanpa\s+wacana|no\s+passage)\s*\.?\s*$/i';
    private const SECTION_RE = '/^\s*(?:bagian|section)\s*:\s*(.+?)\s*$/i';
    private const COL_A_RE = '/^\s*kolom\s*a\s*[:.]?\s*$/i';
    private const COL_B_RE = '/^\s*kolom\s*b\s*[:.]?\s*$/i';
    private const LEFT_ITEM_RE = '/^\s*(\d+)\s*[.\)]\s*(.+?)\s*$/';
    private const RIGHT_ITEM_RE = '/^\s*([A-Za-z])\s*[.\)]\s*(.+?)\s*$/';

    /**
     * @return array<int, array> daftar soal mentah (lihat kunci di bawah)
     */
    public static function parseListFormat(string $filePath): array
    {
        return self::parseListFormatFull($filePath)['questions'];
    }

    /**
     * Seperti parseListFormat, tetapi juga mengembalikan wacana.
     * @return array{questions: array<int, array>, passages: array<int, array>} tiap soal punya 'passage' (indeks wacana atau null) dan 'section'
     */
    public static function parseListFormatFull(string $filePath): array
    {
        $paragraphs = self::readParagraphs($filePath);
        if (empty($paragraphs)) {
            throw new RuntimeException('Dokumen Word kosong atau tidak dapat dibaca.');
        }

        $metaDefaults = ['materi' => '', 'bobot' => '1', 'jenis_soal' => '', 'pembahasan' => '', 'indikator' => '', 'level' => '', 'kategori' => ''];
        $questions = [];
        $current = null;
        $lastOptionLabel = null;
        $mode = null; // null | 'left' | 'right' (blok menjodohkan)
        $passages = [];
        $activePassage = null;   // indeks wacana yang dipakai soal berikutnya
        $collecting = false;     // sedang membaca teks wacana
        $sectionDefault = '';

        $finish = function () use (&$current, &$questions, &$lastOptionLabel, &$mode) {
            if ($current !== null && !preg_match('/^\[tulis pertanyaan/i', trim($current['text']))) {
                $questions[] = $current;
            }
            $current = null;
            $lastOptionLabel = null;
            $mode = null;
        };

        foreach ($paragraphs as $para) {
            $text = str_replace(["\xC2\xA0", "\xE2\x80\x8B"], [' ', ''], $para['text']);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));
            $imageTarget = null;

            foreach ($lines as $line) {
                // --- wacana bersama & bagian soal ---
                if ($collecting) {
                    if (preg_match(self::PASSAGE_END_RE, $line)) {
                        $collecting = false;
                    } else {
                        $passages[$activePassage]['lines'][] = $line;
                    }
                    continue;
                }
                if (preg_match(self::PASSAGE_RE, $line, $m) && !preg_match(self::QUESTION_RE, $line)) {
                    $finish();
                    $kind = strtolower((string) $m[1]);
                    $passages[] = [
                        'title' => trim($m[2]), 'kind' => in_array($kind, ['reading', 'listening', 'stimulus'], true) ? $kind : '',
                        'lines' => [], 'images' => [], 'section' => $sectionDefault,
                    ];
                    $activePassage = count($passages) - 1;
                    $collecting = true;
                    continue;
                }
                if (preg_match(self::NO_PASSAGE_RE, $line)) {
                    $finish();
                    $activePassage = null;
                    continue;
                }
                if (preg_match(self::SECTION_RE, $line, $m)) {
                    $finish();
                    $sectionDefault = trim($m[1]);
                    continue;
                }

                if ($current === null && preg_match(self::META_RE, $line, $m)) {
                    $key = self::normalizeMetaKey($m[1]);
                    $metaDefaults[$key] = trim($m[2]);
                    continue;
                }

                // --- blok menjodohkan: item bernomor "1)" dan huruf "A." bukan soal/opsi baru ---
                if ($current !== null && preg_match(self::COL_A_RE, $line)) {
                    $mode = 'left';
                    continue;
                }
                if ($current !== null && preg_match(self::COL_B_RE, $line)) {
                    $mode = 'right';
                    continue;
                }
                if ($current !== null && $mode !== null
                    && !preg_match(self::ANSWER_RE, $line) && !preg_match(self::META_RE, $line)) {
                    if ($mode === 'left' && preg_match(self::LEFT_ITEM_RE, $line, $m)) {
                        $current['left'][] = ['number' => (int) $m[1], 'text' => trim($m[2])];
                    } elseif ($mode === 'right' && preg_match(self::RIGHT_ITEM_RE, $line, $m)) {
                        $current['right'][strtoupper($m[1])] = trim($m[2]);
                    } elseif ($mode === 'left' && !empty($current['left'])) {
                        $i = count($current['left']) - 1;
                        $current['left'][$i]['text'] = trim($current['left'][$i]['text'] . ' ' . $line);
                    } elseif ($mode === 'right' && !empty($current['right'])) {
                        $keys = array_keys($current['right']);
                        $lastKey = end($keys);
                        $current['right'][$lastKey] = trim($current['right'][$lastKey] . ' ' . $line);
                    }
                    continue;
                }

                if (preg_match(self::QUESTION_RE, $line, $m)) {
                    $finish();
                    $current = [
                        'number' => (int) $m[1], 'text' => trim($m[2]),
                        'material' => $metaDefaults['materi'], 'weight' => $metaDefaults['bobot'],
                        'type_hint' => $metaDefaults['jenis_soal'], 'explanation' => $metaDefaults['pembahasan'],
                        'indicator' => $metaDefaults['indikator'], 'cognitive_level' => $metaDefaults['level'],
                        'options' => [], 'answer_raw' => '', 'answer_text' => '', 'question_images' => [], 'option_images' => [],
                        'left' => [], 'right' => [], 'answer_pairs' => [],
                        'categories' => $metaDefaults['kategori'], 'category_pairs' => [],
                        'passage' => $activePassage, 'section' => $sectionDefault,
                    ];
                    // "Jenis Soal: a,b,c" pada bagian judul berisi daftar jenis, bukan jenis satu soal.
                    if (str_contains($current['type_hint'], ',')) {
                        $current['type_hint'] = '';
                    }
                    $lastOptionLabel = null;
                    $mode = null;
                    $imageTarget = ['question', null];
                    continue;
                }
                if ($current === null) {
                    continue; // judul/petunjuk sebelum soal pertama diabaikan
                }
                if (preg_match(self::OPTION_RE, $line, $m)) {
                    $label = strtoupper($m[1]);
                    $current['options'][$label] = trim($m[2]);
                    $lastOptionLabel = $label;
                    $imageTarget = ['option', $label];
                    continue;
                }
                if (preg_match(self::ANSWER_RE, $line, $m)) {
                    $current['answer_text'] = trim($m[1]);
                    $current['answer_raw'] = self::normalizeChoiceKey($m[1]);
                    $current['answer_pairs'] = self::parseMatchingPairs($m[1]);
                    $current['category_pairs'] = self::parseCategoryPairs($m[1]);
                    $lastOptionLabel = null;
                    $mode = null;
                    continue;
                }
                if (preg_match(self::META_RE, $line, $m)) {
                    $key = self::normalizeMetaKey($m[1]);
                    $val = trim($m[2]);
                    if ($key === 'jenis_soal') $current['type_hint'] = str_contains($val, ',') ? '' : $val;
                    elseif ($key === 'bobot') $current['weight'] = $val;
                    elseif ($key === 'materi') $current['material'] = $val;
                    elseif ($key === 'pembahasan') $current['explanation'] = $val;
                    elseif ($key === 'indikator') $current['indicator'] = $val;
                    elseif ($key === 'level') $current['cognitive_level'] = $val;
                    elseif ($key === 'kategori') $current['categories'] = $val;
                    continue;
                }
                // baris lanjutan sebelum ada opsi/jawaban/blok menjodohkan dianggap sambungan kalimat soal;
                // setelah answer: terisi (mis. isian singkat/menjodohkan), baris berikutnya bukan lagi bagian soal ini.
                if (empty($current['options']) && $current['answer_raw'] === '' && $current['answer_text'] === '' && empty($current['left'])) {
                    $current['text'] = trim($current['text'] . ' ' . $line);
                    $imageTarget = ['question', null];
                }
            }

            if (!empty($para['images']) && $collecting) {
                $passages[$activePassage]['images'] = array_merge($passages[$activePassage]['images'], $para['images']);
            } elseif (!empty($para['images']) && $current !== null) {
                if ($mode !== null || !empty($current['left'])) {
                    $current['question_images'] = array_merge($current['question_images'], $para['images']);
                } elseif ($imageTarget && $imageTarget[0] === 'option') {
                    $current['option_images'][$imageTarget[1]] = array_merge($current['option_images'][$imageTarget[1]] ?? [], $para['images']);
                } elseif (empty($current['options'])) {
                    $current['question_images'] = array_merge($current['question_images'], $para['images']);
                } elseif ($lastOptionLabel) {
                    $current['option_images'][$lastOptionLabel] = array_merge($current['option_images'][$lastOptionLabel] ?? [], $para['images']);
                } else {
                    $current['question_images'] = array_merge($current['question_images'], $para['images']);
                }
            }
        }
        $finish();

        if (empty($questions)) {
            throw new RuntimeException('Format Word tidak dikenali. Gunakan pola: 1. soal, a. pilihan sampai e., lalu baris "answer: a" (menjodohkan: Kolom A / Kolom B dan "answer: 1-A,2-B").');
        }
        return ['questions' => $questions, 'passages' => $passages];
    }

    private static function normalizeMetaKey(string $raw): string
    {
        $key = strtolower(trim(preg_replace('/\s+/', ' ', $raw)));
        $aliases = [
            'weight' => 'bobot', 'type' => 'jenis_soal', 'jenis soal' => 'jenis_soal', 'jenissoal' => 'jenis_soal',
            'kompetensi' => 'materi', 'level kognitif' => 'level', 'kategori jawaban' => 'kategori', 'kategorijawaban' => 'kategori',
        ];
        return $aliases[$key] ?? $key;
    }

    /** "a-Benar, b-Salah; c=Tidak Sesuai" => ['A' => 'Benar', 'B' => 'Salah', 'C' => 'Tidak Sesuai'] (soal kategori model TKA). */
    private static function parseCategoryPairs(string $value): array
    {
        $pairs = [];
        foreach (preg_split('/[;,]+/', $value) as $token) {
            if (preg_match(self::CATEGORY_PAIR_RE, $token, $m)) {
                $key = ctype_digit($m[1]) ? chr(64 + (int) $m[1]) : strtoupper($m[1]);
                $pairs[$key] = trim($m[2]);
            }
        }
        return $pairs;
    }

    /** "1-A, 2=B; 3:C 4→D" => [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D'] */
    private static function parseMatchingPairs(string $value): array
    {
        $pairs = [];
        if (preg_match_all('/(\d+)\s*[-=:>\x{2192}\x{2013}]+\s*([A-Za-z])\b/u', $value, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $pairs[(int) $m[1]] = strtoupper($m[2]);
            }
        }
        return $pairs;
    }

    private static function normalizeChoiceKey(string $value): string
    {
        $answers = [];
        $numberMap = ['1' => 'A', '2' => 'B', '3' => 'C', '4' => 'D', '5' => 'E'];
        foreach (preg_split('/[,;|\/\s]+/', $value) as $token) {
            $clean = strtoupper(trim($token));
            $clean = trim($clean, ".):- ");
            if (in_array($clean, ['A', 'B', 'C', 'D', 'E'], true)) {
                $answers[] = $clean;
            } elseif (isset($numberMap[$clean])) {
                $answers[] = $numberMap[$clean];
            } elseif (preg_match('/^[A-E]/', strtoupper(trim($token)))) {
                $answers[] = strtoupper(trim($token))[0];
            }
        }
        return implode(',', array_values(array_unique($answers)));
    }

    /**
     * @return array<int, array{text: string, images: array<int, array{blob: string, name: string}>}>
     */
    private static function readParagraphs(string $filePath): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP "zip" tidak aktif di server ini, dibutuhkan untuk membaca file .docx. Aktifkan ekstensi zip lalu coba lagi.');
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('File .docx tidak dapat dibuka (rusak atau bukan format Word yang valid).');
        }
        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false) {
            $zip->close();
            throw new RuntimeException('File ini bukan dokumen Word (.docx) yang valid.');
        }
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        $rels = [];
        if ($relsXml !== false) {
            $relsDoc = new DOMDocument();
            $relsDoc->loadXML($relsXml);
            foreach ($relsDoc->getElementsByTagName('Relationship') as $rel) {
                $rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }

        $doc = new DOMDocument();
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::NS_W);
        $xp->registerNamespace('a', self::NS_A);
        $xp->registerNamespace('m', self::NS_M);

        $paragraphs = [];
        foreach ($xp->query('//w:p') as $p) {
            $text = '';
            $images = [];
            // Persamaan Word (OMML) ikut dibaca dan diubah menjadi LaTeX ($..$ / $$..$$), berurutan dengan teks biasa.
            $nodes = $xp->query('.//w:t | .//w:tab | .//w:br | .//w:cr | .//a:blip | .//m:oMathPara | .//m:oMath[not(ancestor::m:oMathPara)]', $p);
            foreach ($nodes as $node) {
                switch ($node->localName) {
                    case 't': $text .= $node->textContent; break;
                    case 'oMath': case 'oMathPara':
                        $text .= OmmlConverter::convertMath($node);
                        break;
                    case 'tab': $text .= "\t"; break;
                    case 'br': case 'cr': $text .= "\n"; break;
                    case 'blip':
                        $rid = $node->getAttributeNS(self::NS_R, 'embed');
                        if ($rid && isset($rels[$rid])) {
                            $target = ltrim(str_replace('..', '', $rels[$rid]), '/');
                            $mediaPath = str_starts_with($target, 'media/') ? 'word/' . $target : $target;
                            $blob = $zip->getFromName($mediaPath);
                            if ($blob !== false) {
                                $images[] = ['blob' => $blob, 'name' => basename($target)];
                            }
                        }
                        break;
                }
            }
            $paragraphs[] = ['text' => $text, 'images' => $images];
        }
        $zip->close();
        return $paragraphs;
    }

    // ==================================================================
    // Impor format TABEL: Excel (.xlsx/.csv) dan tabel di Word (.docx)
    // Satu baris = satu soal. Kolom (urutan bebas, judul kolom dikenali otomatis):
    //   No | Jenis Soal | Soal | A | B | C | D | E | Kunci | Pembahasan | Materi | Indikator | Level | Bobot | Bagian | Kategori | Kolom A | Kolom B
    // ==================================================================

    private const HEADER_ALIASES = [
        'no' => 'number', 'nomor' => 'number', 'no soal' => 'number', 'nomor soal' => 'number',
        'jenis' => 'type', 'jenis soal' => 'type', 'tipe' => 'type', 'tipe soal' => 'type', 'type' => 'type',
        'soal' => 'text', 'pertanyaan' => 'text', 'teks soal' => 'text', 'butir soal' => 'text', 'question' => 'text', 'text' => 'text',
        'a' => 'A', 'opsi a' => 'A', 'pilihan a' => 'A', 'option a' => 'A', 'jawaban a' => 'A',
        'b' => 'B', 'opsi b' => 'B', 'pilihan b' => 'B', 'option b' => 'B', 'jawaban b' => 'B',
        'c' => 'C', 'opsi c' => 'C', 'pilihan c' => 'C', 'option c' => 'C', 'jawaban c' => 'C',
        'd' => 'D', 'opsi d' => 'D', 'pilihan d' => 'D', 'option d' => 'D', 'jawaban d' => 'D',
        'e' => 'E', 'opsi e' => 'E', 'pilihan e' => 'E', 'option e' => 'E', 'jawaban e' => 'E',
        'kunci' => 'answer', 'kunci jawaban' => 'answer', 'jawaban' => 'answer', 'jawaban benar' => 'answer', 'answer' => 'answer', 'key' => 'answer',
        'pembahasan' => 'explanation', 'penjelasan' => 'explanation', 'explanation' => 'explanation',
        'materi' => 'material', 'kompetensi' => 'material', 'indikator' => 'indicator', 'indikator soal' => 'indicator',
        'level' => 'level', 'level kognitif' => 'level', 'bobot' => 'weight', 'skor' => 'weight', 'weight' => 'weight',
        'bagian' => 'section', 'section' => 'section', 'kategori' => 'categories', 'kategori jawaban' => 'categories',
        'kolom a' => 'left', 'kolom kiri' => 'left', 'pernyataan' => 'left', 'kolom b' => 'right', 'kolom kanan' => 'right', 'pasangan' => 'right',
    ];

    /** Baca file tabel (.xlsx/.csv/.docx) dan kembalikan soal dalam bentuk yang sama dengan format daftar. */
    public static function parseTableFile(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        if ($ext === 'docx' && HtmlExamImporter::looksLike($path)) return HtmlExamImporter::parse($path);
        if ($ext === 'docx') {
            $tables = self::readTables($path);
            foreach ($tables as $rows) {
                if (self::findHeader($rows) !== null) return self::fromRows($rows);
            }
            throw new RuntimeException('Tabel soal tidak ditemukan di file Word. Baris pertama tabel harus berisi judul kolom (No, Soal, A, B, C, D, E, Kunci, ...).');
        }
        $rows = TableReader::read($path, $ext, 'Soal');
        return self::fromRows($rows);
    }

    /** Apakah file .docx berisi tabel soal (dipakai untuk memilih parser otomatis). */
    public static function docxHasQuestionTable(string $path): bool
    {
        try {
            if (HtmlExamImporter::looksLike($path)) return true;
            foreach (self::readTables($path) as $rows) {
                if (self::findHeader($rows) !== null) return true;
            }
        } catch (Throwable $e) {
        }
        return false;
    }

    private static function normHeader(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $h) ?? $h;
        return trim((string) preg_replace('/\s+/u', ' ', $h));
    }

    /** @return array{0:int,1:array<string,int>}|null [indeks baris judul, peta kolom] */
    private static function findHeader(array $rows): ?array
    {
        foreach (array_slice($rows, 0, 8, true) as $i => $row) {
            $map = [];
            foreach ($row as $c => $cell) {
                $key = self::HEADER_ALIASES[self::normHeader((string) $cell)] ?? null;
                if ($key !== null && !isset($map[$key])) $map[$key] = $c;
            }
            if (isset($map['text']) && (isset($map['A']) || isset($map['answer']) || isset($map['left']) || isset($map['type']))) {
                return [(int) $i, $map];
            }
        }
        return null;
    }

    public static function fromRows(array $rows): array
    {
        $hdr = self::findHeader($rows);
        if ($hdr === null) {
            throw new RuntimeException('Judul kolom tidak dikenali. Baris pertama harus memuat minimal: Soal, A, B, C, D, E, Kunci (unduh template untuk contoh).');
        }
        [$hi, $map] = $hdr;
        $get = fn (array $row, string $k): string => isset($map[$k]) ? trim((string) ($row[$map[$k]] ?? '')) : '';
        $questions = [];
        $auto = 0;
        foreach ($rows as $i => $row) {
            if ($i <= $hi) continue;
            $text = $get($row, 'text');
            if ($text === '') continue;
            $auto++;
            $num = (int) preg_replace('/\D+/', '', $get($row, 'number'));
            $q = [
                'number' => $num > 0 ? $num : $auto, 'text' => $text,
                'material' => $get($row, 'material'), 'weight' => $get($row, 'weight'),
                'type_hint' => str_contains($get($row, 'type'), ',') ? '' : $get($row, 'type'),
                'explanation' => $get($row, 'explanation'), 'indicator' => $get($row, 'indicator'),
                'cognitive_level' => $get($row, 'level'),
                'options' => [], 'answer_raw' => '', 'answer_text' => '', 'question_images' => [], 'option_images' => [],
                'left' => [], 'right' => [], 'answer_pairs' => [], 'categories' => $get($row, 'categories'), 'category_pairs' => [],
                'passage' => null, 'section' => $get($row, 'section'),
            ];
            foreach (['A', 'B', 'C', 'D', 'E'] as $l) {
                $v = $get($row, $l);
                if ($v !== '') $q['options'][$l] = $v;
            }
            $ans = $get($row, 'answer');
            $q['answer_text'] = $ans;
            $q['answer_raw'] = self::normalizeChoiceKey($ans);
            $q['answer_pairs'] = self::parseMatchingPairs($ans);
            $q['category_pairs'] = self::parseCategoryPairs($ans);
            // Benar/Salah tanpa kolom opsi: "Benar"/"Salah"/"B"/"S" pada kunci.
            $hint = mb_strtolower($q['type_hint']);
            if (empty($q['options']) && in_array($hint, ['benar salah', 'benar/salah', 'true_false', 'bs', 'b/s'], true)) {
                $q['options'] = ['A' => 'Benar', 'B' => 'Salah'];
                $a = mb_strtolower($ans);
                $q['answer_raw'] = in_array($a, ['benar', 'b', 'true', 'a'], true) ? 'A' : 'B';
            }
            // Menjodohkan: sel "Kolom A" berisi baris "1) ..." dan "Kolom B" berisi baris "A. ..."
            $leftCell = $get($row, 'left');
            $rightCell = $get($row, 'right');
            if ($leftCell !== '' && $rightCell !== '') {
                $n = 0;
                foreach (preg_split('/\R+|\s*;\s*/u', $leftCell) as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    $n++;
                    if (preg_match('/^(\d+)\s*[).:\-]\s*(.+)$/u', $line, $m)) $q['left'][] = ['number' => (int) $m[1], 'text' => trim($m[2])];
                    else $q['left'][] = ['number' => $n, 'text' => $line];
                }
                $n = 0;
                foreach (preg_split('/\R+|\s*;\s*/u', $rightCell) as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    if (preg_match('/^([A-Za-z])\s*[).:\-]\s*(.+)$/u', $line, $m)) $q['right'][strtoupper($m[1])] = trim($m[2]);
                    else $q['right'][chr(65 + $n)] = $line;
                    $n++;
                }
            }
            $questions[] = $q;
        }
        if (!$questions) throw new RuntimeException('Tidak ada baris soal di bawah judul kolom (kolom "Soal" kosong).');
        return ['questions' => $questions, 'passages' => []];
    }

    /**
     * Semua tabel tingkat atas di dokumen Word: array tabel → baris → sel (teks; paragraf dipisah baris baru,
     * persamaan Word menjadi LaTeX).
     * @return array<int, array<int, array<int,string>>>
     */
    public static function readTables(string $filePath): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP "zip" tidak aktif di server ini, dibutuhkan untuk membaca file .docx.');
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('File .docx tidak dapat dibuka (rusak atau bukan format Word yang valid).');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) throw new RuntimeException('File ini bukan dokumen Word (.docx) yang valid.');
        $doc = new DOMDocument();
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::NS_W);
        $xp->registerNamespace('m', self::NS_M);
        $tables = [];
        foreach ($xp->query('//w:tbl[not(ancestor::w:tbl)]') as $tbl) {
            $rows = [];
            foreach ($xp->query('./w:tr', $tbl) as $tr) {
                $cells = [];
                foreach ($xp->query('./w:tc', $tr) as $tc) {
                    $lines = [];
                    foreach ($xp->query('.//w:p', $tc) as $p) {
                        $t = '';
                        foreach ($xp->query('.//w:t | .//w:tab | .//w:br | .//m:oMathPara | .//m:oMath[not(ancestor::m:oMathPara)]', $p) as $n) {
                            if ($n->localName === 't') $t .= $n->textContent;
                            elseif ($n->localName === 'tab') $t .= ' ';
                            elseif ($n->localName === 'br') $t .= "\n";
                            else $t .= OmmlConverter::convertMath($n);
                        }
                        $lines[] = trim($t);
                    }
                    $cells[] = trim(implode("\n", array_filter($lines, fn ($l) => $l !== '')));
                }
                $rows[] = $cells;
            }
            $tables[] = $rows;
        }
        return $tables;
    }
}
