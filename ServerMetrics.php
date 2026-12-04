<?php
declare(strict_types=1);

/**
 * Metrik server untuk dashboard admin: CPU, RAM, disk, kecepatan, perkiraan kapasitas peserta ujian bersamaan,
 * aktivitas ujian, dan riwayat singkat. Semua pembacaan dilindungi agar hosting yang membatasi fungsi
 * (open_basedir, disable_functions, tanpa /proc) tidak membuat dashboard error: nilai yang tak terbaca bernilai null.
 */
class ServerMetrics
{
    private static function read(string $path): ?string
    {
        $v = @file_get_contents($path);
        return $v === false ? null : trim($v);
    }

    /** @return array{0:int,1:int}|null [total, idle] dari /proc/stat */
    private static function cpuTimes(): ?array
    {
        $stat = self::read('/proc/stat');
        if (!$stat || !preg_match('/^cpu\s+(.+)$/m', $stat, $m)) return null;
        $p = array_map('intval', preg_split('/\s+/', trim($m[1])));
        if (count($p) < 4) return null;
        return [array_sum(array_slice($p, 0, 8)), ($p[3] ?? 0) + ($p[4] ?? 0)];
    }

    public static function cpu(): array
    {
        $info = self::read('/proc/cpuinfo') ?? '';
        $cores = preg_match_all('/^processor\s*:/m', $info) ?: null;
        $model = preg_match('/^model name\s*:\s*(.+)$/m', $info, $m) ? trim($m[1]) : null;
        // Batas CPU container (cgroup v2: "200000 100000" = 2 core)
        $quota = null;
        $max = self::read('/sys/fs/cgroup/cpu.max');
        if ($max && preg_match('/^(\d+)\s+(\d+)$/', $max, $q) && (int) $q[2] > 0) $quota = (int) $q[1] / (int) $q[2];
        else {
            $qv = self::read('/sys/fs/cgroup/cpu/cpu.cfs_quota_us'); $pv = self::read('/sys/fs/cgroup/cpu/cpu.cfs_period_us');
            if ($qv !== null && $pv !== null && (int) $qv > 0 && (int) $pv > 0) $quota = (int) $qv / (int) $pv;
        }
        $effective = $cores ?? 1;
        if ($quota !== null && $quota < $effective) $effective = max(0.1, $quota);
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : null;

        $pct = null;
        $a = self::cpuTimes();
        if ($a) {
            usleep(150000);
            $b = self::cpuTimes();
            if ($b && $b[0] > $a[0]) $pct = max(0.0, min(100.0, (1 - ($b[1] - $a[1]) / ($b[0] - $a[0])) * 100));
        }
        $source = 'cpu';
        if ($pct === null && is_array($load)) { $pct = min(100.0, $load[0] / $effective * 100); $source = 'load'; }
        return ['model' => $model, 'cores' => $cores, 'effective_cores' => round($effective, 2), 'pct' => $pct !== null ? round($pct, 1) : null,
                'load' => is_array($load) ? array_map(fn ($x) => round($x, 2), $load) : null, 'source' => $pct === null ? null : $source];
    }

    public static function ram(): array
    {
        $total = $avail = null;
        $mi = self::read('/proc/meminfo');
        if ($mi) {
            if (preg_match('/^MemTotal:\s+(\d+)/m', $mi, $m)) $total = (float) $m[1] * 1024;
            if (preg_match('/^MemAvailable:\s+(\d+)/m', $mi, $m)) $avail = (float) $m[1] * 1024;
        }
        $source = $total ? 'server' : null;
        // Batas memori container (cgroup) lebih mendekati kenyataan di hosting/VPS berbasis container
        $limit = self::read('/sys/fs/cgroup/memory.max') ?? self::read('/sys/fs/cgroup/memory/memory.limit_in_bytes');
        $cur = self::read('/sys/fs/cgroup/memory.current') ?? self::read('/sys/fs/cgroup/memory/memory.usage_in_bytes');
        if ($limit !== null && ctype_digit($limit) && $cur !== null && ctype_digit($cur) && ($total === null || (float) $limit < $total * 0.98) && (float) $limit < 1e13) {
            $total = (float) $limit; $avail = max(0.0, (float) $limit - (float) $cur); $source = 'container';
        }
        $used = ($total !== null && $avail !== null) ? $total - $avail : null;
        return ['total' => $total, 'avail' => $avail, 'used' => $used, 'pct' => ($used !== null && $total) ? round($used / $total * 100, 1) : null, 'source' => $source,
                'php_peak' => memory_get_peak_usage(true), 'php_limit' => (string) ini_get('memory_limit')];
    }

