<?php
declare(strict_types=1);

/**
 * Sistem lisensi komersial RZQ EXAM.
 *
 * - Kunci lisensi ditandatangani Ed25519 (ekstensi sodium bawaan PHP 7.2+) oleh PENJUAL
 *   dengan kunci privat yang TIDAK ada di paket ini. Aplikasi hanya memuat kunci publik,
 *   sehingga kunci lisensi tidak dapat dipalsukan tanpa kunci privat.
 * - Verifikasi dilakukan offline (tanpa koneksi internet) — cocok untuk sekolah yang
 *   memakai server di jaringan lokal.
 * - Lisensi dapat diikat ke ID Instalasi (tiap instalasi punya ID unik) dan, opsional, domain.
 * - Tanpa lisensi: masa percobaan (default 14 hari, maks. 50 siswa aktif, semua fitur).
 *
 * Format kunci: RZQ1.<payload-base64url>.<tandatangan-base64url>
 * Payload JSON: v, id, licensee, install_id ('*' = tidak terikat), domains[], edition,
 *               max_students (0 = tanpa batas), features[], issued, expires (null = permanen), grace_days
 */
class License
{
    /** Kunci publik Ed25519 (hex, 64 karakter). Dibuat oleh `php license-tool.php keygen`. */
    public const PUBLIC_KEY_HEX = 'af4666f7a6c0d6818fe1a46cc719be0249ff01d7d69da8dd704cd9e81731960b';

    /** Kunci publik tambahan (rotasi kunci): lisensi lama tetap sah, lisensi baru dapat ditandatangani kunci privat baru. */
    public const EXTRA_PUBLIC_KEYS = ['b4c0604d8962f125e189f9b49c30e70ae1979f025caa581cc4e14dffc2349bd9'];

    public const PREFIX = 'RZQ1';

    /** Fitur bawaan tiap edisi. Bila payload memuat "features", daftar itulah yang dipakai. */
    public const EDITIONS = [
        'standar' => ['label' => 'Standar', 'features' => []],
        'pro'     => ['label' => 'Pro', 'features' => ['camera', 'elearning']],
    ];

    public const FEATURE_LABELS = [
        'camera'    => 'Kamera pengawasan ujian (video + foto + deteksi wajah)',
        'elearning' => 'Modul E-Learning',
    ];

    private static ?array $row = null;
    private static ?array $status = null;

    // ------------------------------------------------------------------
    // Penyimpanan (tabel app_license, satu baris)
    // ------------------------------------------------------------------

