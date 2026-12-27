# Roadmap Pengembangan Luncur

Roadmap ini untuk pengembangan lokal/staging terlebih dahulu. Push dan deployment
production dilakukan terpisah setelah batch yang relevan disetujui.

## Status saat ini

Suite verifikasi lokal saat ini mencakup 450 test PHPUnit dan 7 tes browser
Playwright. Push dan deployment production tetap dilakukan terpisah setelah
review eksplisit. Kontrak yang sudah tersedia:

- Ruang kerja dan rilis publik immutable.
- Editor, batch file mutation, diff, compare, restore, backup/import.
- Preview capability dan share token dengan lifecycle suspend/trash.
- Analytics halaman publik agregat.
- Redirect URL per rilis.
- Domain kustom dengan verifikasi TXT.
- Kolaborasi anggota dan paket akun.
- API CI dengan token scope, idempotency, dan queued deployment status.
- Panel operator: suspend/resume, purge dua tahap, storage prune, penetapan
  paket akun, dan audit platform.
- `luncur:doctor`, reaper deployment, dan purge trash.

## Kontrak saat ini yang harus dipertahankan

- `GET /api/projects/{project}/deployments/{deployment}` membaca status revisi
  dengan scope token `deploy`.
- `PATCH /operator/accounts/{user}/plan` hanya dapat dipanggil operator dan
  mencatat `account_plan_changed`.
- `ProcessDeploymentJob::TIMEOUT_SECONDS` saat ini `600`; konfigurasi queue
  harus memakai `retry_after` lebih besar dari nilai tersebut.
- `php artisan luncur:doctor`, `php artisan luncur:reap-deployments`, dan
  `php artisan luncur:purge-trash` adalah command operasional yang sudah ada.
- Push production tidak termasuk dalam batch lokal; dilakukan setelah review
  eksplisit.

## Aturan pengerjaan batch

1. Satu batch harus punya acceptance criteria yang dapat diuji.
2. Batch berikutnya tidak dimulai bila kontrak batch sebelumnya belum stabil.
3. Setiap batch wajib memperbarui test yang menangkap bug konsumen, bukan hanya
   menguji wiring internal.
4. Setiap batch wajib memperbarui dokumentasi bila kontrak pengguna berubah.
5. Commit dibuat per batch. Push dilakukan terpisah setelah review.
6. Jangan mengaktifkan fitur production yang membutuhkan infrastruktur sebelum
   worker, scheduler, DNS, TLS, dan mailer tersedia.

---

## Batch 1 — Hardening data dan lifecycle tenant

**Status:** selesai (audit; relasi cascade, purge filesystem, dan orphan report
sudah ada — tidak ada perubahan kode, coverage test lifecycle dinyatakan cukup).

### Tujuan

Memastikan seluruh data tenant, event audit, token, dan artefak filesystem punya
lifecycle yang konsisten ketika project, user, domain, atau deployment dihapus.

### Pekerjaan

- Audit foreign key dan soft-delete untuk:
    - project dan slug reservation;
    - deployment dan deployment files;
    - releases;
    - activity events;
    - preview shares;
    - custom domains;
    - project members dan invitations;
    - API tokens dan operations.
- Pastikan purge user menghapus atau mengarsipkan seluruh artefak yang memang
  menjadi tanggung jawab user.
- Pastikan event audit global tetap terbaca setelah project dihapus.
- Pastikan token yang terkait project tidak dapat dipakai setelah project purge.
- Tambahkan command/report untuk mendeteksi row orphan tanpa menghapus data.

### Acceptance criteria

- Purge project tidak meninggalkan row tenant yang tidak dapat dijelaskan.
- Purge user tidak meninggalkan file deployment, backup, staging, atau token.
- Token API, share token, dan capability token yang terkait project purge selalu
  mendapat `401`/`404` sesuai kontraknya.
- Audit event global tetap menyimpan actor dan identitas ringkas project.
- Test orphan report lulus untuk database bersih dan fixture kerusakan.

### Bukan scope

- Object storage cloud.
- Retensi legal/compliance.
- Penghapusan otomatis tanpa report dan guard.

---

## Batch 2 — Queue observability dan recovery

**Status:** selesai (audit; heartbeat, reaper, retry, dan polling status API sudah
tercakup test — tidak ada perubahan kode).

### Tujuan

Membuat deployment queued mudah dipantau dan dipulihkan tanpa membuka akses ke
isi privat.

### Pekerjaan

- Tambahkan status polling yang hemat request atau endpoint `wait` terbatas.
- Tambahkan retry/requeue terkontrol untuk deployment failed yang masih punya
  parked upload valid.
- Tambahkan alasan failure yang stabil untuk consumer API.
- Tambahkan metrik agregat operator:
    - processing;
    - failed;
    - stale;
    - waktu tunggu tertua;
    - retry count.
- Tambahkan batas dan dokumentasi untuk `tries`, `timeout`, `retry_after`, dan
  heartbeat.
- Pastikan reaper tidak berlomba dengan worker yang masih aktif.

### Acceptance criteria

- CI dapat mengunggah, menerima `202`, polling, lalu membedakan `ready` dan
  `failed` secara deterministik.
- Requeue tidak membuat deployment atau operasi idempotency ganda.
- Deployment stale dibersihkan reservasinya tepat satu kali.
- Doctor dan panel operator menunjukkan angka yang sama untuk queue state.
- Test race/retry mencakup worker selesai bersamaan dengan reaper.

### Bukan scope

- Migrasi ke Redis/SQS.
- Autoscaling worker.
- Dashboard observability eksternal.

---

## Batch 3 — Activity dan audit yang dapat ditelusuri

**Status:** selesai (commit `2d60a79`: audit platform dipaginasi, filter
`audit_action`/`audit_project`, dan redaksi detail sensitif).

### Tujuan

Menjadikan activity feed berguna untuk diagnosis, bukan sekadar daftar action.

### Pekerjaan

- Tambahkan label lokal untuk semua action yang saat ini masih tampil sebagai
  identifier mentah.
- Tambahkan filter audit operator berdasarkan action, actor, project, dan
  rentang waktu.
