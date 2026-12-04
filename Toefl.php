<?php
declare(strict_types=1);

/**
 * Bagian soal & estimasi skor model TOEFL ITP (Listening, Structure & Written Expression, Reading).
 *
 * CATATAN PENTING: tabel konversi resmi ETS bersifat hak milik dan tidak disertakan. Skor di sini adalah
 * ESTIMASI (prediction) memakai interpolasi linear dari proporsi jawaban benar per bagian:
 *   skala bagian = min + (benar / jumlah soal) x (maks - min)      (default 31-68, Reading 31-67)
 *   skor total   = (skala Listening + Structure + Reading) x 10 / 3  -> kisaran 310-677
 * Total hanya dihitung bila ketiga bagian ada pada ujian. Rentang bisa diubah lewat 'toefl_scale' di config.php,
 * mis. 'toefl_scale' => ['listening' => [24, 68], 'structure' => [20, 68], 'reading' => [21, 67]].
 */
class Toefl
{
    public const SECTIONS = [
        'listening' => ['label' => 'Listening Comprehension', 'short' => 'Listening', 'min' => 31, 'max' => 68],
        'structure' => ['label' => 'Structure & Written Expression', 'short' => 'Structure', 'min' => 31, 'max' => 68],
        'reading'   => ['label' => 'Reading Comprehension', 'short' => 'Reading', 'min' => 31, 'max' => 67],
    ];

    /** Nilai bebas ("Listening", "Part A", "Reading Comprehension", "Structure and Written Expression") => kunci baku atau null. */
    public static function normalizeSection(?string $value): ?string
    {
        $v = strtolower(trim((string) $value));
        if ($v === '') return null;
        if (str_contains($v, 'listen') || str_contains($v, 'dengar') || str_contains($v, 'simak')) return 'listening';
        if (str_contains($v, 'struct') || str_contains($v, 'grammar') || str_contains($v, 'written') || str_contains($v, 'tata bahasa')) return 'structure';
        if (str_contains($v, 'read') || str_contains($v, 'baca')) return 'reading';
        return null;
    }

    /** Urutan bagian untuk pengelompokan: Listening, Structure, Reading, lalu bagian lain (urut abjad), tanpa bagian di akhir. */
    public static function sectionRank(?string $value): int
    {
        $key = self::normalizeSection($value);
        if ($key !== null) return array_search($key, array_keys(self::SECTIONS), true);
        return trim((string) $value) === '' ? 1000 : 100;
    }

    public static function sectionLabel(?string $value): string
    {
        $key = self::normalizeSection($value);
        if ($key !== null) return self::SECTIONS[$key]['label'];
        return trim((string) $value);
    }

    /** Skala satu bagian dari jumlah benar. */
    public static function scaled(string $key, int $correct, int $total): int
    {
        $range = (array) (config_val('toefl_scale', [])[$key] ?? []);
        $min = (int) ($range[0] ?? self::SECTIONS[$key]['min']);
        $max = (int) ($range[1] ?? self::SECTIONS[$key]['max']);
        if ($total <= 0) return $min;
        $correct = max(0, min($correct, $total));
        return (int) round($min + ($correct / $total) * ($max - $min));
    }

    /** Skor total 310-677 dari tiga skala bagian. */
    public static function totalFromScaled(int $l, int $s, int $r): int
    {
        return (int) max(310, min(677, round(($l + $s + $r) * 10 / 3)));
    }

    /**
     * Hitung ringkasan TOEFL sebuah sesi dari jawaban tersimpan (panggil setelah Scoring::recalculateSession).
     * @return array{sections: array<string, array>, total: ?int, complete: bool}|null null bila tak ada soal berbagian TOEFL
     */
    public static function summarize(int $sessionId): ?array
    {
        $session = Database::one('SELECT question_order FROM student_exam_sessions WHERE id = :id', ['id' => $sessionId]);
        $ids = $session ? json_loads($session['question_order'] ?? null, []) : [];
        if (!is_array($ids) || !$ids) return null;
        $ids = array_map('intval', $ids);
        $in = implode(',', $ids);
        $sections = [];
        foreach (Database::all("SELECT id, section FROM questions WHERE id IN ({$in})") as $q) {
            $key = self::normalizeSection($q['section'] ?? null);
            if ($key === null) continue;
            $sections[(int) $q['id']] = $key;
        }
        if (!$sections) return null;
        $correctByQ = [];
        foreach (Database::all('SELECT question_id, is_correct FROM student_answers WHERE session_id = :sid', ['sid' => $sessionId]) as $a) {
            $correctByQ[(int) $a['question_id']] = (int) $a['is_correct'] === 1;
        }
        $out = [];
        foreach (array_keys(self::SECTIONS) as $key) {
            $qids = array_keys(array_filter($sections, fn ($k) => $k === $key));
            if (!$qids) continue;
            $correct = count(array_filter($qids, fn ($id) => $correctByQ[$id] ?? false));
            $out[$key] = [
                'label' => self::SECTIONS[$key]['label'], 'short' => self::SECTIONS[$key]['short'],
                'correct' => $correct, 'total' => count($qids), 'scaled' => self::scaled($key, $correct, count($qids)),
            ];
        }
        $complete = count($out) === count(self::SECTIONS);
        return [
            'sections' => $out, 'complete' => $complete,
            'total' => $complete ? self::totalFromScaled($out['listening']['scaled'], $out['structure']['scaled'], $out['reading']['scaled']) : null,
        ];
    }
}
