# 🛠️ IMPLEMENTATION PLAN — ILMUNA SIAKAD (PHP NATIVE)

Rencana pembangunan bertahap **Ilmuna SIAKAD** di direktori `C:\laragon\www\siakad` dengan desain **100% satu tema Lumina Gold & Nusantara persis Ilmuna Learn**, database mandiri `uofruaju_siakad_ilmuna`, dan integrasi penuh ke **Ilmuna Learn** + **Margo One SSO**.

---

## 1. 📂 Struktur Direktori Target (`C:\laragon\www\siakad`)

```text
C:\laragon\www\siakad\
├── README.md                          # Blueprint utama SIAKAD
├── SIAKAD_BLUEPRINT.md                # Arsitektur integrasi SSO/Learn, GSM, & Gmail
├── DATABASE_SCHEMA.sql                # Skema 21 tabel MySQL mandiri (uofruaju_siakad_ilmuna)
├── IMPLEMENTATION_PLAN.md             # Rencana kerja Fase 1–7 (dokumen ini)
├── PROMPT_AWAL.md                     # Prompt awal untuk sesi pengerjaan baru
├── .htaccess                          # Clean URL & proteksi direktori sensitif
├── config.php                         # DB mandiri, BASE_URL, SSO OIDC, Learn HMAC API, Gmail Relay/SMTP
├── auth.php                           # Middleware sesi, Margo One SSO login, multi-role switch
├── database.php                       # Singleton PDO + auto-migrasi 21 tabel
├── login.php / logout.php / gateway.php
├── scan.php                           # Kiosk Scanner Presensi Harian (QR / USB / RFID / ACS + TTS + Jam Digital)
│
├── api/
│   ├── scan-attendance.php            # Endpoint AJAX lookup siswa (NISN/NIS/RFID), validasi waktu & simpan presensi
│   ├── print-late-slip.php            # Cetak Surat Izin Masuk Terlambat (wajib sebelum simpan jika telat)
│   ├── rfid-mapping.php               # CRUD Mapping RFID Siswa (GET/POST/PUT/DELETE) sinkron ke siakad_siswa.rfid_uid
│   ├── payment-checkout.php           # Buat invoice / Snap Payment Gateway untuk pembayaran GSM online via web
│   └── payment-webhook.php            # Callback resmi Payment Gateway (verifikasi signature -> Auto-Lunas + Mutasi + Gmail)
│
├── includes/                          # 100% selaras template Learn (1 Tema Lumina Gold)
│   ├── header.php / sidebar.php / footer.php / menu.php
│   ├── modal-template.php             # Universal Popup Modal (+ global vertical scrollbar)
│   ├── calendar-template.php          # Universal Calendar Nusantara
│   ├── table-template.php             # Universal Table & Card Stack
│   ├── mail-engine.php                # Mesin email Gmail (Google Apps Script Relay + SMTP Fallback)
│   ├── payment-gateway.php            # Adapter pluggable Payment Gateway (Midtrans / Xendit / Tripay / Duitku)
│   ├── learn-sync-engine.php          # Sinkronisasi 100% identitas sekolah, kelas, guru, siswa, ortu & nilai dari Learn
│   └── gsm-kuitansi-pdf.php           # Generator Kuitansi GSM & E-Rapor Print-to-PDF
│
├── assets/                            # Salin & selaraskan 100% dari C:\laragon\www\learn\assets
│   ├── css/ (lumina-lms.css, ilmuna-unified-responsive.css)
│   ├── js/
│   │   ├── alert.js                   # window.Ilmuna
│   │   ├── siakad-scan-kiosk.js       # Engine Kiosk Split-Panel, 6 Batas Waktu, 24h Auto-Reset & Modal Terlambat
│   │   ├── siakad-audio-tts.js        # Engine Web Audio API + Text-to-Speech Bahasa Indonesia
│   │   ├── siakad-scanners.js         # Adapter html5-qrcode, USB Barcode, RFID Reader & ACS ACR122U
│   │   └── siakad-acr122u.js          # Driver WebUSB ACS ACR122U (Connect, Detect UID, Write & Verify MIFARE Classic)
│   └── images/ & img/ (logo-learn.png, gunungan.png, logo.ico)
│
├── dashboard/
│   ├── admin/
│   │   ├── index.php                  # Ringkasan eksekutif SIAKAD (GSM, Absensi Harian, Sinkron)
│   │   ├── gsm-tarif.php              # Atur nominal GSM/bulan, jatuh tempo, beasiswa/potongan
│   │   ├── gsm-monitoring.php         # Matriks 12 Bulan x Siswa (Sudah/Belum Bayar), Verifikasi, Bayar Tunai
│   │   ├── gsm-mutasi.php             # Buku Mutasi Kas GSM + Ekspor Excel (.xlsx) & Cetak
│   │   ├── absensi-harian.php         # Monitoring & Rekap Absensi Harian Sekolah (Admin & Piket)
│   │   ├── absensi-waktu.php          # Pengaturan 6 Batas Waktu Kiosk, TTS, Surat Terlambat & PIN Logout
│   │   ├── rfid-management.php        # Manajemen Mapping & Penulisan Kartu RFID (ACS ACR122U WebUSB + Simulasi)
│   │   ├── kartu-pelajar.php          # Cetak Kartu Pelajar NISN/NIS per Siswa & per Kelas (Default B5)
│   │   ├── kartu-setting.php          # Pengaturan Ukuran Kertas (B5/A4) & Dimensi Kartu Terpisah (mm)
│   │   ├── erapor.php                 # Integrasi Nilai LMS + Leger Kelas + Cetak E-Rapor
│   │   ├── buku-induk.php             # Buku Induk Siswa (termasuk tautan RFID UID), Mutasi & Kenaikan Kelas
│   │   └── sync-master.php            # Sinkronisasi 1-klik Master Data & Nilai dari Learn & SSO
│   │
│   ├── wali-kelas/
│   │   ├── absensi-harian.php         # Input cepat absensi harian kelas binaan
│   │   └── erapor-catatan.php         # Catatan wali kelas, ekskul, prestasi & kenaikan kelas
│   │
│   └── orang-tua/
│       ├── index.php                  # Multi-Anak Switcher: Tagihan GSM, Upload Bukti, Mutasi, Kuitansi
│       ├── absensi-harian.php         # Monitoring kehadiran harian anak (jam masuk/pulang)
│       └── erapor.php                 # Pratinjau nilai & E-Rapor anak
│
└── workers/
    └── gsm-reminder-cron.php          # Cron harian (07:00 WIB): kirim email Gmail H-3 & Jatuh Tempo GSM
```

