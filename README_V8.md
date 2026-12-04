# RZQ EXAM v8 — Catatan Update

Taruh/timpa file ke folder aplikasi (config.php dan folder storage/ Anda tidak ikut berubah). Migrasi database otomatis; **tidak ada tabel baru**.

## 1. Kamera merekam ujian
- **Penyebab kamera mati diam-diam diperbaiki**: bila tabel lisensi gagal dibuat (halaman Lisensi menampilkan "Tabel lisensi belum siap"), fitur kamera dulu ikut nonaktif. Sekarang mode percobaan memberi semua fitur dan aplikasi mencoba membuat tabelnya lagi.
- Izin kamera/mikrofon diminta **sebelum** layar penuh (dialog izin tidak lagi mengeluarkan siswa dari layar penuh).
- Kamera **wajib** untuk ujian yang mengaktifkan kamera: bila ditolak, siswa melihat penyebab (izin ditolak / kamera dipakai aplikasi lain / bukan HTTPS) dan tombol **Coba Lagi**. Ubah di config.php: `'camera_required' => false` bila hanya ingin dicatat sebagai pelanggaran.
- Bila mikrofon tidak ada, video tetap direkam (tanpa audio). Bila kamera terputus di tengah ujian, sistem menyambung ulang otomatis dan rekaman berlanjut.
- Nomor segmen tidak lagi mengulang dari 1 setelah halaman dimuat ulang.
- **Pemutar rekaman baru**: Monitoring → tombol **Rekaman** (atau Wall Kamera → "Putar semua rekaman"): semua segmen diputar berurutan, bisa digeser (Range), kecepatan 0,5–4×, unduh per segmen.
- Kamera hanya jalan di **HTTPS** (atau localhost).

## 2. Ujian gabungan beberapa bank soal
- Ujian → **Soal**: tampil soal dari semua mapel/bank milik guru, dikelompokkan per bank. Filter bank, cari teks, **Pilih semua / Kosongkan per bank**, dan **Ambil acak N soal** per bank (soal sewacana tetap utuh).
- Ringkasan jumlah soal per bank; urutan soal: bank utama dulu, lalu bank lain.
- Daftar ujian menampilkan lencana "Gabungan n bank". Mapel pada form ujian = bank utama.

## 3. Rumus LaTeX dan bahasa lain
- KaTeX dipasang **lokal** (static/vendor/katex, bisa offline). Tulis `$\frac{a}{b}$`, blok `$$...$$`, `\( \)`, `\[ \]`, kimia `$\ce{H2O}$`. Dirender di soal, opsi, pembahasan, wacana, preview, laporan, dan halaman cetak.
- Tanda `<` `>` di dalam rumus aman. Tanda dolar untuk harga: tulis `\$` atau beri spasi (`$ 5`).
- **Impor Word**: persamaan dari *Insert > Equation* otomatis menjadi LaTeX (pecahan, akar, pangkat/indeks, sigma, integral, limit, matriks, kurung, huruf Yunani). Persamaan MathType (objek) tidak terbaca.
- Bahasa Arab (RTL otomatis, rata kanan), Jepang (termasuk furigana `<ruby>`), Mandarin, Korea, dll.: ketik langsung (Unicode); font Noto dimuat otomatis. Tag `lang`/`dir` didukung.
- Editor soal & wacana: **Alat Rumus & Bahasa** (tombol sisip rumus, kimia, Arab/Jepang) dan tombol **Pratinjau**.
- Template impor Word diperbarui dengan contoh rumus, kimia, Arab, Jepang, Mandarin, Korea.

## 4. Impor soal dari Excel dan tabel Word
- Menu Bank Soal → Impor kini menerima **.xlsx, .csv, dan .docx**. Format tabel: satu baris = satu soal; kolom `No | Jenis Soal | Soal | A–E | Kunci | Pembahasan | Materi | Indikator | Level | Bobot | Bagian` (+ `Kategori`, `Kolom A`, `Kolom B` untuk kategori/menjodohkan). Urutan kolom bebas, judul dikenali otomatis.
- File Word dengan tabel ber-judul kolom soal dibaca sebagai tabel; selain itu tetap format daftar bernomor seperti sebelumnya. Persamaan Word dan LaTeX di sel ikut terbaca.
- Template: `static/downloads/template_import_soal_tabel.xlsx` dan `.docx` (tombol unduh ada di halaman impor).
- Gambar belum didukung di format tabel (pakai format daftar Word bila perlu gambar).

