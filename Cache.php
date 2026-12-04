<?php
declare(strict_types=1);

/**
 * Cache ringan: Redis (ekstensi phpredis) bila diaktifkan di config.php, lalu APCu, jika tidak ada = tanpa cache.
 * Aplikasi tetap berjalan normal tanpa cache; cache hanya meringankan beban (mis. pantauan Peserta Live).
 */
final class Cache
{
    private static ?Redis $redis = null;
    private static bool $tried = false;
    private static string $error = '';

    /** Konfigurasi Redis dari config.php (kunci 'redis'). */
    public static function settings(): array
    {
        $c = (array) config_val('redis', []);
        return [
            'enabled'  => !empty($c['enabled']),
            'host'     => (string) ($c['host'] ?? '127.0.0.1'),
            'port'     => (int) ($c['port'] ?? 6379),
            'password' => (string) ($c['password'] ?? ''),
            'database' => (int) ($c['database'] ?? 0),
            'prefix'   => (string) ($c['prefix'] ?? 'cbt:'),
            'timeout'  => (float) ($c['timeout'] ?? 1.0),
        ];
    }

    public static function redis(): ?Redis
    {
        if (self::$tried) return self::$redis;
        self::$tried = true;
        $s = self::settings();
        if (!$s['enabled']) return null;
        if (!class_exists('Redis')) { self::$error = 'Ekstensi PHP redis belum terpasang (apt install php-redis).'; return null; }
        try {
            $r = new Redis();
            if (!$r->pconnect($s['host'], $s['port'], $s['timeout'])) throw new RuntimeException('tidak bisa terhubung');
            if ($s['password'] !== '') $r->auth($s['password']);
            if ($s['database'] > 0) $r->select($s['database']);
            $r->setOption(Redis::OPT_PREFIX, $s['prefix']);
            $r->setOption(Redis::OPT_READ_TIMEOUT, 2.0);
            self::$redis = $r;
        } catch (Throwable $e) {
            self::$error = $e->getMessage();
            self::$redis = null;
        }
        return self::$redis;
    }

    public static function driver(): string
    {
        if (self::redis()) return 'redis';
        if (function_exists('apcu_fetch') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) return 'apcu';
        return 'none';
    }

    public static function lastError(): string { return self::$error; }

    public static function get(string $key): ?string
    {
        try {
            if ($r = self::redis()) { $v = $r->get($key); return $v === false ? null : (string) $v; }
            if (self::driver() === 'apcu') { $v = apcu_fetch('cbt:' . $key, $ok); return $ok ? (string) $v : null; }
        } catch (Throwable $e) { self::$error = $e->getMessage(); }
        return null;
    }

    public static function set(string $key, string $value, int $ttl): void
    {
        try {
            if ($r = self::redis()) { $r->setEx($key, max(1, $ttl), $value); return; }
            if (self::driver() === 'apcu') apcu_store('cbt:' . $key, $value, max(1, $ttl));
        } catch (Throwable $e) { self::$error = $e->getMessage(); }
    }

    public static function forget(string $key): void
    {
        try {
            if ($r = self::redis()) { $r->del($key); return; }
            if (self::driver() === 'apcu') apcu_delete('cbt:' . $key);
        } catch (Throwable $e) { self::$error = $e->getMessage(); }
    }

    /** Status untuk halaman admin / uji koneksi. */
    public static function status(): array
    {
        $s = self::settings();
        $info = ['enabled' => $s['enabled'], 'driver' => self::driver(), 'connected' => self::redis() !== null, 'error' => self::$error,
                 'session_handler' => (string) ini_get('session.save_handler')];
        if ($r = self::redis()) {
            try { $i = $r->info(); $info['version'] = $i['redis_version'] ?? ''; $info['memory'] = $i['used_memory_human'] ?? ''; $info['clients'] = $i['connected_clients'] ?? ''; } catch (Throwable $e) {}
        }
        return $info;
    }
}