---

## 2. 🗓️ Tahapan Implementasi (7 Fase)

### Fase 1 — Fondasi Sistem, Tema Identik Learn & Database Mandiri
- [ ] Membuat database `uofruaju_siakad_ilmuna` dan mengeksekusi `DATABASE_SCHEMA.sql` (21 tabel + seed awal).
- [ ] Menyalin & menyelaraskan aset inti 1-tema dari `C:\laragon\www\learn` (`lumina-lms.css`, `ilmuna-unified-responsive.css`, `alert.js`, `modal-template.php`, `calendar-template.php`, `table-template.php`, `gunungan.png`).
- [ ] Membangun `config.php`, `database.php`, `auth.php`, `login.php` (terintegrasi Margo One SSO + jalur lokal admin), `gateway.php`, `includes/header.php`, `sidebar.php`, `menu.php`, `footer.php`.

### Fase 2 — Engine Sinkronisasi Master Data 100% dari LMS (SSO & Ilmuna Learn)
- [ ] Menambahkan endpoint sinkronisasi ter-tanda tangan HMAC di `C:\laragon\www\learn\api\siakad-sync.php` (ekspor aman 100% dari LMS: `identitas_sekolah` [nama sekolah, NPSN, alamat, logo, kepsek, TP], `kelas`, `guru`, `siswa`, `orang_tua`, `orang_tua_siswa`, `users`, `rekap_nilai_siswa_mapel`).
- [ ] Membangun `includes/learn-sync-engine.php` & halaman `dashboard/admin/sync-master.php` untuk sinkronisasi 1-klik (upsert tanpa duplikasi) dan mencatat log di `siakad_sync_logs`.
- [ ] Mendaftarkan klien `ilmuna-siakad` di Margo One SSO (`sso_clients`) agar login SSO 1-klik langsung masuk ke SIAKAD sesuai role.

### Fase 3 — Modul Pembayaran GSM (Cash/Tunai & Payment Gateway) Admin & Bendahara
- [ ] Membangun `dashboard/admin/gsm-tarif.php` (atur tarif bulanan umum/per kelas, tanggal jatuh tempo, kredensial **Payment Gateway** [Midtrans/Xendit/Tripay/Duitku, Sandbox/Production], serta potongan/beasiswa per siswa).
- [ ] Membangun `includes/payment-gateway.php`, `api/payment-checkout.php`, dan `api/payment-webhook.php` (verifikasi signature webhook + auto-lunas + catat `gsm_mutasi_kas` + trigger Gmail otomatis).
- [ ] Membangun `dashboard/admin/gsm-monitoring.php`:
  - Generator tagihan bulanan/tahunan (12 bulan).
  - Matriks 12 Bulan × Siswa (filter kelas, bulan, status Lunas/Menunggu Gateway/Belum Bayar/Jatuh Tempo).
  - Modal **Catat Bayar Cash / Tunai** & pantau log transaksi **Payment Gateway** (100% AJAX Zero Page Reload).
- [ ] Membangun `dashboard/admin/gsm-mutasi.php` (Buku Mutasi Kas + Ekspor Excel `.xlsx` Lumina Gold + Cetak Kuitansi PDF).

