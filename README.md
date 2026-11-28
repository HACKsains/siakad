<div align="center">

  # 🏛️ ILMUNA SIAKAD
  ### Sistem Informasi Akademik, Administrasi Sekolah, Absensi Harian & Pembayaran GSM (Gerakan Sekolah Mengaji)
  **100% Satu Tema Lumina Gold & Sentuhan Nusantara — Terintegrasi Penuh dengan Ilmuna Learn (LMS) & Margo One SSO**

  <p align="center">
    <img src="https://img.shields.io/badge/Backend-PHP%208.2%2B%20Native-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+ Native" />
    <img src="https://img.shields.io/badge/Database-MySQL%20InnoDB%20(uofruaju__siakad__ilmuna)-4479A1?style=for-the-badge&logo=mysql&logoColor=white" alt="MySQL Mandiri" />
    <img src="https://img.shields.io/badge/Tema-100%25%20Identik%20Lumina%20Gold-0D7A87?style=for-the-badge&logo=palette&logoColor=white" alt="Lumina Gold" />
    <img src="https://img.shields.io/badge/Keuangan-Pembayaran%20GSM%20Bulanan-F59E0B?style=for-the-badge&logo=cashapp&logoColor=white" alt="Pembayaran GSM" />
    <img src="https://img.shields.io/badge/Notifikasi-Gmail%20Auto--Alert%20%26%20Mutasi-DC2626?style=for-the-badge&logo=gmail&logoColor=white" alt="Notifikasi Gmail" />
    <img src="https://img.shields.io/badge/SSO%20%26%20LMS-Margo%20One%20%2B%20Ilmuna%20Learn-1D3B5E?style=for-the-badge&logo=auth0&logoColor=white" alt="SSO & LMS Sync" />
  </p>

</div>

---

## 📑 Daftar Dokumen Resmi (`C:\laragon\www\siakad`)

| Dokumen | Fungsi |
|---|---|
| [`README.md`](README.md) | Single Source of Truth fitur, standar UI (identik Learn), dan alur bisnis SIAKAD |
| [`SIAKAD_BLUEPRINT.md`](SIAKAD_BLUEPRINT.md) | Arsitektur integrasi SSO + Learn + SIAKAD, alur pembayaran GSM, & mesin email Gmail |
| [`DATABASE_SCHEMA.sql`](DATABASE_SCHEMA.sql) | Skema lengkap 21 tabel database mandiri `uofruaju_siakad_ilmuna` (InnoDB, `utf8mb4`) |
| [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md) | Struktur direktori & rencana eksekusi bertahap Fase 1–7 beserta checklist verifikasi |
| [`PROMPT_AWAL.md`](PROMPT_AWAL.md) | Prompt awal siap pakai untuk langsung membangun aplikasi di sesi baru |

---

## 1. 🎯 Ruang Lingkup & Pembagian Peran Ekosistem Ilmuna

Agar ekosistem tetap bersih, modular, dan cepat:
- **Margo One SSO (`C:\laragon\www\SSO`)** → Pusat identitas akun, login tunggal (*Single Sign-On*), dan manajemen sesi global.
- **Ilmuna Learn (`C:\laragon\www\learn`)** → **LMS Pembelajaran** (Materi, Modul Ajar, Prota/Prosem, Tugas, Proyek P5, CBT Exam Browser, Absensi per Mapel, Catatan Pelanggaran BK).
- **Ilmuna SIAKAD (`C:\laragon\www\siakad`)** → **Administrasi Akademik & Keuangan Sekolah** (Database Mandiri `uofruaju_siakad_ilmuna`, dengan **Master Data 100% ditarik dari LMS Ilmuna Learn**: Identitas/Nama Sekolah, Kelas, Guru, Siswa, Orang Tua Multi-Anak, & Nilai):
  1. **Pembayaran GSM (Gerakan Sekolah Mengaji) Bulanan** — mendukung **Cash/Tunai di Sekolah** maupun **Bayar Online via Web terhubung Payment Gateway** (QRIS / Virtual Account / E-Wallet dengan Webhook Auto-Lunas) + Notifikasi & Mutasi Gmail Otomatis.
  2. **Absensi Harian Sekolah** (Gerbang / Piket / Wali Kelas — bukan absensi per mapel).
  3. **Integrasi Nilai & E-Rapor Resmi** (tarik nilai akhir dari LMS Learn + absensi harian + ekstrakurikuler + catatan wali kelas + kenaikan kelas).
  4. **Administrasi Kesiswaan & Tata Usaha** (Buku Induk, Mutasi Siswa, Kenaikan Kelas Massal, Surat Menyurat, Sinkronisasi Master Data dari Learn & SSO).

