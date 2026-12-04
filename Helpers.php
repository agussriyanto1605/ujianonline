<?php
declare(strict_types=1);

function config_val(string $key, $default = null)
{
    static $config = null;
    if ($config === null) {
        $config = require BASE_DIR . '/config.php';
    }
    return $config[$key] ?? $default;
}

/** Waktu server saat ini, UTC, format DATETIME MySQL. */
function utcnow(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Ubah string DATETIME (dianggap UTC) menjadi waktu lokal (Asia/Jakarta dsb) untuk tampilan. */
function local_dt(?string $value, string $fmt = 'd-m-Y H:i'): string
{
    if (!$value) {
        return '-';
    }
    try {
        $dt = new DateTime($value, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone((string) config_val('timezone', 'Asia/Jakarta')));
        return $dt->format($fmt);
    } catch (Exception $e) {
        return '-';
    }
}

/** Selisih detik antara dua DATETIME UTC (b - a). */
function dt_diff_seconds(string $a, string $b): int
{
    $ta = strtotime($a . ' UTC');
    $tb = strtotime($b . ' UTC');
    return $tb - $ta;
}

function dt_add_minutes(string $value, int $minutes): string
{
    $ts = strtotime($value . ' UTC') + ($minutes * 60);
    return gmdate('Y-m-d H:i:s', $ts);
}

/**
 * Cocokkan IP dengan daftar "IP" atau "CIDR" (IPv4/IPv6). '*' = semua.
 * @param array<int,string> $list
 */
function ip_in_list(string $ip, array $list): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    foreach ($list as $entry) {
        $entry = trim((string) $entry);
        if ($entry === '') continue;
        if ($entry === '*') return true;
        $bits = null;
        if (strpos($entry, '/') !== false) { [$entry, $b] = explode('/', $entry, 2); $bits = (int) $b; }
        $nb = @inet_pton($entry);
        if ($nb === false || strlen($nb) !== strlen($bin)) continue;
        $max = strlen($bin) * 8;
        $bits = $bits === null ? $max : max(0, min($max, $bits));
        $full = intdiv($bits, 8);
        if ($full > 0 && substr($bin, 0, $full) !== substr($nb, 0, $full)) continue;
        $rem = $bits % 8;
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($bin[$full]) & $mask) !== (ord($nb[$full]) & $mask)) continue;
        }
        return true;
    }
    return false;
}

/**
 * Daftar proxy tepercaya (load balancer) di config.php: 'trusted_proxies' => ['10.0.0.0/24', '127.0.0.1'].
 * null = belum diatur (perilaku lama: header X-Forwarded-* dipercaya apa adanya).
 * @return array<int,string>|null
 */
function trusted_proxies(): ?array
{
    $v = config_val('trusted_proxies', null);
    if ($v === null) $v = ((array) config_val('cluster', []))['trusted_proxies'] ?? null;
    if ($v === null) return null;
    return is_array($v) ? array_map('strval', $v) : [(string) $v];
}

/** True bila header X-Forwarded-* pada permintaan ini boleh dipercaya (datang dari load balancer yang dikenal). */
function forwarded_headers_trusted(): bool
{
    $list = trusted_proxies();
    if ($list === null) return true; // kompatibel dengan instalasi lama
    return ip_in_list((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $list);
}

function client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $list = trusted_proxies();
    if ($list !== null) {
        // Mode aman (banyak server): hanya percaya header dari load balancer di daftar trusted_proxies.
        // X-Forwarded-For ditelusuri dari kanan; IP pertama yang BUKAN proxy tepercaya adalah klien sebenarnya.
        if ($remote === '' || !ip_in_list($remote, $list)) return $remote !== '' ? substr($remote, 0, 100) : '-';
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) return substr($cf, 0, 100);
        $chain = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $c = $chain[$i];
            if ($c === '' || !filter_var($c, FILTER_VALIDATE_IP)) continue;
            if (!ip_in_list($c, $list)) return substr($c, 0, 100);
        }
        $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
        if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) return substr($real, 0, 100);
        return substr($remote, 0, 100);
    }
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')[0] ?? '',
        $_SERVER['HTTP_X_REAL_IP'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];
    foreach ($candidates as $value) {
        $value = trim((string) $value);
        if ($value !== '') {
            return substr($value, 0, 100);
        }
    }
    return '-';
}

/** HTTPS langsung, atau lewat load balancer (X-Forwarded-Proto) yang tepercaya. */
function request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    return forwarded_headers_trusted() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function json_dumps($value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE);
}

function json_loads(?string $value, $default = null)
{
    if ($value === null || $value === '') {
        return $default;
    }
    $decoded = json_decode($value, true);
    return $decoded === null && json_last_error() !== JSON_ERROR_NONE ? $default : $decoded;
}

function base_path(): string
{
    $configured = (string) config_val('base_path', '');
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    // Deteksi otomatis dari lokasi index.php terhadap document root.
    $script = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    return $script === '/' ? '' : rtrim($script, '/');
}