- Tambahkan pagination audit platform.
- Bedakan event user-facing dan event internal/maintenance.
- Tetapkan bentuk detail event per action agar frontend tidak menebak struktur
  JSON.
- Tambahkan redaction rule untuk email/token/path privat yang tidak boleh tampil.

### Acceptance criteria

- Activity project hanya menampilkan event yang boleh dilihat user tersebut.
- Audit operator dapat difilter tanpa membaca isi deployment.
- Token plaintext, password, dan isi file tidak pernah masuk detail event.
- Event account plan, operator purge, suspend/resume, queue failure, dan domain
  verification punya label dan detail yang terbaca.
- Pagination audit tetap cepat pada fixture event besar.

### Bukan scope

- Full-text search eksternal.
- Immutable compliance log berbasis third-party.

---

## Batch 4 — Kontrak API CI v2

**Status:** selesai (commit `fa8e839`: error envelope JSON stabil untuk
authentication, validation, dan error tak terduga pada rute `api/*`).

### Tujuan

Membuat API pipeline lebih jelas untuk client automation dan backward-compatible.

### Pekerjaan

- Tambahkan endpoint metadata deployment yang mengembalikan timestamps dan
  links yang diperlukan pipeline.
- Standarkan error envelope:
    - authentication;
    - authorization;
    - validation;
    - stale version;
    - idempotency collision;
    - deployment failure.
- Dokumentasikan retry policy dan status transition.
- Tambahkan header/request ID bila observability internal sudah tersedia.
- Tambahkan contract fixture atau OpenAPI ringan tanpa membuat generator kedua.
- Sediakan contoh polling shell dan GitHub Actions yang berhenti jika status
  `failed`.

### Acceptance criteria

- Semua response API state-changing punya schema stabil.
- Client dapat membedakan retry aman dari retry yang harus dihentikan.
- Idempotency replay mengembalikan payload dan status HTTP yang konsisten.
- API tidak pernah mengembalikan redirect HTML.
- Test contract mencakup token scope, project scope, queue, failure, dan stale
  version.

### Bukan scope

- GraphQL.
- Build runner di dalam Luncur.
- Arbitrary webhook execution.

---

## Batch 5 — UX revisi dan collaborative editing

**Status:** selesai (polling ringan saat revisi `processing` di halaman project;
kontrol publish/restore hanya untuk revisi `ready`; pesan konflik base version
sudah actionable).

### Tujuan

Mengurangi kebingungan saat beberapa tab/user mengubah project yang sama.

### Pekerjaan

- Tambahkan refresh/polling ringan untuk deployment `processing`.
- Tampilkan siapa actor terakhir dan base version yang berubah.
- Tampilkan diff sebelum menyimpan batch editor.
- Tambahkan pesan stale mutation yang menunjuk tindakan pemulihan.
- Perjelas permission UI untuk viewer/editor/admin/owner.
- Tambahkan empty/error/loading state yang konsisten di tab project.
- Hindari optimistic UI untuk perubahan yang membuat immutable revision sebelum
  server mengonfirmasi.

### Acceptance criteria

- User tidak dapat mempublikasikan deployment processing/failed dari UI.
- Tab history memperbarui status tanpa reload penuh atau menampilkan tombol
  refresh yang jelas.
- Editor menunjukkan konflik base version dengan tindakan yang dapat dipahami.
- Viewer tidak melihat kontrol mutation.
- Screenshot/docs UI diperbarui bila layout berubah.

### Bukan scope

- Real-time WebSocket editing.
- Merge algorithm untuk dua editor simultan.

---

## Batch 6 — Domain dan origin production hardening

**Status:** selesai (trusted-proxy config + `TrustProxies` dijalankan sebelum
host router; flag `serving` pada domain; docs reverse proxy; test
`ReverseProxyTest`).

### Tujuan

Memastikan custom domain dan content origin aman di reverse proxy nyata.

### Pekerjaan

- Dokumentasikan konfigurasi reverse proxy Caddy/Nginx minimal.
- Tambahkan validasi forwarded host/proto sesuai deployment topology.
- Uji canonical URL, asset prefix, redirect, CSP, dan TLS termination.
- Perjelas state domain: pending, verified, serving, unavailable.
- Tambahkan health check untuk content origin.
- Uji revoke/suspend/trash terhadap host custom dan token preview.

### Acceptance criteria

- Host belum verified tidak pernah menyajikan konten.
- Host verified tetapi project suspended/trash tidak menyajikan konten.
- Origin publik dan origin aplikasi menghasilkan URL yang konsisten.
- Tidak ada open redirect atau host-header poisoning pada canonical URL.
- Doctor memberi pesan operasional yang tepat untuk target CNAME kosong/tidak valid.

### Bukan scope

- Penerbitan sertifikat di dalam aplikasi.
- DNS provider API.

---

## Batch 7 — Production operations dan disaster recovery

**Status:** selesai (`HealthCheckService` + endpoint publik `/healthz` dan
`/readyz`; baris kesiapan kritis di `luncur:doctor`; runbook operasional,
contoh systemd, backup/restore drill, dan alert di README; test
`OperationalReadinessTest`).

### Tujuan

Membuat deployment dapat dioperasikan dan dipulihkan oleh operator lain.

### Pekerjaan

- Runbook backup database dan private storage.
- Restore drill pada environment terisolasi.
- Supervisor/systemd/container example untuk queue worker dan scheduler.
- Log rotation dan alert untuk failed jobs, stale deployments, disk rendah,
  storage inconsistency, mail failure.
- Health/readiness endpoint untuk web, database, queue, storage, dan mail config.
- Checklist rotate API token, APP_KEY policy, dan credential handling.

### Acceptance criteria

- Restore drill menghasilkan project, release, dan file yang dapat disajikan.
- Queue worker restart tidak menggandakan deployment.
- Disk rendah dan queue retry mismatch terlihat lewat doctor/monitoring.
- Runbook tidak membutuhkan pengetahuan pribadi developer.
- Semua secret tetap di environment/secret manager, bukan README.

### Bukan scope

- Billing production (Batch 18 menyiapkan adapter dan callback-nya, tetapi
  menjalankan tagihan sungguhan butuh kredensial merchant yang belum ada).