## Catatan fitur lisensi
Halaman Lisensi mencentang Kamera & E-Learning bila lisensi Pro/percobaan aktif. Bila tabel lisensi gagal dibuat, v8 tetap mengaktifkan semua fitur. Bila setelah v8 masih tidak tercentang, berarti kunci terpasang berjenis Standar/kedaluwarsa atau masa percobaan habis: pasang kunci edisi Pro.

## 5. E-Learning lengkap (v8c)
Fitur baru di atas modul yang sudah ada (materi teks/berkas/video/tautan/tugas/kuis CBT, progres, penilaian tugas):
- **Pengumuman** per kelas belajar (sematkan, hapus) — tampil di atas daftar materi.
- **Diskusi/komentar** per materi dengan balasan; guru bertanda Guru; rumus LaTeX didukung.
- **Presensi pertemuan** (H/S/I/A + catatan) — guru mengisi, siswa melihat kehadiran sendiri.
- **Rekap nilai** per kelas belajar: nilai tugas, persentase kuis CBT terbaik, rata-rata, kehadiran; unduh CSV (Excel). Siswa melihat nilai sendiri.
- **Jadwal buka materi/tugas** ("Dibuka mulai") dan opsi **tolak pengumpulan terlambat**.
- Migrasi otomatis (tabel elearning_announcements, elearning_comments, elearning_attendance_sessions, elearning_attendance + 2 kolom).

## 6. Lisensi
- Verifikasi kini mendukung beberapa kunci publik (`EXTRA_PUBLIC_KEYS` di core/License.php): lisensi lama tetap sah.
- `license-tool.php` (alat penjual, jalankan lewat CLI, **jangan diunggah ke server pelanggan**): `keygen`, `issue`, `show`.
- Untuk mengaktifkan Kamera & E-Learning di instalasi sendiri: menu Admin → Lisensi → tempel kunci edisi Pro.

## Pembaruan v8d — Preview LaTeX & Editor Persamaan
- **Preview soal** (`/guru/questions/{id}/preview`) kini memakai KaTeX lokal (`static/js/math-render.js`), sama seperti halaman ujian; MathJax CDN yang bentrok dihapus. Rumus `$..$`, `$$..$$`, `\(..\)`, `\[..\]` dan `\ce{..}` tampil, juga teks Arab/Jepang.
- **Editor Persamaan ala Microsoft Equation** di form Buat/Edit Soal dan Wacana (kartu "Alat Rumus" → *Editor Persamaan*): palet Struktur (pecahan, akar, pangkat, sigma, integral, limit, matriks, dst), Operator, Panah, Yunani, Lainnya; pratinjau langsung; tombol Tab loncat antar isian ▢; sisipkan sebaris atau blok.
- **Tempel dari Word**: salin persamaan di Microsoft Word, lalu Ctrl+V di kolom soal/opsi — otomatis diubah menjadi LaTeX (endpoint `POST /guru/omml-paste`).

## Pembaruan v8e — Impor template Word "ekspor HTML" (NO | SOAL | JENIS | OPSI | JAWABAN | KUNCI)
Berkas Word dari bank soal e-learning lain (isi Word berupa HTML, lima bagian: I. Pilihan Ganda, II. PG Kompleks, III. Menjodohkan, IV. Isian Singkat, V. Essai) kini dikenali otomatis di menu **Impor Soal** (pilih format "Otomatis").
- JENIS 1 = Pilihan Ganda, 2 = PG Kompleks (kunci = tanda `v` pada kolom KUNCI), 3 = Menjodohkan (dibaca sebagai soal kategori pernyataan × kolom), 4 = Isian singkat (alternatif jawaban dipisah `|`), 5 = Uraian (kolom JAWABAN BENAR disimpan sebagai pedoman jawaban pada pembahasan).
- Gambar yang ditautkan dari server asal tetap berupa tautan <img>; bila server asal menghapusnya, unggah ulang gambar di soal.
- Logika di `core/HtmlExamImporter.php`.

