# 🏛️ SIAKAD BLUEPRINT — ARSITEKTUR INTEGRASI, GSM & NOTIFIKASI GMAIL

Dokumen teknis mendalam untuk **Ilmuna SIAKAD (`C:\laragon\www\siakad`)** yang beroperasi dengan database mandiri (`uofruaju_siakad_ilmuna`) dan terhubung mulus dengan **Margo One SSO (`C:\laragon\www\SSO`)** serta **Ilmuna Learn (`C:\laragon\www\learn`)**.

---

## 1. 🔗 Arsitektur Ekosistem 3-Aplikasi (Shared Identity, Isolated Databases)

```mermaid
flowchart TB
    SSO["Margo One SSO\n(C:\\laragon\\www\\SSO)\nDB: uofruaju_margo_sso"]
    LEARN["Ilmuna Learn — LMS\n(C:\\laragon\\www\\learn)\nDB: uofruaju_learn_ilmuna"]
    SIAKAD["Ilmuna SIAKAD — Administrasi & GSM\n(C:\\laragon\\www\\siakad)\nDB: uofruaju_siakad_ilmuna"]
    GMAIL["Google Apps Script Relay\n+ Fallback SMTP cPanel\n(Notifikasi Gmail Orang Tua)"]

    SSO <-->|"OAuth2 / OIDC + JWT\nSingle Sign-On & Multi-Role"| LEARN
    SSO <-->|"OAuth2 / OIDC + JWT\nSingle Sign-On & Multi-Role"| SIAKAD
    LEARN <-->|"Signed REST API (HMAC-SHA256)\nSync Siswa, Ortu, Guru, Kelas & Nilai"| SIAKAD
    SIAKAD -->|"Pengingat Jatuh Tempo GSM\n& Bukti Mutasi Lunas"| GMAIL
```

### Prinsip Sinkronisasi Data (Single Source of Truth — Master Data 100% dari LMS)
| Data | Sumber Utama | Arah Sinkronisasi ke SIAKAD |
|---|---|---|
| Akun & Role (`admin`, `guru`, `guru_bk`, `orang_tua`, `siswa`) | Margo One SSO + Ilmuna Learn | Auto-provision saat login SSO + tombol **Sinkron Master Sekarang** di Admin SIAKAD |
| **Identitas & Nama Sekolah** (`identitas_sekolah`: nama sekolah, NPSN, alamat, logo, kepala sekolah, TP/Semester) | **Ilmuna Learn (`uofruaju_learn_ilmuna`)** | 100% sinkron *read-only* dari LMS ke `siakad_sekolah` (tidak diinput ulang di SIAKAD) |
| **Master Kelas, Guru, Siswa, Orang Tua, Relasi Multi-Anak (`orang_tua_siswa`)** | **Ilmuna Learn (`uofruaju_learn_ilmuna`)** | Sinkronisasi *upsert* otomatis ke tabel lokal `siakad_*` via `learn_id` (HMAC API / Cron) |
| Nilai Akhir Mapel (Kognitif, Afektif BK, Psikomotorik) | Ilmuna Learn (`rekap_nilai_siswa_mapel`) | Tarik per kelas/semester ke `erapor_nilai_sync` untuk Leger & E-Rapor |
| Pembayaran GSM (Cash & Payment Gateway), Tarif, Tagihan, Mutasi Kas, Absensi Harian, Kartu Pelajar, Buku Induk | **Ilmuna SIAKAD (`uofruaju_siakad_ilmuna`)** | Dikelola penuh secara mandiri di SIAKAD |

---

## 2. 💳 State Machine Pembayaran GSM (Cash & Online Payment Gateway)