- SLA atau multi-region failover.

---

## Batch 8 — Billing dan entitlement

**Status:** selesai (entitlement efektif lewat `EntitlementResolver`; tabel
`subscriptions`/`subscription_events` provider-neutral dengan webhook idempoten;
kebijakan grace/past_due/canceled; override operator tercatat dan dapat
dibatalkan; test `EntitlementTest`).

### Tujuan

Mengubah tier operator saat ini menjadi entitlement yang dapat diintegrasikan
ke penyedia pembayaran tanpa mengikat domain model pada provider tertentu.

### Pekerjaan

- Pisahkan account plan dari subscription/payment state.
- Tambahkan provider-neutral customer/subscription identifiers.
- Webhook signature verification dan idempotency.
- Grace period, past_due, cancellation, dan plan transition policy.
- Audit semua entitlement change.
- Tetap dukung operator override untuk incident/support.

### Acceptance criteria

- Webhook dapat diulang tanpa menggandakan perubahan.
- Paket efektif dan status pembayaran dipisahkan.
- Quota/membership memakai entitlement yang sama di semua jalur.
- Operator override tercatat dan dapat dibatalkan.
- Tidak ada payment secret atau card data disimpan aplikasi.

### Bukan scope

- Memilih provider sekarang (sudah terjawab: WijayaPay, Batch 18).
- Menyimpan data kartu.
- Menambahkan invoice generator sebelum provider ditentukan (alasan ini sudah
  tidak berlaku; belum ada permintaan untuk invoice).

---

## Batch 9 — Fondasi pengujian

**Status:** selesai. Factory untuk seluruh 15 model, unit test murni untuk logika
keputusan, guard struktural (model tanpa factory, action audit tanpa label, path
rute hardcoded di frontend). Dua bug nyata ditemukan dan diperbaiki: filter
`draft` dasbor ikut menghitung proyek ditangguhkan, dan diff revisi melaporkan
file yang baru ditambah/dihapus sebagai "biner atau terlalu besar".

**Catatan:** gate coverage numerik tidak dapat ditegakkan di lingkungan ini —
tidak ada pcov maupun xdebug terpasang. Sebagai gantinya ditambahkan gate
struktural yang benar-benar bisa dijalankan.

---

## Batch 10 — Permukaan UI yang hilang

**Status:** selesai. Entry point Operator (hanya bila gate `operate` mengizinkan)
dan Penyimpanan di sidebar, Paket di nav settings, tombol purge permanen di
panel operator, redirect tab Anggota, penghapusan komponen/layout mati, dan
perbaikan link mati.

---

## Batch 11 — Kontrak rute di frontend

**Status:** selesai. Seluruh URL aplikasi dibangun lewat helper Wayfinder;
`FrontendRouteUsageTest` menolak path literal aplikasi di frontend.

---

## Batch 12 — Lapisan billing provider-neutral

**Status:** selesai. `App\Contracts\CheckoutProvider` + `App\Billing\ManualCheckoutProvider`
(bawaan: mencatat permintaan upgrade untuk operator, tanpa transaksi),
`POST /settings/plans/checkout`, dan halaman Paket akun yang menampilkan aksi
nyata atau tidak menampilkan aksi sama sekali bila provider tidak dikonfigurasi.

**Provider sudah dipilih:** WijayaPay, dikerjakan di Batch 18. Catatan lama di
bawah ini diubah setelah keputusan itu diambil — sebelumnya tertulis "belum
dipilih". Menambahkannya berarti
menulis satu kelas yang mengimplementasikan kontrak dan mendaftarkannya di
`LUNCUR_CHECKOUT_PROVIDER`; `SubscriptionService` dan `EntitlementResolver`
tidak berubah.

---

## Batch 13 — Skala dan retensi

**Status:** selesai. `SiteDeploymentService` 1.325 → 495 baris, dipecah ke lima
kolaborator (arsip, planner, committer, snapshot, aset) dengan API publik yang
sama. `ProjectTrafficDay` model + factory, `luncur:prune-traffic` terjadwal, dan
migrasi index untuk query panas (reaper, sampah, audit).

---

## Batch 14 — Observability

**Status:** selesai. `App\Support\ActivityActions` menjadi kosakata tunggal
activity log; label dikirim server-side sehingga tidak ada action yang tampil
sebagai identifier. `luncur:doctor` melaporkan kesehatan antrean (umur revisi
tertahan, heartbeat basi, revisi gagal). `Operation::STATUS_FAILED` kini ditulis
dan kunci yang gagal bersifat terminal.

---

## Batch 15 — Kebersihan

**Status:** selesai. Anggota mati dihapus (`CustomDomain::challengeToken`,
`Project::isMemberOf`, `StorageQuotaService::limit`). `Project::customPublicUrl`
dipakai, bukan dihapus: halaman proyek kini menautkan alamat domain terverifikasi
bila ada. Seeder dibatasi ke lingkungan lokal/pengujian.

**Sengaja tidak dikerjakan:** `chisel.php` / `chisel-paths.php` dan
`install:features` adalah scaffolding starter-kit yang menghapus dirinya sendiri;
menghapusnya bukan keputusan refactor.

---

## Batch 16 — Hardening header HTTP

**Status:** selesai. `App\Http\Middleware\AddSecurityHeaders` dipasang global
(terluar) dan menambahkan CSP, `X-Content-Type-Options`, `X-Frame-Options`,
`Referrer-Policy`, `Permissions-Policy`, serta HSTS hanya saat HTTPS. Respons
konten yang disajikan dikenali dari direktif `sandbox` dan dilewati, sehingga
kebijakan sandbox dan kemampuan di-embed pratinjau tidak berubah. Baris
`Header keamanan` dan `CSP & debug` ditambahkan ke `luncur:doctor`; test
`SecurityHeadersTest`.

### Tujuan

Menutup celah header keamanan pada respons aplikasi tanpa mengganggu sandbox CSP
yang sudah dipakai konten yang disajikan.

### Pekerjaan

