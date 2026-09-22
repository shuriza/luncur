# Luncur

**Dari file jadi website.** Platform untuk menerbitkan website statis: unggah
HTML atau ZIP, dapatkan URL publik, kelola revisi, dan publikasikan saat siap.

Ditujukan untuk kasus di mana website memang hanya butuh HTML/CSS/JS — tanpa
perlu menyiapkan VPS, Nginx, basis data, dan sertifikat sendiri.

- **Stack:** Laravel 13 · PHP 8.3 · React 19 · Inertia 3 · TypeScript · Vite
- **Basis data:** SQLite secara default (driver apa pun yang didukung Laravel)
- **Antrean:** driver basis data (opsional untuk unggahan)
- **Lisensi:** MIT

---

## Daftar isi

- [Konsep inti](#konsep-inti)
- [Menjalankan secara lokal](#menjalankan-secara-lokal)
- [Alur kerja](#alur-kerja)
- [Kontrak URL publik](#kontrak-url-publik)
- [API untuk pipeline CI](#api-untuk-pipeline-ci)
- [Batas dan keamanan](#batas-dan-keamanan)
- [Perintah artisan](#perintah-artisan)
- [Konfigurasi](#konfigurasi)
- [Tata letak penyimpanan](#tata-letak-penyimpanan)
- [Pengujian dan pemeriksaan](#pengujian-dan-pemeriksaan)
- [Kesiapan produksi](#kesiapan-produksi)
- [Struktur proyek](#struktur-proyek)

---

## Konsep inti

Empat aturan yang menjelaskan sebagian besar perilaku aplikasi.

**Ruang kerja ≠ rilis publik.** Setiap proyek punya satu _ruang kerja_
(`working_deployment_id`) dan nol atau satu _rilis publik_
(`published_release_id`). Mengedit file hanya mengubah ruang kerja. Yang dilihat
pengunjung tidak berubah sampai Anda menekan tombol publikasi.

**Revisi tidak pernah ditimpa.** Setiap perubahan — unggahan, suntingan editor,
ubah nama, penghapusan, pemulihan — membuat revisi baru yang immutable.
Riwayatnya utuh dan setiap revisi dapat dipratinjau, diunduh, dibandingkan, dan
dipulihkan.

**Rilis menyimpan konfigurasinya sendiri.** Routing (`static` atau `spa`) dan
dokumen 404 kustom disimpan bersama rilis. Mengubah pengaturan tidak mengubah
website yang sedang tayang sampai Anda mempublikasikan ulang.

Mempublikasikan ulang tanpa menyebut routing akan **mewarisi** pengaturan rilis
yang sedang aktif, bukan mengembalikannya ke `static`. Sebuah `not_found` hanya
disalin bila file itu memang ada pada revisi yang dipublikasikan.

**Versi monotonik menolak tab basi.** Setiap mutasi mengirim `base_version`.
Bila proyek sudah bergerak sejak halaman itu dimuat, permintaan ditolak dengan
kesalahan `base_version` alih-alih menimpa pekerjaan yang lebih baru.

Dua aturan tambahan:

**Slug publik dipisahkan dari identitas proyek.** Identitas internal adalah ULID;
alamat publik disimpan di tabel `project_slugs`. Setiap alamat yang pernah
dipakai tetap dicadangkan untuk akun Anda sehingga tidak bisa direbut orang lain,
tetapi alamat lama tidak lagi melayani konten.

**Aset terikat pada revisi.** URL root-relatif di HTML/CSS ditulis ulang ke
`/v/{project}/{deployment}/`. Rilis lama tetap menunjuk aset versinya sendiri,
jadi mempublikasikan revisi baru tidak merusak halaman yang masih dibuka
pengunjung.

---

## Menjalankan secara lokal

**Prasyarat:** PHP 8.3+ dengan ekstensi `mbstring`, `pdo_sqlite`, `sqlite3`,
`zip`, `fileinfo`; Composer 2; Node (CI memakai Node 22).

```bash
composer setup     # dependensi, .env, APP_KEY, migrasi, aset
composer dev       # server + queue + Vite dalam satu perintah
```

Buka <http://127.0.0.1:8000>, daftar akun, lalu unggah HTML atau ZIP berisi
`index.html`.

`composer setup` tidak merotasi `APP_KEY` yang sudah ada — hanya membuat kunci
bila belum ada, agar data terenkripsi lama tidak rusak.

Menjalankan secara manual:

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install && npm run build
php artisan serve
```

---

## Alur kerja

1. **Buat proyek.** Unggah satu file `.html`/`.htm`, atau `.zip` berisi
   `index.html`. Bisa juga mulai dari salah satu dari empat template bawaan.
   Hasilnya draft — belum ada yang publik.
2. **Periksa.** Tab _Preview_ menampilkan situs dalam iframe ber-sandbox dengan
   pilihan ukuran desktop/tablet/ponsel. Panel _Kesiapan website_ melaporkan
   entry point, aset, dan rujukan lokal yang tidak ditemukan.
3. **Sunting bila perlu.** Tab _File & editor_ menyediakan penjelajah file,
   editor kode dengan pencarian, unggahan aset, serta tambah/ubah nama/hapus
   file. Perubahan disimpan sebagai satu revisi atomik.
4. **Publikasikan.** Publikasi bersifat eksplisit dan dapat disertai catatan
   rilis. Nonaktifkan dari publik kapan saja tanpa menghapus apa pun.
5. **Bagikan atau sambungkan domain.** Buat tautan pratinjau yang terikat pada
   satu revisi, atau tambahkan domain sendiri.

Revisi lama dapat dibandingkan dengan rilis aktif dan dipulihkan seluruhnya
atau hanya file yang Anda centang.

---

## Kontrak URL publik

| URL                                 | Fungsi                                                                                   |
| ----------------------------------- | ---------------------------------------------------------------------------------------- |
| `/s/{project}/{path?}`              | Situs publik. Hanya melayani rilis yang dipublikasikan.                                  |
| `/v/{project}/{deployment}/{path?}` | Aset terikat revisi. Hanya untuk revisi yang dirujuk rilis publik atau milik pemiliknya. |
| `/sh/{token}/{path?}`               | Tautan berbagi. Terikat pada satu revisi, hanya-baca, dapat dicabut dan kedaluwarsa.     |
| `/p/{token}/{path?}`                | Pratinjau milik pemilik, memakai capability token berumur pendek.                        |
| `/api/projects/{project}`           | Kontrak JSON untuk pipeline CI.                                                          |

Saat `LUNCUR_CONTENT_URL` diisi, `public_url` dan awalan aset memakai origin
tersebut, dan CSP mengizinkan aplikasi membingkai konten dari origin terpisah.

---

## API untuk pipeline CI

Otentikasi memakai bearer token dengan scope `read`, `deploy`, dan `publish`.
Token dibuat di **Pengaturan → Token API**, ditampilkan **sekali saja**, dan
hanya hash-nya yang disimpan. Token dapat dibatasi ke satu proyek dan/atau
memiliki masa berlaku.

```bash
# Status proyek                                    butuh scope: read
curl -H "Authorization: Bearer $LUNCUR_TOKEN" \
     "$BASE/api/projects/$PROJECT_ID"

# Unggah revisi                                    butuh scope: deploy
curl -X POST "$BASE/api/projects/$PROJECT_ID/deployments" \
     -H "Authorization: Bearer $LUNCUR_TOKEN" \
     -F "upload=@site.zip" \
     -F "idempotency_key=$GITHUB_RUN_ID"

# Publikasikan revisi                              butuh scope: publish
curl -X POST "$BASE/api/projects/$PROJECT_ID/publish" \
     -H "Authorization: Bearer $LUNCUR_TOKEN" \
     -H "Content-Type: application/json" \
     -d '{"deployment_id":"<ulid>"}'
```

`idempotency_key` membuat permintaan ulang menjadi pemutaran ulang, bukan
revisi kedua — penting untuk workflow yang di-retry. Luncur **tidak**
menjalankan skrip build apa pun: pipeline membangun situs di runner-nya sendiri
lalu mengirim hasilnya. Contoh workflow lengkap ada di
[`.github/workflows/deploy-example.yml`](.github/workflows/deploy-example.yml).

Kuncinya bersifat per proyek, jadi satu pipeline yang men-deploy beberapa situs
boleh memakai `$GITHUB_RUN_ID` yang sama di semuanya. Untuk unggahan, sidik jari
yang dibandingkan adalah isi arsip, bukan namanya: mengirim ulang kunci yang
sama dengan arsip yang **berbeda** ditolak sebagai benturan, bukan diputar ulang.

---

## Batas dan keamanan

**Batas unggahan**

| Batas                                 | Nilai               |
| ------------------------------------- | ------------------- |
| Ukuran file unggahan                  | 15 MB               |
| Ukuran setelah diekstrak              | 50 MB               |
| Jumlah file per revisi                | 2.000               |
| Ukuran satu file yang dapat disunting | 2 MB                |
| Total aset sekali unggah              | 15 MB               |
| Kuota penyimpanan per akun            | 1 GB (dapat diubah) |

Kuota ditegakkan pada **setiap** jalur yang menghasilkan revisi — unggahan,
editor, tambah/ubah nama/hapus file, unggah aset, dan pemulihan snapshot — di
dalam transaksi yang sama, dengan baris akun dikunci lebih dulu. Ruang yang
sudah dipesan sebuah unggahan tidak dihitung dua kali.

**Yang ditolak:** path traversal, symlink, alternate data stream NTFS, benturan
nama yang tidak peka huruf besar-kecil, nama perangkat Windows (`CON`, `LPT1`),
path absolut, dan rename tanpa perubahan.

**Isolasi konten.** Situs yang disajikan berjalan di dalam sandbox CSP **tanpa**
`allow-same-origin`. Konten yang diunggah tidak dapat membaca cookie, sesi, atau
`localStorage` aplikasi — diverifikasi di browser nyata: `document.cookie` dan
`localStorage` sama-sama melempar `SecurityError`. Jika konfigurasi Anda
bergantung pada `allow-same-origin`, itu bukan konfigurasi yang didukung.

**Pembatasan laju**

| Aksi              | Batas             |
| ----------------- | ----------------- |
| Unggah revisi     | 10 / menit / akun |
| Membuat proyek    | 30 / jam / akun   |
| Verifikasi domain | 5 / menit / akun  |
| API               | 60 / menit / akun |

**Verifikasi domain dilakukan oleh server.** Server membaca catatan TXT dari DNS
sendiri. Nilai yang Anda ketik di formulir tidak membuktikan apa pun — Anda bisa
membacanya dari halaman yang sama. Bila server tidak dapat menjalankan pencarian
DNS, verifikasi ditolak dengan alasan yang jelas, bukan dianggap berhasil.

Selama statusnya masih `pending` atau `failed`, host itu **belum melayani apa
pun**. Sebelum diverifikasi, mengklaim sebuah hostname tidak sama dengan
memilikinya.

**Rahasia.** Hanya hash token API dan token berbagi yang disimpan; nilai
plaintext ditampilkan sekali. Penghapusan proyek bersifat dua tahap: sampah
dulu, lalu pembersihan permanen manual atau terjadwal.

---

## Perintah artisan

```bash
php artisan luncur:doctor            # laporkan kesiapan produksi apa adanya
php artisan luncur:reap-deployments  # gagalkan revisi yang berhenti di tengah
php artisan luncur:purge-trash       # hapus permanen proyek kedaluwarsa
```

`luncur:doctor` memeriksa konfigurasi nyata mesin ini dan melaporkan kegagalan
untuk hal yang tidak dapat diverifikasi — misalnya mailer `log`, yang berarti
tautan verifikasi dan reset kata sandi tidak akan pernah sampai.

Jadwal bawaan (butuh `php artisan schedule:work` atau cron):

| Tugas                     | Frekuensi       |
| ------------------------- | --------------- |
| `luncur:reap-deployments` | setiap 10 menit |
| `luncur:purge-trash`      | harian 03.30    |

**Antrean unggahan bersifat opsional.** Secara default unggahan diproses di
dalam request. Mengaktifkan `LUNCUR_QUEUE_DEPLOYMENTS=true` tanpa worker yang
diawasi akan membuat setiap revisi tertahan di status `processing` — karena itu
defaultnya mati.

---

## Konfigurasi

`config/luncur.php`:

| Kunci                        | Default                              | Keterangan                                                         |
| ---------------------------- | ------------------------------------ | ------------------------------------------------------------------ |
| `preview_ttl`                | `900`                                | Umur capability token pratinjau (detik)                            |
| `account_storage_bytes`      | `1073741824`                         | Kuota per akun, dihitung dari semua revisi termasuk yang di sampah |
| `trash_days`                 | `7`                                  | Jendela retensi sebelum `luncur:purge-trash`                       |
| `default_configuration`      | `{routing: static, not_found: null}` | Konfigurasi serving awal                                           |
| `operator_emails`            | kosong                               | Allowlist akun operator                                            |
| `require_email_verification` | `true` di produksi                   | Dapat dimatikan bila email belum dapat dikirim                     |
| `content_origin`             | kosong                               | Origin terpisah untuk konten publik                                |
| `queue_deployments`          | `false`                              | Siapkan unggahan di worker                                         |

Variabel `.env` terkait:

```dotenv
LUNCUR_CONTENT_URL=
LUNCUR_ACCOUNT_STORAGE_BYTES=1073741824
LUNCUR_TRASH_DAYS=7
LUNCUR_OPERATOR_EMAILS=
LUNCUR_REQUIRE_EMAIL_VERIFICATION=
LUNCUR_QUEUE_DEPLOYMENTS=false
```

---

## Tata letak penyimpanan

```
storage/app/private/
├── sites/{project}/{deployment}/   # isi revisi, satu direktori per revisi
├── staging/{ulid}/                 # direktori kerja sementara
├── exports/                        # arsip ZIP yang sedang dibuat
├── backups/                        # arsip cadangan proyek yang sedang dibuat
└── deployments/incoming/           # unggahan yang menunggu worker
```

Database menyimpan metadata; filesystem menyimpan byte. Halaman **Penyimpanan**
melaporkan ketidakcocokan keduanya (direktori yatim, snapshot tidak lengkap) dan
pembersihan hanya menyentuh artefak yang terbukti tidak dirujuk dan lebih tua
dari satu jam. Snapshot yang dirujuk rilis, ruang kerja, atau tautan aktif tidak
pernah dihapus.

Cadangan proyek memakai format portabel berversi (versi `1`), memuat hash dan
ukuran setiap file untuk divalidasi saat impor, dan tidak memuat kredensial apa
pun. Impor menghasilkan draft baru milik pengimpor.

---

## Pengujian dan pemeriksaan

```bash
composer test        # config bersih + lint + PHPStan + phpunit
composer ci:check    # pemeriksaan frontend + tipe + test
```

Terpisah:

```bash
php artisan test                     # 153 test, 979 asersi
php vendor/bin/phpstan analyse       # 0 error
php vendor/bin/pint --test           # format PHP
npm run check                        # lint + format frontend
npm run types:check                  # tsc --noEmit
```

---

## Kesiapan produksi

`php artisan luncur:doctor` melaporkan status sebenarnya. Yang perlu
dikonfigurasi sebelum dipakai publik:

- **SMTP nyata.** Bawaan `MAIL_MAILER=log` hanya menulis ke berkas, sehingga
  verifikasi email dan reset kata sandi tidak akan sampai.
- **HTTPS + `SESSION_SECURE_COOKIE=true`**, dan `APP_DEBUG=false`.
- **Worker antrean + scheduler** bila `LUNCUR_QUEUE_DEPLOYMENTS` diaktifkan.
- **DNS dan TLS** untuk domain kustom. Luncur memverifikasi kepemilikan melalui
  catatan TXT, tetapi penerbitan sertifikat adalah pekerjaan reverse proxy
  (mis. Caddy atau certbot) — tidak ada sertifikat yang dipalsukan di sini.
- **`LUNCUR_CONTENT_URL`** bila konten publik harus berada di origin terpisah
  dari aplikasi.

---

## Struktur proyek

```
app/
├── Console/Commands/     # luncur:doctor, reap-deployments, purge-trash
├── Http/Controllers/     # web + Api/ (JSON, terpisah dari Inertia)
├── Jobs/                 # ProcessDeploymentJob
├── Models/               # Project, Release, Deployment, PreviewShare, …
└── Services/
    ├── ProjectReleaseService.php    # publikasi, pemulihan, penangguhan
    ├── SiteDeploymentService.php    # revisi, operasi file, manifest
    ├── SiteResponseService.php      # penyajian + rewrite aset + sandbox
    ├── ProjectAccessService.php     # berbagi, domain, token
    ├── StorageQuotaService.php      # kuota + reservasi
    ├── StorageMaintenanceService.php # rekonsiliasi database ↔ filesystem
    ├── DeploymentDiffService.php    # diff baris terbatas
    └── ProjectBackupService.php     # ekspor/impor portabel

resources/js/
├── components/           # file-explorer, editor-panel, revision-history, …
├── hooks/                # draft lokal (IndexedDB)
└── pages/                # dashboard, projects, activity, storage, operator, …
```

---

## Lisensi

MIT — sebagaimana dinyatakan pada `license` di `composer.json`.
