<?php
/**
 * Alat PENJUAL (jangan diunggah ke server pelanggan). Jalankan lewat CLI:
 *   php license-tool.php keygen
 *   php license-tool.php issue --secret=<kunci privat hex 128> --licensee="SMK X" [--edition=pro] [--install=RZQ-XXXX-XXXX-XXXX|*]
 *                              [--domains=a.com,b.com] [--max=0] [--expires=2027-12-31] [--features=camera,elearning] [--grace=14]
 *   php license-tool.php show --key=RZQ1....
 * Setelah keygen: tempel kunci PUBLIK ke core/License.php (konstanta PUBLIC_KEY_HEX atau EXTRA_PUBLIC_KEYS) dan SIMPAN kunci privat aman-aman.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) { if (preg_match('/^--([a-z]+)=(.*)$/s', $a, $m)) $opt[$m[1]] = $m[2]; }
$b64u = fn (string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
if ($cmd === 'keygen') {
    $kp = sodium_crypto_sign_keypair();
    echo "Kunci PUBLIK  : ", bin2hex(sodium_crypto_sign_publickey($kp)), "\n";
    echo "Kunci PRIVAT  : ", bin2hex(sodium_crypto_sign_secretkey($kp)), "   (RAHASIA!)\n";
} elseif ($cmd === 'issue') {
    $secret = hex2bin($opt['secret'] ?? '');
    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) { fwrite(STDERR, "--secret harus 128 karakter hex.\n"); exit(1); }
    $edition = $opt['edition'] ?? 'pro';
    $payload = [
        'v' => 1, 'id' => 'L' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2))), 'licensee' => $opt['licensee'] ?? 'Pelanggan',
        'install_id' => $opt['install'] ?? '*', 'domains' => array_values(array_filter(array_map('trim', explode(',', $opt['domains'] ?? '')))),
        'edition' => $edition, 'max_students' => (int) ($opt['max'] ?? 0),
        'features' => isset($opt['features']) ? array_values(array_filter(explode(',', $opt['features']))) : ($edition === 'pro' ? ['camera', 'elearning'] : []),
        'issued' => gmdate('Y-m-d'), 'expires' => ($opt['expires'] ?? '') ?: null, 'grace_days' => (int) ($opt['grace'] ?? 14),
    ];
    $body = 'RZQ1.' . $b64u(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo $body . '.' . $b64u(sodium_crypto_sign_detached($body, $secret)), "\n";
} elseif ($cmd === 'show') {
    $parts = explode('.', preg_replace('/\s+/', '', $opt['key'] ?? ''));
    echo count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/')) . "\n" : "Format salah\n";
} else {
    echo "Perintah: keygen | issue | show (lihat komentar di atas file)\n";
}
