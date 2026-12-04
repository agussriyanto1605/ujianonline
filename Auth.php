<?php
declare(strict_types=1);

class Auth
{
    private static ?array $userCache = null;

    /** Logout otomatis bila sesi PHP sudah lebih tua dari batas menit (mirror PERMANENT_SESSION_LIFETIME Flask). */
    public static function bootCheckExpiry(int $minutes): void
    {
        if (!empty($_SESSION['user_id'])) {
            $last = $_SESSION['last_activity'] ?? time();
            if (time() - $last > $minutes * 60) {
                self::logout();
                return;
            }
        }
        $_SESSION['last_activity'] = time();
    }

    public static function attempt(string $username, string $password): array
    {
        $user = Database::one(
            'SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username = :u',
            ['u' => $username]
        );
        if (!$user) {
            $profile = Database::one('SELECT user_id FROM students WHERE nis = :n', ['n' => $username]);
            if ($profile) {
                $user = Database::one(
                    'SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id',
                    ['id' => $profile['user_id']]
                );
            }
        }
        $success = $user && (int) $user['active'] === 1 && password_verify($password, $user['password_hash']);
        return ['user' => $user, 'success' => (bool) $success];
    }

    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['last_activity'] = time();
        self::$userCache = null;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public static function check(): bool
    {
        return !empty($_SESSION['user_id']);
    }

    public static function user(): ?array
    {
        if (!self::check()) {
            return null;
        }
        if (self::$userCache === null) {
            self::$userCache = Database::one(
                'SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id',
                ['id' => $_SESSION['user_id']]
            );
        }
        return self::$userCache;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function roleName(): string
    {
        $u = self::user();
        return $u['role_name'] ?? '';
    }

    /** Wajib login; panggil di awal setiap controller/aksi yang butuh sesi. */
    public static function requireLogin(): array
    {
        if (!self::check()) {
            redirect('/login');
        }
        $user = self::user();
        if (!$user || (int) $user['active'] !== 1) {
            self::logout();
            redirect('/login');
        }
        return $user;
    }

    public static function requireRole(string ...$roles): array
    {
        $user = self::requireLogin();
        if (!in_array($user['role_name'], $roles, true)) {
            http_response_code(403);
            View::render('errors/403', []);
            exit;
        }
        return $user;
    }
}