---

## 2. 🕌 Fitur Utama 1: Pembayaran GSM (Gerakan Sekolah Mengaji) Bulanan

Dirancang khusus agar transparan bagi **Orang Tua / Wali** dan mudah dipantau oleh **Admin / Bendahara**:

### A. Panel Admin / Bendahara
1. **Pengaturan Nominal Tarif GSM (`gsm_tarif`):**
   - Admin menetapkan nominal iuran GSM per bulan (misal Rp 50.000/bulan) per Tahun Pelajaran — bisa berlaku umum, berbeda per tingkat/kelas, atau diberi **keringanan/beasiswa** (potongan Rp / 100% gratis yatim/dhuafa) per siswa.
   - Admin mengatur **tanggal jatuh tempo bulanan** (misal setiap tanggal 10), kredensial **Payment Gateway** (Midtrans / Xendit / Tripay / Duitku — mode Sandbox/Production), serta template pesan email.
2. **Generate Tagihan Bulanan Otomatis (`gsm_tagihan`):**
   - Sekali klik untuk menerbitkan tagihan 1 bulan atau 12 bulan (Juli–Juni) bagi seluruh siswa aktif.
3. **Matriks Monitoring Pembayaran (Siapa Sudah Bayar & Siapa Belum):**
   - Tabel matriks **Siswa × 12 Bulan** dengan filter Kelas, Bulan, Status (`Lunas`, `Menunggu Pembayaran / Verifikasi`, `Belum Bayar`, `Jatuh Tempo`), dan pencarian instan.
   - Aksi cepat Admin: **Catat Bayar Cash / Tunai** (langsung lunas + catat mutasi + kirim bukti Gmail), pantau status transaksi **Payment Gateway** (Auto-Lunas via Webhook), **Kirim Ulang Pengingat Gmail**, **Cetak Kuitansi PDF**, dan **Ekspor Rekap & Mutasi Kas Excel (`.xlsx`) Lumina Gold**.
4. **Buku Mutasi Kas GSM (`gsm_mutasi_kas`):**
   - Mencatat setiap transaksi masuk secara kronologis (kode mutasi unik `GSM-YYYYMM-XXXX`, metode bayar Cash/Tunai maupun Payment Gateway QRIS/VA/E-Wallet, saldo akumulasi bulanan & tahunan).

### B. Portal Orang Tua / Wali (Multi-Anak)
- Mendukung **1 Orang Tua dengan 2+ anak** di sekolah yang sama (sinkron 100% dari `orang_tua_siswa` Ilmuna Learn).
- Menampilkan ringkasan status GSM tiap anak (Bulan Lunas, Bulan Belum Bayar, Total Tagihan).
- Orang Tua dapat **membayar langsung secara online lewat web** melalui **Payment Gateway** (QRIS, Virtual Account Bank, E-Wallet) — begitu pembayaran selesai, webhook otomatis melunaskan tagihan tanpa menunggu verifikasi manual — atau membayar **Cash/Tunai** ke sekolah, lalu memantau **riwayat mutasi pembayaran** serta **mengunduh kuitansi PDF resmi** berstempel & ber-QR verifikasi.

### C. Notifikasi Gmail Otomatis (Google Apps Script Relay + SMTP Fallback)
Menggunakan mesin pengiriman email teruji dari ekosistem Ilmuna (`ILMUNA_GOOGLE_RELAY_URL` + fallback SMTP `mail.ilmuna.my.id`):
1. **Pengingat Waktunya Bayar GSM (H-3, Hari-H Jatuh Tempo, & Tunggakan):**
   - Dikirim otomatis ke `orang_tua.email_gmail` berisi rincian nama anak, bulan tagihan, nominal Rp, batas waktu, info rekening/QRIS, dan tombol langsung ke Portal Orang Tua SIAKAD.