function url(string $path = ''): string
{
    return base_path() . '/' . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pull_flashes(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function input(string $key, $default = '')
{
    return $_POST[$key] ?? $default;
}

function input_int(string $key, ?int $default = null): ?int
{
    $raw = $_POST[$key] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    return is_numeric($raw) ? (int) $raw : $default;
}

function input_float(string $key, ?float $default = null): ?float
{
    $raw = $_POST[$key] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    return is_numeric($raw) ? (float) $raw : $default;
}

function checked_flag(string $key): bool
{
    return (($_POST[$key] ?? '') === '1');
}

/**
 * Status jadwal efektif ujian: draft, disabled, upcoming, open, atau expired.
 * $exam adalah baris asosiatif dari tabel exams.
 */
function exam_schedule_state(array $exam, ?string $now = null): string
{
    $now = $now ?? utcnow();
    $status = strtolower($exam['status'] ?? 'draft');
    if ($status === 'disabled') return 'disabled';
    if ($status === 'draft') return 'draft';
    if ($status === 'finished') return 'expired';
    $startAt = $exam['start_at'] ?? null;
    $endAt = $exam['end_at'] ?? null;
    if ($startAt && strtotime($now . ' UTC') < strtotime($startAt . ' UTC')) return 'upcoming';
    if ($endAt && strtotime($now . ' UTC') >= strtotime($endAt . ' UTC')) return 'expired';
    if (in_array($status, ['scheduled', 'ongoing'], true)) return 'open';
    return $status;
}

function schedule_state_label(string $state): string
{
    $map = [
        'draft' => 'Draft', 'disabled' => 'Dinonaktifkan', 'upcoming' => 'Belum dimulai',
        'open' => 'Sedang dibuka', 'expired' => 'Jadwal habis',
    ];
    return $map[$state] ?? ucfirst(str_replace('_', ' ', $state));
}

/** Token ujian saat ini. Mode 'auto' menghasilkan token 6 karakter yang berputar per interval. */
function current_exam_token(array $exam): string
{
    if (($exam['token_mode'] ?? 'fixed') !== 'auto') {
        return strtoupper($exam['token']);
    }
    $refreshSeconds = max((int) ($exam['token_refresh_minutes'] ?? 10), 1) * 60;
    $block = intdiv(time(), $refreshSeconds);
    $secret = (string) config_val('secret_key', 'ganti-ini');
    $digest = strtoupper(hash_hmac('sha256', $exam['id'] . ':' . $block, $secret));
    return substr($digest, 0, 6);
}

const VIOLATION_GROUP_OPTIONS = [
    ['code' => 'tab_switch', 'label' => 'Pindah tab/aplikasi', 'event_types' => ['tab_hidden']],
    ['code' => 'window_blur', 'label' => 'Jendela kehilangan fokus', 'event_types' => ['window_blur']],
    ['code' => 'fullscreen', 'label' => 'Keluar/menolak fullscreen', 'event_types' => ['exit_fullscreen', 'fullscreen_denied']],
    ['code' => 'right_click', 'label' => 'Klik kanan', 'event_types' => ['right_click']],
    ['code' => 'clipboard', 'label' => 'Copy, paste, cut, dan select', 'event_types' => ['blocked_copy', 'blocked_paste', 'blocked_cut', 'blocked_selectstart']],
    ['code' => 'shortcut', 'label' => 'Shortcut terlarang', 'event_types' => ['blocked_shortcut']],
    ['code' => 'browser_back', 'label' => 'Tombol kembali browser', 'event_types' => ['browser_back']],
    ['code' => 'frequent_refresh', 'label' => 'Refresh berulang', 'event_types' => ['frequent_refresh']],
    ['code' => 'multiple_tab', 'label' => 'Ujian dibuka pada tab lain', 'event_types' => ['multiple_tab']],
    ['code' => 'camera_denied', 'label' => 'Kamera atau perekaman bermasalah', 'event_types' => ['camera_denied', 'camera_recording_failed', 'camera_upload_failed']],
];

function default_violation_groups(): array
{
    return array_column(VIOLATION_GROUP_OPTIONS, 'code');
}

function violation_event_to_group(string $eventType): ?string
{
    foreach (VIOLATION_GROUP_OPTIONS as $item) {
        if (in_array($eventType, $item['event_types'], true)) {
            return $item['code'];
        }
    }
    return null;
}

function exam_enabled_violation_groups(array $exam): array
{
    $raw = $exam['violation_settings'] ?? null;
    $decoded = json_loads($raw, null);
    if (!is_array($decoded)) {
        return default_violation_groups();
    }
    $allowed = default_violation_groups();
    return array_values(array_filter($decoded, fn ($code) => in_array($code, $allowed, true)));
}

function exam_is_violation_enabled(array $exam, string $eventType): bool
{
    $group = violation_event_to_group($eventType);
    return $group !== null && in_array($group, exam_enabled_violation_groups($exam), true);
}

const SUBJECT_GROUPS = [
    'A' => 'Kelompok Umum (A)', 'B' => 'Kelompok Umum (B)',
    'C1' => 'Dasar Bidang Keahlian (C1)', 'C2' => 'Dasar Program Keahlian (C2)', 'C3' => 'Kompetensi Keahlian (C3)',
];
const EXAM_CATEGORIES = ['Ulangan Harian', 'PTS', 'PAS/UAS', 'Ujian Praktik'];

function save_uploaded_image(array $file, string $folder): ?string
{
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    $allowed = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        throw new InvalidArgumentException('Format gambar tidak didukung.');
    }
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($file['name'], PATHINFO_FILENAME));
    $filename = substr($name, 0, 80) . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = ensure_storage_dir($folder) . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Gagal menyimpan gambar.');
    }
    return $filename;
}

