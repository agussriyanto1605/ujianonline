<?php
declare(strict_types=1);

/**
 * Migrasi skema ringan (idempoten). Dijalankan otomatis satu kali per sesi login
 * sehingga database lama (hasil install versi sebelumnya) tetap bisa memakai fitur
 * baru tanpa import ulang. Bila hosting menolak ALTER TABLE, jalankan manual
 * database/migrate_v2.sql lewat phpMyAdmin.
 */
class Migrator
{
    private static function hasColumn(string $table, string $column): bool
    {
        $row = Database::one(
            'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        );
        return $row && (int) $row['c'] > 0;
    }

    private static function hasIndex(string $table, string $index): bool
    {
        $row = Database::one(
            'SELECT COUNT(*) AS c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
            ['t' => $table, 'i' => $index]
        );
        return $row && (int) $row['c'] > 0;
    }

    private static function addColumn(string $table, string $column, string $definition): void
    {
        if (!self::hasColumn($table, $column)) {
            Database::pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }

    /** Jalankan berkas .sql berisi pernyataan CREATE TABLE IF NOT EXISTS (dipisah ';' di akhir baris). */
    private static function runSqlFile(string $file): void
    {
        $sql = @file_get_contents($file);
        if ($sql === false) {
            return;
        }
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                Database::pdo()->exec($stmt);
            }
        }
    }

    /**
     * Banyak server: beberapa server bisa menjalankan migrasi bersamaan saat peserta pertama login setelah update.
     * Kunci MySQL (GET_LOCK) membuat hanya satu server yang mengubah skema; yang lain menunggu lalu mendapati skema sudah siap.
     */
    public static function ensure(): void
    {
        if (!empty($_SESSION['schema_v7_ok'])) {
            return;
        }
        $locked = false;
        try {
            $row = Database::one("SELECT GET_LOCK('rzq_exam_migrate', 30) AS l");
            $locked = (int) ($row['l'] ?? 0) === 1;
        } catch (Throwable $e) {
            // tanpa kunci: tetap jalan seperti sebelumnya
        }
        try {
            self::migrateAll();
        } finally {
            if ($locked) {
                try { Database::one("SELECT RELEASE_LOCK('rzq_exam_migrate') AS r"); } catch (Throwable $e) {}
            }
        }
    }