    public static function disk(): array
    {
        $dir = storage_path();
        $free = @disk_free_space($dir) ?: (@disk_free_space(BASE_DIR) ?: null);
        $total = @disk_total_space($dir) ?: (@disk_total_space(BASE_DIR) ?: null);
        return ['free' => $free, 'total' => $total, 'pct' => ($free !== null && $total) ? round(($total - $free) / $total * 100, 1) : null];
    }

    public static function uptime(): ?int
    {
        $u = self::read('/proc/uptime');
        return $u ? (int) explode(' ', $u)[0] : null;
    }

    /** Pengukuran kecepatan singkat (sekitar 0,2 detik): ping DB, kueri umum, CPU PHP, tulis/baca disk. */
    public static function speed(): array
    {
        $ping = [];
        for ($i = 0; $i < 5; $i++) { $t = microtime(true); try { Database::one('SELECT 1 AS x'); } catch (Throwable $e) { break; } $ping[] = (microtime(true) - $t) * 1000; }
        $qs = [];
        foreach (['SELECT COUNT(*) c FROM users', 'SELECT id, title, status FROM exams ORDER BY id DESC LIMIT 5', 'SELECT * FROM school_settings WHERE id = 1'] as $sql) {
            $t = microtime(true); try { Database::one($sql); } catch (Throwable $e) { continue; } $qs[] = (microtime(true) - $t) * 1000;
        }
        $t = microtime(true);
        $h = '';
        for ($i = 0; $i < 200000; $i++) $h = md5($h . $i);
        $bench = (microtime(true) - $t) * 1000;

        $mbps = null;
        try {
            $dir = ensure_storage_dir('tmp');
            $file = $dir . '/speed-' . bin2hex(random_bytes(4)) . '.tmp';
            $blob = random_bytes(512 * 1024);
            $t = microtime(true);
            if (@file_put_contents($file, $blob) !== false) { @file_get_contents($file); $sec = microtime(true) - $t; if ($sec > 0) $mbps = round((1.0 / $sec), 1); }
            @unlink($file);
        } catch (Throwable $e) { /* storage tidak bisa ditulis */ }

        $dbPing = $ping ? array_sum($ping) / count($ping) : null;
        $query = $qs ? array_sum($qs) / count($qs) : null;
        $page = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (microtime(true) - (float) $_SERVER['REQUEST_TIME_FLOAT']) * 1000 : null;
        $score = 0;
        $score += $dbPing === null ? 0 : ($dbPing < 3 ? 0 : ($dbPing < 15 ? 1 : 2));
        $score += $bench < 90 ? 0 : ($bench < 250 ? 1 : 2);
        $rating = $score <= 1 ? 'Cepat' : ($score <= 2 ? 'Normal' : 'Lambat');
        return ['db_ping_ms' => $dbPing !== null ? round($dbPing, 2) : null, 'query_ms' => $query !== null ? round($query, 2) : null,
                'php_bench_ms' => round($bench, 1), 'disk_mbps' => $mbps, 'page_ms' => $page !== null ? round($page) : null, 'rating' => $rating];
    }