## Pembaruan v8f — Menu Reset Peserta & Preview Mapel
- **Reset Peserta** (sidebar Admin & Guru, `/guru/reset-peserta`): pilih ujian, saring kelas/status/nama, centang peserta lalu *Reset yang dicentang*. Semua percobaan, jawaban, foto, dan rekaman kamera peserta pada ujian itu dihapus agar bisa mengulang dari awal; tercatat di log aktivitas siswa. Reset per peserta/massal lama di halaman "Peserta & Aktivitas" tetap ada.
- **Preview Mapel** (`/guru/subjects/{id}/preview`): seluruh soal satu mapel dalam satu halaman dengan tombol *Tampilkan Kunci*, termasuk rumus LaTeX. Tombol *Preview* ada di daftar Mata Pelajaran, dan *Preview Semua Soal Mapel Ini* muncul di Bank Soal saat mapel difilter. Opsi: `?aktif=1` (hanya soal aktif), `?type=single_choice` dst.

## Pembaruan v8g — Peserta Live Ujian
Menu **Peserta Live** (sidebar Admin, Guru, Pengawas; `/guru/live`): daftar semua peserta yang sedang mengerjakan (lintas ujian, bisa disaring per ujian/nama/kelas), diperbarui tiap 6 detik.
- Tampilan *Daftar* (foto kecil, nama, kelas, ujian, progres jawaban, online/offline/terkunci, pelanggaran, sisa waktu, ikon video/GPS) atau *Kartu foto*.
- Klik peserta → jendela detail: **video segmen terbaru** (diputar langsung), foto-foto terbaru, tautan semua rekaman, dan tautan ke Monitor ujian. Video/foto tampil bila ujian mengaktifkan kamera; bila tidak, hanya data daftar.
- Guru hanya melihat ujian miliknya; Admin dan Pengawas melihat semua.

### v8g-fix
Peserta Live menampilkan 0 walau ada peserta online: skrip halaman memakai `bootstrap.Modal` sebelum Bootstrap selesai dimuat (Bootstrap dimuat di akhir layout), sehingga skrip berhenti sebelum mengambil data. Modal kini dibuat saat diklik (`getOrCreateInstance`); hal yang sama diperbaiki di Wall Kamera. Kegagalan memuat data kini ditampilkan sebagai pesan, bukan diam.

## v8i — Acak jawaban dengan huruf tetap
Opsi "Acak isi jawaban" pada Ubah Ujian kini mengacak ISI jawaban, sedangkan huruf pilihan di layar peserta tetap berurutan A, B, C, D, E. Nilai yang disimpan tetap label asli opsi, sehingga penilaian, kunci, dan laporan tidak berubah (laporan guru memakai urutan & huruf asli soal). Berlaku untuk Pilihan Ganda, Benar/Salah, dan PG Kompleks.

## v8j — Perbaikan tulisan "&amp;" pada soal
Teks soal/wacana yang disimpan sudah berbentuk HTML aman (mis. `&amp;`), lalu di-escape sekali lagi saat ditampilkan sehingga muncul tulisan `&amp;`, `&lt;`, `&#039;` di layar peserta, preview, dan rumus matriks (`a & b`). `RichText::sanitize` kini idempoten (hasil disanitasi berulang tetap sama) dan daftar/ekspor memakai `RichText::plain()` (buang tag + dekode entitas). Soal lama yang sudah tersimpan dengan `&amp;` otomatis tampil benar tanpa perlu diedit.