function save_uploaded_audio(array $file, string $folder = 'uploads/question_audio'): ?string
{
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    $allowed = ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'webm'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        throw new InvalidArgumentException('Format audio tidak didukung. Gunakan: ' . implode(', ', $allowed) . '.');
    }
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($file['name'], PATHINFO_FILENAME)) ?: 'audio-soal';
    $filename = substr($name, 0, 80) . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = ensure_storage_dir($folder) . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Gagal menyimpan audio.');
    }
    return $filename;
}

/**
 * Pastikan folder penyimpanan ada dan dapat ditulis; dibuat otomatis (rekursif) bila belum ada.
 * Sebelumnya folder storage/uploads/... harus dibuat manual, sehingga impor Word bergambar
 * gagal dengan "Gagal menyimpan gambar hasil impor" di hosting yang belum punya folder tersebut.
 */
function ensure_storage_dir(string $folder): string
{
    $dir = rtrim(storage_path($folder), '/');
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Folder penyimpanan tidak ada dan tidak bisa dibuat: {$dir}. Buat folder storage/ di server lalu atur izin tulis (chmod 775 atau 777 di hosting gratis).");
    }
    if (!is_writable($dir)) {
        @chmod($dir, 0775);
        if (!is_writable($dir)) {
            throw new RuntimeException("Folder penyimpanan tidak bisa ditulis: {$dir}. Atur izin folder storage/ (chmod 775 atau 777 di hosting gratis).");
        }
    }
    return $dir;
}

/** Simpan gambar dari data biner mentah (dipakai untuk gambar hasil impor Word), kembalikan nama file. */
function save_image_blob(string $blob, string $sourceName, string $folder, string $prefix): string
{
    $allowed = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    $ext = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        $info = @getimagesizefromstring($blob);
        $mimeMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        $ext = $mimeMap[$info['mime'] ?? ''] ?? '';
    }
    if ($ext === 'jpeg') $ext = 'jpg';
    if (!in_array($ext, $allowed, true)) {
        throw new InvalidArgumentException('Format gambar tertanam tidak didukung. Gunakan PNG, JPG, GIF, atau WEBP di Word.');
    }
    $stem = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($sourceName, PATHINFO_FILENAME));
    $stem = substr($stem ?: 'gambar', 0, 50);
    $filename = "{$prefix}-{$stem}-" . bin2hex(random_bytes(6)) . ".{$ext}";
    $dest = ensure_storage_dir($folder) . '/' . $filename;
    if (@file_put_contents($dest, $blob) === false) {
        throw new RuntimeException('Gagal menyimpan gambar hasil impor (tulis ke ' . $folder . ' ditolak server; periksa izin folder storage/ dan sisa kuota hosting).');
    }
    return $filename;
}

/** Simpan file yang diunggah lewat $_FILES ke folder penyimpanan tertentu tanpa batasan tipe gambar (dipakai untuk video/foto kamera pengawasan). */
function save_uploaded_binary(array $file, string $folder, string $prefix, array $allowedExt, int $maxBytes): string
{
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Unggahan file gagal atau kosong.');
    }
    if ($file['size'] > $maxBytes) {
        throw new InvalidArgumentException('Ukuran file melebihi batas (' . round($maxBytes / 1024 / 1024, 1) . ' MB).');
    }
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        $ext = $allowedExt[0];
    }
    $filename = "{$prefix}-" . bin2hex(random_bytes(8)) . ".{$ext}";
    $dest = ensure_storage_dir($folder) . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Gagal menyimpan file yang diunggah.');
    }
    return $filename;
}

function storage_path(string $sub = ''): string
{
    $base = (string) config_val('storage_path', BASE_DIR . '/storage');
    return rtrim($base, '/') . ($sub ? '/' . ltrim($sub, '/') : '');
}

function media_url(string $kind, ?string $filename): string
{
    if (!$filename) {
        return '';
    }
    return url('media.php?kind=' . urlencode($kind) . '&f=' . urlencode($filename));
}

