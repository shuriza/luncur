# Kebijakan Keamanan

Terima kasih telah membantu menjaga Luncur dan penggunanya tetap aman.

## Versi yang didukung

Luncur belum merilis versi bernomor. Perbaikan keamanan hanya diterapkan pada
branch `main` terbaru, jadi instalasi yang menjalankan commit lama perlu
memperbarui ke `main`.

## Melaporkan kerentanan

**Jangan membuka issue, pull request, atau diskusi publik untuk kerentanan.**
Laporkan secara privat melalui GitHub:

1. Buka tab **Security** di repositori ini.
2. Pilih **Report a vulnerability**, atau langsung buka
   <https://github.com/shuriza/luncur/security/advisories/new>.

Sertakan sebanyak mungkin dari hal berikut:

- komponen atau endpoint yang terdampak, dan commit yang Anda uji;
- langkah reproduksi yang dapat diikuti, termasuk payload atau berkas contoh;
- dampak yang Anda buktikan: data, akun, atau proyek apa yang dapat dijangkau;
- konfigurasi yang relevan, misalnya apakah `LUNCUR_CONTENT_URL`,
  `LUNCUR_TRUSTED_PROXIES`, atau `LUNCUR_QUEUE_DEPLOYMENTS` diisi.

## Yang dapat Anda harapkan

Waktu di bawah ini adalah target, bukan jaminan:

- konfirmasi bahwa laporan diterima dalam 7 hari;
- penilaian awal dan rencana perbaikan dalam 14 hari;
- perbaikan di `main` secepat yang dimungkinkan tingkat keparahannya, lalu
  advisory dipublikasikan setelah perbaikan tersedia.

Anda akan dicantumkan sebagai penemu di advisory, kecuali Anda memintanya
tidak.

## Cakupan

Dalam cakupan adalah kode di repositori ini, terutama:

- autentikasi, sesi, token API, serta link berbagi dan pratinjau;
- otorisasi dan isolasi antar-akun serta antar-proyek, termasuk peran anggota;
- isolasi antara konten yang disajikan dan aplikasi (lihat catatan di bawah);
- impor ZIP dan cadangan, penyimpanan, serta kuota;
- webhook keluar (SSRF) dan verifikasi domain kustom;
- verifikasi tanda tangan webhook billing dan callback pembayaran.

**Catatan tentang konten yang diunggah.** Luncur adalah hosting situs statis,
jadi HTML dan JavaScript milik pengguna memang dijalankan. Skrip yang berjalan
di dalam situs yang disajikan bukan kerentanan dengan sendirinya. Kerentanan
terjadi bila konten itu dapat keluar dari sandbox: membaca cookie, sesi, atau
penyimpanan aplikasi, bertindak atas nama pengguna yang sedang masuk, atau
menjangkau proyek lain. Model isolasinya dijelaskan di
[Batas dan keamanan](README.md#batas-dan-keamanan).

Di luar cakupan:

- kerentanan yang sudah diumumkan publik pada dependensi pihak ketiga, kecuali
  Anda menunjukkan cara mengeksploitasinya lewat Luncur;
- temuan yang memerlukan akses server atau akses operator, atau konfigurasi
  yang bertentangan dengan [Kesiapan produksi](README.md#kesiapan-produksi),
  misalnya `APP_DEBUG=true` di produksi; nilai bawaan yang tidak aman tetap
  termasuk dalam cakupan;
- serangan volumetrik atau DoS, rekayasa sosial, dan self-XSS;
- header atau praktik terbaik yang tidak dipasang tanpa dampak yang dapat
  dibuktikan;
- akun dan kata sandi demo yang didokumentasikan untuk instalasi lokal;
- instalasi Luncur milik pihak lain; laporkan ke pengelolanya.

## Pengujian dengan itikad baik

Uji pada instalasi lokal milik Anda sendiri. Jangan mengakses, mengubah, atau
menghapus data orang lain, jangan mengganggu ketersediaan layanan, dan beri
waktu yang wajar untuk perbaikan sebelum mengungkap detailnya. Laporan yang
dibuat dengan itikad baik sesuai pedoman ini tidak akan dipermasalahkan.

## Untuk operator

Sebelum membuka instalasi ke publik, jalankan `php artisan luncur:doctor` dan
ikuti [Kesiapan produksi](README.md#kesiapan-produksi). Bila memungkinkan,
sajikan konten pengguna dari origin terpisah dengan `LUNCUR_CONTENT_URL`.

---

## English

Please do not report security issues in public issues, pull requests, or
discussions. Report them privately through GitHub's **Report a vulnerability**
form at <https://github.com/shuriza/luncur/security/advisories/new>, and include
the affected component, the commit you tested, reproduction steps, and the
impact you demonstrated. Only the latest `main` branch receives security
fixes.

Luncur hosts static sites, so scripts in uploaded content are expected to run.
A finding is in scope when uploaded content escapes the sandbox and reaches the
application's cookies, session, or storage, acts as the signed-in user, or
reaches another project.