    /**
     * Perkiraan jumlah peserta yang dapat mengerjakan ujian bersamaan. Model sederhana:
     *  - tiap peserta ±0,3 permintaan/detik (heartbeat 5 dtk + simpan jawaban + monitor),
     *  - biaya satu permintaan dari kecepatan CPU PHP & kueri DB hasil ukur,
     *  - batas = min(CPU, RAM untuk worker PHP, koneksi database).
     * Ini PERKIRAAN teoretis; lakukan uji beban nyata sebelum ujian besar.
     */
    public static function capacity(array $cpu, array $ram, array $speed): array
    {
        $perUserRps = 0.3;
        $factor = max(0.5, min(4.0, ($speed['php_bench_ms'] ?? 40) / 40));
        $estMs = 12 * $factor + 3 * ($speed['query_ms'] ?? 2) + ($speed['db_ping_ms'] ?? 1);
        $wallS = $estMs * 1.5 / 1000;
        $cores = (float) ($cpu['effective_cores'] ?? 1);
        $rpsCpu = $cores * (1000 / $estMs) * 0.6;

        $availMb = ($ram['avail'] ?? null) !== null ? $ram['avail'] / 1048576 : null;
        $workerMb = max(20.0, ($ram['php_peak'] ?? 0) / 1048576 + 12);
        $workers = $availMb !== null ? max(1, (int) floor($availMb * 0.8 / $workerMb)) : null;
        $rpsRam = $workers !== null ? $workers / $wallS : null;

        $maxConn = null;
        try {
            $row = Database::one("SHOW VARIABLES LIKE 'max_user_connections'");
            $mu = $row ? (int) $row['Value'] : 0;
            $row = Database::one("SHOW VARIABLES LIKE 'max_connections'");
            $mc = $row ? (int) $row['Value'] : 0;
            $maxConn = $mu > 0 ? $mu : ($mc > 0 ? $mc : null);
        } catch (Throwable $e) { /* tak terbaca */ }
        $rpsDb = $maxConn !== null ? max(1, floor($maxConn * 0.7)) / $wallS : null;

        $parts = ['cpu' => $rpsCpu / $perUserRps, 'ram' => $rpsRam !== null ? $rpsRam / $perUserRps : null, 'db' => $rpsDb !== null ? $rpsDb / $perUserRps : null];
        $known = array_filter($parts, fn ($v) => $v !== null);
        $limitKey = array_search(min($known), $known, true);
        $max = (int) (floor(min($known) / 10) * 10);
        $labels = ['cpu' => 'Kecepatan CPU', 'ram' => 'Memori (RAM)', 'db' => 'Koneksi database'];
        return [
            'max' => max(0, $max), 'safe' => max(0, (int) (floor($max * 0.7 / 10) * 10)), 'limit' => $limitKey, 'limit_label' => $labels[$limitKey] ?? '-',
            'parts' => array_map(fn ($v) => $v === null ? null : (int) floor($v), $parts), 'est_req_ms' => round($estMs, 1),
            'workers_ram' => $workers, 'max_conn' => $maxConn, 'per_user_rps' => $perUserRps,
        ];
    }