// ---------------------------------------------------------------------------
// Tambahan fitur: aktivitas peserta, kop sekolah, format tanggal Indonesia
// ---------------------------------------------------------------------------

function question_type_labels(): array
{
    return [
        'single_choice' => 'Pilihan Ganda',
        'multiple_choice' => 'PG Kompleks',
        'true_false' => 'Benar/Salah',
        'short_answer' => 'Isian Singkat',
        'matching' => 'Menjodohkan',
        'category' => 'PG Kompleks Kategori (TKA)',
        'essay' => 'Uraian',
    ];
}

/**
 * Daftar kategori jawaban untuk soal bertipe 'category' (gaya TKA: tiap pernyataan dipilihkan
 * satu kategori, mis. Benar/Salah, Ya/Tidak, Sesuai/Tidak Sesuai). Disimpan sebagai JSON pada
 * kolom questions.category_labels; bila kosong dipakai Benar/Salah.
 */
function question_categories(array $question): array
{
    $decoded = json_loads($question['category_labels'] ?? null, null);
    $out = [];
    if (is_array($decoded)) {
        foreach ($decoded as $c) {
            $c = trim((string) $c);
            if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
        }
    }
    return count($out) >= 2 ? $out : ['Benar', 'Salah'];
}

/** Pernyataan (baris bernomor) sebuah soal kategori, berurutan sesuai posisi. */
function category_statements(array $options): array
{
    $rows = array_values(array_filter($options, fn ($o) => trim((string) ($o['text'] ?? '')) !== ''));
    usort($rows, fn ($a, $b) => (int) $a['position'] <=> (int) $b['position']);
    return $rows;
}

function question_type_label(string $type): string
{
    return question_type_labels()[$type] ?? $type;
}

function indo_month_names(): array
{
    return [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
}

/** "2026-09-28" => "Senin, 28 September 2026" (withDay=false => "28 September 2026"). */
function indo_date(?string $ymd, bool $withDay = true): string
{
    if (!$ymd) {
        return '-';
    }
    $ts = strtotime(substr($ymd, 0, 10) . ' 12:00:00 UTC');
    if ($ts === false) {
        return '-';
    }
    $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $months = indo_month_names();
    $text = (int) gmdate('j', $ts) . ' ' . $months[(int) gmdate('n', $ts)] . ' ' . gmdate('Y', $ts);
    return $withDay ? $days[(int) gmdate('w', $ts)] . ', ' . $text : $text;
}

/** Tanggal lokal (zona waktu aplikasi) dari DATETIME UTC, format Y-m-d. */
function local_date_ymd(?string $utcDatetime): ?string
{
    if (!$utcDatetime) {
        return null;
    }
    $v = local_dt($utcDatetime, 'Y-m-d');
    return $v === '-' ? null : $v;
}

/** Catat aktivitas siswa (tampil di halaman Peserta & Aktivitas). Tidak pernah melempar error. */
function log_student_activity(int $studentId, string $type, string $detail, ?int $sessionId = null, ?int $examId = null): void
{
    try {
        Database::run(
            'INSERT INTO student_activities (student_id, session_id, exam_id, activity_type, detail, ip_address, user_agent, created_at)
             VALUES (:sid, :sess, :eid, :type, :detail, :ip, :ua, :now)',
            [
                'sid' => $studentId, 'sess' => $sessionId, 'eid' => $examId, 'type' => $type,
                'detail' => mb_substr($detail, 0, 500), 'ip' => client_ip(),
                'ua' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500), 'now' => utcnow(),
            ]
        );
    } catch (Throwable $e) {
        error_log('log_student_activity: ' . $e->getMessage());
    }
}

function activity_type_label(string $type): string
{
    $map = [
        'login' => 'Login', 'logout' => 'Logout', 'start_exam' => 'Mulai ujian', 'resume_exam' => 'Kembali ke ujian',
        'submitted' => 'Mengumpulkan', 'auto_submitted' => 'Dikumpulkan otomatis', 'reset_by_teacher' => 'Direset guru',
        'resume_by_teacher' => 'Dipulihkan guru', 'password_reset' => 'Password direset',
    ];
    return $map[$type] ?? $type;
}

function school_settings(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = Database::one('SELECT * FROM school_settings WHERE id = 1') ?? ['school_name' => 'Nama Sekolah'];
    }
    return $cache;
}