2. **Konfirmasi Sudah Bayar & Bukti Mutasi (Real-Time saat Lunas):**
   - Begitu Admin mencatat pembayaran tunai atau menyetujui bukti transfer, sistem langsung mengirim **Email Mutasi & Bukti Pembayaran Lunas** ke Gmail Orang Tua (No. Referensi Mutasi, Nama Anak, Bulan GSM, Nominal, Tanggal/Jam Verifikasi, Petugas, dan ringkasan sisa bulan).
3. **Laporan Ringkasan Mutasi Harian/Bulanan** untuk Admin/Bendahara.

---

## 3. 📅 Fitur Utama 2: Absensi Harian Sekolah (Kiosk Scan QR / USB / RFID / ACS) & Kartu Pelajar B5

Berbeda dengan absensi per mata pelajaran di LMS Learn, SIAKAD mencatat **kehadiran harian resmi sekolah** (Check-in & Check-out) berbasis **NISN, NIS, dan RFID UID** yang termonitor *real-time* oleh **Admin** dan **Orang Tua (Multi-Anak)**:

### A. Kiosk Scanner Presensi Multi-Mode (`scan.php`)
Diadaptasi penuh dari arsitektur `ScanPage` modern ke **PHP 8.2+ Native + Vanilla JS ES6** dengan **100% tema Lumina Gold & Nusantara**:
1. **4 Mode Scanner Terpadu (Multi-Input):**
   - **QR Code Kamera** (Kamera HP/Laptop via `html5-qrcode`).
   - **USB Barcode / QR External Scanner** (keyboard-wedge input).
   - **RFID Card Reader** (HID keyboard / Web Serial berbasis `siakad_siswa.rfid_uid`).
   - **ACS ACR122U NFC/RFID Reader** (WebUSB / local bridge).
   - Fallback manual: input cepat **Wali Kelas / Guru Piket** & **GPS Mandiri**.
2. **Antarmuka Split-Panel Kiosk Interaktif:**
   - **Panel Kiri:** Jam Digital *real-time*, badge mode aktif (`CHECK-IN` / `CHECK-OUT` / `TUTUP`), informasi jendela waktu aktif, latar animasi gelombang & partikel canvas bertema Lumina Gold.
   - **Panel Kanan:** Kartu statistik langsung (**Check-in**, **Check-out**, **Terlambat**, **Total Siswa**), tombol aksi cepat (**Scan QR Code**, **Scanner External / RFID / ACS**), indikator status perangkat (**RFID Scanner**, **ACS Reader**), feed **Aktivitas Terkini** (auto-refresh 30 detik), tombol ke Dashboard, serta **Modal Logout Terproteksi Password/PIN** (agar siswa di gerbang tidak bisa menutup kiosk).
3. **Engine Audio & Text-to-Speech (TTS Bahasa Indonesia):**
   - **Sequence Welcome 1x/Hari:** Musik/chime sambutan diputar lebih dulu, lalu dilanjutkan TTS `"Selamat datang di sistem presensi digital"`.
   - **Pengumuman Batas Waktu Otomatis (1x/Hari):** Suara + TTS otomatis berbunyi saat jam menyentuh 6 titik batas waktu (`CHECKIN_START`, `LATE_THRESHOLD`, `CHECKIN_END`, `CHECKOUT_START`, `CHECKOUT_END`, `SPECIAL_CHECKOUT_END`).
   - **Suara Aksi & Umpan Balik:** Beep scan, sukses (`"Terima kasih, presensi berhasil"`), terlambat (`"Anda terlambat"`), duplikat (`"Anda sudah melakukan presensi hari ini"`), pergantian mode (`"Sistem beralih ke mode check in / check out"`), dan peringatan error.
   - **Auto-Reset 24 Jam & Anti-Spam:** Reset otomatis `localStorage` audio/aktivitas setiap pergantian hari, pencegahan scan ganda per hari/tipe, dan *cooldown* anti double-tap 60 detik.
