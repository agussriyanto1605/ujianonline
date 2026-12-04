<?php
declare(strict_types=1);

/**
 * Port dari services/scoring.py versi Flask. Bekerja langsung di atas baris
 * database (array asosiatif) karena PHP di sini tidak memakai ORM.
 */
class Scoring
{
    private static function normalizeText(?string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', strtolower((string) $value)));
    }

    private static function hasAnswerContent(string $questionType, ?string $rawText): bool
    {
        $raw = trim((string) $rawText);
        if ($raw === '') {
            return false;
        }
        if ($questionType === 'multiple_choice') {
            $parsed = json_loads($raw, null);
            if (!is_array($parsed)) {
                $parsed = array_values(array_filter(array_map('trim', explode(',', $raw))));
            }
            return !empty($parsed);
        }
        if ($questionType === 'matching' || $questionType === 'category') {
            $parsed = json_loads($raw, []);
            return is_array($parsed) && !empty($parsed);
        }
        return true;
    }

    /**
     * Kembalikan [is_correct|null, auto_score] untuk satu jawaban soal non-essay.
     * $question harus memuat 'question_type', 'answer_key', dan 'options' (list opsi:
     * ['label'=>..,'is_correct'=>bool,'match_key'=>?string]).
     */
    public static function scoreAnswer(array $question, ?string $answerText, float $weight, ?bool $partial = null): array
    {
        $qtype = $question['question_type'];
        $raw = $answerText ?? '';
        $key = self::keyAsPhp($question['answer_key'] ?? null);
        $options = $question['options'] ?? [];

        if (in_array($qtype, ['single_choice', 'true_false'], true)) {
            $selected = self::normalizeText($raw);
            $correctLabels = array_map(fn ($o) => strtolower($o['label']), array_filter($options, fn ($o) => (bool) $o['is_correct']));
            $isCorrect = in_array($selected, $correctLabels, true);
            return [$isCorrect, $isCorrect ? $weight : 0.0];
        }

        if ($qtype === 'multiple_choice') {
            $parsed = json_loads($raw, null);
            if (is_array($parsed)) {
                $selected = array_map('strtolower', array_map('strval', $parsed));
                sort($selected);
            } else {
                $selected = array_values(array_filter(array_map(fn ($x) => strtolower(trim($x)), explode(',', $raw))));
                sort($selected);
            }
            $correct = array_map(fn ($o) => strtolower($o['label']), array_filter($options, fn ($o) => (bool) $o['is_correct']));
            sort($correct);
            $isCorrect = $selected === $correct;
            return [$isCorrect, $isCorrect ? $weight : 0.0];
        }

        if ($qtype === 'short_answer') {
            $alternatives = is_array($key) ? $key : [$key];
            $normalizedAlternatives = array_map(fn ($v) => self::normalizeText((string) $v), array_filter($alternatives, fn ($v) => $v !== null));
            $isCorrect = in_array(self::normalizeText($raw), $normalizedAlternatives, true);
            return [$isCorrect, $isCorrect ? $weight : 0.0];
        }

        if ($qtype === 'matching') {
            $submitted = json_loads($raw, []);
            $expected = is_array($key) ? $key : [];
            [$hits, $total] = self::matchingHits(is_array($submitted) ? $submitted : [], $expected);
            $isCorrect = $total > 0 && $hits === $total;
            if ($isCorrect) {
                return [true, $weight];
            }
            // Nilai sebagian per pasangan benar (opsional: 'matching_partial_credit' => true di config.php)
            if ($total > 0 && $hits > 0 && ($partial ?? (bool) config_val('matching_partial_credit', false))) {
                return [false, round($weight * $hits / $total, 4)];
            }
            return [false, 0.0];
        }

        if ($qtype === 'category') {
            // Soal kategori ala TKA: tiap pernyataan dipilihkan satu kategori. Penilaian memakai
            // perbandingan pasangan yang sama dengan menjodohkan (pernyataan => kategori).
            $submitted = json_loads($raw, []);
            $expected = is_array($key) ? $key : [];
            [$hits, $total] = self::matchingHits(is_array($submitted) ? $submitted : [], $expected);
            $isCorrect = $total > 0 && $hits === $total;
            if ($isCorrect) {
                return [true, $weight];
            }
            if ($total > 0 && $hits > 0 && ($partial ?? (bool) config_val('category_partial_credit', false))) {
                return [false, round($weight * $hits / $total, 4)];
            }
            return [false, 0.0];
        }

        // essay dinilai manual
        return [null, 0.0];
    }

