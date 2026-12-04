<?php
declare(strict_types=1);

/**
 * Dukungan banyak server aplikasi di belakang load balancer (Nginx/HAProxy).
 *
 * Prinsip: server aplikasi TANPA STATUS lokal. Sesi login & cache ada di Redis bersama, data di database bersama,
 * berkas unggahan/rekaman di storage bersama (NFS). Kelas ini menambahkan:
 *  - identitas server (node id) + header X-Served-By untuk melihat server mana yang melayani,
 *  - detak jantung (heartbeat) tiap server ke Redis -> daftar server & beban di Dashboard Admin,
 *  - pemeriksaan kesehatan (healthz.php) untuk load balancer,
 *  - peringatan salah konfigurasi (storage tidak dipakai bersama, sesi tidak di Redis, versi kode/konfigurasi/jam berbeda).
 * Semua operasi Redis dibungkus try/catch: kegagalan cluster tidak pernah menghentikan permintaan pengguna.
 */
final class Cluster
{
    private const HEARTBEAT_EVERY = 10;   // detik antar detak jantung per server
    private const ONLINE_WINDOW   = 45;   // detik: server dianggap mati bila tak ada detak lebih lama dari ini
    private const KEEP_SECONDS    = 3600; // server yang hilang > 1 jam dibuang dari daftar

    private static ?string $nodeId = null;

    /** Pengaturan kelompok 'cluster' di config.php. */
    public static function settings(): array
    {
        return (array) config_val('cluster', []);
    }

    /** Nama unik server ini: config 'cluster.node_id' atau nama host. */
    public static function nodeId(): string
    {
        if (self::$nodeId !== null) return self::$nodeId;
        $id = (string) (self::settings()['node_id'] ?? '');
        if ($id === '') $id = (string) (gethostname() ?: 'node');
        $id = preg_replace('/[^A-Za-z0-9._-]/', '-', $id) ?? 'node';
        return self::$nodeId = substr($id, 0, 60);
    }

    public static function drainFlag(): string
    {
        return BASE_DIR . '/.drain';
    }

    /** True bila server ini sedang dikosongkan (touch .drain): healthz mengembalikan 503 agar LB berhenti mengirim permintaan baru. */
    public static function draining(): bool
    {
        return is_file(self::drainFlag());
    }

    // ------------------------------------------------------------------
    // Dipanggil di setiap permintaan (bootstrap)
    // ------------------------------------------------------------------

    /** Hitung permintaan per menit dan (tiap ±10 detik) tulis detak jantung ke Redis. Tidak pernah melempar galat. */
    public static function touch(): void
    {
        try {
            if (PHP_SAPI === 'cli') return;
            $r = Cache::redis();
            if ($r === null) return;
            $node = self::nodeId();
            $minute = intdiv(time(), 60);
            $r->multi(Redis::PIPELINE);
            $r->incr('reqs:' . $node . ':' . $minute);
            $r->set('hb:' . $node, '1', ['nx', 'ex' => self::HEARTBEAT_EVERY]);
            $res = $r->exec();
            if (!is_array($res)) return;
            if (($res[0] ?? 0) === 1) $r->expire('reqs:' . $node . ':' . $minute, 240);
            if (!empty($res[1])) self::publish($r, $node, $minute);
        } catch (Throwable $e) {
            // cluster hanyalah pemantauan; abaikan
        }
    }

    private static function cores(): int
    {
        static $n = null;
        if ($n === null) {
            $info = @file_get_contents('/proc/cpuinfo') ?: '';
            $n = max(1, (int) preg_match_all('/^processor\s*:/m', $info));
        }
        return $n;
    }