- Tambahkan middleware header keamanan untuk respons aplikasi (bukan konten):
    - `Content-Security-Policy` untuk Inertia/Vite;
    - `Strict-Transport-Security` (hanya saat HTTPS);
    - `X-Content-Type-Options: nosniff`;
    - `X-Frame-Options` / `frame-ancestors`;
    - `Referrer-Policy`;
    - `Permissions-Policy`.
- Pastikan CSP sandbox konten yang disajikan tidak tertimpa.
- Laporkan konfigurasi produksi yang relevan lewat `luncur:doctor`.

### Acceptance criteria

- Respons web dan API memuat header yang diharapkan; test menangkapnya.
- Halaman Inertia tetap berfungsi (tidak ada aset yang diblokir CSP).
- Konten yang disajikan tetap tanpa `allow-same-origin` seperti sebelumnya.
- Header tidak muncul ganda pada respons konten.

### Bukan scope

- WAF atau rate limiting tambahan.
- CSP reporting endpoint eksternal.

---

## Batch 17 — Keputusan lokalisasi

**Status:** selesai. Arah dipilih: **Indonesia-saja**. `lang/id/{auth,passwords,
pagination,validation}.php` ditambahkan (katalog validasi lengkap, parity kunci
dengan berkas framework), `lang/en` dihapus, `APP_FALLBACK_LOCALE` disamakan ke
`id`, dan dua flash message yang masih berbahasa Inggris diterjemahkan. Test
`LocalizationTest` menolak katalog `lang/en`, memverifikasi string framework
selesai dalam bahasa Indonesia, dan menjaga parity kunci.

### Tujuan

Menghilangkan ambiguitas `APP_LOCALE=id` dengan `APP_FALLBACK_LOCALE=en` sementara
UI dan pesan aplikasi berbahasa Indonesia tanpa lapisan terjemahan.

### Pekerjaan

- Putuskan satu arah: Indonesia-saja (hapus kebingungan fallback) atau
  ekstraksi string ke `lang/id` dan `lang/en`.
- Bila ekstraksi: pindahkan string pengguna dari controller, validasi, dan
  komponen React ke katalog terjemahan.
- Samakan pesan validasi/error dengan katalog bila arahnya ekstraksi.

### Acceptance criteria

- Tidak ada locale yang mengklaim dukungan yang tidak ada.
- Bila ekstraksi: tidak ada string pengguna yang tersisa hardcoded pada jalur
  yang dipindahkan; test menangkap kunci terjemahan yang hilang.

### Bukan scope

- Bahasa selain Indonesia/Inggris.

---

## Batch 18 — Provider pembayaran nyata

**Status:** selesai (WijayaPay). `App\Billing\WijayaPayCheckoutProvider`
mengimplementasikan `CheckoutProvider`: menandatangani permintaan
(`X-Signature = md5(code_merchant.api_key.ref_id)`), membuat sesi
(`checkout_sessions`), dan mengembalikan halaman pending karena WijayaPay
mengembalikan detail QR/VA alih-alih halaman checkout. Callback
(`POST /api/billing/wijayapay`) memverifikasi `X-Signature`, me-resolve `ref_id`
lewat sesi yang tercatat (callback tidak menyebut akun sendiri), dan hanya
callback bertanda tangan yang mengaktifkan paket lewat `SubscriptionService`
yang sudah provider-neutral. Halaman `settings/plan-pending` menampilkan QR/VA
dan men-_poll_ status. Test `WijayaPayBillingTest`.

### Tujuan

Mengaktifkan checkout nyata dengan menulis satu implementasi kontrak, tanpa
mengubah `SubscriptionService` atau `EntitlementResolver`.

### Pekerjaan

- Pilih provider (mis. Midtrans/Xendit untuk pasar ID, atau Stripe).
- Implementasikan `App\Contracts\CheckoutProvider` dan daftarkan lewat
  `LUNCUR_CHECKOUT_PROVIDER`.
- Verifikasi signature webhook provider dan jaga idempotensi.
- Uji di sandbox provider: upgrade, gagal bayar, pembatalan.

### Acceptance criteria

- Webhook provider asli dapat diulang tanpa menggandakan perubahan.
- Paket efektif berubah hanya setelah pembayaran terkonfirmasi.
- Tidak ada payment secret atau data kartu yang disimpan aplikasi.

### Bukan scope

- Invoice generator (alasan aslinya "sebelum provider ditentukan" sudah tidak
  berlaku sejak Batch 18 memilih WijayaPay; belum ada permintaan untuk ini).
- Menyimpan data kartu.

---

## Batch 19 — Webhook keluar untuk pipeline CI

**Status:** selesai. `App\Services\DeploymentWebhookService` + job
`SendDeploymentWebhook` mengirim POST bertanda tangan HMAC-SHA256
(`X-Luncur-Signature`) saat revisi selesai atau gagal, dipanggil dari
`DeploymentCommitter` dan `failDeployment`. URL disimpan per proyek
(`projects.webhook_url`/`webhook_secret`), divalidasi saat didaftarkan dan
diperiksa ulang saat dikirim; alamat internal/lokal dan skema non-http(s)
ditolak (guard SSRF). UI pengaturan proyek menambah kartu webhook dengan rotasi
secret. Test `DeploymentWebhookTest`.

### Tujuan

Memberi pipeline sinyal push saat revisi selesai atau gagal, sebagai alternatif
polling.

### Pekerjaan

- Daftarkan URL callback per project dengan tanda tangan.
- Kirim event saat revisi mencapai `ready` atau `failed`.
- Kebijakan retry aman dan idempotent.
- Cegah SSRF ke alamat internal/lokal.

### Acceptance criteria

- Signature diverifikasi konsumen; replay tidak menggandakan efek.
- Callback ke alamat internal ditolak dengan alasan yang jelas.
- Kegagalan callback tidak mengubah status revisi.

### Bukan scope

- Arbitrary webhook execution (sudah di luar cakupan Batch 4).

---

## Batch 20 — Dukungan object storage (S3)

**Status:** selesai. Snapshot immutable dan unggahan antrean sudah dipindahkan
ke `ContentStore`, sehingga disk non-lokal dapat dipakai tanpa mengubah
workflow aplikasi.

### Tujuan

