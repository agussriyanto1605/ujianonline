<?php
declare(strict_types=1);

class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(self::token()) . '">';
    }

    /** Panggil di awal setiap handler POST. Menghentikan request (403) bila token tidak cocok. */
    public static function verify(): void
    {
        $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRFTOKEN'] ?? '');
        if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) $sent)) {
            http_response_code(403);
            die('Token keamanan (CSRF) tidak valid. Muat ulang halaman dan coba lagi.');
        }
    }
}
