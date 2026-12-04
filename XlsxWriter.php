<?php
declare(strict_types=1);

/**
 * Penulis .xlsx minimal tanpa dependensi (hanya ekstensi zip bawaan PHP).
 * Mendukung banyak sheet, lebar kolom, sel gabungan, panel beku, dan beberapa gaya siap pakai.
 *
 * Contoh:
 *   $x = new XlsxWriter();
 *   $s = $x->addSheet('Rekap');
 *   $x->addRow($s, ['Judul'], 'title');
 *   $x->addRow($s, ['No', 'Nama'], 'header');
 *   $x->addRow($s, [1, 'Budi']);
 *   $x->download('rekap.xlsx');
 */
class XlsxWriter
{
    /** nama gaya => indeks cellXfs pada styles.xml */
    private const STYLES = [
        'normal' => 0, 'title' => 1, 'header' => 2, 'cell' => 3, 'center' => 4,
        'num' => 5, 'note' => 6, 'bold' => 7, 'pass' => 8, 'fail' => 9, 'int' => 10,
    ];

    /** @var array<int, array{name:string, rows:array, widths:array, merges:array, freeze:int}> */
    private array $sheets = [];

    public function addSheet(string $name): int
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $name);
        $clean = trim((string) $clean) === '' ? 'Sheet' : trim((string) $clean);
        $clean = mb_substr($clean, 0, 31);
        $used = array_map(fn ($s) => mb_strtolower($s['name']), $this->sheets);
        $base = $clean;
        $n = 2;
        while (in_array(mb_strtolower($clean), $used, true)) {
            $suffix = ' ' . $n++;
            $clean = mb_substr($base, 0, 31 - mb_strlen($suffix)) . $suffix;
        }
        $this->sheets[] = ['name' => $clean, 'rows' => [], 'widths' => [], 'merges' => [], 'freeze' => 0];
        return count($this->sheets) - 1;
    }

    /** @param array<int,float|int> $widths lebar kolom (satuan karakter), mulai kolom A */
    public function setWidths(int $sheet, array $widths): void
    {
        $this->sheets[$sheet]['widths'] = array_values($widths);
    }

    /** Bekukan baris teratas sampai $rows baris (mis. baris header). */
    public function freezeRows(int $sheet, int $rows): void
    {
        $this->sheets[$sheet]['freeze'] = max(0, $rows);
    }

    /** Nomor baris (mulai 1) yang akan dipakai oleh addRow berikutnya. */
    public function nextRow(int $sheet): int
    {
        return count($this->sheets[$sheet]['rows']) + 1;
    }

    /**
     * @param array $values sel: null | int | float | string | ['v' => nilai, 's' => gaya]
     * @return int nomor baris yang baru ditulis
     */
    public function addRow(int $sheet, array $values, string $style = 'normal'): int
    {
        $this->sheets[$sheet]['rows'][] = ['values' => array_values($values), 'style' => $style];
        return count($this->sheets[$sheet]['rows']);
    }

    /** Gabungkan sel, mis. mergeRange($s, 1, 1, 1, 6) => A1:F1. Kolom mulai 1. */
    public function mergeRange(int $sheet, int $row1, int $col1, int $row2, int $col2): void
    {
        $this->sheets[$sheet]['merges'][] = self::colLetter($col1) . $row1 . ':' . self::colLetter($col2) . $row2;
    }

    public static function colLetter(int $index): string
    {
        $s = '';
        while ($index > 0) {
            $m = ($index - 1) % 26;
            $s = chr(65 + $m) . $s;
            $index = intdiv($index - 1, 26);
        }
        return $s;
    }

    private static function xml(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function sheetXml(array $sheet): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $out .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        if ($sheet['freeze'] > 0) {
            $f = (int) $sheet['freeze'];
            $out .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $f . '" topLeftCell="A' . ($f + 1)
                . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        }
        if (!empty($sheet['widths'])) {
            $out .= '<cols>';
            foreach ($sheet['widths'] as $i => $w) {
                $c = $i + 1;
                $out .= '<col min="' . $c . '" max="' . $c . '" width="' . number_format((float) $w, 2, '.', '') . '" customWidth="1"/>';
            }
            $out .= '</cols>';
        }
        $out .= '<sheetData>';
        foreach ($sheet['rows'] as $r => $row) {
            $rowNum = $r + 1;
            $out .= '<row r="' . $rowNum . '">';
            foreach ($row['values'] as $c => $cell) {
                $style = $row['style'];
                $value = $cell;
                if (is_array($cell)) {
                    $value = $cell['v'] ?? null;
                    $style = $cell['s'] ?? $style;
                }
                $sIdx = self::STYLES[$style] ?? 0;
                $ref = self::colLetter($c + 1) . $rowNum;
                if ($value === null || $value === '') {
                    $out .= '<c r="' . $ref . '" s="' . $sIdx . '"/>';
                } elseif (is_int($value) || is_float($value)) {
                    if (is_float($value) && (is_nan($value) || is_infinite($value))) {
                        $out .= '<c r="' . $ref . '" s="' . $sIdx . '"/>';
                    } else {
                        $out .= '<c r="' . $ref . '" s="' . $sIdx . '"><v>' . (is_float($value) ? rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.') : $value) . '</v></c>';
                    }
                } else {
                    $out .= '<c r="' . $ref . '" s="' . $sIdx . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml((string) $value) . '</t></is></c>';
                }
            }
            $out .= '</row>';
        }
        $out .= '</sheetData>';
        if (!empty($sheet['merges'])) {
            $out .= '<mergeCells count="' . count($sheet['merges']) . '">';
            foreach ($sheet['merges'] as $m) {
                $out .= '<mergeCell ref="' . $m . '"/>';
            }
            $out .= '</mergeCells>';
        }
        $out .= '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>';
        $out .= '<pageSetup paperSize="9" orientation="landscape"/>';
        $out .= '</worksheet>';
        return $out;
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="4">'
        .   '<font><sz val="11"/><name val="Calibri"/></font>'
        .   '<font><b/><sz val="14"/><name val="Calibri"/></font>'
        .   '<font><i/><sz val="10"/><color rgb="FF555555"/><name val="Calibri"/></font>'
        .   '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="5">'
        .   '<fill><patternFill patternType="none"/></fill>'
        .   '<fill><patternFill patternType="gray125"/></fill>'
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFD9E2F3"/><bgColor indexed="64"/></patternFill></fill>'
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFC6EFCE"/><bgColor indexed="64"/></patternFill></fill>'
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        .   '<border><left/><right/><top/><bottom/><diagonal/></border>'
        .   '<border><left style="thin"><color auto="1"/></left><right style="thin"><color auto="1"/></right>'
        .   '<top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="11">'
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        .   '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        .   '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
        .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top" wrapText="1"/></xf>'
        .   '<xf numFmtId="2" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
        .   '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        .   '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        .   '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
        .   '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
        .   '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
    }

    /** Bangun file .xlsx dan kembalikan path file sementara. Pemanggil wajib menghapusnya. */
    public function build(): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP "zip" tidak aktif, dibutuhkan untuk membuat file Excel.');
        }
        if (empty($this->sheets)) {
            $this->addSheet('Sheet1');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Gagal membuat file Excel sementara.');
        }
        $n = count($this->sheets);

        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $ct .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);

        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');

        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($this->sheets as $i => $sheet) {
            $id = $i + 1;
            $wb .= '<sheet name="' . self::xml($sheet['name']) . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
            $rels .= '<Relationship Id="rId' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $id . '.xml"/>';
            $zip->addFromString('xl/worksheets/sheet' . $id . '.xml', $this->sheetXml($sheet));
        }
        $wb .= '</sheets></workbook>';
        $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $rels .= '</Relationships>';
        $zip->addFromString('xl/workbook.xml', $wb);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->close();
        return $tmp;
    }

    /** Kirim file ke browser sebagai unduhan lalu hentikan eksekusi. */
    public function download(string $filename): void
    {
        $tmp = $this->build();
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'laporan.xlsx';
        if (!str_ends_with(strtolower($safe), '.xlsx')) {
            $safe .= '.xlsx';
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safe . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: private, max-age=0, must-revalidate');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }
}