Melepas ketergantungan pada disk lokal sehingga banyak instance dapat berbagi
artefak, sementara operasi yang membutuhkan file seekable tetap memakai
workspace lokal.

### Pekerjaan

- Abstraksikan key, prefix, stream, listing, publikasi, materialisasi, dan
  penghapusan melalui `ContentStore`.
- Pindahkan deploy, edit, asset, restore, serving, editor, diff, readiness,
  backup/import, queue, reaper, inspect, dan prune ke kontrak tersebut.
- Pertahankan ZIP extraction, mutasi, ekspor, dan archive backup pada
  `LocalWorkspace`.
- Sesuaikan health check, backup/restore, dan maintenance agar bucket tidak
  diperlakukan sebagai direktori.

### Acceptance criteria

- Deploy, preview, edit, restore, dan penyajian text/binary bekerja di disk
  non-lokal.
- Backup/import menghasilkan project yang dapat disajikan kembali.
- Queue parking, retry, reaper, inspect, dan prune tidak membutuhkan path
  object store di filesystem lokal.
- Doctor melaporkan disk non-lokal sebagai usable tanpa mengarang free space.

### Bukan scope

- CDN di depan object storage.
- Backup bucket ke provider lain atau migrasi data antar-provider.

## Batch 21 — Uji browser otomatis

**Status:** selesai (Playwright).

### Tujuan

Menutup celah "tidak ada runner JS" untuk jalur yang paling berisiko dan tidak
terjangkau test HTTP biasa.

### Pekerjaan

- Pasang runner browser (mis. Playwright atau Pest browser).
- Uji isolasi sandbox CSP: `document.cookie` dan `localStorage` harus melempar
  `SecurityError` pada konten yang disajikan.
- Uji penyajian domain kustom dan alur editor kritis.

### Acceptance criteria

- Uji browser berjalan di CI lokal dan menangkap regresi sandbox.
- Uji tidak bergantung pada data produksi.

### Bukan scope

- Visual regression testing lintas peramban.

### Yang dikerjakan

- Runner **Playwright** (`@playwright/test` + Chromium) dengan `npm run
  test:browser`. Suite-nya berdiri sendiri terhadap server khusus
  (`tests/browser/server.mjs`) dan database SQLite-nya sendiri
  (`database/browser.sqlite`), jadi tidak menyentuh data pengembangan.
- Fixture dibuat oleh `BrowserFixturesSeeder` lewat jalur yang sama dengan
  pengguna sungguhan — `ProjectService` → `SiteDeploymentService` →
  `ProjectReleaseService` — bukan baris yang ditulis langsung ke tabel.
- Tiga tes: header sandbox CSP pada konten yang disajikan; `document.cookie` dan
  `localStorage` melempar pada konten itu; dan cookie sesi pengguna yang sudah
  masuk tidak dapat dibaca dari konten, sementara sesinya sendiri tetap hidup.
- Alur editor: draf bertahan di IndexedDB melewati reload, tetapi tidak dipakai
  otomatis — editor menahan berkas seperti yang disajikan sampai pengunjung
  menekan **Pulihkan**, sehingga revisi usang tidak tergabung tanpa sengaja.
  Preview juga diuji: iframe-nya tersandbox tanpa `allow-same-origin` dan sungguh
  merender situsnya.
- Dua jebakan lingkungan yang perlu diketahui: Git Bash mengubah
  `SESSION_PATH=/` menjadi path Windows (setiap halaman 500) sehingga server butuh
  `MSYS2_ENV_CONV_EXCL`; dan Wayfinder memanggang origin URL ke dalam aset saat
  build, sehingga aset harus dibangun ulang dengan `APP_URL` milik server tes —
  memakai build pengembangan membuat setiap form mengirim ke port yang salah.

### Yang belum

- Tidak ada. Penyajian domain kustom sudah diuji: fixture-nya memakai domain
  terverifikasi sungguh-sungguh, dan hostname-nya dipetakan ke server tes lewat
  resolver Chromium sendiri (`--host-resolver-rules`), sehingga permintaan benar-
  benar datang dengan header Host itu. Tesnya divalidasi dengan negative control —
  mengganti hostname membuatnya gagal, jadi ia tidak lolos karena jatuh ke
  loopback.

---

## Batch 22 — Kelengkapan notifikasi email

**Status:** selesai. `App\Notifications\AccountNotifier` menjadi satu tempat
keputusan notifikasi owner: revisi gagal (dipanggil dari `failDeployment`, funnel
tunggal semua kegagalan), domain terverifikasi, dan penyimpanan hampir penuh
(kolom `users.storage_warned_at` menjaganya sekali per pelanggaran ambang, dan
dibersihkan saat penggunaan turun lagi). Notifikasi tidak memuat token atau
rahasia; test `OwnerNotificationsTest`.

### Tujuan

Memberi tahu pemilik project pada peristiwa yang saat ini hanya terlihat bila
membuka aplikasi.

### Pekerjaan

- Notifikasi deploy gagal, domain terverifikasi, dan kuota mendekati penuh.
- Hormati preferensi bila kelak ditambahkan.

### Acceptance criteria

- Peristiwa memicu notifikasi sekali, bukan berulang.
- Notifikasi tidak memuat token atau rahasia.

### Bukan scope

- Push notification atau saluran selain email.

---

## Batch 23 — Kedalaman analitik lalu lintas

**Status:** sudah terpenuhi sebelum batch ini (tidak ada perubahan kode). Pemilih
rentang 7/30/90 hari dan daftar halaman teratas sudah ada di
`ProjectTrafficService::summary()` dan UI statistik; query tetap terindeks dan
`luncur:prune-traffic` membuang data di luar jendela retensi.

**Sengaja tidak dikerjakan:** referrer. Analitik Luncur memang tidak
mengumpulkan IP, cookie, referrer, atau data pengenal (lihat README); menambah
referrer akan melanggar keputusan privasi itu.

### Tujuan

Membuat agregat `ProjectTrafficDay` lebih berguna tanpa menambah beban query.

### Pekerjaan

- Tambahkan top halaman/referrer dan pemilih rentang waktu di UI.
- Jaga query tetap terindeks.

### Acceptance criteria