    /**
     * Hitung pasangan menjodohkan yang benar. Hanya label yang ada di kunci yang dinilai
     * (baris pengecoh / kunci berlebih pada jawaban diabaikan); label tidak peka huruf besar-kecil
     * dan teks pasangan dibandingkan tanpa peduli spasi berlebih maupun huruf besar-kecil.
     * @return array{0:int,1:int} [jumlah benar, jumlah pasangan pada kunci]
     */
    public static function matchingHits(array $submitted, array $expected): array
    {
        $norm = fn ($v) => trim((string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $v))));
        $given = [];
        foreach ($submitted as $label => $value) {
            if (is_array($value)) continue;
            $given[strtoupper(trim((string) $label))] = $norm($value);
        }
        $hits = 0;
        $total = 0;
        foreach ($expected as $label => $value) {
            if (is_array($value) || $norm($value) === '') continue;
            $total++;
            if (($given[strtoupper(trim((string) $label))] ?? '') === $norm($value)) $hits++;
        }
        return [$hits, $total];
    }

    private static function keyAsPhp(?string $answerKey)
    {
        if (!$answerKey) return null;
        $decoded = json_loads($answerKey, null);
        return $decoded ?? $answerKey;
    }

    /**
     * Hitung ulang skor sebuah sesi ujian dari jawaban tersimpan, lalu simpan ke DB.
     * Mengembalikan array ringkasan skor.
     */
    public static function recalculateSession(int $sessionId): array
    {
        $session = Database::one('SELECT * FROM student_exam_sessions WHERE id = :id', ['id' => $sessionId]);
        if (!$session) {
            throw new RuntimeException('Sesi ujian tidak ditemukan.');
        }
        $exam = Database::one('SELECT * FROM exams WHERE id = :id', ['id' => $session['exam_id']]);
        $links = Database::all(
            'SELECT eq.question_id, eq.weight_override, q.question_type, q.weight, q.answer_key
             FROM exam_questions eq JOIN questions q ON q.id = eq.question_id WHERE eq.exam_id = :eid',
            ['eid' => $exam['id']]
        );
        $presentedIds = json_loads($session['question_order'] ?? null, null);
        if (!is_array($presentedIds)) {
            $presentedIds = array_map(fn ($l) => (int) $l['question_id'], $links);
        }
        $presentedIds = array_map('intval', $presentedIds);

        $answers = Database::all('SELECT * FROM student_answers WHERE session_id = :sid', ['sid' => $sessionId]);
        $answersByQ = [];
        foreach ($answers as $a) {
            $answersByQ[(int) $a['question_id']] = $a;
        }

        $totalWeight = 0.0;
        $earned = 0.0;
        $correct = 0;
        $wrong = 0;
        $blank = 0;

        foreach ($links as $link) {
            $qid = (int) $link['question_id'];
            if (!in_array($qid, $presentedIds, true)) {
                continue;
            }
            $weight = $link['weight_override'] !== null ? (float) $link['weight_override'] : (float) $link['weight'];
            $totalWeight += $weight;
            $answer = $answersByQ[$qid] ?? null;

            if (!$answer || !self::hasAnswerContent($link['question_type'], $answer['answer_text'] ?? null)) {
                $blank++;
                continue;
            }

            if ($link['question_type'] === 'essay') {
                $finalScore = $answer['manual_score'] !== null ? (float) $answer['manual_score'] : (float) $answer['auto_score'];
                $earned += $finalScore;
                if ($answer['manual_score'] !== null) {
                    if ((float) $answer['manual_score'] > 0) $correct++; else $wrong++;
                }
                continue;
            }

            $options = Database::all(
                'SELECT label, is_correct, match_key FROM question_options WHERE question_id = :qid',
                ['qid' => $qid]
            );
            $question = [
                'question_type' => $link['question_type'],
                'answer_key' => $link['answer_key'],
                'options' => $options,
            ];
            [$isCorrect, $autoScore] = self::scoreAnswer($question, $answer['answer_text'], $weight, isset($exam['partial_credit']) ? (bool) $exam['partial_credit'] : null);
            Database::run(
                'UPDATE student_answers SET is_correct = :ic, auto_score = :sc WHERE id = :id',
                ['ic' => $isCorrect === null ? null : (int) $isCorrect, 'sc' => $autoScore, 'id' => $answer['id']]
            );
            if ($answer['manual_score'] !== null) { // koreksi manual guru menimpa nilai otomatis (semua tipe soal)
                $autoScore = min(max((float) $answer['manual_score'], 0.0), $weight);
                $isCorrect = $autoScore >= $weight && $weight > 0;
            }
            $earned += $autoScore;
            if ($isCorrect) $correct++; else $wrong++;
        }

        $percentage = $totalWeight > 0 ? round(($earned / $totalWeight) * 100, 2) : 0.0;
        $summary = [
            'score' => round($earned, 2), 'max_score' => round($totalWeight, 2), 'percentage' => $percentage,
            'correct_count' => $correct, 'wrong_count' => $wrong, 'blank_count' => $blank,
        ];
        Database::run(
            'UPDATE student_exam_sessions SET score=:score, max_score=:max_score, percentage=:percentage,
             correct_count=:correct_count, wrong_count=:wrong_count, blank_count=:blank_count WHERE id=:id',
            $summary + ['id' => $sessionId]
        );
        return $summary;
    }

    private static function substantiallyWorked(array $item): bool
    {
        $answered = (int) $item['correct_count'] + (int) $item['wrong_count'];
        $blank = (int) $item['blank_count'];
        if ($answered === 0 && $blank === 0) {
            return true;
        }
        return $answered >= $blank;
    }

    /** Pilih percobaan resmi dari daftar sesi yang sudah submitted_at terisi. */
    public static function selectOfficialAttempt(array $completedSessions, string $attemptScoreMode): ?array
    {
        if (empty($completedSessions)) {
            return null;
        }
        $worked = array_filter($completedSessions, [self::class, 'substantiallyWorked']);
        $pool = !empty($worked) ? array_values($worked) : $completedSessions;

        usort($pool, function ($a, $b) use ($attemptScoreMode) {
            if ($attemptScoreMode === 'latest') {
                return [$a['attempt_number'], $a['id']] <=> [$b['attempt_number'], $b['id']];
            }
            return [(float) $a['percentage'], $a['attempt_number'], $a['id']] <=> [(float) $b['percentage'], $b['attempt_number'], $b['id']];
        });
        return end($pool);
    }

    /** Tutup paksa sesi yang deadline-nya lewat tapi masih in_progress. Dipanggil oportunistik. */
    public static function finalizeOverdueSessions(int $batchLimit = 200): int
    {
        $now = utcnow();
        $stmt = Database::pdo()->prepare(
            "SELECT id FROM student_exam_sessions WHERE status = 'in_progress' AND deadline_at <= :now LIMIT " . (int) $batchLimit
        );
        $stmt->execute(['now' => $now]);
        $overdue = $stmt->fetchAll();

        $fixed = 0;
        foreach ($overdue as $row) {
            Database::run(
                "UPDATE student_exam_sessions SET status='auto_submitted', submitted_at=:now WHERE id=:id",
                ['now' => $now, 'id' => $row['id']]
            );
            self::recalculateSession((int) $row['id']);
            $fixed++;
        }
        return $fixed;
    }
}