## v8k — Password tampil di kartu & tanda tangan Kepala Sekolah
- **Password di kartu ujian**: password awal siswa kini tersimpan TERENKRIPSI (libsodium, kunci diturunkan dari `secret_key` di config.php; kolom baru `users.card_password`, dibuat otomatis oleh Migrator) setiap kali akun dibuat/diimpor/direset oleh admin, lalu tampil di Kartu Peserta tanpa perlu reset. Otomatis dikosongkan saat siswa mengganti password sendiri. Akun lama (dibuat sebelum update) kolomnya kosong sampai diimpor ulang/direset lewat "Reset password lalu cetak". **Jangan ubah `secret_key`** setelah ini, karena password tersimpan tidak bisa dibuka lagi.
- **Tanda tangan Kepala Sekolah**: blok "Kota, tanggal ujian / Kepala Sekolah / nama / NIP" di kanan-bawah setiap Kartu Peserta Ujian, diambil dari Pengaturan Sekolah (Nama & NIP Kepala Sekolah, Kota). Ada ruang kosong untuk tanda tangan basah/stempel. Pilihan *TTD Kepala Sekolah* (Tampilkan/Sembunyikan) di toolbar kartu. Dengan TTD, kartu dicetak maksimal 6 per halaman supaya muat.

## v8l — Koreksi uraian & semua kategori soal
- **Koreksi per soal** (`/guru/exams/{id}/koreksi`, tombol *Koreksi* di menu ujian): daftar soal ujian di kiri (saring per kategori: Uraian, Isian, PG, PG Kompleks, Benar/Salah, Menjodohkan, Kategori; penanda jumlah uraian yang belum dikoreksi), semua jawaban peserta untuk soal terpilih di kanan, input nilai + tombol 0 / 50% / Penuh / "isi semua", filter "hanya yang belum dikoreksi", *Simpan & soal berikutnya*.
- **Koreksi per peserta** (`/guru/sessions/{id}/grade`): kini bisa *Uraian saja* atau *Semua soal*; tombol juga ada di Detail Sesi.
- **Semua kategori soal** dapat dikoreksi manual: nilai manual menimpa nilai otomatis (mis. kunci keliru atau jawaban alternatif benar); centang "kembali ke nilai otomatis" untuk membatalkan. Nilai dibatasi maksimal bobot soal (termasuk bobot khusus ujian).
- Nilai peserta dihitung ulang otomatis; status sesi menjadi *graded* bila semua uraian sudah dinilai.
- Perbaikan: bobot khusus ujian (`weight_override`) pada penilaian uraian sebelumnya salah terhubung; sudah diperbaiki.

## v8m — Hapus semua soal dalam satu mapel
Di **Mata Pelajaran**, tombol *Hapus Soal* pada tiap mapel membuka konfirmasi (wajib mengetik HAPUS) dengan dua mode: **hanya soal yang belum dipakai ujian** (aman, default) atau **semua soal** (soal dicabut dari ujian dan jawaban peserta pada soal itu ikut terhapus). Ditolak bila ada ujian yang sedang berlangsung memakai soal tersebut. Guru hanya menghapus soal miliknya; admin semua soal di mapel itu. Perbaikan terkait: hapus soal tunggal yang sudah pernah dijawab kini juga membersihkan jawaban terlebih dahulu (sebelumnya bisa ditolak database).

## v8n — Hapus pengguna tidak lagi error 500 + hapus siswa massal
- **Penyebab error 500**: menghapus siswa yang sudah punya sesi ujian atau log login melanggar foreign key (`fk_sessions_student`, `fk_loginlogs_user`), dan guru yang punya soal/wacana/kelas e-learning juga tidak dicek. Kini hapus siswa membersihkan dulu sesi ujian (jawaban, foto & rekaman kamera ikut), log login, lalu akun; guru/proktor/admin yang masih memiliki data dinonaktifkan, dan kegagalan lain ditangani dengan pesan (bukan 500).
- **Hapus Siswa Massal** (Admin → Pengguna → tombol merah): pilih *semua siswa* atau *satu kelas*, ketik HAPUS. Berjalan dalam transaksi per 300 siswa; ditolak bila ada siswa yang sedang ujian kecuali dicentang "tetap hapus". Akun guru/admin tidak tersentuh.