- Halaman statistik menampilkan rentang waktu tanpa memperlambat dasbor.
- Prune tetap membuang data yang tidak terjangkau.

### Bukan scope

- Analitik pihak ketiga.

---

## Urutan rekomendasi

```text
Batch 1 Data lifecycle
   ├── Batch 2 Queue recovery
   │      └── Batch 4 API CI v2
   ├── Batch 3 Activity audit
   │      └── Batch 5 UX collaboration
   └── Batch 6 Domain hardening
          └── Batch 7 Production operations

Batch 8 Billing
  └── Batch 12 Checkout provider-neutral ──► Batch 18 Payment provider (WijayaPay)

Batch 9 Test foundation
   ├── Batch 10 UI surface
   ├── Batch 11 Wayfinder contract
   └── Batch 13 Scale ──► Batch 14 Observability
                              └── Batch 15 Cleanup

Batch 16 Headers ──► Batch 17 Locale decision
Batch 22 Notifications (butuh SMTP)
Batch 12 Checkout ──► Batch 18 Payment provider
Batch 4 API CI ──► Batch 19 Outbound webhook
Batch 7 Ops ──► Batch 20 Object storage (prasyarat skala horizontal)
Batch 21 Browser tests
Batch 23 Traffic depth (opsional)
```

Urutan pengerjaan yang disarankan: **16 → 17 → 22 → 18 → 19 → 20 → 21**,
dengan 23 kapan saja. Alasan: 16/17/22 murah dan langsung menaikkan kualitas;
18/19 bergantung keputusan bisnis; 20/21 investasi besar.

## Status terkini

Batch 1–28 selesai. **Batch 28 (kata sandi situs)** memungkinkan pemilik
dan admin mengunci website yang sudah terbit tanpa mengubah pratinjau
aplikasi atau tautan berbagi.

### Kontrak Batch 28

- Kata sandi opsional dan bawaan kosong. Proyek lama tetap publik.
- Hash disimpan di proyek, bukan di rilis, jadi penggantian berlaku segera dan
  menggugurkan sesi pengunjung yang lama.
- Gerbang hanya untuk situs yang `isPubliclyServable`. Draft, penangguhan, dan
  sampah tetap 404.
- Server memeriksa host dan masa berlaku 14 hari pada cookie HttpOnly.
  Aset di dalam sandbox memakai token HMAC per revisi selama 6 jam.
- Tautan berbagi dan pratinjau ruang kerja tidak ikut terkunci.

### Verifikasi Batch 28

- `SitePasswordTest` mencakup situs tanpa kata sandi, buka/salah/ganti/lepas,
  aset `/v/`, domain kustom, token lintas origin, path balik, batas percobaan,
  penolakan viewer, dan salinan proyek yang tidak membawa hash.
- Playwright memeriksa akses pengunjung pada host aplikasi dan domain kustom,
  termasuk pemuatan CSS relatif dan impor CSS bertingkat di dalam sandbox.

Batch 1–27 selesai. **Batch 27 — riwayat webhook deployment** menambahkan
status pengiriman yang dapat diperiksa dan dikirim ulang dari pengaturan proyek.

### Kontrak Batch 27

- `DeploymentWebhookDelivery` menyimpan satu event per proyek/revisi/status;
  dispatch berulang tidak membuat job kedua untuk event yang masih tersimpan.
- Riwayat manager-only menampilkan 15 event terbaru. Retensi menyimpan hingga
  100 event selesai per proyek, tanpa menghapus pekerjaan `pending`.
- Retry manual hanya untuk `failed`, dengan klaim atomik dan scoped binding.
  `pending`/`delivered`, viewer, dan delivery milik proyek lain ditolak.
- Maksimal 3 percobaan per siklus; kode HTTP dan kegagalan koneksi tercatat.
  Callback gagal tidak menggagalkan revisi. Pesan jaringan tidak membocorkan
  credential URL ke riwayat, log job, atau UI.
- ID pengiriman stabil dan HMAC memungkinkan konsumen menolak duplikat;
  pengiriman tetap at-least-once, bukan exactly-once. Job membaca konfigurasi
  webhook terkini dan menghormati penonaktifan webhook sebelum pengiriman.
- Cutover memerlukan drain job lama, migrasi tabel, dan restart worker;
  tidak ada dukungan payload job lama melalui alias/shim.

### Verifikasi Batch 27

- `DeploymentWebhookTest`: retry stale/dobel, otorisasi, isolasi proyek,
  signature dan ID stabil, HTTP/koneksi gagal, webhook dinonaktifkan,
  revalidasi target, serta retensi yang mempertahankan `pending`.
- Smoke browser dengan DB terpisah dan receiver HTTP lokal: `503` tampil di UI,
  retry menjadi `pending`, worker mengirim `200`, refresh menampilkan
  `delivered`; kedua HMAC valid dengan ID sama. Mobile 390 px tanpa overflow,
  empty state tersedia, viewer tidak mendapat kontrol/riwayat.

## Status terkini (Batch 26)

Batch 1–26 selesai. **Batch 26 (scheduled publishing) selesai**: sebuah revisi
kini dapat dijadwalkan terbit di kemudian hari, tanpa siapa pun di depan
keyboard saat jadwalnya tiba.

### Kontrak Batch 26

- Revisi **dikunci saat dijadwalkan**. Menerbitkan "apa pun yang terbaru saat
  itu" akan membuat tombol ini menjadi undian, karena ruang kerja dapat berubah
  selagi jadwal menunggu. Pengaturan penyajian ikut tersimpan karena alasan
  yang sama.
- Publikasi tetap lewat `ProjectReleaseService::publish()` — corong yang sama
  dengan dasbor, API CI, dan reconfigure. Karena itu gerbang peninjauan Batch 25
  berlaku otomatis, tanpa salinan aturan kedua.
- Jadwal **tidak membatalkan penangguhan operator**. `publish()` tidak
  memeriksa penangguhan (pemanggil melakukannya lewat Gate, yang tidak dimiliki
  scheduler), sehingga `ScheduledPublicationService` memeriksanya sendiri.
