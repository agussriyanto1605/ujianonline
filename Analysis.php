<?php
declare(strict_types=1);

/**
 * Analisis butir soal & jawaban untuk satu ujian.
 * Dasar hitung: percobaan resmi tiap siswa (sesuai pengaturan "nilai percobaan" ujian).
 *  - Tingkat kesukaran (p)   = rata-rata perolehan skor soal / bobot soal (0..1)
 *  - Daya pembeda (D)        = p kelompok atas (27%) - p kelompok bawah (27%)
 *  - Pengecoh                = sebaran pilihan jawaban pada soal pilihan ganda
 *  - Reliabilitas (Cronbach) = konsistensi internal butir (bila semua siswa mendapat soal yang sama)
 */
class Analysis
{
    public static function difficultyLabel(?float $p): string
    {
        if ($p === null) return '-';
        if ($p <= 0.30) return 'Sukar';
        if ($p <= 0.70) return 'Sedang';
        return 'Mudah';
    }

    public static function discriminationLabel(?float $d): string
    {
        if ($d === null) return '-';
        if ($d >= 0.40) return 'Sangat baik';
        if ($d >= 0.30) return 'Baik';
        if ($d >= 0.20) return 'Cukup';
        if ($d >= 0.0) return 'Jelek';
        return 'Sangat jelek';
    }

    public static function recommendation(?float $p, ?float $d): string
    {
        if ($d === null) return 'Data belum cukup';
        if ($d < 0.0) return 'Buang / ganti soal';
        if ($d < 0.20) return 'Revisi soal';
        if ($p !== null && ($p < 0.15 || $p > 0.90)) return 'Periksa tingkat kesukaran';
        return 'Layak dipakai';
    }

    /** Sesi selesai -> satu percobaan resmi per siswa, urut kelas lalu nama. */
    public static function officialSessions(array $exam): array
    {
        $rows = Database::all(
            'SELECT s.*, u.full_name, sp.nis, c.name AS class_name
             FROM student_exam_sessions s JOIN users u ON u.id = s.student_id
             LEFT JOIN students sp ON sp.user_id = u.id LEFT JOIN classes c ON c.id = sp.class_id
             WHERE s.exam_id = :id AND s.submitted_at IS NOT NULL
             ORDER BY c.name, u.full_name, s.attempt_number',
            ['id' => $exam['id']]
        );
        $byStudent = [];
        foreach ($rows as $r) {
            $byStudent[(int) $r['student_id']][] = $r;
        }
        $out = [];
        foreach ($byStudent as $list) {
            $off = Scoring::selectOfficialAttempt($list, (string) $exam['attempt_score_mode']);
            if ($off) {
                $out[] = $off;
            }
        }
        usort($out, fn ($a, $b) => [(string) $a['class_name'], (string) $a['full_name']] <=> [(string) $b['class_name'], (string) $b['full_name']]);
        return $out;
    }

    /** Soal terpasang pada ujian (berurutan) beserta opsi & bobot efektif. Nomor mulai 1. */
    public static function examQuestions(int $examId): array
    {
        $questions = Database::all(
            'SELECT q.*, eq.weight_override, eq.position AS eq_position
             FROM exam_questions eq JOIN questions q ON q.id = eq.question_id
             WHERE eq.exam_id = :id ORDER BY eq.position, q.id',
            ['id' => $examId]
        );
        if (!$questions) {
            return [];
        }
        $ids = implode(',', array_map(fn ($q) => (int) $q['id'], $questions));
        $optionsByQ = [];
        foreach (Database::all("SELECT * FROM question_options WHERE question_id IN ({$ids}) ORDER BY question_id, position, id") as $o) {
            $optionsByQ[(int) $o['question_id']][] = $o;
        }
        foreach ($questions as $i => &$q) {
            $q['number'] = $i + 1;
            $q['options'] = $optionsByQ[(int) $q['id']] ?? [];
            $q['eff_weight'] = $q['weight_override'] !== null ? (float) $q['weight_override'] : (float) $q['weight'];
        }
        unset($q);
        return $questions;
    }

    private static function hasContent(string $type, ?string $text): bool
    {
        $raw = trim((string) $text);
        if ($raw === '') return false;
        if ($type === 'multiple_choice' || $type === 'matching' || $type === 'category') {
            $parsed = json_loads($raw, null);
            if (is_array($parsed)) return !empty($parsed);
            return $type === 'multiple_choice';
        }
        return true;
    }

