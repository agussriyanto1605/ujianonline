<?php
declare(strict_types=1);
// Installer sederhana berbasis browser. HAPUS FILE INI setelah instalasi selesai
// (atau lindungi dengan .htaccess) supaya tidak bisa dipakai ulang oleh orang lain.

define('BASE_DIR', __DIR__);
$error = null;
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim($_POST['host'] ?? '127.0.0.1');
    $port = (int) ($_POST['port'] ?? 3306);
    $name = trim($_POST['name'] ?? 'cbt_sekolah');
    $user = trim($_POST['user'] ?? '');
    $pass = (string) ($_POST['pass'] ?? '');
    $appName = trim($_POST['app_name'] ?? 'RZQ EXAM') ?: 'RZQ EXAM';
    $adminUser = trim($_POST['admin_user'] ?? 'admin') ?: 'admin';
    $adminPass = (string) ($_POST['admin_pass'] ?? '');
    $adminName = trim($_POST['admin_name'] ?? 'Administrator') ?: 'Administrator';

    try {
        if (strlen($adminPass) < 8) {
            throw new RuntimeException('Password admin minimal 8 karakter.');
        }
        // 1) Koneksi tanpa nama DB dulu, buat database bila belum ada.
        $pdoRoot = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdoRoot->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        // 2) Konek ke database tujuan, jalankan schema.sql.
        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $sql = file_get_contents(BASE_DIR . '/database/schema.sql');
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }

        // 3) Buat akun admin awal bila belum ada.
        $roleId = $pdo->query("SELECT id FROM roles WHERE name='administrator'")->fetchColumn();
        $exists = $pdo->prepare('SELECT id FROM users WHERE username = ?');
        $exists->execute([$adminUser]);
        if (!$exists->fetchColumn()) {
            $stmt = $pdo->prepare(
                'INSERT INTO users (username, full_name, password_hash, role_id, active, must_change_password, created_at)
                 VALUES (:u, :n, :p, :r, 1, 0, :now)'
            );
            $stmt->execute([
                'u' => $adminUser, 'n' => $adminName,
                'p' => password_hash($adminPass, PASSWORD_DEFAULT),
                'r' => $roleId, 'now' => gmdate('Y-m-d H:i:s'),
            ]);
        }

        // 4) Tulis config.php.
        $secret = bin2hex(random_bytes(32));
        $configContent = "<?php\nreturn [\n"
            . "    'db' => ['host' => " . var_export($host, true) . ", 'port' => {$port}, 'name' => " . var_export($name, true)
            . ", 'user' => " . var_export($user, true) . ", 'pass' => " . var_export($pass, true) . ", 'charset' => 'utf8mb4'],\n"
            . "    'app_name' => " . var_export($appName, true) . ",\n"
            . "    'timezone' => 'Asia/Jakarta',\n"
            . "    'secret_key' => " . var_export($secret, true) . ",\n"
            . "    'base_path' => '',\n"
            . "    'gps_mode' => 'off',\n"
            . "    'session_minutes' => 720,\n"
            . "    'session_stale_seconds' => 60,\n"
            . "    'max_upload_mb' => 16,\n"
            . "    'camera_segment_seconds' => 60,\n"
            . "    'camera_max_segment_mb' => 15,\n"
            . "    'photo_snapshot_seconds' => 45,\n"
            . "    'camera_required' => true,\n"
            . "    'photo_max_kb' => 600,\n"
            . "    'debug' => false,\n"
            . "];\n";
        file_put_contents(BASE_DIR . '/config.php', $configContent);

        $done = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><title>Instalasi RZQ EXAM (PHP)</title>
<style>body{font-family:system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 16px;color:#1c2b3a}
label{display:block;margin-top:12px;font-weight:600}input{width:100%;padding:8px;margin-top:4px;box-sizing:border-box}
button{margin-top:20px;padding:10px 18px;background:#246bce;color:#fff;border:0;border-radius:6px;font-weight:700}
.err{background:#fde8e8;color:#a91e1e;padding:10px;border-radius:6px}.ok{background:#e6f7ee;color:#166a3d;padding:14px;border-radius:6px}</style>
</head><body>
<h1>Instalasi RZQ EXAM (versi PHP)</h1>
<?php if ($done): ?>
  <div class="ok">
    <p><strong>Instalasi selesai.</strong> config.php sudah dibuat dan skema database sudah diterapkan.</p>
    <p>Silakan login di <a href="./">halaman aplikasi</a>, lalu <strong>hapus file install.php ini</strong> dari server.</p>
  </div>
<?php else: ?>
  <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <form method="post">
    <h3>Database MySQL</h3>
    <label>Host<input name="host" value="127.0.0.1"></label>
    <label>Port<input name="port" value="3306"></label>
    <label>Nama database<input name="name" value="cbt_sekolah"></label>
    <label>User MySQL<input name="user" value="root"></label>
    <label>Password MySQL<input type="password" name="pass"></label>
    <h3>Aplikasi</h3>
    <label>Nama aplikasi<input name="app_name" value="RZQ EXAM"></label>
    <h3>Akun admin awal</h3>
    <label>Username<input name="admin_user" value="admin"></label>
    <label>Nama lengkap<input name="admin_name" value="Administrator"></label>
    <label>Password (min. 8 karakter)<input type="password" name="admin_pass"></label>
    <button type="submit">Pasang Aplikasi</button>
  </form>
<?php endif; ?>
</body></html>