## v8o — Hasil ujian disembunyikan = Benar/Salah/Kosong juga disembunyikan
Bila opsi *Tampilkan nilai ke siswa* pada ujian tidak dicentang (atau nilai menunggu koreksi uraian), halaman hasil siswa tidak lagi menampilkan jumlah Benar, Salah, dan Kosong; hanya "Pelanggaran" dan pesan bahwa nilai belum ditampilkan.

## v8p — Koreksi uraian dengan jawaban panjang
- **Batas jawaban**: simpan jawaban uraian kini hingga ±300 KB (sebelumnya 20 KB, sehingga esai panjang ditolak "Jawaban terlalu panjang"; soal non-uraian tetap 20 KB). Kolom database sudah LONGTEXT.
- **Layar siswa**: kotak jawaban uraian lebih tinggi, bisa ditarik membesar, dengan penghitung kata/karakter.
- **Koreksi guru**: tiap jawaban menampilkan jumlah kata/karakter, jawaban panjang diringkas dalam kotak yang bisa digulir dengan tombol *Tampilkan penuh / Ringkas*, teks panjang tanpa spasi tetap terbungkus rapi, tombol *Buka semua jawaban*, dan kolom *Sorot kata kunci* (pisahkan koma) untuk menandai kata kunci pedoman jawaban pada semua jawaban sekaligus.

## v8q — Koreksi essay lebih lengkap
Halaman **Koreksi** (`/guru/exams/{id}/koreksi`) kini memiliki:
- **Rubrik penilaian** per soal uraian (satu baris: `Nama kriteria | skor maks`). Guru mengisi skor tiap kriteria, total dijumlahkan otomatis (dibatasi bobot soal) dan disimpan sebagai nilai; skor per kriteria tersimpan dan bisa diedit lagi.
- **Kata kunci jawaban** + tombol *Saran (kata kunci)* yang mengisi nilai sebanding dengan jumlah kata kunci yang ditemukan dalam jawaban; kata kunci juga disorot pada semua jawaban.
- **Umpan balik/catatan guru** per jawaban yang tampil di halaman hasil siswa (bila nilai ditampilkan).
- **Kemajuan koreksi** (bar persentase), lencana "belum/dinilai" per jawaban, saring **per kelas**, "hanya yang belum dikoreksi", tombol soal **sebelumnya/berikutnya**.
- **Unduh rekap CSV** (semua uraian atau satu soal): kelas, nama, NIS, jawaban, nilai, bobot, umpan balik.
- Opsi *batalkan nilai* untuk mengembalikan jawaban uraian ke status belum dikoreksi.
- Penyimpanan hanya memproses jawaban yang berubah, sehingga cepat untuk kelas besar.
Kolom baru (`student_answers.feedback`, `rubric_scores`, `questions.rubric`, `essay_keywords`) dibuat otomatis oleh Migrator.

## v8r — Pengaturan jawaban soal uraian (essay)
- Form soal (tipe Uraian) kini punya blok "Pengaturan Jawaban Uraian": pedoman/kunci jawaban (khusus guru), kata kunci, rubrik (Kriteria | skor maks), batas minimal/maksimal kata.
- Disimpan di kolom baru `answer_guide`, `essay_min_words`, `essay_max_words` (+ `essay_keywords`, `rubric`), auto-migrasi.
- Halaman koreksi menampilkan kunci/pedoman; siswa melihat batas kata dan penghitung peringatan.

## v8s — Jawaban mendukung rumus, Arab, Jepang (sama seperti soal)
- Opsi jawaban (PG, PGK, benar/salah, menjodohkan, kategori) kini dirender lewat `option_html()` (disanitasi): rumus `$..$`, `<span lang="ar" dir="rtl">`, `<ruby>` furigana, dll. tampil di ujian siswa, preview, koreksi, dan detail sesi.
- Jawaban uraian siswa: arah tulis otomatis (Arab RTL), font Arab/Jepang, tombol simbol & rumus ($\frac{}{}$, akar, pangkat, ∑, ∫, H₂O...) dan tombol Pratinjau.
- Tampilan jawaban siswa di halaman koreksi, kunci/pedoman, dan pembahasan merender rumus & bahasa.
- Pratinjau di editor soal ikut menampilkan Pedoman jawaban uraian.