### Fase 4 — Mesin Notifikasi Gmail Otomatis (Pengingat & Mutasi)
- [ ] Membangun `includes/mail-engine.php` (Google Apps Script Relay + Fallback SMTP cPanel + template email HTML Lumina Gold).
- [ ] Memicu email **Konfirmasi Lunas & Bukti Mutasi** secara otomatis setiap kali pembayaran GSM diverifikasi/dicatat lunas, serta email pemberitahuan jika bukti ditolak.
- [ ] Membangun `workers/gsm-reminder-cron.php` untuk pengiriman otomatis pengingat **H-3** dan **Hari Jatuh Tempo** ke Gmail orang tua (menggabungkan tagihan multi-anak dalam 1 email + dedup via `gsm_notif_logs`).

### Fase 5 — Portal Orang Tua SIAKAD (Multi-Anak)
- [ ] Membangun `dashboard/orang-tua/index.php`:
  - Multi-Anak Switcher (`siakad_orang_tua_siswa`).
  - Kartu ringkasan tagihan GSM per bulan, tombol **Bayar Online (Payment Gateway: QRIS / VA / E-Wallet)**, info pembayaran Cash di sekolah, riwayat mutasi pembayaran, dan unduh **Kuitansi PDF**.
- [ ] Membangun `dashboard/orang-tua/absensi-harian.php` & `dashboard/orang-tua/erapor.php`.

### Fase 6 — Absensi Harian Sekolah (Kiosk Scan QR / USB / RFID / ACS) & Kartu Pelajar B5
- [ ] Membangun **`scan.php`** + **`api/scan-attendance.php`** + **`api/print-late-slip.php`** + modul JS (`siakad-scan-kiosk.js`, `siakad-audio-tts.js`, `siakad-scanners.js`):
  - Split-panel kiosk UI bertema Lumina Gold (Jam Digital, mode `CHECK-IN`/`CHECK-OUT` otomatis, stat cards, hardware status RFID & ACS, feed Aktivitas Terkini auto-refresh 30 detik, dan modal Logout terproteksi Password/PIN).
  - Dukungan penuh **QR Kamera (`html5-qrcode`)**, **USB Barcode External**, **RFID Card Reader**, dan **ACS ACR122U** berbasis **NISN / NIS / RFID UID**.
  - **Engine Audio & TTS Bahasa Indonesia** (welcome chime→TTS 1x/hari, pengumuman 6 batas waktu otomatis, suara sukses/terlambat/duplikat, auto-reset `localStorage` tiap 24 jam, anti double-tap 60 detik).
  - **Modal Siswa Terlambat wajib cetak Surat Izin Masuk** sebelum tombol konfirmasi simpan terbuka.
- [ ] Membangun **`dashboard/admin/rfid-management.php`** + **`api/rfid-mapping.php`** + **`assets/js/siakad-acr122u.js`**:
  - Daftar siswa dengan filter kelas, pencarian instan, status RFID (`Terdaftar`/`Belum Ada`), auto-refresh 30 detik.
  - Driver **WebUSB ACS ACR122U** (`0x072F / 0x2200`): koneksi langsung dari browser, deteksi UID kartu MIFARE Classic, kontrol LED/Buzzer, progress penulisan 7-tahap + verifikasi baca ulang blok 4 (beserta fallback input manual/simulasi), serta CRUD `rfid_mappings` yang otomatis sinkron ke `siakad_siswa.rfid_uid`.
- [ ] Membangun **`dashboard/admin/absensi-waktu.php`** (pengaturan 6 batas waktu, toggle TTS/Welcome/Surat Terlambat, dan PIN logout kiosk).
- [ ] Membangun **`dashboard/admin/kartu-setting.php`** (pengaturan terpisah kertas **B5**/`A4`/`CR80` dan dimensi kartu `width × height` dalam mm, margin, gap, payload QR `NISN`/`NIS`).
- [ ] Membangun **`dashboard/admin/kartu-pelajar.php`** (cetak Kartu Pelajar per siswa & batch per kelas pada kertas B5 siap potong/print).
- [ ] Membangun **`dashboard/admin/absensi-harian.php`** & **`dashboard/wali-kelas/absensi-harian.php`** (monitoring real-time Admin/Piket, input massal cepat, dan ekspor Excel `.xlsx`) + terhubung ke **`dashboard/orang-tua/absensi-harian.php`**.

### Fase 7 — Integrasi Nilai LMS, E-Rapor, Buku Induk & Verifikasi Menyeluruh
- [ ] Membangun `dashboard/admin/erapor.php`, `dashboard/wali-kelas/erapor-catatan.php`, dan `dashboard/admin/buku-induk.php` (Mutasi Siswa & Kenaikan Kelas Massal).
- [ ] Verifikasi menyeluruh:
  1. `php -l` seluruh berkas PHP.
  2. Uji sinkronisasi master data & nilai dari `uofruaju_learn_ilmuna` ke `uofruaju_siakad_ilmuna`.
  3. Uji siklus penuh GSM: atur tarif → generate tagihan → orang tua unggah bukti → admin verifikasi → mutasi kas bertambah → email mutasi terkirim ke Gmail.
  4. Uji tampilan desktop & mobile (`360px+`), modal vertical scrollbar, dan unduh Excel/PDF.