/** Baris teks kop: daftar [teks, kelas-css]. Dipakai HTML dan ekspor Excel. */
function kop_lines(?array $s = null): array
{
    $s = $s ?? school_settings();
    $lines = [];
    foreach ([['kop_line1', 'kop-l1'], ['kop_line2', 'kop-l2']] as [$key, $cls]) {
        $t = trim((string) ($s[$key] ?? ''));
        if ($t !== '') {
            $lines[] = [$t, $cls];
        }
    }
    $name = trim((string) ($s['school_name'] ?? ''));
    if ($name !== '') {
        $lines[] = [$name, 'kop-school'];
    }
    $l3 = trim((string) ($s['kop_line3'] ?? ''));
    if ($l3 !== '') {
        $lines[] = [$l3, 'kop-l3'];
    }
    $override = trim((string) ($s['kop_address_override'] ?? ''));
    if ($override !== '') {
        foreach (preg_split('/\r\n|\r|\n/', $override) as $line) {
            if (trim($line) !== '') {
                $lines[] = [trim($line), 'kop-addr'];
            }
        }
        return $lines;
    }
    $address = trim((string) ($s['school_address'] ?? ''));
    $city = trim((string) ($s['school_city'] ?? ''));
    if ($address !== '' && $city !== '' && stripos($address, $city) === false) {
        $address .= ', ' . $city;
    } elseif ($address === '' && $city !== '') {
        $address = $city;
    }
    if ($address !== '') {
        $lines[] = [$address, 'kop-addr'];
    }
    $contact = [];
    if (trim((string) ($s['school_phone'] ?? '')) !== '') $contact[] = 'Telp. ' . trim((string) $s['school_phone']);
    if (trim((string) ($s['school_email'] ?? '')) !== '') $contact[] = 'Email: ' . trim((string) $s['school_email']);
    if (trim((string) ($s['school_website'] ?? '')) !== '') $contact[] = 'Website: ' . trim((string) $s['school_website']);
    if (trim((string) ($s['npsn'] ?? '')) !== '') $contact[] = 'NPSN: ' . trim((string) $s['npsn']);
    if ($contact) {
        $lines[] = [implode(' | ', $contact), 'kop-addr'];
    }
    return $lines;
}

/** Kop surat sekolah (logo kiri/kanan + teks tengah + garis ganda) untuk dokumen cetak. */
function kop_html(?array $s = null): string
{
    $s = $s ?? school_settings();
    $showLogo = (int) ($s['kop_show_logo'] ?? 1) === 1;
    $left = $showLogo && !empty($s['logo_filename']);
    $right = $showLogo && !empty($s['kop_logo_right_filename']);
    $html = '<div class="kop"><table class="kop-table"><tr>';
    if ($left || $right) {
        $html .= '<td class="kop-logo">' . ($left ? '<img src="' . e(url('admin/school-logo')) . '" alt="">' : '') . '</td>';
    }
    $html .= '<td class="kop-text">';
    foreach (kop_lines($s) as [$text, $cls]) {
        $html .= '<div class="' . e($cls) . '">' . e($text) . '</div>';
    }
    $html .= '</td>';
    if ($left || $right) {
        $html .= '<td class="kop-logo">' . ($right ? '<img src="' . e(url('admin/school-logo?side=right')) . '" alt="">' : '') . '</td>';
    }
    $html .= '</tr></table><div class="kop-rule"></div></div>';
    return $html;
}

/** Urutan acak yang stabil untuk seed yang sama (tidak berubah saat halaman dimuat ulang). */
function stable_shuffle(array $items, string $seed): array
{
    $items = array_values($items);
    usort($items, fn ($a, $b) => strcmp(md5($seed . '|' . $a), md5($seed . '|' . $b)));
    return $items;
}

/** Daftar pasangan (kolom kanan) unik untuk soal menjodohkan, termasuk pengecoh. */
function matching_pool(array $options): array
{
    $pool = [];
    foreach ($options as $o) {
        $v = trim((string) ($o['match_key'] ?? ''));
        if ($v !== '' && !in_array($v, $pool, true)) {
            $pool[] = $v;
        }
    }
    return $pool;
}


// ---------------------------------------------------------------------------
// GPS siswa

/**
 * Mode GPS: 'off' (tidak diminta sama sekali), 'optional' (diminta, boleh ditolak), 'required' (wajib saat login).
 * Diatur admin di Pengaturan; bila belum diatur, memakai config 'gps_mode', lalu default 'off'.
 */
function gps_mode(): string
{
    static $mode = null;
    if ($mode !== null) return $mode;
    $valid = ['off', 'optional', 'required'];
    $v = null;
    try {
        $r = Database::one('SELECT gps_mode FROM school_settings WHERE id = 1');
        $v = $r['gps_mode'] ?? null;
    } catch (Throwable $e) {
        $v = null;
    }
    if (!in_array($v, $valid, true)) {
        $v = config_val('gps_mode', 'off');
    }
    return $mode = in_array($v, $valid, true) ? $v : 'off';
}
// ---------------------------------------------------------------------------