- Terblokir ≠ gagal. Proyek yang ditangguhkan atau menunggu persetujuan membuat
  jadwal tetap `pending` dan mencatat alasannya di `last_error`, karena kedua
  keadaan bisa dibalik; hanya proyek/revisi yang sudah hilang yang
  mengakhiri baris sebagai `failed`.
- Menjadwalkan memakai ability `publish` yang sama, bukan ability baru.
- Revisi milik jadwal `pending` masuk kontrak proteksi retensi walaupun bukan
  lagi ruang kerja terbaru; regresinya tercakup di `ScheduledPublicationTest`.

### Verifikasi

- `ScheduledPublicationTest` mencakup 11 kasus, termasuk: jadwal
  menerbitkan revisi yang dipilih (bukan yang terbaru), jadwal belum waktunya
  tidak menyala, proyek ditangguhkan menunda publikasi, gerbang peninjauan
  tetap berlaku lalu tembus setelah disetujui, `viewer` tidak bisa
  menjadwalkan, dan jadwal lintas proyek ditolak.

## Status terkini (Batch 25)

Batch 1–25 selesai. **Batch 25 (release approval) selesai**: sebuah proyek kini
dapat mewajibkan peninjauan sebelum publikasi, tanpa mengubah perilaku proyek
yang sudah ada.

### Kontrak Batch 25

- `projects.requires_release_approval` bersifat **opsional dan bawaan false**,
  sehingga proyek lama tetap mempublikasikan seperti sebelumnya.
- `ReleaseApproval` terikat pada **satu revisi dan hash pengaturan
  penyajiannya**. Revisi baru atau perubahan routing/404 membatalkan
  persetujuan, karena yang akan terbit bukan yang ditinjau.
- Gerbang diperiksa di `ProjectReleaseService::publish()` — satu corong yang
  dipakai dasbor, API CI, dan reconfigure — bukan per controller.
- Mengajukan dapat dilakukan `editor`; **memutuskan hanya owner/admin**.

### Verifikasi

- `ReleaseApprovalTest` menambahkan 11 kasus, termasuk: proyek tanpa gerbang
  tetap bisa publikasi, API CI tidak bisa melewati gerbang, reconfigure ikut
  digate, editor tidak bisa menyetujui, persetujuan lintas proyek ditolak,
  dan keputusan tidak dapat diubah dua kali.

## Status terkini (Batch 24)

Batch 1–24 selesai. **Batch 24 (production readiness center) selesai**: panel
operator kini menampilkan laporan kesiapan yang **sama** dengan `/readyz` dan
`luncur:doctor`, bukan laporan kedua yang dihitung dengan aturan berbeda.

### Kontrak Batch 24

- `HealthCheckService::report()` menjadi satu sumber verdict. `/readyz`,
  `luncur:doctor`, dan panel operator membaca laporan yang sama.
- Panel operator menerima prop `readiness` berisi `status`, `ready`, dan
  `checks` (status, severity, detail per komponen).
- Detail kini aman untuk operator: kegagalan basis data tidak lagi menampilkan
  pesan exception, yang memuat connection string.
- Komponen kritis yang `down` mengeluarkan instance dari rotasi; komponen
  peringatan (`advisory`) tidak.

### Temuan dan perbaikan

Test baru menemukan cacat nyata: **panel operator mengembalikan 500 tepat saat
penyimpanan rusak** — `freeBytes()` membangun ulang adapter Flysystem, dan root
yang berupa berkas membuatnya melempar saat membuat direktori. Panel insiden
tidak boleh mati justru ketika insiden terjadi. `LocalStorageCapacity` kini
menjawab "tidak diketahui" alih-alih melempar; yang melaporkan penyimpanan
tidak dapat dipakai adalah pemeriksaan kesiapan.

### Verifikasi

- `OperationalReadinessTest` menambahkan dua kasus: panel melaporkan verdict
  yang sama dengan probe, dan komponen kritis yang mati membuat panel
  melaporkan tidak siap (sebelumnya 500).

### Kontrak Batch 20

- `ContentStore` menjadi satu-satunya API untuk prefix, key, listing, stream
  read/write, publikasi snapshot, materialisasi ke workspace, dan penghapusan.
- `sites/{projectId}/{deploymentId}` menyimpan snapshot immutable; unggahan
  antrean berada di `deployments/incoming/`.
- ZIP extraction, mutasi, ekspor, dan backup memakai `LocalWorkspace` yang
  seekable. Area ini bukan salinan durable.
- Publikasi object storage mengunggah stream satu per satu dan membersihkan
  prefix parsial bila transaksi gagal. Disk lokal tetap memakai perpindahan
  direktori.
- Editor, diff, readiness, serving, restore, export, backup/import, queue job,
  reaper, inspect, dan prune membaca key melalui `ContentStore`.
- Kapasitas object storage melaporkan ruang bebas sebagai tidak diketahui dan
  menguji write permission dengan probe kecil.

### Konfigurasi dan operasi

`LUNCUR_CONTENT_DISK` harus menunjuk disk yang tersedia di
`config/filesystems.php`. Semua instance yang melayani project yang sama harus
berbagi bucket/prefix dan kredensial; workspace lokal tetap harus writable pada
setiap instance. `StorageMaintenanceService` tidak lagi memperlakukan bucket
sebagai direktori, dan pembersihan area scratch tetap lokal.

### Verifikasi

- `ObjectStorageFoundationTest` memverifikasi driver S3-compatible, kapasitas,
  probe write, dan kontrak legacy path.
- `ObjectStorageWorkflowTest` memverifikasi deploy, serving text/binary, edit,
  diff, asset, restore, backup/import, queue parking/retry, reaper, inspect,
  dan prune terhadap server S3-compatible nyata.
- Suite lokal tetap memakai disk `local`; `ContentStoreTest` memverifikasi
  key-safety dan round-trip workspace.

## Dua N+1 pada panel operator

Sebuah penjaga jumlah kueri (yang sebelumnya tidak ada) menemukan dua N+1 yang
masih hidup, di luar yang sudah diperbaiki pada audit terdahulu:

- **`subscriptions` dimuat per akun.** `effectivePlanKey()` dan `paymentStatus()`
  masing-masing membuka kueri sendiri, sehingga panel membayar dua round trip per
  baris. Kini relasi di-eager-load dan kedua metode membaca `$user->subscriptions`
  (koleksi yang sudah dimuat), bukan `->subscriptions()` yang selalu baru.
