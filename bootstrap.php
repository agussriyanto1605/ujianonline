<?php
declare(strict_types=1);

define('BASE_DIR', dirname(__DIR__));

$configFile = BASE_DIR . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    die('config.php belum ada. Salin config.sample.php menjadi config.php lalu sesuaikan, atau jalankan install.php.');
}
$config = require $configFile;

date_default_timezone_set('UTC'); // Database selalu UTC; tampilan dikonversi lewat helper local_dt().

spl_autoload_register(function (string $class): void {
    $map = [
        'Database'   => '/core/Database.php',
        'Auth'       => '/core/Auth.php',
        'Csrf'       => '/core/Csrf.php',
        'View'       => '/core/View.php',
        'Helpers'    => '/core/Helpers.php',
        'Scoring'    => '/core/Scoring.php',
        'RichText'   => '/core/RichText.php',
        'DocxImporter' => '/core/DocxImporter.php',
        'OmmlConverter' => '/core/OmmlConverter.php',
        'HtmlExamImporter' => '/core/HtmlExamImporter.php',
        'XlsxWriter' => '/core/XlsxWriter.php',
        'Analysis' => '/core/Analysis.php',
        'Migrator' => '/core/Migrator.php',
        'TableReader' => '/core/TableReader.php',
        'License' => '/core/License.php',
        'Toefl' => '/core/Toefl.php',
        'ServerMetrics' => '/core/ServerMetrics.php',
        'Cache' => '/core/Cache.php',
        'Cluster' => '/core/Cluster.php',
    ];
    if (isset($map[$class])) {
        require BASE_DIR . $map[$class];
    }
});

require BASE_DIR . '/core/Helpers.php';
require BASE_DIR . '/core/Database.php';
require BASE_DIR . '/core/Csrf.php';
require BASE_DIR . '/core/Auth.php';
require BASE_DIR . '/core/View.php';
require BASE_DIR . '/core/Scoring.php';
require BASE_DIR . '/core/RichText.php';
require BASE_DIR . '/core/DocxImporter.php';

Database::init($config['db']);

// healthz.php (pemeriksaan load balancer) tidak memerlukan sesi/migrasi.
if (defined('CBT_NO_SESSION')) {
    return;
}

$sessionMinutes = (int) ($config['session_minutes'] ?? 720);
session_set_cookie_params([
    'lifetime' => $sessionMinutes * 60,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_name('cbt_session');
// Sesi login di Redis (untuk banyak peserta / banyak server aplikasi). Bila Redis tidak tersedia -> otomatis kembali ke berkas.
if (!empty($config['redis']['enabled']) && ($config['redis']['session'] ?? true)) {
    $rc = Cache::settings();
    if (Cache::redis() !== null) {
        $auth = $rc['password'] !== '' ? '&auth=' . rawurlencode($rc['password']) : '';
        ini_set('session.save_handler', 'redis');
        ini_set('session.save_path', 'tcp://' . $rc['host'] . ':' . $rc['port'] . '?prefix=' . rawurlencode($rc['prefix'] . 'sess:') . '&database=' . $rc['database'] . '&timeout=' . $rc['timeout'] . $auth);
        ini_set('redis.session.locking_enabled', '0'); // simpan jawaban paralel tidak saling menunggu
    } else {
        error_log('[RZQ EXAM] Redis aktif di config tetapi tidak terhubung (' . Cache::lastError() . '); memakai sesi berkas.');
    }
}
session_start();

// Banyak server: tandai server yang melayani, hitung permintaan, kirim detak jantung ke Redis.
if (((array) ($config['cluster'] ?? []))['expose_node_header'] ?? true) {
    header('X-Served-By: ' . Cluster::nodeId());
}
Cluster::touch();

Auth::bootCheckExpiry($sessionMinutes);
Migrator::ensure();