    private static function variance(array $values): float
    {
        $n = count($values);
        if ($n < 2) return 0.0;
        $mean = array_sum($values) / $n;
        $sum = 0.0;
        foreach ($values as $v) {
            $sum += ($v - $mean) ** 2;
        }
        return $sum / ($n - 1);
    }

    public static function analyze(array $exam): array
    {
        $questions = self::examQuestions((int) $exam['id']);
        $sessions = self::officialSessions($exam);
        $n = count($sessions);

        $answers = [];
        if ($sessions) {
            $in = implode(',', array_map(fn ($s) => (int) $s['id'], $sessions));
            foreach (Database::all("SELECT * FROM student_answers WHERE session_id IN ({$in})") as $a) {
                $answers[(int) $a['session_id']][(int) $a['question_id']] = $a;
            }
        }

        // Urutan siswa dari nilai tertinggi (untuk kelompok atas/bawah).
        $ranked = $sessions;
        usort($ranked, fn ($a, $b) => (float) $b['percentage'] <=> (float) $a['percentage']);
        $groupSize = $n >= 4 ? max(1, (int) round($n * 0.27)) : 0;
        $upperIds = $groupSize ? array_map(fn ($s) => (int) $s['id'], array_slice($ranked, 0, $groupSize)) : [];
        $lowerIds = $groupSize ? array_map(fn ($s) => (int) $s['id'], array_slice($ranked, -$groupSize)) : [];

        // Matriks skor ratio [sessionId][questionId] => 0..1 | null (tidak disajikan / belum dinilai)
        $matrix = [];
        $presented = [];
        foreach ($sessions as $s) {
            $sid = (int) $s['id'];
            $order = json_loads($s['question_order'] ?? null, null);
            $presentedIds = is_array($order) ? array_map('intval', $order) : array_map(fn ($q) => (int) $q['id'], $questions);
            $presented[$sid] = array_flip($presentedIds);
        }

        foreach ($questions as &$q) {
            $qid = (int) $q['id'];
            $type = (string) $q['question_type'];
            $weight = (float) $q['eff_weight'];
            $keyDecoded = json_loads($q['answer_key'] ?? null, null);
            $stats = [
                'presented' => 0, 'answered' => 0, 'blank' => 0, 'correct' => 0, 'partial' => 0, 'wrong' => 0, 'ungraded' => 0,
                'option_counts' => [], 'pair_stats' => [], 'top_wrong' => [], 'avg_score' => null,
            ];
            foreach ($q['options'] as $o) {
                $stats['option_counts'][strtoupper((string) $o['label'])] = 0;
            }
            $ratios = [];
            $upper = [];
            $lower = [];
            $wrongFreq = [];
            $expectedMap = (in_array($type, ['matching', 'category'], true) && is_array($keyDecoded)) ? $keyDecoded : [];
            if ($type === 'matching' || $type === 'category') {
                foreach ($q['options'] as $o) {
                    $label = strtoupper((string) $o['label']);
                    if (trim((string) $o['text']) === '' || !isset($expectedMap[$label])) continue;
                    $stats['pair_stats'][$label] = ['text' => (string) $o['text'], 'answered' => 0, 'correct' => 0];
                }
            }

            foreach ($sessions as $s) {
                $sid = (int) $s['id'];
                if (!isset($presented[$sid][$qid])) {
                    $matrix[$sid][$qid] = null;
                    continue;
                }
                $stats['presented']++;
                $a = $answers[$sid][$qid] ?? null;
                $ratio = 0.0;
                if (!$a || !self::hasContent($type, $a['answer_text'] ?? null)) {
                    $stats['blank']++;
                    $matrix[$sid][$qid] = 0.0;
                } else {
                    $stats['answered']++;
                    $isEssay = $type === 'essay';
                    if ($isEssay && $a['manual_score'] === null) {
                        $stats['ungraded']++;
                        $matrix[$sid][$qid] = null;
                        continue;
                    }
                    $earned = $a['manual_score'] !== null ? (float) $a['manual_score'] : (float) $a['auto_score'];
                    $ratio = $weight > 0 ? min(1.0, $earned / $weight) : 0.0;
                    $matrix[$sid][$qid] = $ratio;
                    if ($ratio >= 0.999) $stats['correct']++;
                    elseif ($ratio > 0) $stats['partial']++;
                    else $stats['wrong']++;

                    $text = (string) $a['answer_text'];
                    if (in_array($type, ['single_choice', 'true_false'], true)) {
                        $lab = strtoupper(trim($text));
                        if (isset($stats['option_counts'][$lab])) $stats['option_counts'][$lab]++;
                    } elseif ($type === 'multiple_choice') {
                        $sel = json_loads($text, null);
                        if (!is_array($sel)) $sel = array_filter(array_map('trim', explode(',', $text)));
                        foreach ($sel as $lab) {
                            $lab = strtoupper((string) $lab);
                            if (isset($stats['option_counts'][$lab])) $stats['option_counts'][$lab]++;
                        }
                    } elseif ($type === 'matching' || $type === 'category') {
                        $given = json_loads($text, []);
                        if (is_array($given)) {
                            foreach ($stats['pair_stats'] as $lab => &$ps) {
                                if (isset($given[$lab]) && $given[$lab] !== '') {
                                    $ps['answered']++;
                                    if (mb_strtolower(trim((string) $given[$lab])) === mb_strtolower(trim((string) $expectedMap[$lab]))) $ps['correct']++;
                                }
                            }
                            unset($ps);
                        }
                    } elseif ($type === 'short_answer' && $ratio < 0.999) {
                        $norm = trim(preg_replace('/\s+/', ' ', mb_strtolower($text)));
                        if ($norm !== '') $wrongFreq[$norm] = ($wrongFreq[$norm] ?? 0) + 1;
                    }
                }
                $ratios[] = $ratio;
                if (in_array($sid, $upperIds, true)) $upper[] = $ratio;
                if (in_array($sid, $lowerIds, true)) $lower[] = $ratio;
            }

            $p = $ratios ? array_sum($ratios) / count($ratios) : null;
            $d = ($groupSize && $upper && $lower) ? (array_sum($upper) / count($upper)) - (array_sum($lower) / count($lower)) : null;
            arsort($wrongFreq);
            $stats['top_wrong'] = array_slice($wrongFreq, 0, 5, true);
            $stats['p'] = $p;
            $stats['d'] = $d;
            $stats['p_label'] = self::difficultyLabel($p);
            $stats['d_label'] = self::discriminationLabel($d);
            $stats['recommendation'] = self::recommendation($p, $d);
            $stats['avg_score'] = $p !== null ? round($p * $weight, 2) : null;
            $q['stats'] = $stats;
        }
        unset($q);

        // Ringkasan nilai
        $pcts = array_map(fn ($s) => (float) $s['percentage'], $sessions);
        sort($pcts);
        $count = count($pcts);
        $mean = $count ? array_sum($pcts) / $count : null;
        $median = null;
        if ($count) {
            $mid = intdiv($count, 2);
            $median = $count % 2 ? $pcts[$mid] : ($pcts[$mid - 1] + $pcts[$mid]) / 2;
        }
        $sd = $count > 1 ? sqrt(self::variance($pcts)) : null;
        $pass = count(array_filter($pcts, fn ($v) => $v >= (float) $exam['kkm']));

        // Cronbach alpha hanya bila semua siswa mendapat himpunan soal yang sama dan sudah dinilai.
        $alpha = null;
        if ($n >= 3) {
            $cols = [];
            foreach ($questions as $q) {
                $qid = (int) $q['id'];
                $ok = true;
                foreach ($sessions as $s) {
                    if (($matrix[(int) $s['id']][$qid] ?? null) === null) { $ok = false; break; }
                }
                if ($ok) $cols[] = $qid;
            }
            $k = count($cols);
            if ($k >= 2) {
                $sumItemVar = 0.0;
                $totals = array_fill(0, $n, 0.0);
                foreach ($cols as $qid) {
                    $vals = [];
                    foreach ($sessions as $i => $s) {
                        $v = (float) $matrix[(int) $s['id']][$qid];
                        $vals[] = $v;
                        $totals[$i] += $v;
                    }
                    $sumItemVar += self::variance($vals);
                }
                $totalVar = self::variance($totals);
                if ($totalVar > 0) {
                    $alpha = ($k / ($k - 1)) * (1 - $sumItemVar / $totalVar);
                }
            }
        }

        $avgP = null;
        $ps = array_filter(array_map(fn ($q) => $q['stats']['p'], $questions), fn ($v) => $v !== null);
        if ($ps) $avgP = array_sum($ps) / count($ps);

        return [
            'exam' => $exam,
            'questions' => $questions,
            'sessions' => $sessions,
            'matrix' => $matrix,
            'group_size' => $groupSize,
            'summary' => [
                'n' => $n, 'mean' => $mean, 'max' => $count ? max($pcts) : null, 'min' => $count ? min($pcts) : null,
                'median' => $median, 'sd' => $sd, 'pass_count' => $pass, 'pass_pct' => $count ? $pass / $count * 100 : null,
                'alpha' => $alpha, 'avg_p' => $avgP,
            ],
        ];
    }

