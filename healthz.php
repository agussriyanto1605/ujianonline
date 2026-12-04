<?php
declare(strict_types=1);

/**
 * Pemeriksaan kesehatan untuk load balancer (HAProxy: option httpchk GET /healthz.php).
 * - Tidak memulai sesi (tidak membuat berkas/kunci sesi tiap pemeriksaan).
 * - 200 = sehat, 503 = tidak sehat (database/Redis/storage bermasalah atau server sedang di-drain lewat berkas .drain).
 * - Rincian JSON hanya tampil bila diakses LANGSUNG dari jaringan privat (tanpa X-Forwarded-For) dengan ?detail=1.
 */
define('CBT_NO_SESSION', true);
header('Cache-Control: no-store');

$ok = false;
$checks = [];
$node = '-';
try {
    require __DIR__ . '/core/bootstrap.php';
    $node = Cluster::nodeId();
    $h = Cluster::health();
    $ok = $h['ok'];
    $checks = $h['checks'];
} catch (Throwable $e) {
    $checks = ['bootstrap' => ['ok' => false, 'msg' => substr($e->getMessage(), 0, 120)]];
}

header('X-Served-By: ' . $node);
http_response_code($ok ? 200 : 503);

$remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$direct = !isset($_SERVER['HTTP_X_FORWARDED_FOR']) && !isset($_SERVER['HTTP_X_REAL_IP'])
    && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;

if ($direct && ($_GET['detail'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $ok, 'node' => $node, 'time' => gmdate('c'), 'checks' => $checks], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
echo $ok ? "ok\n" : "unhealthy\n";
