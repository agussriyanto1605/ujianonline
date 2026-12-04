<?php
// Salin file ini menjadi config.php lalu sesuaikan.
// (Atau jalankan install.php di browser untuk membuatnya otomatis.)
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'cbt_sekolah',
        'user'    => 'cbt_user',
        'pass'    => 'GANTI_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'app_name'   => 'RZQ EXAM',
    'timezone'   => 'Asia/Jakarta',       // zona waktu tampilan; database selalu UTC
    'secret_key' => 'ganti-dengan-string-acak-panjang',
    'base_path'  => '',                   // kosong = otomatis (mis. /cbt bila di subfolder)

    // GPS peserta: 'off' (default), 'optional', atau 'required'. Nilai ini dipakai bila admin belum mengaturnya
    // di menu Pengaturan (pengaturan di aplikasi selalu lebih diutamakan). GPS butuh HTTPS atau http://localhost.
    'gps_mode' => 'off',

    // Masa percobaan (tanpa kunci lisensi): lama (hari) dan batas siswa aktif.
    'trial_days' => 14,
    'trial_max_students' => 50,

    // Soal menjodohkan: false = harus benar semua pasangan (default); true = skor sebanding jumlah pasangan benar.
    'matching_partial_credit' => false,

    // Soal kategori ala TKA (Benar/Salah per pernyataan dsb.): false = semua pernyataan harus benar (default);
    // true = skor sebanding jumlah pernyataan yang benar.
    'category_partial_credit' => false,

    // E-Learning: batas ukuran unggahan materi guru dan berkas tugas siswa (MB)
    'elearning_max_mb' => 50,
    'elearning_submit_max_mb' => 10,

    // Batas waktu (detik) satu proses impor pengguna; naikkan bila hosting mengizinkan waktu eksekusi lebih lama.
    'import_time_budget'    => 20,

    // Redis (opsional, disarankan untuk ratusan-ribuan peserta): menyimpan sesi login & cache pantauan live.
    // Butuh ekstensi PHP redis (apt install php-redis) dan server Redis. Bila gagal terhubung, aplikasi otomatis memakai sesi berkas.
    'redis' => [
        'enabled'  => false,
        'host'     => '127.0.0.1',
        'port'     => 6379,
        'password' => '',
        'database' => 0,
        'prefix'   => 'cbt:',
        'session'  => true,    // true = sesi login disimpan di Redis
        'timeout'  => 1.0,
    ],

    // Banyak server aplikasi di belakang load balancer (lihat deploy/cluster/README_CLUSTER.md).
    // Syarat: Redis aktif (sesi bersama), database & storage_path bersama, config.php SAMA di semua server, jam server sinkron (NTP).
    // 'trusted_proxies' => ['10.0.0.0/24'],   // IP/CIDR load balancer. Bila diisi, X-Forwarded-For HANYA dipercaya dari alamat ini
    //                                         // (mencegah peserta memalsukan IP). Kosongkan/hapus = perilaku lama (header dipercaya).
    'cluster' => [
        // 'node_id' => 'app1',                // nama server di dashboard & header X-Served-By (default: nama host)
        'expose_node_header' => true,          // kirim header X-Served-By agar terlihat server mana yang melayani
        'health_require_redis' => true,        // /healthz.php gagal (503) bila Redis tak terjangkau
    ],

    'session_minutes'       => 720,
    'session_stale_seconds' => 60, // batas sesi dianggap tidak aktif (untuk ambil-alih sesi)
    'max_upload_mb'         => 16,
    'debug'                 => false,

    // Pengawasan kamera saat ujian (aktif/nonaktif diatur per-ujian oleh guru).
    'camera_segment_seconds' => 60,   // panjang tiap segmen video yang direkam & diunggah
    'camera_max_segment_mb'  => 15,   // ukuran maksimum satu segmen video
    'photo_snapshot_seconds' => 45,   // interval foto snapshot wajah peserta
    'camera_required'        => true, // true = peserta WAJIB mengizinkan kamera agar ujian berkamera bisa dimulai (false = hanya dicatat sebagai pelanggaran)
    'photo_max_kb'           => 600,  // ukuran maksimum satu foto snapshot
    'face_detect'            => true, // deteksi & crop wajah peserta di browser (false = hanya snapshot penuh)

    // Folder penyimpanan (opsional, harus dapat ditulis web server).
    // Default: <root_proyek>/storage
    // 'storage_path' => '/var/data/cbt-storage',

    // TOEFL ITP (estimasi): rentang skor skala per bagian [min, maks]. Bukan tabel konversi resmi ETS.
    // 'toefl_scale' => ['listening' => [31, 68], 'structure' => [31, 68], 'reading' => [31, 67]],
];