4. **Alur Wajib Cetak Surat Izin Terlambat:**
   - Jika siswa melakukan Check-in melewati `late_threshold_time`, kiosk menampilkan **Modal Konfirmasi Terlambat** yang menampilkan durasi keterlambatan dan **mewajibkan klik "Cetak Surat Izin Masuk"** (`api/print-late-slip.php` berisi NIS, Nama, Kelas, Durasi Terlambat, Alamat) sebelum tombol **"Konfirmasi & Simpan Presensi"** aktif.

### B. Pengaturan Batas Waktu Absensi Terpisah (`dashboard/admin/absensi-waktu.php`)
- Admin dapat mengatur secara dinamis di tabel `absensi_waktu_config`:
  - `checkin_start_time`, `late_threshold_time`, `checkin_end_time`
  - `checkout_start_time`, `checkout_end_time`, `special_checkout_end_time`
  - Toggle **TTS Suara**, **Welcome Music**, **Wajib Cetak Surat Terlambat**, durasi *cooldown*, dan **PIN/Password Logout Kiosk**.

### C. Cetak Kartu Pelajar Berbasis NISN & NIS — Ukuran Kertas B5 + Pengaturan Ukuran Kartu Terpisah
- **Cetak Per Siswa atau Massal per Kelas (`dashboard/admin/kartu-pelajar.php`):**
  - Default dicetak pada kertas ukuran **B5 (`176 × 250 mm`)** dengan tata letak grid otomatis presisi tinggi.
  - Setiap kartu memuat: Foto Siswa, Nama, Kelas, **NIS & NISN**, **QR Code** (isi payload dapat dipilih: `NISN`, `NIS`, atau `NISN|NIS`), **Barcode 1D**, dan label/ikon **RFID Ready** bila `rfid_uid` sudah ditautkan.
- **Halaman Pengaturan Ukuran Kartu Terpisah (`dashboard/admin/kartu-setting.php` → tabel `kartu_pelajar_config`):**
  - Pengaturan ukuran kartu dipisah dari halaman cetak sehingga Admin bebas menyesuaikan: ukuran kertas (`B5` / `A4` / `CR80`), orientasi, **lebar & tinggi kartu dalam mm** (default `85.6 × 54.0 mm`), margin tepi, jarak antar kartu (`gap X/Y`), elemen yang ditampilkan, hingga warna aksen Lumina Gold.

### D. Manajemen & Penulisan Kartu RFID 13.56MHz (`dashboard/admin/rfid-management.php`)
Diadaptasi penuh dari komponen `RFIDManagement` + `ACR122UManager` ke **PHP Native + Vanilla ES6** bertema Lumina Gold:
- **Koneksi Langsung ACS ACR122U via WebUSB (`assets/js/siakad-acr122u.js`):** Mendukung koneksi USB langsung dari Chrome/Edge (`Vendor ID 0x072F`, `Product ID 0x2200`) untuk kartu **MIFARE Classic 1K/4K (ISO 14443 Type A)** — lengkap dengan baca firmware, status kartu, kontrol LED & Buzzer, autentikasi blok, baca UID, serta tulis + verifikasi blok data kartu.
- **Modal Mapping & Tulis RFID 2-Kolom:**
  - Kolom kiri: Info Siswa (Nama, Kelas, NIS, NISN), Nomor RFID (otomatis dari deteksi UID / auto-generate 10–14 digit / input manual), dan catatan opsional.
  - Kolom kanan: Panel koneksi **ACR122U**, **Deteksi Kartu RFID** (cek kompatibilitas), dan **Progress Penulisan 7-Tahap** (*Inisialisasi → Deteksi → Autentikasi → Enkripsi → Penulisan → Verifikasi → Selesai*, retry maksimal 3x, dukungan mode simulasi bila reader belum terpasang).
- **Tabel Mapping Siswa & Audit (`rfid_mappings`):** Pencarian instan, filter kelas, status `Terdaftar`/`Belum Ada`, edit/hapus mapping (otomatis sinkron dengan `siakad_siswa.rfid_uid` dan mencatat `last_used_at` saat scan di kiosk).