- **`cursor()` meniadakan `with('files')`.** `StorageMaintenanceService`
  men-streaming deployment satu per satu, sehingga eager loading tidak pernah
  berlaku dan pemeriksaan berkas menjadi satu kueri per deployment. `cursor()`
  diganti `lazy()`, yang melakukan chunking sambil tetap eager-load.

Panel kini memakai **21 kueri tetap** dari 1 sampai 12 proyek; sebelumnya 23 → 41
dan terus bertambah. Penjaganya berlaku untuk tiga halaman (panel operator,
penyimpanan, dasbor) lewat data provider, memuat setiap halaman dengan daftar
pendek lalu panjang dan menyamakan hitungannya, sehingga N+1 tampak sebagai
selisih — bukan sebagai ambang absolut yang rapuh terhadap perubahan tak terkait.

Satu jebakan yang tercatat agar penjaga ini tidak disalahartikan: **pemuatan
pertama lebih mahal satu kueri** karena entitlement dan kuota diisi ke cache saat
dibaca pertama kali, berapa pun jumlah barisnya. Membandingkan angka "dingin"
akan menandai pengisian cache sekali itu sebagai N+1. Karena itu setiap halaman
diukur dua kali dan angka kedua yang dipakai. Tidak ada N+1 baru pada halaman
penyimpanan dan dasbor — keduanya datar (masing-masing 3 dan 10 kueri).

## Penjaga dokumentasi environment

`EnvironmentDocumentationTest` mewajibkan setiap kunci `LUNCUR_*` dan `WJPAY_*`
yang dibaca config tercantum di `.env.example` **tepat sekali**. Kunci bawaan
framework sengaja dikecualikan: Laravel membawa puluhan kunci untuk driver yang
tidak dipakai instalasi ini, dan mendokumentasikannya akan mengubur segelintir
kunci yang sungguh milik aplikasi.

Alasan penjaga ini ada: cacat CI kemarin bermula dari `.env.example` yang tidak
sinkron — kunci `LUNCUR_CHECKOUT_PROVIDER` ganda dan sebuah komentar tertimpa.
Penjaga mendeteksi kedua bentuk itu (kunci hilang dan kunci ganda), yang sudah
dibuktikan dengan negative control. Penambahannya juga menemukan satu kunci
aplikasi yang belum terdokumentasi: `LUNCUR_TRAFFIC_RETENTION_DAYS`.

## Audit & perbaikan (di luar batch)

### CI merah sejak Batch 18

Menjalankan workflow mengungkap tiga cacat yang tidak terlihat dari mesin ini,
karena semuanya hanya muncul dengan `.env` hasil salinan `.env.example`:

- **`.env.example` rusak.** Penambahan variabel WijayaPay menimpa komentar
  `LUNCUR_QUEUE_DEPLOYMENTS` dan menduplikasi `LUNCUR_CHECKOUT_PROVIDER=`. Nilai
  kosong itu kemudian diteruskan apa adanya, `class_exists('')` gagal, dan
  halaman Paket mengembalikan 500.
- **Provider kosong seharusnya tidak melempar.** Nilai kosong berarti "belum
  dikonfigurasi", bukan "kelas bernama string kosong"; kini jatuh ke
  `ManualCheckoutProvider`.
- **`/readyz` melaporkan instansi tidak siap padahal sehat.** Ambang ruang disk
  memakai `account_storage_bytes` (batas akun, 10 GB), dan status `degraded` pada
  komponen kritis membuat `ready()` bernilai false — sehingga host kecil,
  termasuk runner CI, selalu 503. Kini ruang disk memakai ambangnya sendiri
  (`LUNCUR_STORAGE_FREE_FLOOR_MB`) dan hanya status `down` yang mengeluarkan
  instansi dari rotasi, sesuai maksud yang memang sudah tertulis di tesnya.

Pelajaran yang tercatat: verifikasi lokal saja tidak cukup bila CI menyalin
konfigurasi contoh. Perbaikan ini dibuktikan dengan menjalankan tes menggunakan
`.env` persis seperti CI, bukan hanya dengan membaca kodenya.

Audit read-only atas kode Batch 16–23 menemukan delapan isu yang kemudian
diperbaiki: SSRF webhook lewat redirect (kini redirect tidak diikuti), retry job
webhook yang tidak pernah jalan (`$this->fail()` diganti `throw`), klaim penanda
`storage_warned_at` yang tidak atomik, penanda yang tidak dibersihkan saat ruang
dibebaskan (kini dibersihkan di `ProjectService::purge`), N+1 di panel operator
dan halaman penyimpanan, serta `webhook_url` yang sebelumnya ikut terkirim ke
peran `viewer` dan ditulis utuh ke log. Satu temuan audit (NPE `published_at`)
dinyatakan salah dan tidak diubah. Dua temuan hardening lanjutan juga sudah
dikerjakan: deteksi konten kini memakai header penanda eksplisit
(`X-Luncur-Content`) alih-alih menebak dari teks CSP — sehingga redirect dari
konten yang disajikan tetap bisa di-embed pratinjau — dan guard SSRF kini
menangani IPv4-mapped IPv6 serta bentuk IPv4 alternatif (`2130706433`,
`0x7f000001`, `0177.0.0.1`). Sisa temuan performa juga sudah dikerjakan: jumlah
revisi dasbor memakai satu `COUNT`, pemilih revisi halaman banding dibatasi 100
(dengan base terpilih selalu disertakan), dan ekspor CSV analitik men-_stream_
baris dari basis data alih-alih memuat seluruh periode ke memori.

## Definisi selesai per batch

Sebuah batch dianggap selesai jika:

- acceptance criteria terpenuhi;
- test regresi relevan lulus;
- `php artisan test` lulus;
- `npm run types:check` dan `npm run check` lulus bila frontend tersentuh;
- `npm run build` lulus bila asset/UI tersentuh;
- README/kontrak diperbarui;
- commit batch dibuat;
- push ditunda sampai review eksplisit.