    public static function live(): array
    {
        $now = utcnow();
        $today = (new DateTime('today', new DateTimeZone(app_timezone())))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $one = fn (string $sql, array $p = []) => (int) (Database::one($sql, $p)['c'] ?? 0);
        $byStatus = [];
        foreach (Database::all('SELECT status, COUNT(*) AS c FROM exams GROUP BY status') as $r) $byStatus[$r['status']] = (int) $r['c'];
        $avg = Database::one('SELECT AVG(percentage) a FROM student_exam_sessions WHERE submitted_at >= :t', ['t' => $today]);
        return [
            'online' => $one("SELECT COUNT(*) c FROM student_exam_sessions WHERE status = 'in_progress' AND last_seen_at >= :t", ['t' => gmdate('Y-m-d H:i:s', time() - 30)]),
            'in_progress' => $one("SELECT COUNT(*) c FROM student_exam_sessions WHERE status = 'in_progress'"),
            'students' => $one('SELECT COUNT(*) c FROM students sp JOIN users u ON u.id = sp.user_id WHERE u.active = 1'),
            'logins_hour' => $one("SELECT COUNT(DISTINCT student_id) c FROM student_activities WHERE activity_type = 'login' AND created_at >= :t", ['t' => gmdate('Y-m-d H:i:s', time() - 3600)]),
            'running_exams' => $one("SELECT COUNT(*) c FROM exams WHERE status IN ('ongoing','scheduled') AND (start_at IS NULL OR start_at <= :n) AND (end_at IS NULL OR end_at >= :n2)", ['n' => $now, 'n2' => $now]),
            'submitted_today' => $one('SELECT COUNT(*) c FROM student_exam_sessions WHERE submitted_at >= :t', ['t' => $today]),
            'violations_today' => $one('SELECT COUNT(*) c FROM violations WHERE created_at >= :t', ['t' => $today]),
            'avg_score_today' => $avg && $avg['a'] !== null ? round((float) $avg['a'], 1) : null,
            'exams_by_status' => $byStatus,
        ];
    }