    private static function publish(Redis $r, string $node, int $minute): void
    {
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : null;
        $ram = ServerMetrics::ram();
        $skew = null;
        try { $t = $r->time(); if (is_array($t)) $skew = round(time() - (float) $t[0], 1); } catch (Throwable $e) {}
        $prev = (int) ($r->get('reqs:' . $node . ':' . ($minute - 1)) ?: 0);
        $info = [
            'node' => $node,
            'host' => (string) (gethostname() ?: ''),
            'addr' => (string) ($_SERVER['SERVER_ADDR'] ?? ''),
            'php' => PHP_VERSION,
            'cores' => self::cores(),
            'load1' => is_array($load) ? round((float) $load[0], 2) : null,
            'ram_pct' => $ram['pct'] ?? null,
            'reqs_min' => $prev,
            'storage_id' => self::storageId(),
            'code' => self::codeFingerprint(),
            'cfg' => self::configFingerprint(),
            'session' => (string) ini_get('session.save_handler'),
            'skew' => $skew,
            'draining' => self::draining(),
            'time' => time(),
        ];
        $r->hSet('nodeinfo', $node, json_encode($info, JSON_UNESCAPED_UNICODE));
        $r->zAdd('nodes', time(), $node);
        if (random_int(1, 20) === 1) {
            foreach ($r->zRangeByScore('nodes', '-inf', (string) (time() - self::KEEP_SECONDS)) as $old) {
                $r->hDel('nodeinfo', $old);
                $r->zRem('nodes', $old);
            }
        }
    }

    /** Sidik jari kode: server dengan kode berbeda (lupa ikut disalin) akan terlihat di Dashboard. */
    private static function codeFingerprint(): string
    {
        $parts = [];
        foreach (['/core/Helpers.php', '/core/Cluster.php', '/index.php'] as $f) {
            $parts[] = @filesize(BASE_DIR . $f) . ':' . @md5_file(BASE_DIR . $f);
        }
        return substr(sha1(implode('|', $parts)), 0, 8);
    }

    /** Sidik jari konfigurasi penting (kunci rahasia, database, Redis) — tanpa membuka nilainya. */
    private static function configFingerprint(): string
    {
        $db = (array) config_val('db', []);
        $rd = (array) config_val('redis', []);
        $raw = implode('|', [(string) config_val('secret_key', ''), (string) ($db['host'] ?? ''), (string) ($db['name'] ?? ''),
            (string) ($rd['host'] ?? ''), (string) ($rd['prefix'] ?? ''), (string) config_val('storage_path', '')]);
        return substr(hash_hmac('sha256', $raw, 'rzq-cluster-fp'), 0, 8);
    }