### E. Monitoring Real-Time Admin, Orang Tua & Sinkron E-Rapor
- **Admin & Piket:** Rekap harian/bulanan, filter kelas/status (`H`/`T`/`I`/`S`/`A`), riwayat surat terlambat, dan ekspor Excel (`.xlsx`).
- **Portal Orang Tua (Multi-Anak):** Memantau langsung jam masuk, jam pulang, status terlambat, dan rekap kehadiran bulanan tiap anak.
- **E-Rapor SIAKAD:** Otomatis mengisi kolom ketidakhadiran (`Sakit`, `Izin`, `Alpa`) pada semester berjalan.

---

## 4. 🎓 Fitur Utama 3: Integrasi Nilai LMS, E-Rapor & Administrasi

1. **Sinkronisasi Nilai dari Ilmuna Learn (`erapor_nilai_sync`):**
   - Menarik nilai akhir per mata pelajaran (Kognitif, Afektif 70/30 BK, Psikomotorik, Predikat, Status KKTP) dari `rekap_nilai_siswa_mapel` di Ilmuna Learn secara aman via API HMAC-SHA256.
2. **E-Rapor & Leger Kelas:**
   - Menggabungkan Nilai Mapel (dari Learn) + Absensi Harian (dari SIAKAD) + Ekstrakurikuler + Prestasi + Catatan Wali Kelas + Keputusan Kenaikan Kelas.
   - Ekspor **Leger Nilai Excel (`.xlsx`)** dan **Cetak E-Rapor Resmi PDF / Print-to-PDF**.
3. **Administrasi Kesiswaan:**
   - **Buku Induk Siswa**, **Mutasi Siswa** (Masuk, Pindah, Keluar, Lulus), **Kenaikan Kelas Massal** antar Tahun Pelajaran, dan **Cetak Surat Keterangan Resmi** (Surat Aktif Siswa, Surat Pindah, Surat Panggilan Orang Tua).

---

## 5. 🎨 Standar Desain WAJIB (100% Satu Tema & Persis dengan Ilmuna Learn)

Seluruh halaman `C:\laragon\www\siakad` **WAJIB** mengikuti 100% aturan di `C:\laragon\www\learn\README.md`:
1. **Palet Warna Lumina Gold & Sentuhan Nusantara:**
   - Primary Navy `#1D3B5E`, Teal `#0D7A87`, Sky `#52B2DC`, Accent Gold `#F59E0B` / `#D97706`, Emerald `#10B981`.
   - Watermark **Gunungan Wayang** (`assets/img/gunungan.png`) & tekstur **Batik Kawung** halus pada tabel, modal, dan alert.
2. **Komponen Global Wajib (Dilarang Buat Sendiri / Pakai Bawaan Browser):**
   - Alert/Toast/Confirm: **`window.Ilmuna`** (`assets/js/alert.js`) — dilarang `alert()`, `confirm()`, `prompt()`.
   - Popup Modal: **`includes/modal-template.php`** + **Global Vertical Scrollbar** (`overflow-y: scroll` pada semua modal body / form modal di desktop & mobile).
   - Kalender & Tanggal: **`includes/calendar-template.php`** (`data-ilm-calendar="date|datetime"`).
   - Tabel & Paginasi: **`includes/table-template.php`** (Dual-View Kartu/Tabel + Mobile Card Stack).
   - Ikon: **100% Iconify Solar Icons (`solar:*-bold`)**.
3. **Filosofi Data-First & Zero Page Reload:**
   - Tanpa Hero/Judul Besar di halaman data; langsung ke Segmented Tabs (ala `curriculum.php`), Filter Toolbar (ala `assessment-access.php`), dan Data Container.
   - 100% AJAX `fetch()` dengan header `X-Requested-With: XMLHttpRequest`, Clean URL tanpa `.php`, dan bypass Guardian Dome untuk endpoint API/Export.
   - Ultra-Responsive Mobile (`360px+`) & Logo Anti-Download.