    /** Login dan mulai ujian per jam, 12 jam terakhir (jam lokal). */
    public static function hourly(): array
    {
        $tz = new DateTimeZone(app_timezone());
        $buckets = [];
        for ($i = 11; $i >= 0; $i--) {
            $d = new DateTime('now', $tz); $d->setTime((int) $d->format('H'), 0)->modify("-{$i} hours");
            $buckets[$d->format('Y-m-d H')] = ['label' => $d->format('H') . ':00', 'logins' => 0, 'starts' => 0];
        }
        $since = gmdate('Y-m-d H:i:s', time() - 13 * 3600);
        foreach (Database::all("SELECT activity_type t, created_at FROM student_activities WHERE activity_type IN ('login','start_exam') AND created_at >= :s ORDER BY id DESC LIMIT 20000", ['s' => $since]) as $r) {
            $k = (new DateTime($r['created_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H');
            if (isset($buckets[$k])) $buckets[$k][$r['t'] === 'login' ? 'logins' : 'starts']++;
        }
        return array_values($buckets);
    }

    public static function ensureTable(): void
    {
        Database::pdo()->exec('CREATE TABLE IF NOT EXISTS server_samples (
          id INT AUTO_INCREMENT PRIMARY KEY, ts DATETIME NOT NULL, cpu_pct DOUBLE NULL, ram_pct DOUBLE NULL, db_ms DOUBLE NULL, online INT NOT NULL DEFAULT 0, KEY ix_samples_ts (ts)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** Simpan satu sampel per menit untuk grafik tren; sampel lebih dari 3 hari dihapus. */
    public static function record(?float $cpu, ?float $ram, ?float $db, int $online): void
    {
        try {
            // Banyak server: satu sampel per menit PER SERVER (kolom node); grafik tren merata-ratakan semua server.
            $node = Cluster::nodeId();
            $last = Database::one('SELECT ts FROM server_samples WHERE node = :n ORDER BY id DESC LIMIT 1', ['n' => $node]);
            if ($last && time() - strtotime($last['ts'] . ' UTC') < 55) return;
            Database::run('INSERT INTO server_samples (ts, cpu_pct, ram_pct, db_ms, online, node) VALUES (:t,:c,:r,:d,:o,:n)', ['t' => utcnow(), 'c' => $cpu, 'r' => $ram, 'd' => $db, 'o' => $online, 'n' => $node]);
            if (random_int(1, 30) === 1) Database::run('DELETE FROM server_samples WHERE ts < :t', ['t' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
        } catch (Throwable $e) { /* tabel belum ada: dibuat Migrator */ }
    }

    public static function history(int $limit = 90): array
    {
        try {
            // Rata-rata per menit lintas semua server (satu server = sama seperti sebelumnya).
            $rows = Database::all('SELECT MIN(ts) AS ts, AVG(cpu_pct) AS cpu_pct, AVG(ram_pct) AS ram_pct, AVG(db_ms) AS db_ms, MAX(online) AS online
                                   FROM server_samples GROUP BY DATE_FORMAT(ts, \'%Y%m%d%H%i\') ORDER BY MIN(id) DESC LIMIT ' . (int) $limit);
        } catch (Throwable $e) { return []; }
        return array_reverse(array_map(fn ($r) => ['t' => local_dt($r['ts'], 'H:i'), 'cpu' => $r['cpu_pct'] !== null ? (float) $r['cpu_pct'] : null,
            'ram' => $r['ram_pct'] !== null ? (float) $r['ram_pct'] : null, 'db' => $r['db_ms'] !== null ? (float) $r['db_ms'] : null, 'online' => (int) $r['online']], $rows));
    }

    /** Jalankan satu bagian pengukuran; bila gagal, pakai nilai cadangan dan catat galatnya. */
    private static function safe(string $name, callable $fn, $fallback, array &$errors)
    {
        try { return $fn(); } catch (Throwable $e) { $errors[] = $name . ': ' . $e->getMessage(); return $fallback; }
    }

    public static function snapshot(): array
    {
        $err = [];
        $cpu = self::safe('cpu', fn () => self::cpu(), ['model' => null, 'cores' => null, 'effective_cores' => 1, 'pct' => null, 'load' => null, 'source' => null], $err);
        $ram = self::safe('ram', fn () => self::ram(), ['total' => null, 'avail' => null, 'used' => null, 'pct' => null, 'source' => null, 'php_peak' => memory_get_peak_usage(true), 'php_limit' => (string) ini_get('memory_limit')], $err);
        $speed = self::safe('speed', fn () => self::speed(), ['db_ping_ms' => null, 'query_ms' => null, 'php_bench_ms' => 0, 'disk_mbps' => null, 'page_ms' => null, 'rating' => 'Normal'], $err);
        $capacity = self::safe('capacity', fn () => self::capacity($cpu, $ram, $speed), ['max' => 0, 'safe' => 0, 'limit' => 'cpu', 'limit_label' => '-', 'parts' => ['cpu' => null, 'ram' => null, 'db' => null], 'est_req_ms' => 0, 'workers_ram' => null, 'max_conn' => null, 'per_user_rps' => 0.3], $err);
        $live = self::safe('live', fn () => self::live(), ['online' => 0, 'in_progress' => 0, 'students' => 0, 'logins_hour' => 0, 'running_exams' => 0, 'submitted_today' => 0, 'violations_today' => 0, 'avg_score_today' => null, 'exams_by_status' => []], $err);
        self::safe('record', fn () => self::record($cpu['pct'], $ram['pct'], $speed['db_ping_ms'], (int) $live['online']), null, $err);
        $disk = self::safe('disk', fn () => self::disk(), ['free' => null, 'total' => null, 'pct' => null], $err);
        $uptime = self::safe('uptime', fn () => self::uptime(), null, $err);
        $hourly = self::safe('hourly', fn () => self::hourly(), [], $err);
        $history = self::safe('history', fn () => self::history(), [], $err);
        if ($err) { try { @file_put_contents(storage_path('server-metrics-error.log'), gmdate('c') . ' ' . implode(' | ', $err) . "\n", FILE_APPEND); } catch (Throwable $e) {} }
        return [
            'time_ms' => (int) (microtime(true) * 1000), 'node' => Cluster::nodeId(), 'cpu' => $cpu, 'ram' => $ram, 'disk' => $disk, 'uptime' => $uptime,
            'speed' => $speed, 'capacity' => $capacity, 'live' => $live, 'hourly' => $hourly, 'history' => $history, 'errors' => $err,
        ];
    }
}