    private static function migrateAll(): void
    {
        if (!empty($_SESSION['schema_v7_ok'])) {
            return;
        }
        try {
            // Analisis butir & kisi-kisi
            self::addColumn('questions', 'indicator', 'TEXT NULL');
            self::addColumn('questions', 'cognitive_level', 'VARCHAR(20) NULL');

            // Kop sekolah
            self::addColumn('school_settings', 'kop_line1', 'VARCHAR(200) NULL');
            self::addColumn('school_settings', 'kop_line2', 'VARCHAR(200) NULL');
            self::addColumn('school_settings', 'kop_line3', 'VARCHAR(200) NULL');
            self::addColumn('school_settings', 'kop_address_override', 'TEXT NULL');
            self::addColumn('school_settings', 'kop_show_logo', 'TINYINT(1) NOT NULL DEFAULT 1');
            self::addColumn('school_settings', 'kop_logo_right_filename', 'VARCHAR(255) NULL');

            // Menjodohkan: teks pasangan bisa panjang (kalimat definisi)
            $col = Database::one(
                "SELECT CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'question_options' AND COLUMN_NAME = 'match_key'"
            );
            if ($col && (int) $col['len'] > 0 && (int) $col['len'] < 500) {
                Database::pdo()->exec('ALTER TABLE `question_options` MODIFY COLUMN `match_key` VARCHAR(500) NULL');
            }

            // Berita acara (satu baris per ujian + kelas/ruang; class_id 0 = semua kelas)
            Database::pdo()->exec(
                "CREATE TABLE IF NOT EXISTS exam_event_reports (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  exam_id INT NOT NULL,
                  class_id INT NOT NULL DEFAULT 0,
                  room VARCHAR(100) NULL,
                  session_label VARCHAR(50) NULL,
                  exam_date DATE NULL,
                  time_start VARCHAR(10) NULL,
                  time_end VARCHAR(10) NULL,
                  proctor1_name VARCHAR(150) NULL,
                  proctor1_nip VARCHAR(80) NULL,
                  proctor2_name VARCHAR(150) NULL,
                  proctor2_nip VARCHAR(80) NULL,
                  notes TEXT NULL,
                  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  UNIQUE KEY uq_event_exam_class (exam_id, class_id),
                  CONSTRAINT fk_event_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            // v3: lokasi GPS siswa (terakhir + riwayat) dan foto wajah hasil crop
            self::addColumn('users', 'card_password', 'VARCHAR(255) NULL');
            self::addColumn('student_answers', 'feedback', 'TEXT NULL');
            self::addColumn('student_answers', 'rubric_scores', 'TEXT NULL');
            self::addColumn('questions', 'essay_keywords', 'TEXT NULL');
            self::addColumn('questions', 'rubric', 'TEXT NULL');
            self::addColumn('questions', 'answer_guide', 'TEXT NULL');
            self::addColumn('questions', 'essay_min_words', 'INT NULL');
            self::addColumn('questions', 'essay_max_words', 'INT NULL');
            self::addColumn('users', 'last_gps_lat', 'DOUBLE NULL');
            self::addColumn('users', 'last_gps_lng', 'DOUBLE NULL');
            self::addColumn('users', 'last_gps_accuracy', 'DOUBLE NULL');
            self::addColumn('users', 'last_gps_at', 'DATETIME NULL');
            self::addColumn('student_photos', 'kind', "VARCHAR(20) NOT NULL DEFAULT 'snapshot'");
            self::addColumn('student_photos', 'face_score', 'DOUBLE NULL');
            if (!self::hasIndex('student_photos', 'ix_photos_session_kind')) {
                Database::pdo()->exec('ALTER TABLE `student_photos` ADD KEY `ix_photos_session_kind` (`session_id`, `kind`, `captured_at`)');
            }
            Database::pdo()->exec(
                "CREATE TABLE IF NOT EXISTS student_gps_logs (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  student_id INT NOT NULL,
                  session_id INT NULL,
                  lat DOUBLE NOT NULL,
                  lng DOUBLE NOT NULL,
                  accuracy DOUBLE NULL,
                  source VARCHAR(20) NOT NULL DEFAULT 'exam',
                  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  KEY ix_gpslog_session (session_id, created_at),
                  KEY ix_gpslog_student (student_id, created_at),
                  CONSTRAINT fk_gpslog_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
                  CONSTRAINT fk_gpslog_session FOREIGN KEY (session_id) REFERENCES student_exam_sessions(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            // v5: soal kategori ala TKA (daftar kategori jawaban per soal)
            self::addColumn('questions', 'category_labels', 'TEXT NULL');

            // v5: modul E-Learning (tabel dibuat dari database/elearning.sql, idempoten)
            self::runSqlFile(BASE_DIR . '/database/elearning.sql');
            // v8: E-Learning lengkap (pengumuman, diskusi, presensi) + jadwal buka materi & aturan terlambat
            self::runSqlFile(BASE_DIR . '/database/elearning_v8.sql');
            self::addColumn('elearning_items', 'available_from', 'DATETIME NULL');
            self::addColumn('elearning_items', 'allow_late', 'TINYINT(1) NOT NULL DEFAULT 1');

            // v6: lisensi komersial + mode GPS (nonaktif/opsional/wajib) yang diatur admin
            License::ensureTable();
            self::addColumn('school_settings', 'gps_mode', 'VARCHAR(10) NULL');

            // v7: wacana/stimulus bersama (TKA & TOEFL), bagian soal, model skor ujian (TOEFL ITP), nilai sebagian per ujian
            Database::pdo()->exec(
                "CREATE TABLE IF NOT EXISTS question_passages (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  subject_id INT NOT NULL,
                  teacher_id INT NOT NULL,
                  title VARCHAR(200) NOT NULL,
                  kind VARCHAR(20) NOT NULL DEFAULT 'reading',
                  content LONGTEXT NULL,
                  image_filename VARCHAR(255) NULL,
                  audio_filename VARCHAR(255) NULL,
                  audio_max_plays INT NOT NULL DEFAULT 0,
                  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  KEY ix_passages_subject (subject_id),
                  KEY ix_passages_teacher (teacher_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            self::addColumn('questions', 'passage_id', 'INT NULL');
            self::addColumn('questions', 'section', 'VARCHAR(40) NULL');
            if (!self::hasIndex('questions', 'ix_questions_passage')) {
                Database::pdo()->exec('ALTER TABLE `questions` ADD KEY `ix_questions_passage` (`passage_id`)');
            }
            self::addColumn('exams', 'score_model', "VARCHAR(20) NOT NULL DEFAULT 'standard'");
            self::addColumn('exams', 'group_sections', 'TINYINT(1) NOT NULL DEFAULT 0');
            self::addColumn('exams', 'partial_credit', 'TINYINT(1) NULL');
            self::addColumn('school_settings', 'app_logo_filename', 'VARCHAR(255) NULL');
            ServerMetrics::ensureTable();
            self::addColumn('server_samples', 'node', "VARCHAR(60) NOT NULL DEFAULT ''");
            $_SESSION['schema_v7_ok'] = 1;
        } catch (Throwable $e) {
            // Jangan hentikan aplikasi; fitur baru akan menampilkan error jelas bila kolom belum ada.
            error_log('Migrator: ' . $e->getMessage());
        }
    }
}
