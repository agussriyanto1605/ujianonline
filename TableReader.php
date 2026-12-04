<?php
declare(strict_types=1);

/**
 * Pembaca tabel sederhana untuk impor: .xlsx (ZipArchive + DOM, tanpa pustaka luar) dan .csv.
 * Mengembalikan baris-baris sebagai array of array string (sel kosong = '').
 */
class TableReader
{
    public static function read(string $path, string $ext, ?string $preferSheet = null): array
    {
        $ext = strtolower($ext);
        if ($ext === 'csv' || $ext === 'txt') return self::readCsv($path);
        if ($ext === 'xlsx') return self::readXlsx($path, $preferSheet);
        throw new InvalidArgumentException('Format file harus .xlsx atau .csv (simpan .xls lama sebagai .xlsx terlebih dulu).');
    }

    private static function readCsv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($raw, "\n") ?: '';
        $best = ',';
        $bestCount = -1;
        foreach ([',', ';', "\t", '|'] as $d) {
            $c = substr_count($firstLine, $d);
            if ($c > $bestCount) { $bestCount = $c; $best = $d; }
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $rows = [];
        while (($cols = fgetcsv($fh, 0, $best, '"', '')) !== false) {
            if ($cols === [null]) continue;
            $rows[] = array_map(fn ($v) => trim((string) $v), $cols);
        }
        fclose($fh);
        return $rows;
    }

    private static function readXlsx(string $path, ?string $preferSheet): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP "zip" tidak aktif di server ini, dibutuhkan untuk membaca file .xlsx. Simpan sebagai .csv lalu impor lagi.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new InvalidArgumentException('File Excel tidak dapat dibuka (rusak atau bukan .xlsx).');
        try {
            $wbXml = $zip->getFromName('xl/workbook.xml');
            if ($wbXml === false) throw new InvalidArgumentException('File ini bukan Excel (.xlsx) yang valid.');
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

            $wb = new DOMDocument();
            $wb->loadXML($wbXml);
            $rels = [];
            if ($relsXml !== false) {
                $rd = new DOMDocument();
                $rd->loadXML($relsXml);
                foreach ($rd->getElementsByTagName('Relationship') as $r) $rels[$r->getAttribute('Id')] = $r->getAttribute('Target');
            }
            $sheets = [];
            foreach ($wb->getElementsByTagName('sheet') as $s) {
                $rid = $s->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                $target = $rels[$rid] ?? null;
                if ($target === null) continue;
                $target = ltrim($target, '/');
                $sheets[] = ['name' => $s->getAttribute('name'), 'path' => str_starts_with($target, 'xl/') ? $target : 'xl/' . $target];
            }
            if (!$sheets) throw new InvalidArgumentException('Tidak ada lembar kerja pada file Excel.');
            $chosen = $sheets[0];
            if ($preferSheet !== null) {
                foreach ($sheets as $s) {
                    if (mb_strtolower(trim($s['name'])) === mb_strtolower($preferSheet)) { $chosen = $s; break; }
                }
            }

            $shared = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $sd = new DOMDocument();
                $sd->loadXML($ssXml);
                foreach ($sd->getElementsByTagName('si') as $si) {
                    $t = '';
                    foreach ($si->getElementsByTagName('t') as $tn) $t .= $tn->textContent;
                    $shared[] = $t;
                }
            }

            $sheetXml = $zip->getFromName($chosen['path']);
            if ($sheetXml === false) throw new InvalidArgumentException('Lembar kerja tidak dapat dibaca.');
            $doc = new DOMDocument();
            $doc->loadXML($sheetXml);
            $rows = [];
            foreach ($doc->getElementsByTagName('row') as $rowNode) {
                $cells = [];
                $max = -1;
                foreach ($rowNode->getElementsByTagName('c') as $c) {
                    $ref = $c->getAttribute('r');
                    $col = self::colIndex($ref);
                    if ($col < 0) $col = $max + 1;
                    $type = $c->getAttribute('t');
                    $v = '';
                    if ($type === 'inlineStr') {
                        foreach ($c->getElementsByTagName('t') as $tn) $v .= $tn->textContent;
                    } else {
                        $vn = $c->getElementsByTagName('v')->item(0);
                        $raw = $vn ? $vn->textContent : '';
                        if ($type === 's') $v = $shared[(int) $raw] ?? '';
                        elseif ($type === 'b') $v = $raw === '1' ? 'TRUE' : 'FALSE';
                        elseif ($type === 'str' || $type === 'e') $v = $raw;
                        else $v = self::numberToString($raw);
                    }
                    $cells[$col] = trim($v);
                    $max = max($max, $col);
                }
                $line = [];
                for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? '';
                $rows[] = $line;
            }
            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function colIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/i', $ref, $m)) return -1;
        $n = 0;
        foreach (str_split(strtoupper($m[1])) as $ch) $n = $n * 26 + (ord($ch) - 64);
        return $n - 1;
    }

    /** Angka Excel (mis. NIS yang tersimpan sebagai angka) → teks tanpa notasi ilmiah/desimal semu. */
    private static function numberToString(string $raw): string
    {
        if ($raw === '' || !is_numeric($raw)) return $raw;
        $f = (float) $raw;
        if (floor($f) == $f && abs($f) < 1e15) return sprintf('%.0f', $f);
        return rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
    }
}