```mermaid
stateDiagram-v2
    [*] --> Belum_Bayar : Admin Generate Tagihan Bulanan
    Belum_Bayar --> Jatuh_Tempo : Lewat Tanggal Jatuh Tempo (Cron H+1)
    Belum_Bayar --> Menunggu_Gateway : Ortu Klik Bayar Online (Payment Gateway)
    Jatuh_Tempo --> Menunggu_Gateway : Ortu Klik Bayar Online (Payment Gateway)
    Menunggu_Gateway --> Lunas : Webhook Gateway Terverifikasi (Settlement/Paid)
    Menunggu_Gateway --> Belum_Bayar : Invoice Gateway Kadaluarsa / Dibatalkan
    Belum_Bayar --> Lunas : Admin Catat Bayar Cash / Tunai di Sekolah
    Jatuh_Tempo --> Lunas : Admin Catat Bayar Cash / Tunai di Sekolah
    Lunas --> [*] : Catat Mutasi Kas + Kirim Kuitansi & Mutasi ke Gmail Ortu
```

### Aturan Bisnis GSM & Payment Gateway:
1. **2 Jalur Pembayaran Resmi (Cash & Online Payment Gateway):**
   - **Cash / Tunai di Sekolah:** Admin/Bendahara memilih siswa & bulan tagihan → klik *Catat Bayar Tunai* → status langsung `lunas`, tercatat di `gsm_mutasi_kas`, dan email bukti mutasi otomatis terkirim ke Gmail Orang Tua.
   - **Online lewat Web (Payment Gateway Pluggable):** Mendukung adapter **Midtrans / Xendit / Tripay / Duitku** (`includes/payment-gateway.php`). Saat Orang Tua klik *Bayar Online*, endpoint `api/payment-checkout.php` membuat invoice (QRIS / Virtual Account / E-Wallet). Begitu dibayar, Payment Gateway memanggil `api/payment-webhook.php` (validasi signature kriptografis + idempotency `gateway_order_id`) → status otomatis berubah ke `lunas`, saldo `gsm_mutasi_kas` bertambah, dan Gmail bukti mutasi terkirim otomatis tanpa campur tangan admin.
2. **Tarif Fleksibel:**
   - Default per Tahun Pelajaran (misal `Rp 50.000 / bulan`).
   - Override per Kelas (misal kelas XII berbeda) atau **Diskon/Beasiswa per Siswa** (`potongan_nominal` / `keterangan_beasiswa`, misal Yatim 100% gratis → tagihan otomatis Rp 0 / status `Dibebaskan`).
3. **Anti-Duplikasi Tagihan:**
   - `UNIQUE KEY (id_siswa, tahun_pelajaran, bulan_angka, tahun_tagihan)` pada `gsm_tagihan` menjamin 1 siswa tidak pernah ditagih 2 kali pada bulan yang sama.
4. **Kode Mutasi Unik & Audit Trail:**
   - Setiap transaksi `Lunas` (baik Cash maupun Payment Gateway) menghasilkan nomor kuitansi & kode mutasi unik `GSM-YYYYMM-XXXXXX` di `gsm_mutasi_kas` beserta `verified_by` (`Admin` / `Auto-Webhook Gateway`), `verified_at`, `metode_bayar`, dan `saldo_setelah`.

---

## 3. 📧 Arsitektur Notifikasi Gmail Otomatis (Tagihan & Mutasi)

Menggunakan pola pengiriman email berlapis persis seperti `C:\laragon\www\learn\config.php`:
1. **Layer 1 (Utama):** Google Apps Script HTTPS Relay (Port 443, HMAC-SHA256 + Anti-Replay Timestamp/Nonce).
2. **Layer 2 (Fallback Otomatis):** SMTP SSL cPanel (`mail.ilmuna.my.id:465`).

### 4 Jenis Email Resmi SIAKAD (Template HTML Lumina Gold):
1. **`reminder_h_minus_3` (Pengingat H-3 Jatuh Tempo):**
   - Dikirim otomatis oleh `workers/gsm-reminder-cron.php` ke `siakad_orang_tua.email_gmail`.
   - Jika orang tua punya **2+ anak**, tagihan semua anak digabung rapi dalam **1 email ringkas** agar tidak spam!
2. **`reminder_due_date` (Pengingat Hari Jatuh Tempo / Tunggakan):**
   - Dikirim pada tanggal jatuh tempo bagi tagihan yang masih berstatus `belum_bayar`.