/** Jarak dua titik koordinat dalam meter (rumus haversine). */
function gps_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000.0;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $dp = deg2rad($lat2 - $lat1);
    $dl = deg2rad($lng2 - $lng1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

function gps_valid(?float $lat, ?float $lng): bool
{
    return $lat !== null && $lng !== null && $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180
        && !($lat == 0.0 && $lng == 0.0);
}

function gps_maps_url($lat, $lng): string
{
    if ($lat === null || $lng === null || $lat === '' || $lng === '') return '';
    return 'https://www.google.com/maps?q=' . rawurlencode(number_format((float) $lat, 6, '.', '') . ',' . number_format((float) $lng, 6, '.', ''));
}

function gps_label($lat, $lng): string
{
    if ($lat === null || $lng === null || $lat === '' || $lng === '') return '';
    return number_format((float) $lat, 6, '.', '') . ', ' . number_format((float) $lng, 6, '.', '');
}

/**
 * Simpan lokasi siswa: lokasi terakhir di tabel users + satu baris riwayat di student_gps_logs.
 * Untuk sumber 'exam' (heartbeat berkala) baris riwayat hanya ditulis bila siswa berpindah
 * lebih dari 25 m atau sudah lewat 5 menit sejak catatan terakhir, agar tabel tidak membengkak.
 * Sumber 'login' dan 'start' selalu dicatat.
 * @return bool true bila lokasi valid dan tersimpan
 */
function record_student_gps(int $studentId, ?int $sessionId, $lat, $lng, $accuracy, string $source = 'exam'): bool
{
    $lat = is_numeric($lat) ? (float) $lat : null;
    $lng = is_numeric($lng) ? (float) $lng : null;
    $acc = is_numeric($accuracy) ? max(0.0, (float) $accuracy) : null;
    if (!gps_valid($lat, $lng)) return false;
    $now = utcnow();

    Database::run(
        'UPDATE users SET last_gps_lat=:lat, last_gps_lng=:lng, last_gps_accuracy=:acc, last_gps_at=:now WHERE id=:id',
        ['lat' => $lat, 'lng' => $lng, 'acc' => $acc, 'now' => $now, 'id' => $studentId]
    );

    if ($source === 'exam' && $sessionId) {
        $last = Database::one(
            'SELECT lat, lng, created_at FROM student_gps_logs WHERE session_id = :sid ORDER BY id DESC LIMIT 1',
            ['sid' => $sessionId]
        );
        if ($last) {
            $age = strtotime($now . ' UTC') - strtotime($last['created_at'] . ' UTC');
            $moved = gps_distance_m((float) $last['lat'], (float) $last['lng'], $lat, $lng);
            if ($age < 300 && $moved < 25) return true;
        }
    }
    Database::run(
        'INSERT INTO student_gps_logs (student_id, session_id, lat, lng, accuracy, source, created_at)
         VALUES (:st, :sess, :lat, :lng, :acc, :src, :now)',
        ['st' => $studentId, 'sess' => $sessionId, 'lat' => $lat, 'lng' => $lng, 'acc' => $acc, 'src' => $source, 'now' => $now]
    );
    return true;
}


// ---------------------------------------------------------------------------
// Password & impor massal
// ---------------------------------------------------------------------------

/** Password acak mudah diketik (tanpa karakter yang mirip: i l o 0 1). */
function random_password(int $length = 8): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) $out .= $alphabet[random_int(0, $max)];
    return $out;
}

/**
 * Password awal untuk dicetak di kartu peserta. Disimpan TERENKRIPSI (libsodium secretbox, kunci diturunkan dari secret_key di config.php),
 * terpisah dari hash login. Dikosongkan otomatis saat siswa mengganti passwordnya sendiri.
 */
function card_password_key(): string
{
    return hash('sha256', 'rzq-card-password|' . (string) config_val('secret_key', 'rzq'), true);
}

function store_card_password(int $userId, ?string $plain): void
{
    try {
        $enc = null;
        if ($plain !== null && $plain !== '' && function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $enc = base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, card_password_key()));
        }
        Database::run('UPDATE users SET card_password = :c WHERE id = :id', ['c' => $enc, 'id' => $userId]);
    } catch (Throwable $e) {
        // kolom belum ada / sodium tidak tersedia: kartu tetap bisa dicetak dengan kolom password kosong
    }
}

function read_card_password(?string $stored): ?string
{
    if ($stored === null || $stored === '' || !function_exists('sodium_crypto_secretbox_open')) return null;
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), card_password_key());
    return $plain === false ? null : $plain;
}

/** Hash bcrypt cost 9 untuk operasi massal (impor/reset banyak akun); password_verify tetap kompatibel. */
function hash_password_bulk(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT, ['cost' => 9]);
}

/** Alamat dasar aplikasi (https://domain/subfolder) untuk dicetak di kartu login. */
function app_base_url(): string
{
    $https = request_is_https();
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https://' : 'http://') . $host . rtrim(base_path(), '/');
}


/** Label model skor ujian. */
function score_model_labels(): array
{
    return [
        'standard' => 'Standar (persentase / bobot)',
        'toefl_itp' => 'TOEFL ITP (estimasi skor 310-677 per bagian)',
    ];
}

