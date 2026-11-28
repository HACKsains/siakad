# 🚀 PROMPT AWAL — PEMBANGUNAN ILMUNA SIAKAD (PHP NATIVE)

Salin dan tempel prompt di bawah ini di sesi baru pada workspace `C:\laragon\www\siakad`:

---

```text
Kamu adalah Senior Full-Stack PHP Engineer yang akan membangun aplikasi **Ilmuna SIAKAD** di direktori `C:\laragon\www\siakad` menggunakan **PHP 8.2+ Native** (PDO MySQL, database mandiri `uofruaju_siakad_ilmuna`), dengan tampilan **100% SATU TEMA & PERSIS** dengan **Ilmuna Learn (`C:\laragon\www\learn`)** serta terintegrasi penuh ke **Ilmuna Learn (LMS)** dan **Margo One SSO (`C:\laragon\www\SSO`)**.

### 1. WAJIB BACA TERLEBIH DAHULU (Single Source of Truth)
Sebelum menulis kode, baca dokumen blueprint berikut secara menyeluruh:
1. `C:\laragon\www\siakad\README.md`
2. `C:\laragon\www\siakad\SIAKAD_BLUEPRINT.md`
3. `C:\laragon\www\siakad\DATABASE_SCHEMA.sql`
4. `C:\laragon\www\siakad\IMPLEMENTATION_PLAN.md`
5. `C:\laragon\www\learn\README.md` (rujukan mutlak tema Lumina Gold & Nusantara Touch).

### 2. SYARAT MUTLAK ARSITEKTUR, TEMA & FITUR
- **100% 1 Tema Identik Ilmuna Learn:** Salin dan gunakan `lumina-lms.css`, `ilmuna-unified-responsive.css` (termasuk global vertical scrollbar pada semua popup modal), `alert.js` (`window.Ilmuna`), `modal-template.php`, `calendar-template.php`, `table-template.php`, Iconify Solar Icons (`solar:*`), Data-First (Zero Title/Hero), 100% AJAX Zero Page Reload, Ultra-Responsive Mobile (`360px+`), dan Logo Anti-Download.
- **Database Mandiri (`uofruaju_siakad_ilmuna`):** Jalankan `DATABASE_SCHEMA.sql` (21 tabel) di MySQL lokal Laragon. Gunakan PDO native prepared statements (`ATTR_EMULATE_PREPARES => false`) dengan parameter unik (anti `SQLSTATE[HY093]`).
- **Master Data 100% dari LMS Ilmuna Learn & SSO:** Nama/identitas sekolah (`identitas_sekolah`), akun multi-role (`admin`, `bendahara`, `wali_kelas`, `guru`, `guru_bk`, `orang_tua`, `siswa`), kelas, guru, siswa (termasuk `rfid_uid` & foto), orang tua + relasi multi-anak (`orang_tua_siswa`), dan rekap nilai mapel semuanya disinkronkan langsung dari Ilmuna Learn (tanpa input ulang manual di SIAKAD).
- **Pembayaran GSM (Gerakan Sekolah Mengaji) Bulanan — Cash & Payment Gateway:**
  - Admin menentukan nominal tarif GSM per bulan, tanggal jatuh tempo, pengaturan **Payment Gateway** (adapter pluggable Midtrans / Xendit / Tripay / Duitku — Sandbox/Production), dan potongan/beasiswa per siswa.
  - Admin memantau matriks 12 bulan × siswa (siapa sudah bayar, menunggu pembayaran, belum bayar, jatuh tempo), **Catat Bayar Cash / Tunai** di sekolah, pantau status transaksi **Payment Gateway**, buku mutasi kas, kuitansi PDF, dan ekspor Excel (`.xlsx`) Lumina Gold.
  - Orang Tua (Multi-Anak) melihat tagihan GSM per bulan, klik **Bayar Online lewat Web (Payment Gateway: QRIS / Virtual Account / E-Wallet)** yang otomatis lunas via **Webhook (`api/payment-webhook.php`)**, lihat riwayat mutasi, dan unduh kuitansi.
  - **Notifikasi Gmail Otomatis** (Google Apps Script Relay + Fallback SMTP cPanel): pengingat waktunya bayar (H-3 & jatuh tempo) + email bukti mutasi otomatis saat lunas (baik Cash maupun Payment Gateway).
- **Absensi Harian Sekolah (Kiosk Scanner Multi-Mode) & Kartu Pelajar B5:**
  - **Kiosk Scanner (`scan.php`):** Split-panel UI bertema Lumina Gold dengan dukungan **QR Kamera (`html5-qrcode`)**, **USB Barcode External**, **RFID Card Reader**, dan **ACS ACR122U** berbasis **NISN / NIS / RFID UID**; 6 batas waktu dinamis (`absensi_waktu_config`) dengan auto-switch `CHECK-IN ↔ CHECK-OUT`; **Audio & TTS Bahasa Indonesia** (welcome chime→TTS 1x/hari, pengumuman batas waktu, sukses/terlambat/duplikat, auto-reset 24 jam); **Modal Terlambat wajib cetak Surat Izin Masuk** (`api/print-late-slip.php`); feed Aktivitas Terkini; dan **Logout Kiosk terproteksi Password/PIN**.
  - **Manajemen & Penulisan Kartu RFID 13.56MHz (`dashboard/admin/rfid-management.php`):** Driver WebUSB **ACS ACR122U** (`assets/js/siakad-acr122u.js`, VID `0x072F` / PID `0x2200`) untuk koneksi langsung reader, deteksi UID kartu MIFARE Classic, kontrol LED/Buzzer, progress penulisan 7-tahap + verifikasi blok data, serta CRUD `rfid_mappings` (`api/rfid-mapping.php`) yang otomatis sinkron ke `siakad_siswa.rfid_uid`.
  - **Cetak Kartu Pelajar B5 & Setting Terpisah:** Cetak kartu siswa berbasis NISN & NIS pada kertas **B5** (`dashboard/admin/kartu-pelajar.php`) dengan halaman **pengaturan ukuran kertas & dimensi kartu terpisah** (`dashboard/admin/kartu-setting.php` → `kartu_pelajar_config`).
  - Record absen harian termonitor *real-time* oleh **Admin** & **Orang Tua (Multi-Anak)** serta otomatis masuk ke rekap ketidakhadiran **E-Rapor**.
- **Nilai & E-Rapor + Administrasi Kesiswaan:** Integrasi nilai akhir dari LMS Learn + Leger + E-Rapor + Buku Induk + Mutasi Siswa + Kenaikan Kelas Massal.

### 3. POLA EKSEKUSI
1. Kerjakan bertahap mengikuti **Fase 1 → Fase 7** di `IMPLEMENTATION_PLAN.md`.
2. Verifikasi `php -l` pada setiap file yang dibuat dan uji fungsional ke MySQL lokal sebelum lanjut ke fase berikutnya.
3. Laporkan progres secara ringkas dalam Bahasa Indonesia pada tiap fase.

Silakan baca keempat dokumen blueprint di `C:\laragon\www\siakad\` sekarang, lalu langsung mulai eksekusi **Fase 1 (Fondasi Sistem, Salin Aset 1-Tema Learn, & Migrasi Database `uofruaju_siakad_ilmuna`)**.
```