    /** ID unik folder storage (berkas .storage-id). Dua server yang melaporkan ID berbeda = storage TIDAK dipakai bersama. */
    private static function storageId(): ?string
    {
        try {
            $file = storage_path('cluster/.storage-id');
            $v = @file_get_contents($file);
            if ($v !== false && trim($v) !== '') return trim($v);
            ensure_storage_dir('cluster');
            $id = bin2hex(random_bytes(8));
            $h = @fopen($file, 'x');
            if ($h) { fwrite($h, $id); fclose($h); return $id; }
            $v = @file_get_contents($file);
            return $v !== false && trim($v) !== '' ? trim($v) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Pembacaan untuk Dashboard Admin
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> daftar server (online lebih dulu), tiap item berisi 'online' dan 'age'. */
    public static function nodes(): array
    {
        $r = Cache::redis();
        if ($r === null) return [];
        try {
            $now = time();
            $scores = $r->zRangeByScore('nodes', (string) ($now - self::KEEP_SECONDS), '+inf', ['withscores' => true]);
            if (!$scores) return [];
            $ids = array_map('strval', array_keys($scores));
            $raw = $r->hMGet('nodeinfo', $ids) ?: [];
            $out = [];
            foreach ($ids as $id) {
                $info = json_decode((string) ($raw[$id] ?? ''), true);
                if (!is_array($info)) $info = ['node' => $id];
                $age = $now - (int) $scores[$id];
                $info['age'] = $age;
                $info['online'] = $age <= self::ONLINE_WINDOW;
                $out[] = $info;
            }
            usort($out, fn ($a, $b) => [$b['online'], $a['node']] <=> [$a['online'], $b['node']]);
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Ringkasan cluster + peringatan salah konfigurasi. */
    public static function status(): array
    {
        $cache = Cache::status();
        $nodes = self::nodes();
        $online = array_values(array_filter($nodes, fn ($n) => !empty($n['online'])));
        $warn = [];
        if (count($online) > 1) {
            $distinct = fn (string $k) => array_values(array_unique(array_filter(array_map(fn ($n) => $n[$k] ?? null, $online), fn ($v) => $v !== null && $v !== '')));
            if (count($distinct('storage_id')) > 1) $warn[] = 'Folder storage TIDAK dipakai bersama: server melihat folder berbeda. Foto, rekaman, dan gambar soal yang diunggah lewat satu server tidak terlihat di server lain. Pasang NFS dan isi storage_path di config.php.';
            if (count($distinct('code')) > 1) $warn[] = 'Versi kode berbeda antar server. Salin berkas aplikasi yang sama ke semua server.';
            if (count($distinct('cfg')) > 1) $warn[] = 'config.php berbeda antar server (secret_key, database, Redis, atau storage_path). Gunakan config.php yang sama di semua server.';
            foreach ($online as $n) {
                if (($n['session'] ?? 'redis') !== 'redis') { $warn[] = 'Server ' . $n['node'] . ' tidak menyimpan sesi login di Redis — peserta akan terlempar ke halaman login saat berpindah server.'; break; }
            }
            foreach ($online as $n) {
                if (isset($n['skew']) && abs((float) $n['skew']) > 2.0) { $warn[] = 'Jam server ' . $n['node'] . ' selisih ' . $n['skew'] . ' detik dari Redis. Aktifkan sinkronisasi waktu (chrony/NTP) di semua server agar timer ujian seragam.'; break; }
            }
        }
        return [
            'node' => self::nodeId(),
            'redis' => $cache['connected'] ?? false,
            'nodes' => $nodes,
            'online' => count($online),
            'total_rpm' => array_sum(array_map(fn ($n) => (int) ($n['reqs_min'] ?? 0), $online)),
            'warnings' => $warn,
            'draining' => self::draining(),
        ];
    }

    // ------------------------------------------------------------------
    // Pemeriksaan kesehatan (dipakai healthz.php)
    // ------------------------------------------------------------------

    /**
     * @return array{ok:bool,checks:array<string,array{ok:bool,msg:string}>}
     */
    public static function health(): array
    {
        $checks = [];
        $checks['drain'] = ['ok' => !self::draining(), 'msg' => self::draining() ? 'server sedang dikosongkan (.drain)' : 'normal'];
        try {
            $row = Database::one('SELECT 1 AS x');
            $checks['database'] = ['ok' => (int) ($row['x'] ?? 0) === 1, 'msg' => 'ok'];
        } catch (Throwable $e) {
            $checks['database'] = ['ok' => false, 'msg' => 'gagal: ' . substr($e->getMessage(), 0, 120)];
        }
        $rc = Cache::settings();
        if ($rc['enabled'] && (self::settings()['health_require_redis'] ?? true)) {
            $ok = false; $msg = Cache::lastError() ?: 'tidak terhubung';
            try { $r = Cache::redis(); if ($r !== null) { $r->ping(); $ok = true; $msg = 'ok'; } } catch (Throwable $e) { $msg = substr($e->getMessage(), 0, 120); }
            $checks['redis'] = ['ok' => $ok, 'msg' => $msg];
        }
        $dir = storage_path();
        $checks['storage'] = ['ok' => is_dir($dir) && is_writable($dir), 'msg' => is_dir($dir) ? (is_writable($dir) ? 'ok' : 'tidak bisa ditulis') : 'folder tidak ada'];
        $ok = true;
        foreach ($checks as $c) { if (!$c['ok']) { $ok = false; break; } }
        return ['ok' => $ok, 'checks' => $checks];
    }
}