    /**
     * Analisis hasil ujian: sebaran nilai, ketuntasan, perbandingan kelas, capaian per materi/bagian/level/bentuk soal,
     * daftar peringkat & peserta remedial (beserta materi terlemah), serta ringkasan TOEFL bila model skor TOEFL.
     * @param array $an hasil self::analyze()
     */
    public static function results(array $an): array
    {
        $exam = $an['exam'];
        $kkm = (float) $exam['kkm'];
        $sessions = $an['sessions'];
        $questions = $an['questions'];
        $matrix = $an['matrix'];

        // Sebaran nilai (10 kelas interval) dan predikat
        $bins = [];
        for ($i = 0; $i < 10; $i++) $bins[] = ['label' => ($i * 10) . ($i === 9 ? '-100' : '-' . ($i * 10 + 9)), 'count' => 0];
        $grades = ['A (90-100)' => 0, 'B (80-89)' => 0, 'C (70-79)' => 0, 'D (<70)' => 0];
        foreach ($sessions as $ses) {
            $v = (float) $ses['percentage'];
            $bins[min(9, max(0, (int) floor($v / 10)))]['count']++;
            if ($v >= 90) $grades['A (90-100)']++; elseif ($v >= 80) $grades['B (80-89)']++; elseif ($v >= 70) $grades['C (70-79)']++; else $grades['D (<70)']++;
        }

        // Per kelas
        $byClass = [];
        foreach ($sessions as $ses) $byClass[(string) ($ses['class_name'] ?: '-')][] = (float) $ses['percentage'];
        ksort($byClass);
        $classes = [];
        foreach ($byClass as $name => $vals) {
            $pass = count(array_filter($vals, fn ($v) => $v >= $kkm));
            $classes[] = ['name' => $name, 'n' => count($vals), 'mean' => array_sum($vals) / count($vals), 'max' => max($vals), 'min' => min($vals), 'pass' => $pass, 'pass_pct' => $pass / count($vals) * 100];
        }

        // Capaian per kelompok soal (rata-rata p -> persen)
        $group = function (callable $keyFn) use ($questions): array {
            $acc = [];
            foreach ($questions as $q) {
                $k = trim((string) $keyFn($q));
                if ($k === '') continue;
                $acc[$k]['label'] = $k;
                $acc[$k]['items'] = ($acc[$k]['items'] ?? 0) + 1;
                if ($q['stats']['p'] !== null) { $acc[$k]['sum'] = ($acc[$k]['sum'] ?? 0) + $q['stats']['p']; $acc[$k]['cnt'] = ($acc[$k]['cnt'] ?? 0) + 1; }
            }
            $out = [];
            foreach ($acc as $a) $out[] = ['label' => $a['label'], 'items' => $a['items'], 'pct' => !empty($a['cnt']) ? $a['sum'] / $a['cnt'] * 100 : null];
            usort($out, fn ($a, $b) => ($a['pct'] ?? 101) <=> ($b['pct'] ?? 101));
            return $out;
        };
        $byMaterial = $group(fn ($q) => $q['material'] ?? '');
        $bySection = $group(fn ($q) => Toefl::sectionLabel($q['section'] ?? null));
        $byLevel = $group(fn ($q) => strtoupper((string) ($q['cognitive_level'] ?? '')));
        $byType = $group(fn ($q) => question_type_label((string) $q['question_type']));

        // Soal tersulit / termudah / perlu revisi
        $withP = array_values(array_filter($questions, fn ($q) => $q['stats']['p'] !== null));
        usort($withP, fn ($a, $b) => $a['stats']['p'] <=> $b['stats']['p']);
        $hardest = array_slice($withP, 0, 5);
        $easiest = array_slice(array_reverse($withP), 0, 5);
        $revise = array_values(array_filter($questions, fn ($q) => $q['stats']['d'] !== null && $q['stats']['d'] < 0.20));

        // Materi per soal untuk analisis tiap peserta
        $materialOf = [];
        foreach ($questions as $q) {
            $m = trim((string) ($q['material'] ?? ''));
            if ($m === '') $m = trim((string) ($q['section'] ?? ''));
            if ($m !== '') $materialOf[(int) $q['id']] = $m;
        }
        $students = [];
        foreach ($sessions as $ses) {
            $sid = (int) $ses['id'];
            $per = [];
            foreach ($materialOf as $qid => $m) {
                $r = $matrix[$sid][$qid] ?? null;
                if ($r === null) continue;
                $per[$m]['sum'] = ($per[$m]['sum'] ?? 0) + $r;
                $per[$m]['n'] = ($per[$m]['n'] ?? 0) + 1;
            }
            $weak = [];
            foreach ($per as $m => $a) $weak[$m] = $a['sum'] / $a['n'] * 100;
            asort($weak);
            $dur = ($ses['submitted_at'] && $ses['started_at']) ? max(0, (strtotime($ses['submitted_at'] . ' UTC') - strtotime($ses['started_at'] . ' UTC')) / 60) : null;
            $students[] = [
                'name' => $ses['full_name'], 'nis' => $ses['nis'], 'class' => $ses['class_name'], 'score' => (float) $ses['percentage'],
                'correct' => (int) $ses['correct_count'], 'wrong' => (int) $ses['wrong_count'], 'blank' => (int) $ses['blank_count'],
                'violations' => (int) $ses['violation_count'], 'minutes' => $dur, 'weak' => array_slice($weak, 0, 2, true), 'session_id' => $sid,
            ];
        }
        $ranked = $students;
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $remedial = array_values(array_filter($ranked, fn ($s) => $s['score'] < $kkm));
        usort($remedial, fn ($a, $b) => $a['score'] <=> $b['score']);

        $mins = array_filter(array_column($students, 'minutes'), fn ($v) => $v !== null);
        $toefl = null;
        if (($exam['score_model'] ?? 'standard') === 'toefl_itp' && $sessions) {
            $acc = []; $totals = [];
            foreach ($sessions as $ses) {
                $t = Toefl::summarize((int) $ses['id']);
                if (!$t) continue;
                foreach ($t['sections'] as $k => $sec) { $acc[$k]['label'] = $sec['label']; $acc[$k]['scaled'][] = $sec['scaled']; $acc[$k]['pct'][] = $sec['total'] ? $sec['correct'] / $sec['total'] * 100 : 0; }
                if ($t['total'] !== null) $totals[] = $t['total'];
            }
            $toefl = ['sections' => array_map(fn ($a) => ['label' => $a['label'], 'avg_scaled' => array_sum($a['scaled']) / count($a['scaled']), 'avg_pct' => array_sum($a['pct']) / count($a['pct'])], $acc),
                      'avg_total' => $totals ? array_sum($totals) / count($totals) : null, 'max_total' => $totals ? max($totals) : null, 'min_total' => $totals ? min($totals) : null];
        }

        return [
            'bins' => $bins, 'grades' => $grades, 'classes' => $classes,
            'by_material' => $byMaterial, 'by_section' => $bySection, 'by_level' => $byLevel, 'by_type' => $byType,
            'hardest' => $hardest, 'easiest' => $easiest, 'revise' => $revise,
            'ranked' => $ranked, 'remedial' => $remedial, 'toefl' => $toefl,
            'avg_minutes' => $mins ? array_sum($mins) / count($mins) : null,
            'avg_violations' => $students ? array_sum(array_column($students, 'violations')) / count($students) : null,
            'blank_rate' => $students ? array_sum(array_column($students, 'blank')) / max(1, array_sum(array_map(fn ($s) => $s['correct'] + $s['wrong'] + $s['blank'], $students))) * 100 : null,
        ];
    }
}