/**
 * Susun urutan soal sebuah sesi ujian.
 * - Soal yang berbagi wacana selalu berdampingan (wacana tidak terpecah oleh pengacakan).
 * - Acak urutan soal (random_questions) mengacak antar "unit" (wacana atau soal tunggal), bukan isi wacana.
 * - Ujian TOEFL ITP atau yang mencentang "Kelompokkan per bagian" diurutkan: Listening, Structure, Reading, lalu bagian lain.
 * @param array<int, array{question_id:int, passage_id:?int, section:?string}> $links urut menurut posisi
 */
function arrange_exam_links(array $links, array $exam): array
{
    $units = [];
    $byPassage = [];
    foreach ($links as $l) {
        $pid = (int) ($l['passage_id'] ?? 0);
        if ($pid > 0) {
            if (!isset($byPassage[$pid])) {
                $byPassage[$pid] = count($units);
                $units[] = [];
            }
            $units[$byPassage[$pid]][] = $l;
        } else {
            $units[] = [$l];
        }
    }
    if (!empty($exam['random_questions'])) {
        shuffle($units);
    }
    $grouped = !empty($exam['group_sections']) || ($exam['score_model'] ?? 'standard') === 'toefl_itp';
    if ($grouped) {
        // usort PHP 8 stabil: urutan antar unit pada bagian yang sama tetap.
        usort($units, fn ($a, $b) => Toefl::sectionRank($a[0]['section'] ?? null) <=> Toefl::sectionRank($b[0]['section'] ?? null));
    }
    return array_merge(...($units ?: [[]]));
}

/** Daftar bagian soal yang disarankan pada form (Listening/Structure/Reading untuk TOEFL; Literasi/Numerasi untuk TKA). */
function section_presets(): array
{
    return ['Listening', 'Structure', 'Reading', 'Literasi', 'Numerasi'];
}

function passage_kind_labels(): array
{
    return ['reading' => 'Bacaan / Teks (Reading)', 'listening' => 'Audio / Simakan (Listening)', 'stimulus' => 'Stimulus (data, grafik, kasus)'];
}

/** Isi wacana => HTML aman. Teks polos (tanpa tag) dipecah menjadi paragraf per baris. */
function passage_html(?string $content): string
{
    $content = (string) $content;
    if ($content === '') return '';
    if (preg_match('/<[a-z][^>]*>/i', $content)) {
        return RichText::sanitize($content);
    }
    $paras = array_filter(array_map('trim', preg_split('/\R/', $content)), fn ($l) => $l !== '');
    return implode('', array_map(fn ($l) => '<p>' . e($l) . '</p>', $paras));
}


/** URL logo aplikasi (RZQ EXAM): logo unggahan admin bila ada, bila tidak logo bawaan. ?v= agar cache browser ikut berganti. */
function app_logo_url(): string
{
    static $v = null;
    if ($v === null) {
        $v = '0';
        try {
            $row = Database::one('SELECT app_logo_filename, updated_at FROM school_settings WHERE id = 1');
            if ($row && !empty($row['app_logo_filename'])) $v = substr(md5($row['app_logo_filename']), 0, 8);
        } catch (Throwable $e) { /* kolom belum termigrasi: pakai logo bawaan */ }
    }
    return url('app-logo?v=' . $v);
}

/** Zona waktu tampilan aplikasi (config 'timezone'). */
function app_timezone(): string
{
    return (string) config_val('timezone', 'Asia/Jakarta');
}

/** Waktu server saat ini sebagai milidetik epoch UTC dan teks zona waktu, dipakai jam hidup di layar. */
function server_clock_attrs(): string
{
    $tz = new DateTimeZone(app_timezone());
    $off = $tz->getOffset(new DateTime('now', $tz));
    $sign = $off < 0 ? '-' : '+';
    $abs = abs($off);
    $gmt = sprintf('UTC%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
    return 'data-server-ms="' . (int) (microtime(true) * 1000) . '" data-tz="' . e(app_timezone()) . '" data-gmt="' . e($gmt) . '"';
}

function human_bytes(?float $b): string
{
    if ($b === null) return '-';
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < count($u) - 1) { $b /= 1024; $i++; }
    return number_format($b, $i === 0 ? 0 : 1, ',', '.') . ' ' . $u[$i];
}