3. **`payment_verified_mutasi` (Konfirmasi Sudah Bayar & Bukti Mutasi):**
   - Dikirim seketika (*real-time*) saat Admin menyetujui bukti transfer atau mencatat bayar tunai.
   - Memuat: Kode Mutasi, Nama Anak & Kelas, Bulan GSM, Nominal Dibayar, Metode Pembayaran, Tanggal Verifikasi, serta daftar bulan lain yang masih belum lunas (jika ada).
4. **`payment_rejected` (Pemberitahuan Bukti Transfer Perlu Diperbaiki):**
   - Menginformasikan alasan penolakan dari bendahara agar orang tua dapat mengunggah ulang bukti yang benar.

### Anti-Spam & Idempotency Email:
- Setiap pengiriman dicatat di `gsm_notif_logs` dengan kunci `(id_tagihan, notif_type, sent_date)` agar cron tidak pernah mengirim email ganda pada hari yang sama.

---

## 4. 📷 Arsitektur Kiosk Scanner Presensi (QR / USB / RFID / ACS), Engine Waktu, Audio TTS & Kartu Pelajar B5

Diadaptasi dari arsitektur `ScanPage` modern ke **PHP 8.2+ Native + Vanilla JS ES6** (`scan.php`, `assets/js/siakad-scan-kiosk.js`, `assets/js/siakad-audio-tts.js`, `assets/js/siakad-scanners.js`) agar berjalan super ringan di browser kiosk gerbang sekolah tanpa Node.js build step.

```mermaid
flowchart LR
    INPUT["Input Scanner\n(QR Kamera / USB Barcode /\nRFID Card / ACS ACR122U)"] --> LOOKUP["Lookup Siswa\n(NISN / NIS / rfid_uid)"]
    LOOKUP --> DEDUP{"Sudah Absen\nMode Ini Hari Ini?\n/ Cooldown 60d?"}
    DEDUP -- Ya --> DUP["Toast + Audio/TTS:\nSudah Presensi Hari Ini"]
    DEDUP -- Tidak --> TIME{"Validasi 6 Batas Waktu\n(absensi_waktu_config)"}
    TIME -- Tutup --> CLOSED["Audio Error:\nWaktu Presensi Ditutup"]
    TIME -- "Check-In Terlambat\n(> late_threshold)" --> SLIP["Modal Wajib Cetak\nSurat Izin Terlambat\n(api/print-late-slip.php)"]
    SLIP -- "Setelah Cetak" --> SAVE["Simpan ke absensi_harian\n(api/scan-attendance.php)"]
    TIME -- "Valid Normal /\nCheck-Out" --> SAVE
    SAVE --> FEED["Update Stat Cards + Feed\n+ Audio/TTS Sukses\n+ Monitor Admin & Ortu"]
```

### A. 6 Titik Batas Waktu Dinamis (`absensi_waktu_config`)
Sistem memeriksa waktu setiap menit dan otomatis beralih mode + memicu pengumuman suara TTS 1x/hari (tersimpan di `localStorage` dengan auto-reset otomatis setiap 24 jam / pergantian tanggal):

| Titik Batas Waktu | Contoh Default | Mode | Pengumuman Suara / TTS & Perilaku |
|---|---|---|---|
| `checkin_start_time` | `06:00` | `CHECK-IN` | *"Sistem beralih ke mode CHECK-IN"* (buka presensi masuk) |
| `late_threshold_time` | `07:15` | `CHECK-IN` | *"Perhatian! Waktu terlambat dimulai"* (aktifkan alur surat izin terlambat) |
| `checkin_end_time` | `08:30` | `TUTUP` | *"Check-in ditutup. Menunggu waktu check-out"* |
| `checkout_start_time` | `14:00` | `CHECK-OUT` | *"Sistem beralih ke mode CHECK-OUT"* (buka presensi pulang) |
| `checkout_end_time` | `16:00` | `CHECK-OUT` | *"Check-out normal ditutup. Check-out khusus tersedia"* |
| `special_checkout_end_time` | `17:30` | `TUTUP` | *"Check-out ditutup. Waktu presensi sudah berakhir"* |