    public static function ensureTable(): void
    {
        Database::pdo()->exec(
            "CREATE TABLE IF NOT EXISTS app_license (
              id TINYINT NOT NULL PRIMARY KEY,
              install_id VARCHAR(40) NOT NULL,
              license_key TEXT NULL,
              activated_at DATETIME NULL,
              trial_started_at DATETIME NOT NULL,
              trial_sig VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private static function secret(): string
    {
        return (string) config_val('secret_key', 'rzq');
    }

    private static function trialSig(string $installId, string $startedAt): string
    {
        return hash_hmac('sha256', $installId . '|' . $startedAt, self::secret());
    }

    private static function row(): array
    {
        if (self::$row !== null) {
            return self::$row;
        }
        $r = Database::one('SELECT * FROM app_license WHERE id = 1');
        if (!$r) {
            $installId = self::newInstallId();
            $now = utcnow();
            Database::run(
                'INSERT IGNORE INTO app_license (id, install_id, trial_started_at, trial_sig) VALUES (1, :i, :t, :s)',
                ['i' => $installId, 't' => $now, 's' => self::trialSig($installId, $now)]
            );
            $r = Database::one('SELECT * FROM app_license WHERE id = 1');
        }
        return self::$row = $r;
    }

    private static function newInstallId(): string
    {
        $h = strtoupper(bin2hex(random_bytes(6)));
        return 'RZQ-' . substr($h, 0, 4) . '-' . substr($h, 4, 4) . '-' . substr($h, 8, 4);
    }

    public static function installId(): string
    {
        try {
            return (string) self::row()['install_id'];
        } catch (Throwable $e) {
            return '-';
        }
    }

    // ------------------------------------------------------------------
    // Verifikasi kunci lisensi
    // ------------------------------------------------------------------

    private static function b64uDecode(string $s): string|false
    {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($s, true);
    }

    /** @return array{ok:bool, error?:string, payload?:array} */
    public static function parse(string $key): array
    {
        $key = preg_replace('/\s+/', '', trim($key)) ?? '';
        $parts = explode('.', $key);
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return ['ok' => false, 'error' => 'Format kunci lisensi tidak dikenali.'];
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return ['ok' => false, 'error' => 'Ekstensi PHP "sodium" belum aktif di server ini. Aktifkan ekstensi sodium untuk memverifikasi lisensi.'];
        }
        $sig = self::b64uDecode($parts[2]);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return ['ok' => false, 'error' => 'Kunci lisensi rusak atau tidak lengkap.'];
        }
        $valid = false;
        foreach (array_merge([self::PUBLIC_KEY_HEX], self::EXTRA_PUBLIC_KEYS) as $hex) {
            $pub = hex2bin((string) $hex);
            if ($pub !== false && strlen($pub) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && sodium_crypto_sign_verify_detached($sig, $parts[0] . '.' . $parts[1], $pub)) {
                $valid = true;
                break;
            }
        }
        if (!$valid) {
            return ['ok' => false, 'error' => 'Tanda tangan lisensi tidak sah.'];
        }
        $json = self::b64uDecode($parts[1]);
        $payload = $json === false ? null : json_decode($json, true);
        if (!is_array($payload) || ($payload['v'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => 'Isi lisensi tidak valid.'];
        }
        return ['ok' => true, 'payload' => $payload];
    }

    private static function currentHost(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        return trim($host, '[]');
    }

    private static function domainAllowed(array $domains): bool
    {
        if (!$domains) {
            return true;
        }
        $host = self::currentHost();
        if ($host === '') {
            return true; // dijalankan dari CLI
        }
        foreach ($domains as $d) {
            $d = strtolower(trim((string) $d));
            if ($d === '' ) continue;
            if ($d === '*' || $d === $host) return true;
            if (str_starts_with($d, '*.') && str_ends_with($host, substr($d, 1)) && $host !== substr($d, 2)) return true;
        }
        return false;
    }

    /** Pemeriksaan yang bergantung pada instalasi ini (bukan hanya tanda tangan). */
    private static function bindingError(array $p): ?string
    {
        $bound = (string) ($p['install_id'] ?? '*');
        if ($bound !== '*' && strcasecmp($bound, self::installId()) !== 0) {
            return 'Lisensi ini diterbitkan untuk instalasi lain (ID ' . $bound . '). ID instalasi ini: ' . self::installId() . '.';
        }
        if (!self::domainAllowed((array) ($p['domains'] ?? []))) {
            return 'Lisensi tidak berlaku untuk alamat/domain ini (' . self::currentHost() . ').';
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Status lisensi
    // ------------------------------------------------------------------

    /**
     * state: licensed | grace | expired | invalid | trial | trial_expired
     * allowed: aplikasi boleh dipakai penuh (licensed/grace/trial)
     */
    public static function status(): array
    {
        if (self::$status !== null) {
            return self::$status;
        }
        $base = [
            'state' => 'trial', 'allowed' => true, 'message' => '', 'licensee' => null, 'edition' => null,
            'edition_label' => null, 'max_students' => 0, 'features' => [], 'expires' => null,
            'days_left' => null, 'license_id' => null, 'install_id' => '-',
        ];
        try {
            $row = self::row();
        } catch (Throwable $e) {
            // Tabel belum tersedia (migrasi gagal): jangan mengunci sekolah dari aplikasinya sendiri.
            error_log('License: ' . $e->getMessage());
            // Coba buat tabel sekali lagi (hosting gratis kadang menolak DDL saat migrasi pertama).
            try {
                self::ensureTable();
                self::$row = null;
                $row = self::row();
            } catch (Throwable $e2) {
                $row = null;
            }
            if ($row === null) {
                // Tetap izinkan SEMUA fitur (kamera, E-Learning) agar sekolah tidak kehilangan fitur
                // hanya karena tabel lisensi belum bisa dibuat. (Sebelumnya features = [] sehingga kamera mati diam-diam.)
                return self::$status = array_merge($base, [
                    'state' => 'trial', 'allowed' => true, 'message' => 'Tabel lisensi belum siap (mode percobaan, semua fitur aktif).',
                    'features' => array_keys(self::FEATURE_LABELS), 'edition_label' => 'Percobaan',
                    'max_students' => max(1, (int) config_val('trial_max_students', 50)), 'trial_days_left' => null,
                ]);
            }
        }
        $base['install_id'] = (string) $row['install_id'];
        $today = gmdate('Y-m-d');

        $key = trim((string) ($row['license_key'] ?? ''));
        if ($key !== '') {
            $parsed = self::parse($key);
            $err = $parsed['ok'] ? self::bindingError($parsed['payload']) : $parsed['error'];
            if ($err !== null) {
                return self::$status = array_merge($base, ['state' => 'invalid', 'allowed' => false, 'message' => $err]);
            }
            $p = $parsed['payload'];
            $edition = (string) ($p['edition'] ?? 'standar');
            $features = isset($p['features']) && is_array($p['features'])
                ? array_values(array_map('strval', $p['features']))
                : (self::EDITIONS[$edition]['features'] ?? []);
            $st = array_merge($base, [
                'state' => 'licensed', 'allowed' => true, 'licensee' => (string) ($p['licensee'] ?? ''),
                'edition' => $edition, 'edition_label' => self::EDITIONS[$edition]['label'] ?? ucfirst($edition),
                'max_students' => max(0, (int) ($p['max_students'] ?? 0)), 'features' => $features,
                'expires' => $p['expires'] ?? null, 'license_id' => (string) ($p['id'] ?? ''),
                'issued' => $p['issued'] ?? null,
            ]);
            if ($st['expires']) {
                $diff = (int) floor((strtotime($st['expires'] . ' UTC') - strtotime($today . ' UTC')) / 86400);
                $st['days_left'] = $diff;
                if ($diff < 0) {
                    $grace = max(0, (int) ($p['grace_days'] ?? 14));
                    if (-$diff <= $grace) {
                        $st['state'] = 'grace';
                        $st['message'] = 'Lisensi sudah berakhir pada ' . $st['expires'] . '. Masa tenggang tersisa ' . ($grace + $diff) . ' hari — segera perpanjang.';
                    } else {
                        $st['state'] = 'expired';
                        $st['allowed'] = false;
                        $st['message'] = 'Lisensi berakhir pada ' . $st['expires'] . ' dan masa tenggang sudah habis. Masukkan kunci lisensi perpanjangan.';
                    }
                }
            }
            return self::$status = $st;
        }

        // Tanpa kunci: masa percobaan.
        $trialDays = max(1, (int) config_val('trial_days', 14));
        $started = (string) $row['trial_started_at'];
        $sigOk = hash_equals(self::trialSig((string) $row['install_id'], $started), (string) $row['trial_sig']);
        $startTs = $sigOk ? strtotime($started . ' UTC') : 0; // data percobaan diubah = dianggap sudah habis
        $left = (int) ceil(($startTs + $trialDays * 86400 - time()) / 86400);
        $st = array_merge($base, [
            'features' => array_keys(self::FEATURE_LABELS), 'max_students' => max(1, (int) config_val('trial_max_students', 50)),
            'edition_label' => 'Percobaan', 'days_left' => max(0, $left), 'trial_days_left' => max(0, $left),
        ]);
        if ($left > 0) {
            $st['message'] = 'Mode percobaan: ' . $left . ' hari tersisa, maksimal ' . $st['max_students'] . ' siswa aktif.';
        } else {
            $st['state'] = 'trial_expired';
            $st['allowed'] = false;
            $st['message'] = $sigOk ? 'Masa percobaan telah berakhir. Masukkan kunci lisensi untuk melanjutkan.'
                : 'Data masa percobaan tidak valid. Masukkan kunci lisensi untuk melanjutkan.';
        }
        return self::$status = $st;
    }

    public static function allowed(): bool
    {
        return (bool) self::status()['allowed'];
    }

    public static function has(string $feature): bool
    {
        $st = self::status();
        return $st['allowed'] && in_array($feature, $st['features'], true);
    }

    // ------------------------------------------------------------------
    // Batas siswa
    // ------------------------------------------------------------------

    public static function activeStudents(): int
    {
        $r = Database::one(
            "SELECT COUNT(*) AS c FROM users u JOIN roles r ON r.id = u.role_id WHERE r.name = 'student' AND u.active = 1"
        );
        return (int) ($r['c'] ?? 0);
    }

    public static function canAddStudents(int $count = 1, ?int $currentActive = null): bool
    {
        $max = (int) self::status()['max_students'];
        if ($max <= 0) {
            return true;
        }
        return ($currentActive ?? self::activeStudents()) + $count <= $max;
    }

    public static function limitMessage(): string
    {
        $st = self::status();
        return 'Batas siswa aktif pada lisensi (' . (int) $st['max_students'] . ') sudah tercapai. Nonaktifkan siswa yang tidak lagi diperlukan atau tingkatkan lisensi di menu Lisensi.';
    }

    /** @throws InvalidArgumentException */
    public static function assertCanAddStudents(int $count = 1): void
    {
        if (!self::canAddStudents($count)) {
            throw new InvalidArgumentException(self::limitMessage());
        }
    }

    // ------------------------------------------------------------------
    // Aktivasi
    // ------------------------------------------------------------------

    /** @return array{ok:bool, message:string} */
    public static function activate(string $key): array
    {
        $parsed = self::parse($key);
        if (!$parsed['ok']) {
            return ['ok' => false, 'message' => $parsed['error']];
        }
        $err = self::bindingError($parsed['payload']);
        if ($err !== null) {
            return ['ok' => false, 'message' => $err];
        }
        $p = $parsed['payload'];
        if (!empty($p['expires']) && strtotime($p['expires'] . ' UTC') + 86400 * max(0, (int) ($p['grace_days'] ?? 14)) < time()) {
            return ['ok' => false, 'message' => 'Lisensi ini sudah kedaluwarsa (berakhir ' . $p['expires'] . ').'];
        }
        self::row();
        $clean = preg_replace('/\s+/', '', trim($key));
        Database::run('UPDATE app_license SET license_key = :k, activated_at = :n WHERE id = 1', ['k' => $clean, 'n' => utcnow()]);
        self::$row = self::$status = null;
        return ['ok' => true, 'message' => 'Lisensi atas nama "' . ($p['licensee'] ?? '-') . '" berhasil diaktifkan.'];
    }

    public static function remove(): void
    {
        self::row();
        Database::run('UPDATE app_license SET license_key = NULL, activated_at = NULL WHERE id = 1');
        self::$row = self::$status = null;
    }

    // ------------------------------------------------------------------
    // Gerbang akses (dipanggil dari index.php sebelum controller dijalankan)
    // ------------------------------------------------------------------

    private const ALWAYS_OPEN = ['/login', '/logout', '/admin/license', '/admin/license/activate', '/admin/license/remove', '/admin/school-logo', '/app-logo'];

    private const CAMERA_PATTERNS = [
        '#^/exam-api/session/[^/]+/(recording|photo)$#',
        '#^/guru/exams/[^/]+/camera-wall(-data)?$#',
        '#^/guru/sessions/[^/]+/camera-log$#',
        '#^/guru/sessions/[^/]+/recordings$#',
        '#^/guru/camera/#',
    ];

    public static function gate(string $path): void
    {
        $st = self::status();

        if (!$st['allowed']) {
            if (in_array($path, self::ALWAYS_OPEN, true)) {
                return;
            }
            if (Auth::check() && Auth::roleName() === 'administrator') {
                flash('danger', $st['message']);
                redirect('/admin/license');
            }
            self::deny('Layanan belum aktif', 'Lisensi aplikasi ini tidak aktif. Silakan hubungi administrator sekolah.', 503);
        }

        if (str_starts_with($path, '/elearning') && !self::has('elearning')) {
            self::deny('Fitur tidak tersedia', 'Modul E-Learning tidak termasuk dalam lisensi ini. Hubungi administrator untuk meningkatkan lisensi.', 403);
        }
        foreach (self::CAMERA_PATTERNS as $re) {
            if (preg_match($re, $path) && !self::has('camera')) {
                self::deny('Fitur tidak tersedia', 'Kamera pengawasan tidak termasuk dalam lisensi ini. Hubungi administrator untuk meningkatkan lisensi.', 403);
            }
        }
    }

    private static function deny(string $title, string $message, int $code): void
    {
        http_response_code($code);
        if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/exam-api/')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
            exit;
        }
        View::render('errors/license', ['title' => $title, 'message' => $message]);
        exit;
    }
}