/** Informasi server untuk dashboard admin. Semua pemanggilan dilindungi agar hosting yang membatasi fungsi tidak error. */
function server_info(): array
{
    $safe = function (callable $fn, $default = null) { try { $v = @$fn(); return $v === false ? $default : $v; } catch (Throwable $e) { return $default; } };
    $db = $safe(fn () => Database::one('SELECT VERSION() AS v, DATABASE() AS d, @@time_zone AS tz, NOW() AS now'), []) ?: [];
    $dbSize = $safe(fn () => Database::one('SELECT SUM(data_length + index_length) AS s FROM information_schema.TABLES WHERE table_schema = DATABASE()')['s'] ?? null);
    $storage = storage_path();
    $free = $safe(fn () => disk_free_space($storage));
    $total = $safe(fn () => disk_total_space($storage));
    $load = $safe(fn () => function_exists('sys_getloadavg') ? sys_getloadavg() : null);
    $stored = $safe(function () use ($storage) {
        $size = 0;
        if (!is_dir($storage)) return 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS));
        $n = 0;
        foreach ($it as $f) { if ($f->isFile()) { $size += $f->getSize(); if (++$n > 20000) break; } }
        return $size;
    });
    $ext = [];
    foreach (['pdo_mysql' => 'Koneksi MySQL', 'mbstring' => 'Teks multibahasa', 'zip' => 'Impor soal Word', 'dom' => 'Impor soal Word', 'gd' => 'Gambar', 'fileinfo' => 'Tipe berkas', 'sodium' => 'Lisensi'] as $name => $why) {
        $ext[] = ['name' => $name, 'why' => $why, 'ok' => extension_loaded($name)];
    }
    $https = request_is_https();
    $writable = [];
    foreach (['uploads/questions', 'uploads/passages', 'uploads/question_audio', 'recordings', 'photos'] as $sub) {
        $dir = storage_path($sub);
        $writable[$sub] = is_dir($dir) ? is_writable($dir) : (is_writable($storage) || null);
    }
    return [
        'rows' => [
            'Aplikasi' => [
                ['Nama / versi', (string) config_val('app_name', 'RZQ EXAM') . ' v8 (PHP Edition)'],
                ['Koneksi aman (HTTPS)', $https ? 'Ya' : 'Tidak — kamera & GPS peserta butuh HTTPS'],
                ['Alamat akses', ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '-') . base_path() . '/'],
            ],
            'Server' => [
                ['Perangkat lunak web', (string) ($_SERVER['SERVER_SOFTWARE'] ?? '-')],
                ['Sistem operasi', PHP_OS_FAMILY . ' (' . php_uname('s') . ' ' . php_uname('r') . ')'],
                ['Alamat IP server', (string) ($_SERVER['SERVER_ADDR'] ?? '-')],
                ['Beban server (1/5/15 menit)', is_array($load) ? implode(' / ', array_map(fn ($x) => number_format($x, 2), $load)) : 'Tidak tersedia di hosting ini'],
                ['Ruang disk (bebas / total)', ($free !== null && $total) ? human_bytes((float) $free) . ' / ' . human_bytes((float) $total) : 'Tidak tersedia'],
                ['Ukuran folder storage', $stored !== null ? human_bytes((float) $stored) : '-'],
            ],
            'PHP' => [
                ['Versi PHP / SAPI', PHP_VERSION . ' / ' . PHP_SAPI],
                ['memory_limit', (string) ini_get('memory_limit')],
                ['upload_max_filesize / post_max_size', ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size')],
                ['max_execution_time', ini_get('max_execution_time') . ' detik'],
                ['Zona waktu PHP', date_default_timezone_get() . ' (database & server memakai UTC)'],
                ['Zona waktu tampilan aplikasi', app_timezone()],
            ],
            'Database' => [
                ['Versi MySQL/MariaDB', (string) ($db['v'] ?? '-')],
                ['Nama database', (string) ($db['d'] ?? '-')],
                ['Ukuran database', $dbSize !== null ? human_bytes((float) $dbSize) : '-'],
                ['Zona waktu database', (string) ($db['tz'] ?? '-')],
            ],
        ],
        'extensions' => $ext,
        'writable' => $writable,
    ];
}


/** Bungkus LaTeX "telanjang" (mis. 2^{3}, \\frac{1}{2}) dengan $...$ bila teks tidak berisi pembatas rumus dan kata biasa. */
function auto_math_wrap(string $text): string
{
    $t = trim($text);
    if ($t === '' || strpbrk($t, '$<') !== false || strpos($t, '\\(') !== false || strpos($t, '\\[') !== false) return $text;
    if (!preg_match('/\\\\[a-zA-Z]+|[\^_]\{|[A-Za-z0-9\)]\^[A-Za-z0-9\(\-]/', $t)) return $text;
    $rest = preg_replace('/\\\\[a-zA-Z]+/', '', $t);
    do { $rest = preg_replace('/\{[^{}]*\}/', '', $rest, -1, $n); } while ($n > 0);
    if (preg_match('/\p{L}{4,}/u', (string) $rest)) return $text;
    return '$' . $t . '$';
}

/** Teks opsi/jawaban dengan dukungan rumus ($..$), bahasa Arab/Jepang (span lang/dir, ruby) — aman (disanitasi). */
function option_html(?string $text): string
{
    return RichText::sanitize(auto_math_wrap((string) $text));
}