### B. Engine Audio & TTS (`assets/js/siakad-audio-tts.js`)
- Memanfaatkan **Web Audio API** (chime/beep instan tanpa latensi jaringan) dan **`window.speechSynthesis`** (`lang = 'id-ID'`).
- **Welcome Sequence (1x/hari):** Memutar musik/chime sambutan terlebih dulu hingga selesai, baru mengucapkan `"Selamat datang di sistem presensi digital"` agar tidak bertabrakan.
- **Auto-Reset 24 Jam:** Saat `lastResetDate !== today`, semua kunci `playedBoundaries_*`, `welcomePlayed_*`, `recentSubmissions`, dan `processedStudents` di `localStorage` dibersihkan otomatis.

### C. Arsitektur Cetak Kartu Pelajar B5 & Pengaturan Ukuran Kartu Terpisah
- Pengaturan disimpan terpisah di **`kartu_pelajar_config`** (diakses lewat `dashboard/admin/kartu-setting.php`):
  - Kertas default **B5 (`176 × 250 mm`)**, mendukung `A4` dan `CR80_SINGLE`.
  - Dimensi kartu diatur terpisah (`card_width_mm × card_height_mm`, default standar ISO `85.6 × 54.0 mm`), lengkap dengan `margin_top_mm`, `margin_left_mm`, `gap_x_mm`, dan `gap_y_mm`.
- Halaman cetak **`dashboard/admin/kartu-pelajar.php`** menghitung otomatis jumlah kolom & baris per lembar B5, merender `@page { size: 176mm 250mm; margin: 0; }` presisi tinggi untuk cetak langsung PDF/printer, lengkap dengan QR Code berbasis **NISN / NIS**, Barcode 1D, foto siswa, dan status **RFID UID**.

### D. Arsitektur Penulisan & Mapping Kartu RFID (`ACR122UManager` WebUSB)
- Halaman **`dashboard/admin/rfid-management.php`** memanfaatkan class **`ACR122UManager`** (`assets/js/siakad-acr122u.js`) berbasis **WebUSB API** (`VID 0x072F / PID 0x2200`):
  1. **Connect & Status:** `GET_FIRMWARE (0xFF 0x00 0x48 0x00 0x00)` & `GET_READER_STATUS (0xFF 0x00 0x20 0x00 0x01 0x00)`.
  2. **Deteksi UID Kartu:** Anti-collision `0xFF 0xCA 0x00 0x00 0x00` + umpan balik LED/Buzzer (`0xFF 0x00 0x40`).
  3. **Tulis & Verifikasi MIFARE Classic:** `LOAD_AUTHENTICATION_KEYS (0xFF 0x82)` → `AUTHENTICATE (0xFF 0x86)` blok 4 → `WRITE_BINARY (0xFF 0xD6)` 16-byte payload terenkripsi → `READ_BINARY (0xFF 0xB0)` verifikasi byte-per-byte.
  4. **Simpan ke MySQL (`api/rfid-mapping.php`):** Menulis ke tabel `rfid_mappings` dan menyinkronkan `siakad_siswa.rfid_uid` agar kartu langsung dikenali oleh `scan.php`.

---

## 5. 🔐 Standar Keamanan & Performa

- **Zero-Trust API Sync (`Learn ↔ SIAKAD`):** Signature `HMAC-SHA256(method + path + timestamp + nonce + sha256(body))`, window 300 detik.
- **PDO Native Prepared Statements 100%:** `PDO::ATTR_EMULATE_PREPARES => false` dan wajib parameter unik (anti `SQLSTATE[HY093]`).
- **Upload Bukti Transfer Aman:** Validasi MIME asli (`finfo`), batas ukuran 3 MB (`jpg/jpeg/png/webp/pdf`), rename acak `gsm_bukti_<uniq>.ext`, simpan di `uploads/gsm_bukti/` dengan `.htaccess` anti-eksekusi PHP.
- **Export Excel (`.xlsx`) & PDF:** Menggunakan engine OpenXML native (persis `learn/dashboard/admin/students-excel.php`) + fallback Print-to-PDF A4 jika headless browser tidak tersedia di server, serta `ILMUNA_SKIP_GD_WAF_INTERSTITIAL` untuk semua endpoint API & unduhan.