## v8t — Halaman Mata Pelajaran
- Daftar mapel + tombol aksi (Preview, Ubah, Nonaktifkan, Hapus Soal, Hapus) di atas, rata kanan; di HP tampil sebagai kartu agar mudah dijangkau.
- Form "Tambah Mapel" dipindah ke bawah daftar (satu baris lebar di desktop).

## v8u — Opsi jawaban bisa ditulis rumus, Arab, Jepang
- Kolom opsi di form soal kini kotak teks (otomatis membesar, arah tulis otomatis, font Arab/Jepang) — tempel dari Word/Equation dan tombol rumus bekerja di tiap opsi.
- Pratinjau langsung di bawah setiap opsi (rumus $..$, Arab, Jepang, ruby) dan tombol Pratinjau memakai sanitasi yang sama dengan tampilan siswa.

## v8v — Toolbar tiap opsi jawaban + rumus otomatis
- Di bawah setiap opsi: tombol ƒx Rumus, ∑ Equation (membuka Editor Persamaan untuk opsi itu), ع Arab, 日本語, ふ Furigana; tempel dari Word (persamaan) tetap bekerja.
- LaTeX tanpa tanda $ (mis. `2^{3}`, `\frac{1}{2}`) otomatis dibungkus `$...$` saat disimpan dan saat ditampilkan (opsi lama ikut terbaca benar). Teks campuran kata+rumus tetap harus memakai `$...$`.

## v8w — Editor rumus dipindah ke bawah opsi jawaban

## v8x — Editor Persamaan di setiap opsi + di soal
- Editor Alat Rumus tetap di bawah kolom soal; tiap opsi (A–H) kini punya Editor Persamaan sendiri (tombol "∑ Equation" → panel tab Struktur/Yunani/dll., pratinjau langsung, Sisipkan sebaris/blok) yang menyisipkan ke opsi itu. File baru: static/js/eq-inline.js.

## v8y — Pencarian cepat di Reset Peserta + Tema warna
- Reset Peserta: kolom "Cari cepat" memfilter daftar langsung saat mengetik (nama, NIS, kelas, status; beberapa kata sekaligus). "Pilih semua" hanya memilih baris yang tampil.
- Tema warna: tombol palet melayang di kanan bawah semua halaman — 9 warna siap pakai, warna kustom, mode gelap, dan "Kembalikan default". Mengubah sidebar, tombol, tautan, dan fokus form. Disimpan di browser perangkat (static/js/theme.js).

## v8z — Nginx & Redis
- Folder `deploy/`: konfigurasi Nginx (satu server & load balancer), PHP-FPM/OPcache, Redis, pemasang `install-ubuntu.sh`, Docker (`docker-compose.yml`). Panduan: `deploy/README_DEPLOY.md`.
- Redis di aplikasi (`config.php` → `redis`): sesi login di Redis dan cache pantauan live 3 detik (`core/Cache.php`); otomatis kembali ke sesi berkas bila Redis tidak tersedia. Status di Dashboard Admin.

## v8za — Load balancer untuk banyak server
- Aplikasi kini bisa dijalankan di **2 sampai banyak server** di belakang Nginx/HAProxy. Panduan: `deploy/cluster/README_CLUSTER.md`.
- Baru: `core/Cluster.php`, `healthz.php` (cek kesehatan untuk LB), header `X-Served-By`, kartu **Server Aplikasi** di Dashboard Admin (status, beban, permintaan/menit, peringatan storage/kode/config/jam), opsi config `trusted_proxies` dan `cluster`.
- Migrasi skema memakai kunci database (aman bila banyak server di-update bersamaan); kolom baru `server_samples.node` (otomatis).
- Skrip: `deploy/cluster/cbt-lb` (tambah/hapus/drain/bobot server Nginx), `install-data-node.sh`, `install-app-node.sh`, `haproxy.cfg`, `keepalived.conf.sample`, `deploy/docker/make-cluster.sh`.
- Tanpa perubahan konfigurasi, instalasi satu server berjalan seperti sebelumnya.

