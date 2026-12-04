<?php
declare(strict_types=1);

require __DIR__ . '/core/bootstrap.php';

// Media soal hanya untuk pengguna yang sudah login (sama seperti versi Flask: @login_required).
Auth::requireLogin();

$kind = $_GET['kind'] ?? '';
$filename = basename((string) ($_GET['f'] ?? ''));
$folders = [
    'questions' => 'uploads/questions',
    'options' => 'uploads/options',
    'question-audio' => 'uploads/question_audio',
    'passages' => 'uploads/passages',
];
if ($filename === '' || !isset($folders[$kind])) {
    http_response_code(404);
    exit('Tidak ditemukan.');
}
$path = storage_path($folders[$kind]) . '/' . $filename;
if (!is_file($path)) {
    http_response_code(404);
    exit('Tidak ditemukan.');
}
$mime = mime_content_type($path) ?: 'application/octet-stream';
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
readfile($path);
