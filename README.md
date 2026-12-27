# Luncur

**Dari file jadi website.** Platform untuk menerbitkan website statis: unggah
HTML atau ZIP, dapatkan URL publik, kelola revisi, dan publikasikan saat siap.

Ditujukan untuk kasus di mana website memang hanya butuh HTML/CSS/JS — tanpa
perlu menyiapkan VPS, Nginx, basis data, dan sertifikat sendiri.

- **Stack:** Laravel 13 · PHP 8.3 · React 19 · Inertia 3 · TypeScript · Vite
- **Basis data:** SQLite secara default (driver apa pun yang didukung Laravel)
- **Antrean:** driver basis data (opsional untuk unggahan)
- **Lisensi:** [MIT](LICENSE)

![Dashboard Luncur](docs/screenshots/dashboard.png)

---

## Daftar isi

- [Galeri antarmuka](#galeri-antarmuka)
- [Konsep inti](#konsep-inti)
- [Menjalankan secara lokal](#menjalankan-secara-lokal)
- [Demonstrasi Luncur](#demonstrasi-luncur)
- [Alur kerja](#alur-kerja)
- [Kontrak URL publik](#kontrak-url-publik)
- [Kata sandi situs](#kata-sandi-situs)
- [Redirect URL](#redirect-url)
- [API untuk pipeline CI](#api-untuk-pipeline-ci)
- [Panel operator](#panel-operator)
- [Batas dan keamanan](#batas-dan-keamanan)
- [Perintah artisan](#perintah-artisan)
- [Konfigurasi](#konfigurasi)
- [Penyimpanan dan cadangan](#penyimpanan-dan-cadangan)
- [Pengujian dan pemeriksaan](#pengujian-dan-pemeriksaan)
- [Kesiapan produksi](#kesiapan-produksi)
- [Struktur proyek](#struktur-proyek)
- [Kolaborasi dan paket](#kolaborasi-dan-paket)

---

## Galeri antarmuka

Semua gambar diambil dari instalasi lokal aplikasi ini.

### Halaman publik

Halaman depan untuk pengunjung yang belum masuk.

![Halaman depan](docs/screenshots/welcome.png)

### Autentikasi

| Masuk                                | Daftar akun                              |
| ------------------------------------ | ---------------------------------------- |
| ![Masuk](docs/screenshots/login.png) | ![Daftar](docs/screenshots/register.png) |

| Lupa kata sandi                                          |
| -------------------------------------------------------- |
| ![Lupa kata sandi](docs/screenshots/forgot-password.png) |

### Dasbor proyek

Daftar proyek dengan pencarian, filter status, dan kartu ringkasan paket.

![Dasbor](docs/screenshots/dashboard.png)

### Ruang kerja proyek

| Pratinjau                                          | File & editor                                 |
| -------------------------------------------------- | --------------------------------------------- |
| ![Pratinjau](docs/screenshots/project-preview.png) | ![Editor](docs/screenshots/project-files.png) |

| Riwayat revisi                                   | Statistik                                            |
| ------------------------------------------------ | ---------------------------------------------------- |
| ![Riwayat](docs/screenshots/project-history.png) | ![Statistik](docs/screenshots/project-analytics.png) |

| Pengaturan rilis                                     | Anggota tim                                      |
| ---------------------------------------------------- | ------------------------------------------------ |
| ![Pengaturan](docs/screenshots/project-settings.png) | ![Anggota](docs/screenshots/project-members.png) |

### Bandingkan dan diff revisi

| Bandingkan dua revisi                       | Diff baris demi baris              |
| ------------------------------------------- | ---------------------------------- |
| ![Bandingkan](docs/screenshots/compare.png) | ![Diff](docs/screenshots/diff.png) |

### Website publik

Situs yang sudah dipublikasikan disajikan dari rilis, bukan dari ruang kerja.

![Situs publik](docs/screenshots/public-site.png)

### Penyimpanan, aktivitas, dan sampah

| Penyimpanan                                  | Aktivitas                                   |
| -------------------------------------------- | ------------------------------------------- |
| ![Penyimpanan](docs/screenshots/storage.png) | ![Aktivitas](docs/screenshots/activity.png) |

| Sampah                                |
| ------------------------------------- |
| ![Sampah](docs/screenshots/trash.png) |

### Pengaturan akun

| Paket akun                           | Token API                             |
| ------------------------------------ | ------------------------------------- |
| ![Paket](docs/screenshots/plans.png) | ![Token](docs/screenshots/tokens.png) |

| Sesi perangkat                         | Profil                                  |
| -------------------------------------- | --------------------------------------- |
| ![Sesi](docs/screenshots/sessions.png) | ![Profil](docs/screenshots/profile.png) |

### Panel operator

Hanya untuk akun pada `LUNCUR_OPERATOR_EMAILS`. Menampilkan status platform,
penetapan paket akun, dan audit aktivitas lintas akun.

![Panel operator](docs/screenshots/operator.png)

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

### Akun operator lokal

Isi `LUNCUR_OPERATOR_EMAILS` di `.env`, lalu bersihkan cache konfigurasi:

```dotenv
LUNCUR_OPERATOR_EMAILS=operator@example.com
```

```bash
php artisan config:clear
```

Akun dengan email tersebut dapat membuka `/operator`.

---

## Demonstrasi Luncur

Demo ini menyiapkan **tiga akun** dan **tiga proyek nyata** lewat alur aplikasi
yang sama dengan pengguna sungguhan: unggah ZIP, sunting, publikasi, dan minta
persetujuan rilis. Tidak ada revisi palsu, traffic buatan, atau status webhook
karangan.

### Menyiapkan demo

Jalankan pada **checkout terpisah** dengan database kosong, bukan pada database
kerja Anda. `DemoSeeder` menolak berjalan bila sudah ada akun atau proyek.

```bash
git clone https://github.com/shuriza/luncur.git luncur-demo
cd luncur-demo
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed --class=Database\Seeders\DemoSeeder
npm install && npm run build
composer dev
```

Seeder juga menolak di luar lingkungan `local`/`testing` dan bila basis datanya
bukan SQLite atau content disk-nya bukan `local`. Untuk mengulang demo, hapus
checkout lalu mulai lagi; tidak ada reset otomatis yang menghapus data.

### Akun demo

| Peran                  | Email                     | Kata sandi        |
| ---------------------- | ------------------------- | ----------------- |
| Pemilik (paket Studio) | `owner@demo.luncur.test`  | `LuncurDemo2026!` |
| Editor                 | `editor@demo.luncur.test` | `LuncurDemo2026!` |
| Viewer                 | `viewer@demo.luncur.test` | `LuncurDemo2026!` |

Akun-akun ini hanya ada di database demo. Jangan memakai kata sandi yang sama
pada instalasi yang dapat diakses publik.

### Tiga proyek untuk diceritakan

| Proyek            | Keadaan awal                                      | Yang dibuktikan                                  |
| ----------------- | ------------------------------------------------- | ------------------------------------------------ |
| `demo-ruang-reka` | Rilis v1 publik, ruang kerja berisi revisi v2     | Ruang kerja dan rilis publik terpisah            |
| `demo-tinjauan`   | Draft, wajib peninjauan, satu permintaan menunggu | Editor tidak dapat menerbitkan tanpa persetujuan |
| `demo-draft`      | Draft, belum pernah publik                        | URL publik 404 sampai dipublikasikan             |

Situs contohnya fiktif: **Ruang Reka**, lokakarya kreatif. Kedua revisinya
berbeda jelas — v1 menulis "Pendaftaran segera dibuka", v2 menulis "Pendaftaran
dibuka" dengan jadwal yang diperbarui. Sumbernya ada di `resources/demo/`.

### Skrip presentasi (±8 menit)

1. **Masuk sebagai pemilik.** Dasbor menampilkan tiga proyek: satu publik, dua
   draft.
2. **Buka situs publik** `demo-ruang-reka` di tab lain. Perhatikan teks
   "Pendaftaran segera dibuka" dan tanggal lama.
3. **Buka proyeknya → Preview.** Ruang kerja sudah berisi revisi baru. Tekan
   **Publikasikan revisi kerja**, lalu muat ulang tab publik: teks berubah
   menjadi "Pendaftaran dibuka" dengan tanggal baru. Rilis lama tetap utuh di
   **Riwayat** dan dapat dibandingkan atau dipulihkan.
4. **Buka `demo-draft`.** Tab publiknya 404 karena belum pernah dirilis.
   Publikasikan bila ingin menunjukkan bahwa draft tidak bocor sebelum rilis.
5. **Beralih ke editor** (`editor@demo.luncur.test`). Buka `demo-tinjauan`,
   tekan **Publikasikan sekarang**: muncul pesan bahwa revisi menunggu
   peninjauan, dan URL publik tetap 404.
6. **Kembali sebagai pemilik**, buka **Pengaturan → Permintaan rilis**, tekan
   **Setujui**. Editor (atau pemilik) kini dapat menerbitkan.
7. **Tunjukkan batas peran.** Masuk sebagai viewer: tombol publikasi dan
   pengaturan tidak tersedia. Editor tidak dapat menyetujui permintaannya
   sendiri.
8. **Opsional — webhook.** Isi URL callback ke penerima lokal, publikasikan
   revisi, lalu periksa **Riwayat pengiriman webhook**. Kegagalan dapat dikirim
   ulang, dan ID pengiriman tetap sama.

### Yang sengaja tidak disiapkan

- **Traffic/analytics.** Angka kunjungan hanya muncul dari kunjungan nyata ke
  URL publik; demo tidak mengarang data.
- **Domain kustom.** Verifikasi DNS membutuhkan infrastruktur nyata.
- **Pembayaran.** Tanpa penyedia checkout, halaman paket mencatat permintaan
  untuk operator, bukan transaksi.
- **Webhook sukses.** Penerima callback harus Anda jalankan sendiri agar
  tanda tangan HMAC benar-benar diverifikasi.

### Membersihkan demo

```bash
rm -rf luncur-demo        # checkout demo beserta database dan snapshot-nya
```

Karena demo memakai database dan direktori penyimpanan milik checkout itu
sendiri, menghapus foldernya tidak menyentuh instalasi kerja Anda.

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
6. **Pantau dan kolaborasi.** Owner melihat analytics publik 7/30/90 hari dan
   CSV agregat; paket Studio mendukung undangan tim dengan peran terpisah.

Revisi juga dapat **dijadwalkan** terbit di kemudian hari dari panel Publikasi.
Revisi dikunci saat dijadwalkan — bukan "apa pun yang terbaru saat itu" — dan
pengaturan penyajian ikut tersimpan, jadi perubahan setelahnya tidak ikut
terbit. Penjadwalan memakai hak `publish` yang sama, dan gerbang peninjauan
tetap berlaku: jadwal menunggu sampai disetujui. Bila proyek ditangguhkan saat
jadwal tiba, publikasi ditunda dan alasannya tampil di panel, bukan dibatalkan.
Jadwal dijalankan `luncur:publish-scheduled`, yang butuh scheduler aktif.
Selama jadwal masih `pending`, revisinya tetap termasuk snapshot yang dilindungi
dari retensi meskipun ruang kerja sudah menunjuk revisi yang lebih baru.

Revisi lama dapat dibandingkan dengan rilis aktif dan dipulihkan seluruhnya
atau hanya file yang Anda centang.

Revisi mana pun juga dapat diunduh sebagai **cadangan portabel** (`.zip` berisi
manifest dan konfigurasi penyajian), lalu diimpor kembali dari dasbor sebagai
draft baru. Lihat [Penyimpanan dan cadangan](#penyimpanan-dan-cadangan).

Di tab **Statistik** proyek, pemilik melihat total kunjungan halaman, tren harian,
dan halaman teratas selama 30 hari UTC terakhir. Rentangnya dapat diubah menjadi
7 atau 90 hari, dan CSV agregat dapat diunduh. Hitungan hanya mencakup respons
GET `200` untuk dokumen HTML di URL publik; aset, 404, redirect, preview,
tautan berbagi, dan URL revisi tidak dihitung. Luncur menyimpan agregat harian
per path tanpa alamat IP, cookie, referrer, query string, atau fingerprint.
Hitungannya adalah tampilan halaman, bukan pengunjung unik; satu pengunjung
dapat dihitung beberapa kali.

Paket akun membatasi proyek dan penyimpanan: `starter` 5 proyek/1 GB, `studio`
25 proyek/5 GB, dan `legacy` untuk akun yang sudah ada (10 GB). Kolaborasi
tersedia pada Studio. Operator menetapkan paket, dan pemilik akun dapat memulai
perubahan paket dari halaman **Paket akun**: tanpa penyedia pembayaran
dikonfigurasi, ini mencatat permintaan perubahan untuk ditinjau operator, bukan
melakukan transaksi. Lihat [Entitlement dan batas pembayaran](#entitlement-dan-batas-pembayaran).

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

Capability pratinjau (`/p/{token}`) dan tautan berbagi (`/sh/{token}`) dicabut
segera saat proyek ditangguhkan atau dipindahkan ke sampah: token yang masih
berlaku tidak lagi menyajikan apa pun.

---

## Kata sandi situs

Di **Pengaturan proyek**, pemilik atau admin dapat mengunci website yang sudah
terbit. Pengunjung melihat formulir kata sandi, bukan isi situs, sampai kata
sandi yang benar dikirim. Sesi itu berlaku 14 hari pada host yang sama, dan
gugur saat kata sandi diganti atau dilepas.

- Pratinjau di aplikasi dan tautan berbagi tidak meminta kata sandi situs.
  Keduanya sudah memakai kredensial sendiri.
- Proyek yang belum terbit, ditangguhkan, atau ada di sampah tetap
  mengembalikan HTTP 404 tanpa formulir kata sandi.
- Aset `/v/...` ikut terkunci. URL aset memuat token yang memberi akses ke
  satu revisi selama 6 jam. Jangan bagikan URL tersebut. Mengganti kata
  sandi langsung membatalkan token lama.
- Yang disimpan adalah hash bcrypt. Teks kata sandi tidak masuk activity log,
  props halaman, atau arsip file.

---

## Redirect URL

Di **Proyek → Pengaturan → Redirect URL**, tambahkan maksimal 50 aturan dengan
path asal, tujuan, dan status **301** (permanen) atau **302** (sementara).
**Simpan pengaturan rilis** langsung menerbitkan konfigurasi baru untuk deployment
yang sedang publik; file dan rilis sebelumnya tidak diubah. Proyek harus sudah
dipublikasikan sebelum pengaturan ini dapat disimpan.

- Path harus internal, misalnya `/lama` → `/baru`. Pencocokan persis dan peka
  huruf besar/kecil; garis miring terakhir diabaikan. Tidak ada wildcard.
- Redirect didahulukan sebelum file, fallback SPA, dan halaman 404. Query
  pengunjung diteruskan tanpa diurutkan ulang, termasuk parameter berulang.
- URL eksternal, `//host`, query/fragmen di aturan, encoding persen, segmen
  `.`/`..`, sumber ganda, dan loop ditolak. Tujuan tidak harus berupa file:
  path virtual SPA juga dapat digunakan.
- Tujuan tetap berada dalam namespace situs, revisi, atau tautan preview yang
  sedang diakses. Redirect memakai `no-store` agar penghapusan aturan maupun
  pencabutan akses tidak tertahan cache browser.
- Aturan diwariskan saat publikasi berikutnya dan setelah nonaktif/publikasi
  ulang; ikut dibawa oleh cadangan portabel. Kosongkan daftar untuk menghapusnya.

Saat publish melalui API, sertakan `configuration.redirects` bila ingin mengubah
aturan. Menghilangkan field ini mempertahankan aturan aktif; `[]` menghapusnya:

```json
{
    "configuration": {
        "redirects": [{ "from": "/lama", "to": "/baru", "status": 301 }]
    }
}
```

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

# Status satu revisi                               butuh scope: deploy
curl -H "Authorization: Bearer $LUNCUR_TOKEN" \
     "$BASE/api/projects/$PROJECT_ID/deployments/$DEPLOYMENT_ID"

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

### Mode antrean

Saat `LUNCUR_QUEUE_DEPLOYMENTS=true`, unggahan lewat API **tidak** diproses di
dalam request. Responsnya `202 Accepted` dengan status `processing`, dan pipeline
harus menunggu revisi selesai dengan memanggil endpoint status:

```json
{
    "deployment_id": "01H...",
    "file_count": 0,
    "total_size": 0,
    "status": "processing"
}
```

Endpoint status mengembalikan `status` (`processing`, `ready`, atau `failed`),
`failure_reason`, `heartbeat_at`, serta ukuran yang dipesan:

```json
{
    "deployment_id": "01H...",
    "status": "ready",
    "failure_reason": null,
    "file_count": 12,
    "total_size": 204800,
    "reserved_size": 0,
    "heartbeat_at": "2026-10-01T09:30:00+00:00"
}
```

Saat antrean nonaktif, unggahan diproses langsung dan responsnya `201 Created`
dengan status `ready`.

Kuncinya bersifat per proyek, jadi satu pipeline yang men-deploy beberapa situs
boleh memakai `$GITHUB_RUN_ID` yang sama di semuanya. Untuk unggahan, sidik jari
yang dibandingkan adalah isi arsip, bukan namanya: mengirim ulang kunci yang
sama dengan arsip yang **berbeda** ditolak sebagai benturan, bukan diputar ulang.

Permintaan yang **gagal** juga dicatat di ledger idempotensi. Kunci yang sudah
dipakai oleh percobaan gagal bersifat terminal: mengirim ulang kunci itu
ditolak dengan `422` dan pesan agar memakai kunci baru, bukan diputar ulang
sebagai sukses (yang akan melaporkan revisi yang tidak pernah ada) dan bukan
pula dijalankan ulang diam-diam.

### Webhook keluar (alternatif polling)

Selain polling, sebuah proyek dapat mendaftarkan **URL callback** di
**Pengaturan proyek → Webhook deployment**. Saat revisi selesai **disiapkan**
(`ready`) atau gagal (`failed`), Luncur mengirim `POST`; event ini bukan bukti
bahwa revisi sudah dipublikasikan ke URL publik.

```http
POST /hooks/luncur HTTP/1.1
Content-Type: application/json
X-Luncur-Event: deployment.ready
X-Luncur-Delivery: <delivery-id>
X-Luncur-Signature: sha256=<hmac>

{"event":"deployment.ready","delivery":{"id":"…","attempt":1},
 "project":{"id":"…","slug":"…","name":"…"},
 "deployment":{"id":"…","status":"ready","source":"upload","file_count":12,
 "total_size":204800,"failure_reason":null,"published_at":"…"},
 "occurred_at":"…"}
```

Signature adalah `HMAC-SHA256` atas **body mentah** dengan secret webhook
proyek. Verifikasi di sisi konsumen, dan **jangan** pakai nilai yang sudah
di-parse:

```bash
expected=$(printf '%s' "$RAW_BODY" | openssl dgst -sha256 -hmac "$LUNCUR_WEBHOOK_SECRET" | awk '{print $2}')
[ "sha256=$expected" = "$HTTP_X_LUNCUR_SIGNATURE" ] || exit 1
```

Jalankan worker dengan koneksi antrean persisten, misalnya `database`, agar
callback tidak menahan request deployment. Respons non-2xx dan kegagalan koneksi
dicoba paling banyak **3 kali**, dengan jeda 10 lalu 60 detik. Redirect tidak
diikuti. Kegagalan callback **tidak** mengubah status revisi, termasuk bila
instalasi memakai driver `sync`.

**Riwayat dan kirim ulang.** Pemilik/admin melihat 15 event terbaru di bawah
pengaturan webhook: ID pengiriman, revisi, status, jumlah percobaan, kode HTTP,
waktu percobaan terakhir, dan alasan kegagalan yang tidak memuat URL/credential
dari exception jaringan. Gunakan **Perbarui riwayat** untuk mengambil status
worker terbaru. Riwayat dimulai setelah fitur ini dipasang; event lama tidak
diisi ulang. Hingga 100 event selesai (`delivered`/`failed`) disimpan per proyek;
baris `pending` tidak dihapus oleh retensi. Penghapusan permanen proyek atau
revisi menghapus riwayat terkait.

**Kirim ulang** hanya berlaku untuk `failed`, bukan `pending` atau `delivered`.
Satu klik mengantrekan siklus maksimal 3 percobaan baru; hitungan percobaan
dimulai ulang. Klaim atomik mencegah dua klik atau halaman kedaluwarsa
mengantrekan dua siklus. Endpoint memakai hak `manageSettings`, scoped binding,
dan batas 10 request/menit. Viewer/editor tidak menerima riwayat atau kontrol
webhook.

`X-Luncur-Delivery` dan `delivery.id` tetap sama pada retry otomatis maupun manual
selama event masih disimpan. Konsumen harus memverifikasi HMAC lalu menyimpan ID
itu secara atomik dengan efek event untuk mengabaikan duplikat. Pengiriman bukan
jaminan exactly-once: worker bisa berhenti setelah konsumen menerima event tetapi
sebelum Luncur mencatat sukses. `occurred_at` adalah waktu event dicatat, bukan
waktu retry.

Job selalu memakai **URL dan secret proyek saat dijalankan**. Menonaktifkan
webhook menghentikan pengiriman yang masih mengantre; URL/secret baru berlaku
pada retry berikutnya. Gunakan **Buat ulang secret** untuk memperoleh secret
yang ditampilkan sekali. URL wajib `http`/`https`, tidak boleh menuju alamat
internal, loopback, atau link-local; diperiksa saat didaftarkan dan saat dikirim.

Untuk cutover Batch 27, hentikan enqueue sementara dan habiskan job webhook
versi lama sebelum mengganti kode: payload job sekarang membawa `deliveryId`,
bukan `deploymentId`. Jalankan `php artisan migrate --force`, lalu restart
worker dengan `php artisan queue:restart`. Tidak ada shim payload job lama.

---

## Panel operator

Panel operator (`/operator`) hanya dapat dibuka akun pada
`LUNCUR_OPERATOR_EMAILS`; akun lain mendapat `403`. Panel ini mengatur status
layanan platform dan **tidak** memberi akses otomatis ke isi website privat.

- **Kesiapan instance:** laporan yang sama dengan `/readyz` dan
  `luncur:doctor`. Komponen kritis yang benar-benar tidak tersedia
  mengeluarkan instance dari rotasi; komponen peringatan tidak.
- **Status platform:** jumlah proyek, revisi, proyek di sampah, proyek
  ditangguhkan, antrean job, job gagal, revisi sedang diproses, revisi gagal,
  umur revisi tertahan, ruang disk, dan masalah penyimpanan.
- **Penangguhan proyek:** menangguhkan atau membuka penangguhan tanpa menghapus
  file. Setiap tindakan tercatat sebagai aktivitas proyek.
- **Paket akun:** menetapkan tier akun lewat
  `PATCH /operator/accounts/{user}/plan`. Perubahan dicatat sebagai
  `account_plan_changed`; pengguna tidak dapat mengubah paketnya sendiri.
- **Audit platform:** daftar aktivitas terbaru lintas akun dan proyek, dengan
  filter action berlabel. Setiap action yang ditulis aplikasi punya label di
  `App\Support\ActivityActions`; sebuah action tanpa label tampil sebagai
  identifier dan ditangkap oleh test katalog.
- **Bersihkan penyimpanan platform:** pembersihan seluruh tenant untuk artefak
  yang terbukti tidak dirujuk dan lebih tua dari satu jam.

Penghapusan permanen bersifat dua tahap di semua jalur: proyek harus berada di
sampah sebelum dapat di-purge, termasuk dari panel operator.

---

## Batas dan keamanan

**Batas unggahan**

| Batas                                   | Nilai     |
| --------------------------------------- | --------- |
| Ukuran file unggahan                    | 15 MB     |
| Ukuran setelah diekstrak                | 50 MB     |
| Jumlah file per revisi                  | 2.000     |
| Ukuran satu file yang dapat disunting   | 2 MB      |
| Total aset sekali unggah                | 15 MB     |
| Kuota penyimpanan Starter/Studio/Legacy | 1/5/10 GB |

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

| Aksi                                                           | Batas             |
| -------------------------------------------------------------- | ----------------- |
| Unggah revisi                                                  | 10 / menit / akun |
| Membuat proyek (termasuk impor cadangan)                       | 30 / jam / akun   |
| Ubah isi file (tambah, sunting, ubah nama, hapus, batch, aset) | 10 / menit / akun |
| Verifikasi domain                                              | 5 / menit / akun  |
| API                                                            | 60 / menit / akun |

Setiap perubahan file menyalin direktori kerja dan menghitung hash ulang seluruh
isinya, sama seperti satu unggahan — karena itu batasnya sama.

**Verifikasi domain dilakukan oleh server.** Server membaca catatan TXT dari DNS
sendiri. Nilai yang Anda ketik di formulir tidak membuktikan apa pun — Anda bisa
membacanya dari halaman yang sama. Bila server tidak dapat menjalankan pencarian
DNS, verifikasi ditolak dengan alasan yang jelas, bukan dianggap berhasil.

Selama statusnya masih `pending`, host itu **belum melayani apa pun**. Sebelum
diverifikasi, mengklaim sebuah hostname tidak sama dengan memilikinya. Percobaan
verifikasi yang gagal menyimpan alasannya dan membiarkan statusnya `pending`.

**Rahasia.** Hanya hash token API dan token berbagi yang disimpan; nilai
plaintext ditampilkan sekali. Penghapusan proyek bersifat dua tahap: sampah
dulu, lalu pembersihan permanen manual atau terjadwal.

**Paket dan kolaborasi.** Tier `starter` menetapkan 5 proyek/1 GB; `studio`
menetapkan 25 proyek/5 GB dan mengaktifkan undangan. Akun yang telah ada
sebelum penegakan paket dimigrasikan ke `legacy` dengan batas 10 GB agar tidak
kehilangan akses. Undangan berlaku tujuh hari, hanya untuk email yang sama dan
terverifikasi. Peran: `viewer` baca; `editor` ubah dan terbitkan; `admin` juga
mengelola anggota dan setelan — tetapi hanya owner yang dapat mengundang admin
baru dan menghapus proyek. Pembayaran, invoice, webhook, dan penagihan otomatis
belum tersedia; operator mengubah tier.

---

## Perintah artisan

```bash
php artisan luncur:doctor            # laporkan kesiapan produksi apa adanya
php artisan luncur:reap-deployments  # gagalkan revisi yang berhenti di tengah
php artisan luncur:purge-trash       # hapus permanen proyek kedaluwarsa
php artisan luncur:prune-traffic     # buang agregat traffic di luar jendela analytics
php artisan luncur:requeue-webhooks  # pulihkan delivery webhook yang tertahan
```

`luncur:doctor` memeriksa konfigurasi nyata mesin ini dan melaporkan kegagalan
untuk hal yang tidak dapat diverifikasi — misalnya mailer `log`, yang berarti
tautan verifikasi dan reset kata sandi tidak akan pernah sampai. Yang juga
dilaporkan: status wajib-verifikasi email, migrasi yang tertunda, direktori
revisi yang hilang atau tidak lengkap, antrean yang aktif dengan pekerjaan yang
menunggu, **jendela `retry_after` antrean**, dan **kesiapan kritis**
(basis data + penyimpanan) yang sama dengan `GET /readyz`. Antrean yang aktif
tanpa pekerjaan menunggu dianggap sehat, bukan peringatan.

Saat `LUNCUR_QUEUE_DEPLOYMENTS=true`, `retry_after` harus **lebih besar** dari
timeout job deployment (`ProcessDeploymentJob::TIMEOUT_SECONDS`, 600 detik).
Bila tidak, job dapat diambil ulang sebelum attempt pertama selesai dan
diproses ganda — `luncur:doctor` menandainya sebagai `GAGAL`:

```dotenv
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=660
```

`luncur:purge-trash` menerima `--days=` untuk menimpa jendela retensi.
Override yang kosong, bukan angka, atau nol **ditolak dengan exit code non-nol**
— bukan diperlakukan sebagai "semua yang di sampah sudah kedaluwarsa", karena
penghapusan di sana permanen.

| Tugas                      | Frekuensi       |
| -------------------------- | --------------- |
| `luncur:publish-scheduled` | setiap menit    |
| `luncur:reap-deployments`  | setiap 10 menit |
| `luncur:purge-trash`       | harian 03.30    |
| `luncur:prune-traffic`     | harian 04.10    |
| `luncur:requeue-webhooks`  | setiap 5 menit  |

`luncur:prune-traffic` menerima `--days=` dengan aturan yang sama seperti
`luncur:purge-trash`: override kosong, bukan angka, atau nol ditolak dengan exit
code non-nol. Jendela bawaan 400 hari (`LUNCUR_TRAFFIC_RETENTION_DAYS`), jauh di
atas rentang analytics terjauh (90 hari), jadi sweep ini tidak pernah mengubah
laporan yang bisa diminta pengguna.

Analytics menyimpan paling banyak 1.000 path berbeda per proyek per hari. Path
berikutnya digabung ke `/__other__`, sehingga fallback SPA tidak dapat membuat
baris database tanpa batas hanya dengan URL acak.

**Antrean unggahan bersifat opsional.** Secara default unggahan diproses di
dalam request. Mengaktifkan `LUNCUR_QUEUE_DEPLOYMENTS=true` tanpa worker yang
diawasi akan membuat setiap revisi tertahan di status `processing` — karena itu
defaultnya mati.

---

## Konfigurasi

`config/luncur.php`:

| Kunci                        | Default                              | Keterangan                                                   |
| ---------------------------- | ------------------------------------ | ------------------------------------------------------------ |
| `preview_ttl`                | `900`                                | Umur capability token pratinjau (detik)                      |
| `account_storage_bytes`      | `10737418240`                        | Batas maksimum global penyimpanan; tier Starter lebih rendah |
| `trash_days`                 | `7`                                  | Jendela retensi sebelum `luncur:purge-trash`                 |
| `default_configuration`      | `{routing: static, not_found: null}` | Konfigurasi serving awal                                     |
| `operator_emails`            | kosong                               | Allowlist akun operator                                      |
| `require_email_verification` | `true` di produksi                   | Nilai kosong mengikuti lingkungan aplikasi                   |
| `content_disk`               | `local`                              | Disk konten durable (`sites/`, `deployments/incoming/`)      |
| `subscription_grace_days`    | `7`                                  | Jendela tenggang saat pembayaran langganan gagal             |
| `billing_webhook_secret`     | kosong                               | Secret HMAC untuk `POST /api/billing/webhook`                |
| `queue_deployments`          | `false`                              | Siapkan unggahan di worker                                   |

Variabel `.env` terkait:

```dotenv
LUNCUR_CONTENT_URL=
LUNCUR_CONTENT_DISK=local
LUNCUR_CUSTOM_DOMAIN_TARGET=
LUNCUR_TRUSTED_PROXIES=
LUNCUR_ACCOUNT_STORAGE_BYTES=10737418240
LUNCUR_TRASH_DAYS=7
LUNCUR_OPERATOR_EMAILS=
LUNCUR_REQUIRE_EMAIL_VERIFICATION=
LUNCUR_QUEUE_DEPLOYMENTS=false
```

**Bahasa.** Luncur hanya menyajikan satu bahasa, Indonesia
(`APP_LOCALE=id`). Seluruh pesan validasi, autentikasi, dan paginasi disediakan
di `lang/id`; tidak ada katalog `lang/en`, sehingga tidak ada string pengguna
yang diam-diam jatuh ke bahasa Inggris. `APP_FALLBACK_LOCALE` disamakan ke `id`.
Menambahkan bahasa lain berarti menambah katalog `lang/<kode>` dan mengekstrak
string UI — pekerjaan yang sengaja belum dilakukan.

---

## Penyimpanan dan cadangan

Byte durable dan workspace sengaja dipisahkan:

| Area                           | `LUNCUR_CONTENT_DISK=local`                 | Disk S3-compatible                    |
| ------------------------------ | ------------------------------------------- | ------------------------------------- |
| `sites/{project}/{deployment}` | `storage/app/private/sites/`                | prefiks objek `sites/`                |
| `deployments/incoming/`        | `storage/app/private/deployments/incoming/` | prefiks objek `deployments/incoming/` |
| `staging/{ulid}/`              | `storage/app/private/staging/`              | tetap lokal                           |
| `exports/`, `backups/`         | `storage/app/private/`                      | tetap lokal                           |

Database menyimpan metadata. `ContentStore` membaca dan menulis snapshot serta
unggahan antrean melalui Flysystem, termasuk stream untuk object storage. ZIP
extraction, mutasi, dan pembuatan arsip memakai workspace lokal yang seekable;
workspace itu bukan salinan durable dan tidak perlu direplikasi.

**Pembersihan bersifat berjenjang, bukan satu sapuan platform.**

| Aksi                                      | Cakupan                                                                                       |
| ----------------------------------------- | --------------------------------------------------------------------------------------------- |
| `POST /storage/inspect`                   | Laporan saja, tanpa mengubah apa pun.                                                         |
| `POST /storage/prune`                     | Hanya artefak milik akun pemanggil: direktori snapshot yang dapat ditelusuri lewat proyeknya. |
| `POST /operator/storage/prune` (operator) | Seluruh platform, termasuk artefak yang tidak dapat dipetakan ke satu akun.                   |

Halaman **Penyimpanan** menampilkan hitungan dari pemeriksaan atau pembersihan
terakhir — direktori revisi tanpa baris, direktori proyek tanpa baris, baris
tanpa direktori, snapshot tidak lengkap, staging lama, ekspor lama, cadangan
lama, dan unggahan tertinggal — beserta berapa artefak yang dibersihkan dan
berapa yang dipertahankan. Tiap kategori ditandai cakupannya (`akun ini` atau
`platform`): pembersihan milik akun tidak dapat melihat staging, ekspor,
cadangan, dan unggahan tertinggal, karena artefak itu bernama acak dan bukan
milik akun tertentu.

Snapshot tidak lengkap dan baris tanpa direktori adalah kehilangan data nyata
(berkasnya hilang dari disk), bukan ruang sisa, dan ditandai berbeda dari
kategori lain. Pembersihan hanya menyentuh artefak yang terbukti tidak dirujuk
dan lebih tua dari satu jam; snapshot yang dirujuk rilis, ruang kerja, tautan
aktif, atau jadwal publikasi `pending` tetap dilindungi. Retensi otomatis untuk sampah:
`luncur:purge-trash` membebaskan berkas proyek di sampah setelah jendela
retensi.

Cadangan proyek memakai format portabel berversi (versi `1`), memuat hash dan
ukuran setiap file untuk divalidasi saat impor, dan tidak memuat kredensial apa
pun. Impor menghasilkan draft baru milik pengimpor.

**Titik masuk cadangan:**

| Aksi               | Titik masuk                                                                                                                                                     |
| ------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Ekspor satu revisi | Tombol **Cadangan** di riwayat revisi halaman proyek, atau **Unduh cadangan** di halaman Bandingkan. `GET /projects/{project}/deployments/{deployment}/backup`. |
| Impor              | Tombol **Impor cadangan** di dasbor. `POST /backups/import`, multipart dengan field `backup`.                                                                   |

Impor membaca nama proyek dan konfigurasi penyajian dari manifest di dalam arsip,
jadi tidak ada kolom nama yang harus diisi. Arsip diperlakukan sebagai masukan
tidak tepercaya: versi format, path, ukuran, dan hash setiap file divalidasi
ulang sebelum draft dibuat. Rute impor memakai limiter yang sama dengan
pembuatan proyek.

---

## Pengujian dan pemeriksaan

```bash
composer test        # config bersih + lint + PHPStan + phpunit
composer ci:check    # pemeriksaan frontend + tipe + test
```

Terpisah:

```bash
php artisan test                     # 450 test, 2882 asersi
php vendor/bin/phpstan analyse       # 0 error
php vendor/bin/pint --test           # format PHP
npm run check                        # lint + format frontend
npm run types:check                  # tsc --noEmit
npm run build                        # aset produksi
npm run test:browser                 # tes browser (Playwright)
```

**Tes browser.** Klaim isolasi paling penting — konten yang disajikan tidak dapat
membaca cookie atau storage aplikasi, meski satu origin — hanya dapat dibuktikan
oleh peramban, karena perambanlah yang menegakkan sandbox CSP. Tes HTTP dapat
memastikan headernya ada; hanya tes browser yang memastikan headernya benar-benar
mengisolasi. Hal yang sama berlaku untuk ruang editor: draf disimpan di IndexedDB
dan preview berjalan di iframe tersandbox, dua hal yang tidak terjangkau sama
sekali oleh tes HTTP.

Playwright memakai server sendiri, database `database/browser.sqlite`, dan
penyimpanan `storage/framework/testing/browser`. Setiap pengujian ulang
menyiapkan ulang database dan berkas situs tes. Seeder membuat situs melalui
alur unggahan dan penerbitan yang dipakai pengguna. Domain kustom diuji dengan hostname yang
dipetakan ke server tes lewat resolver Chromium sendiri, dan setiap tes semacam
ini divalidasi dengan negative control agar tidak lolos karena alasan yang salah.

```bash
npm run test:browser:install         # unduh Chromium sekali
npm run test:browser
```

CI menjalankannya lewat `composer ci:browser` setelah pemeriksaan biasa, sehingga
suite ini tidak bergantung pada seseorang yang ingat menjalankannya.

**Gate struktural.** Suite ini memuat beberapa penjaga yang gagal saat sebuah
konvensi dilanggar, bukan saat sebuah fitur rusak. Instalasi ini tidak memasang
pcov maupun xdebug, jadi ambang coverage numerik tidak dapat ditegakkan di sini;
penjaga berikut bisa, dan masing-masing menjaga invarian yang benar-benar
pernah dilanggar:

| Penjaga                       | Menolak                                            |
| ----------------------------- | -------------------------------------------------- |
| `ModelFactoryCoverageTest`    | model baru tanpa factory                           |
| `FrontendRouteUsageTest`      | path rute aplikasi yang ditulis manual di frontend |
| `ActivityActionCatalogueTest` | action audit tanpa label di `ActivityActions`      |

---

## Kesiapan produksi

Jalankan `php artisan luncur:doctor --production` pada server tujuan sebelum
membuka akses publik. Perintah ini mengembalikan kode keluar 1 bila lingkungan
masih lokal atau ada pemeriksaan wajib yang gagal. Dalam mode produksi,
`luncur:doctor` juga menerapkan pemeriksaan keamanan ini tanpa opsi tambahan.
Pemeriksaan konfigurasi tidak menguji pengiriman email, DNS, atau sertifikat TLS
secara langsung. Uji tautan verifikasi dan akses situs dari luar server.

- Atur `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` dengan HTTPS,
  dan `SESSION_SECURE_COOKIE=true`. Mode produksi selalu menonaktifkan debug
  dan membatasi cookie sesi ke HTTPS.
- Pilih layanan pengiriman email, atur `MAIL_FROM_ADDRESS` ke alamat pengirim
  yang valid, dan aktifkan `LUNCUR_REQUIRE_EMAIL_VERIFICATION=true`. Nilai
  kosong mengikuti bawaan produksi. `MAIL_MAILER=log` hanya menulis ke berkas.
- Arahkan `LUNCUR_CONTENT_URL` ke host HTTPS tersendiri tanpa path, misalnya
  `https://konten.example.org` bila aplikasi di `https://app.example.com`.
  Konfigurasikan DNS, TLS, serta reverse proxy kedua host ke aplikasi.
- **Worker antrean + scheduler** bila `LUNCUR_QUEUE_DEPLOYMENTS` diaktifkan,
  dengan `retry_after` lebih besar dari timeout job.
- **DNS dan TLS** untuk domain kustom. Luncur memverifikasi kepemilikan melalui
  catatan TXT, tetapi penerbitan sertifikat adalah pekerjaan reverse proxy
  (mis. Caddy atau certbot) — tidak ada sertifikat yang dipalsukan di sini.
  Set `LUNCUR_CUSTOM_DOMAIN_TARGET` ke hostname CNAME ingress yang benar-benar
  dikonfigurasi di reverse proxy. Permintaan host khusus dipetakan ke proyek
  oleh middleware host setelah TXT lolos; DNS tetap harus diarahkan ke ingress
  itu dan sertifikat TLS harus diterbitkan di sana. TXT bukan bukti TLS.

---

## Runbook operasional

### Probe kesehatan

Dua endpoint tanpa autentikasi untuk load balancer atau pemantau uptime. Keduanya
hanya melaporkan label status — alasan lengkapnya ada di `luncur:doctor` dan
panel operator, karena pesan pengecualian dapat memuat detail internal.

| Endpoint       | Perilaku                                                                              |
| -------------- | ------------------------------------------------------------------------------------- |
| `GET /healthz` | Selalu `200`. Body memuat `status` (`ok`/`degraded`/`down`) dan status tiap komponen. |
| `GET /readyz`  | `200` bila semua komponen **kritis** sehat, `503` bila tidak.                         |

Komponen **kritis** (basis data, penyimpanan) menentukan boleh-tidaknya instance
menerima trafik. Komponen **advisory** (antrean, email) hanya memengaruhi
perilaku latar: instance tetap melayani, jadi antrean yang menumpuk atau mailer
`log` menurunkan status ke `degraded` tetapi tidak mengeluarkan instance dari
rotasi. Arahkan health check load balancer ke `/readyz`.

### Worker antrean dan scheduler

Worker dan scheduler harus diawasi proses supervisor. Contoh systemd:

```ini
# /etc/systemd/system/luncur-worker.service
[Unit]
Description=Luncur queue worker
After=network.target

[Service]
User=www-data
Restart=always
RestartSec=5
WorkingDirectory=/var/www/luncur
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --timeout=660

[Install]
WantedBy=multi-user.target
```

```ini
# /etc/systemd/system/luncur-scheduler.service
[Unit]
Description=Luncur scheduler
After=network.target

[Service]
User=www-data
Restart=always
RestartSec=5
WorkingDirectory=/var/www/luncur
ExecStart=/usr/bin/php artisan schedule:work

[Install]
WantedBy=multi-user.target
```

Container setara: jalankan `php artisan queue:work` sebagai proses utama satu
container dan `php artisan schedule:work` di container lain, dengan kebijakan
restart `always`.

**Restart worker tidak menggandakan revisi.** Job yang sudah selesai tidak
membuat revisi kedua bila pesannya dikirim ulang, jadi `systemctl restart` aman.

### Backup dan restore

Backup aplikasi memiliki dua bagian durable:

1. **Database** — metadata proyek, rilis, revisi, anggota, dan token.
2. **Disk konten** — `sites/` dan `deployments/incoming/`. Pada instalasi lokal,
   arsipkan `storage/app/private/sites` dan
   `storage/app/private/deployments/incoming`; pada object storage, cadangkan
   bucket/prefix yang sama melalui provider. `staging/`, `exports/`, dan
   `backups/` adalah workspace sementara dan bukan sumber backup.

```bash
# Contoh dump harian untuk instalasi lokal.
php artisan down
sqlite3 database/database.sqlite ".backup 'cadangan-$(date +%F).sqlite'"
tar -C storage/app -czf "private-$(date +%F).tar.gz" private/sites private/deployments/incoming
php artisan up
```

**Drill restore** (lakukan pada environment terisolasi, bukan produksi):

1. Pulihkan database. Pada disk lokal, pulihkan `storage/app/private/sites` dan
   `storage/app/private/deployments/incoming`; pada object storage, sambungkan
   bucket durable yang sama dan set `LUNCUR_CONTENT_DISK` ke disk tersebut.
2. `php artisan migrate --force` bila skema lebih baru.
3. `php artisan luncur:doctor` — harus melaporkan basis data dan penyimpanan
   sehat tanpa migrasi tertunda.
4. Buka satu proyek dan pastikan halaman publiknya melayani. Bila ingin menguji
   jalur cadangan portabel, ekspor satu revisi lewat tombol **Cadangan**, lalu
   impor di akun lain dan publikasikan hasilnya — sebuah cadangan yang dapat
   diimpor tetapi tidak dapat dilayani bukan cadangan.

### Alert yang perlu dipasang

| Sinyal                       | Sumber                                             | Ambang tindakan                                     |
| ---------------------------- | -------------------------------------------------- | --------------------------------------------------- |
| Basis data/penyimpanan turun | `/readyz` mengembalikan `503`                      | Halaman operator                                    |
| Antrean menumpuk             | `luncur:doctor` — "Antrean deployment" `PERHATIAN` | Periksa worker                                      |
| Revisi macet di `processing` | `luncur:doctor`; `luncur:reap-deployments`         | Pastikan scheduler berjalan                         |
| `retry_after` ≤ timeout job  | `luncur:doctor` — `GAGAL`                          | Naikkan `DB_QUEUE_RETRY_AFTER`                      |
| Ruang disk rendah            | `/healthz` — komponen `storage` `degraded`         | Tambah kapasitas atau jalankan `luncur:purge-trash` |
| Inkonsistensi penyimpanan    | `luncur:doctor` — "Konsistensi berkas" `GAGAL`     | Selidiki kehilangan berkas                          |
| Email gagal terkirim         | `luncur:doctor` — "Pengiriman email" `GAGAL`       | Betulkan konfigurasi SMTP                           |

Rotasi log: aplikasi menulis ke `LOG_CHANNEL` yang dikonfigurasi. Gunakan
rotasi tingkat sistem (mis. `logrotate` untuk `storage/logs/laravel.log`) atau
driver `daily`; jangan biarkan berkas log tumbuh tanpa batas.

### Rotasi kredensial

- **`APP_KEY`.** Dipakai untuk enkripsi sesi dan cookie. Menggantinya
  membatalkan semua sesi dan data terenkripsi yang ada; simpan di secret manager
  dan rotasi hanya dengan jendela pemeliharaan. Jangan pernah commit `.env`.
- **Token API.** Setiap token punya scope dan dapat dicabut dari halaman
  **Token API**. Untuk insiden, cabut token yang terdampak alih-alih mengubah
  `APP_KEY` (yang memaksa semua orang masuk ulang).
- **Email operator.** Allowlist `LUNCUR_OPERATOR_EMAILS` menentukan siapa yang
  dapat mengakses panel operator. Tinjau secara berkala.
- Semua nilai rahasia berada di environment atau secret manager; tidak ada di
  `README` ini maupun di repositori.

---

## Reverse proxy dan domain kustom

Luncur tidak menerminasi TLS dan tidak menerbitkan sertifikat. Semua trafik
masuk lewat reverse proxy (Caddy, Nginx, atau ingress lain) yang menerminasi
TLS dan meneruskan permintaan ke aplikasi.

### Percayai header proxy hanya bila ada proxy

Aplikasi mengabaikan `X-Forwarded-Host`, `X-Forwarded-Proto`, dan `X-Forwarded-For`
sampai operator menyebut alamat proxy-nya. Default kosong berarti "tidak
mempercayai apa pun": klien yang mengirim header itu sendiri tidak bisa
memindahkan canonical URL atau mengklaim domain yang tidak dimilikinya.

```dotenv
# Satu alamat, beberapa alamat, atau `*` bila proxy adalah satu-satunya jalan masuk.
LUNCUR_TRUSTED_PROXIES=10.0.0.10
```

Middleware host kustom membaca `Host` setelah header dipercaya, jadi percayai
proxy sebelum mengharapkan domain kustom bekerja di belakangnya.

### Contoh Caddy

```
luncur.example.com {
    reverse_proxy 127.0.0.1:8000
}

*.sites.example.com {
    reverse_proxy 127.0.0.1:8000
}
```

### Contoh Nginx

```
server {
    listen 443 ssl;
    server_name luncur.example.com ~^(?<sub>.+)\.sites\.example\.com$;

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    }
}
```

### Alur domain kustom

1. Pengguna menambahkan host di panel; statusnya `pending`.
2. Pengguna mempublikasikan TXT `_luncur-verification.<host>` dan menekan
   "Periksa catatan TXT". Bila cocok, status menjadi `verified`.
3. Pengguna mengarahkan CNAME host ke `LUNCUR_CUSTOM_DOMAIN_TARGET` — ingress
   yang benar-benar dirutekan ke aplikasi ini.
4. Reverse proxy menerbitkan sertifikat TLS untuk host itu dan meneruskan
   permintaannya; middleware host memetakannya ke proyek.

TXT hanya membuktikan kepemilikan, bukan bahwa TLS aktif. Host yang `pending`
tidak pernah menyajikan konten, dan host `verified` berhenti menyajikan begitu
proyeknya ditangguhkan atau dipindahkan ke sampah.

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
    ├── AccountPlanService.php       # paket akun + penetapan tier
    ├── StorageQuotaService.php      # kuota + reservasi
    ├── StorageMaintenanceService.php # rekonsiliasi database ↔ filesystem
    ├── DeploymentDiffService.php    # diff baris terbatas
    └── ProjectBackupService.php     # ekspor/impor portabel

resources/js/
├── components/           # file-explorer, editor-panel, revision-history, …
├── hooks/                # draft lokal (IndexedDB)
└── pages/                # dashboard, projects, activity, storage, operator, …

docs/screenshots/         # gambar antarmuka yang dipakai README ini
```

---

## Kolaborasi dan paket

Analytics mendukung rentang 7, 30, atau 90 hari UTC dan CSV agregat melalui
`GET /projects/{project}/analytics.csv?days=30`, hanya bagi owner. Hitungan
mencakup tampilan halaman publik, bukan pengunjung unik; tak ada IP, cookie,
referrer, query, maupun fingerprint.

`starter`: 5 proyek/1 GB; `studio`: 25 proyek/5 GB dan kolaborasi; akun lama
menggunakan `legacy` (10 GB) supaya migrasi tidak mengurangi kapasitas. Batas
server-side juga menghitung proyek di sampah. Kapabilitas kolaborasi dibaca dari
definisi paket (`collaboration`), bukan dari nama paket yang di-hard-code.

Pemilik proyek dapat mengundang email terverifikasi melalui tab **Anggota**.
Undangan berlaku tujuh hari dan dapat dicabut; penerima harus masuk dengan
alamat email persis yang diundang. Peran `viewer` hanya membaca, `editor`
mengubah dan menerbitkan, dan `admin` juga mengelola anggota serta setelan.
Pemilik saja yang dapat menghapus proyek atau mengubah slug/nama, dan hanya
owner yang dapat mengundang admin baru. Operator tidak memperoleh akses ke isi
proyek privat.

**Peninjauan rilis (opsional).** Di **Pengaturan → Wajib peninjauan sebelum
rilis**, pemilik atau admin dapat mewajibkan persetujuan sebelum publikasi.
Bila aktif, `editor` hanya dapat mengajukan permintaan; pemilik atau `admin`
harus menyetujuinya. Persetujuan terikat pada **satu revisi dan pengaturan
penyajiannya**, jadi revisi baru atau perubahan routing/404 memerlukan
persetujuan baru. Penolakan wajib beralasan. Fitur ini **nonaktif secara
bawaan**, sehingga proyek yang sudah ada tidak berubah perilakunya.

API CI juga tunduk pada peninjauan ini: token dengan scope `publish` tidak
dapat melewatinya.

### Entitlement dan batas pembayaran

Paket yang berlaku (entitlement efektif) dihitung di satu tempat —
`EntitlementResolver` — dengan urutan prioritas:

1. **Override operator** (menang), untuk insiden atau dukungan.
2. **Langganan aktif** dari penyedia pembayaran, bila ada.
3. **Penetapan langsung** `users.plan` oleh operator.

Semua pemeriksaan kuota dan fitur (batas proyek, batas penyimpanan, kolaborasi)
membaca entitlement efektif yang sama, sehingga tidak ada jalur yang memakai
aturan berbeda.

Status pembayaran disimpan terpisah dari paket: tabel `subscriptions` menyimpan
`provider`, `customer_id`, `subscription_id`, `plan`, `status`,
`current_period_end`, dan `grace_ends_at`. Aplikasi ini tidak memanggil penyedia
mana pun dan tidak menafsirkan identitas penyedia; integrasi mengisi tabel ini.
Kebijakan yang ditegakkan:

- **`active`** memberi entitlement sampai `current_period_end`.
- **`past_due`** tetap memberi entitlement selama jendela tenggang
  (`LUNCUR_SUBSCRIPTION_GRACE_DAYS`, default 7 hari), lalu lapses — pembayaran
  yang lambat tidak langsung mengunci pelanggan yang membayar.
- **`canceled`** berhenti memberi entitlement, kecuali masih ada
  `current_period_end` di masa depan: periode berbayar yang tersisa tetap
  dihormati, sesuai `cancel_at_period_end` yang dikirim penyedia.

**Webhook billing.** `POST /api/billing/webhook` menerima event netral
(provider, event_id, user_id, plan, status, periode) dan memverifikasi header
`X-Luncur-Signature: sha256=<hmac>` atas body mentah memakai
`LUNCUR_BILLING_WEBHOOK_SECRET`. Bila secret kosong, endpoint menolak setiap
permintaan (fitur mati) alih-alih menerima event tanpa tanda tangan. Payload
penyedia diterjemahkan oleh integrasi; aplikasi tidak menafsirkan format
penyedia mana pun.

**Webhook idempoten.** `SubscriptionService::applyEvent()` mencatat id event
penyedia di tabel `subscription_events` dengan indeks unik; event yang dikirim
ulang dikenali dan tidak diterapkan dua kali, termasuk bila dua kiriman datang
bersamaan.

**Override operator.** `PATCH /operator/accounts/{user}/entitlement-override`
dengan `plan` dan `reason` wajib, serta `DELETE` pada path yang sama untuk
membatalkannya. Override tidak mengubah `users.plan` maupun langganan, sehingga
membatalkannya mengembalikan keadaan persis sebelumnya. Ketiganya dicatat
sebagai aktivitas: `entitlement_override_set` dan `entitlement_override_cleared`.

Penetapan paket langsung tetap tersedia melalui
`PATCH /operator/accounts/{user}/plan` dan dicatat sebagai `account_plan_changed`.

**Permintaan perubahan paket.** Pemilik akun dapat memulai perubahan paket
melalui `POST /settings/plans/checkout`. Aplikasi tidak memanggil penyedia
pembayaran mana pun: ia meminta penyedia yang dikonfigurasi untuk memulai
checkout. Kontraknya adalah `App\Contracts\CheckoutProvider` dengan tiga metode —
`name()`, `isConfigured()`, `takesPayment()`, dan `startCheckout()` — dan
dipilih lewat `LUNCUR_CHECKOUT_PROVIDER`.

Bawaannya `ManualCheckoutProvider`: instalasi tanpa penyedia pembayaran tetap
punya alur yang nyata — memilih paket mencatat event `plan_change_requested`
untuk ditinjau operator, tanpa transaksi apa pun dan tanpa mengubah entitlement.
Operator kemudian menetapkan paket dengan aksi operator yang sudah ada. Bila
penyedia tidak dikonfigurasi, halaman Paket akun tidak menampilkan tombol beli
sama sekali, bukan tombol yang akan gagal.

Menambahkan penyedia sungguhan berarti menulis satu kelas yang
mengimplementasikan kontrak itu dan mendaftarkannya di config; `SubscriptionService`,
`EntitlementResolver`, dan domain model tidak berubah. Verifikasi tanda tangan
tetap milik penyedia (secret dan algoritmanya spesifik penyedia); idempotensi dan
entitlement tetap milik aplikasi.

**WijayaPay.** Satu penyedia sungguhan sudah tersedia:
`App\Billing\WijayaPayCheckoutProvider`. Setel `LUNCUR_CHECKOUT_PROVIDER` ke
kelas itu, isi `WJPAY_CODE_MERCHANT` dan `WJPAY_API_KEY`, dan beri harga tiap
paket yang dapat dibeli lewat `LUNCUR_PRICE_STARTER`/`LUNCUR_PRICE_STUDIO`. Paket
tanpa harga membuat penyedia melaporkan dirinya **belum dikonfigurasi** —
halaman Paket tidak menjual sesuatu yang tidak dapat ditagih.

WijayaPay mengembalikan detail pembayaran (QRIS/VA) alih-alih halaman checkout,
jadi setelah checkout browser diarahkan ke halaman pending di aplikasi yang
menampilkan QR/VA dan men-_poll_ status. Paket **tidak** aktif di halaman itu:
hanya callback bertanda tangan dari penyedia yang mengaktifkannya, lewat
`POST /api/billing/wijayapay`. Callback memverifikasi
`X-Signature = md5(code_merchant.api_key.ref_id)` dan me-resolve `ref_id` melalui
baris `checkout_sessions` yang dicatat saat checkout dimulai — callback tidak
pernah menyebut akun sendiri, sehingga pemanggil tidak dapat menamai akun orang
lain. Whitelist IP callback WijayaPay (`172.235.245.77`) di sisi Anda.

---

## Lisensi

MIT — lihat [LICENSE](LICENSE).
