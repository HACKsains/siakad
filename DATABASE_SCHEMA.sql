-- ==============================================================================
-- ILMUNA SIAKAD — DATABASE SCHEMA MANDIRI (19 TABEL RESMI)
-- Domain  : https://siakad.ilmuna.my.id
-- Database: uofruaju_siakad (Username: uofruaju_siakad | MySQL 8.0+ / MariaDB 10.4+, InnoDB, utf8mb4)
-- Terintegrasi dengan Margo One SSO & Ilmuna Learn (LMS)
-- Catatan: Pengaturan Kartu Pelajar (includes/kartu-pelajar-config.php),
--          Pengaturan PDF E-Rapor & Leger (includes/erapor-pdf-config.php),
--          Pengaturan Struk Termal Terlambat (includes/late-slip-config.php), dan
--          Konstanta & Utilitas Waktu Kiosk (utils/time-utils.php)
--          disimpan langsung di file kode PHP (bukan di database).
-- ==============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ==============================================================================
-- KLASTER 1: IDENTITAS SEKOLAH, PENGATURAN & PENGGUNA (SINKRON SSO & LEARN)
-- ==============================================================================

-- 1. Pengaturan Global SIAKAD (Sinkronisasi, Rekening GSM, Email Relay/SMTP)
CREATE TABLE IF NOT EXISTS `siakad_settings` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key` VARCHAR(80) NOT NULL,
    `setting_value` TEXT NULL DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_siakad_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Profil Identitas Sekolah (100% Sinkron Read-Only dari Ilmuna Learn: identitas_sekolah)
CREATE TABLE IF NOT EXISTS `siakad_sekolah` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `learn_sekolah_id` INT(11) UNSIGNED NOT NULL DEFAULT 1,
    `nama_sekolah` VARCHAR(180) NOT NULL DEFAULT 'Ilmuna Academy',
    `npsn` VARCHAR(30) NULL DEFAULT NULL,
    `alamat` TEXT NULL DEFAULT NULL,
    `logo_sekolah` VARCHAR(255) NULL DEFAULT NULL,
    `nama_kepala_sekolah` VARCHAR(150) NULL DEFAULT NULL,
    `nip_kepala_sekolah` VARCHAR(50) NULL DEFAULT NULL,
    `tahun_pelajaran_aktif` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `semester_aktif` ENUM('Ganjil','Genap') NOT NULL DEFAULT 'Ganjil',
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ssek_learn` (`learn_sekolah_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Akun Pengguna SIAKAD (Sinkron Margo One SSO & Ilmuna Learn)
CREATE TABLE IF NOT EXISTS `siakad_users` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `sso_user_id` INT(11) UNSIGNED NULL DEFAULT NULL,
    `learn_user_id` INT(11) UNSIGNED NULL DEFAULT NULL,
    `username` VARCHAR(80) NOT NULL,
    `email` VARCHAR(150) NULL DEFAULT NULL,
    `full_name` VARCHAR(150) NOT NULL,
    `password_hash` VARCHAR(255) NULL DEFAULT NULL,
    `roles_csv` VARCHAR(160) NOT NULL DEFAULT 'siswa' COMMENT 'admin,bendahara,wali_kelas,guru,guru_bk,orang_tua,siswa',
    `avatar` VARCHAR(255) NULL DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL DEFAULT NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_su_username` (`username`),
    KEY `idx_su_email` (`email`),
    KEY `idx_su_sso` (`sso_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- KLASTER 2: MASTER DATA AKADEMIK (SINKRON DARI ILMUNA LEARN)
-- ==============================================================================

-- 4. Master Kelas / Rombel
CREATE TABLE IF NOT EXISTS `siakad_kelas` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `learn_kelas_id` INT(11) UNSIGNED NOT NULL,
    `nama_kelas` VARCHAR(100) NOT NULL,
    `kode_kelas` VARCHAR(50) NULL DEFAULT NULL,
    `tingkat` VARCHAR(15) NULL DEFAULT NULL COMMENT 'X / XI / XII',
    `tahun_pelajaran` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `wali_kelas_guru_id` INT(11) UNSIGNED NULL DEFAULT NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sk_learn` (`learn_kelas_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Master Guru & Tenaga Pendidik
CREATE TABLE IF NOT EXISTS `siakad_guru` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `learn_guru_id` INT(11) UNSIGNED NOT NULL,
    `id_user` INT(11) UNSIGNED NULL DEFAULT NULL,
    `nama_guru` VARCHAR(150) NOT NULL,
    `nip` VARCHAR(50) NULL DEFAULT NULL,
    `nuptk` VARCHAR(50) NULL DEFAULT NULL,
    `jenis_kelamin` ENUM('L','P') NOT NULL DEFAULT 'L',
    `no_hp` VARCHAR(30) NULL DEFAULT NULL,
    `email` VARCHAR(150) NULL DEFAULT NULL,
    `status_kepegawaian` VARCHAR(50) NULL DEFAULT 'Tetap Yayasan',
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sg_learn` (`learn_guru_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Master Siswa / Buku Induk Peserta Didik
CREATE TABLE IF NOT EXISTS `siakad_siswa` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `learn_siswa_id` INT(11) UNSIGNED NOT NULL,
    `id_kelas` INT(11) UNSIGNED NULL DEFAULT NULL,
    `nisn` VARCHAR(30) NOT NULL,
    `nis` VARCHAR(30) NOT NULL,
    `rfid_uid` VARCHAR(64) NULL DEFAULT NULL COMMENT 'UID Kartu RFID / NFC (Reader HID / ACS ACR122U)',
    `foto` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Foto resmi siswa untuk Kartu Pelajar & Buku Induk',
    `nama_lengkap` VARCHAR(150) NOT NULL,
    `tempat_lahir` VARCHAR(100) NULL DEFAULT NULL,
    `tanggal_lahir` DATE NULL DEFAULT NULL,
    `alamat` TEXT NULL DEFAULT NULL,
    `no_hp` VARCHAR(30) NULL DEFAULT NULL,
    `gmail` VARCHAR(150) NULL DEFAULT NULL,
    `status_siswa` ENUM('Aktif','Pindah','Keluar','Lulus') NOT NULL DEFAULT 'Aktif',
    `potongan_gsm_nominal` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Beasiswa / keringanan GSM per bulan',
    `keterangan_beasiswa` VARCHAR(150) NULL DEFAULT NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ss_learn` (`learn_siswa_id`),
    UNIQUE KEY `uq_ss_rfid` (`rfid_uid`),
    KEY `idx_ss_kelas` (`id_kelas`),
    KEY `idx_ss_nisn` (`nisn`),
    KEY `idx_ss_nis` (`nis`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Master Orang Tua / Wali
CREATE TABLE IF NOT EXISTS `siakad_orang_tua` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `learn_ortu_id` INT(11) UNSIGNED NOT NULL,
    `id_user` INT(11) UNSIGNED NULL DEFAULT NULL,
    `nama_ayah` VARCHAR(150) NULL DEFAULT NULL,
    `no_hp_ayah` VARCHAR(30) NULL DEFAULT NULL,
    `pekerjaan_ayah` VARCHAR(100) NULL DEFAULT NULL,
    `nama_ibu` VARCHAR(150) NULL DEFAULT NULL,
    `no_hp_ibu` VARCHAR(30) NULL DEFAULT NULL,
    `pekerjaan_ibu` VARCHAR(100) NULL DEFAULT NULL,
    `nama_wali` VARCHAR(150) NULL DEFAULT NULL,
    `no_hp_wali` VARCHAR(30) NULL DEFAULT NULL,
    `email_gmail` VARCHAR(150) NULL DEFAULT NULL COMMENT 'Tujuan utama notifikasi tagihan & mutasi GSM',
    `alamat` TEXT NULL DEFAULT NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sot_learn` (`learn_ortu_id`),
    KEY `idx_sot_gmail` (`email_gmail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Relasi Multi-Anak Orang Tua <-> Siswa
CREATE TABLE IF NOT EXISTS `siakad_orang_tua_siswa` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_orang_tua` INT(11) UNSIGNED NOT NULL,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `hubungan` VARCHAR(50) NOT NULL DEFAULT 'Orang Tua Kandung',
    `is_primary` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sots_pair` (`id_orang_tua`, `id_siswa`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- KLASTER 3: PEMBAYARAN GSM (GERAKAN SEKOLAH MENGAJI) BULANAN & MUTASI KAS
-- ==============================================================================

-- 9. Pengaturan Nominal Tarif GSM per Tahun Pelajaran / Kelas
CREATE TABLE IF NOT EXISTS `gsm_tarif` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `tahun_pelajaran` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `id_kelas` INT(11) UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = berlaku umum seluruh kelas',
    `nominal_bulanan` DECIMAL(12,2) NOT NULL DEFAULT 50000.00,
    `tanggal_jatuh_tempo` TINYINT(2) NOT NULL DEFAULT 10 COMMENT 'Tanggal jatuh tempo setiap bulan (1-28)',
    `keterangan` VARCHAR(200) NULL DEFAULT 'Iuran Bulanan Gerakan Sekolah Mengaji (GSM)',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_gt_tp` (`tahun_pelajaran`, `id_kelas`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Tagihan GSM Bulanan per Siswa
CREATE TABLE IF NOT EXISTS `gsm_tagihan` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `kode_tagihan` VARCHAR(40) NOT NULL,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `id_kelas` INT(11) UNSIGNED NULL DEFAULT NULL,
    `tahun_pelajaran` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `bulan_angka` TINYINT(2) NOT NULL COMMENT '1=Jan .. 12=Des',
    `tahun_tagihan` SMALLINT(4) NOT NULL,
    `nominal_dasar` DECIMAL(12,2) NOT NULL,
    `potongan` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `nominal_tagihan` DECIMAL(12,2) NOT NULL,
    `jatuh_tempo` DATE NOT NULL,
    `status` ENUM('belum_bayar','menunggu_verifikasi','lunas','ditolak','dibebaskan') NOT NULL DEFAULT 'belum_bayar',
    `lunas_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_gtag_kode` (`kode_tagihan`),
    UNIQUE KEY `uq_gtag_siswa_bln` (`id_siswa`, `tahun_pelajaran`, `bulan_angka`, `tahun_tagihan`),
    KEY `idx_gtag_status` (`status`, `jatuh_tempo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Transaksi & Pembayaran GSM (Cash/Tunai di Sekolah & Online Payment Gateway)
CREATE TABLE IF NOT EXISTS `gsm_pembayaran` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `kode_transaksi` VARCHAR(45) NOT NULL COMMENT 'Contoh: GSM-202611-000142',
    `id_tagihan` BIGINT(20) UNSIGNED NOT NULL,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `nominal_bayar` DECIMAL(12,2) NOT NULL,
    `metode_bayar` ENUM('Tunai','Payment Gateway','QRIS','Virtual Account','E-Wallet','Transfer Bank') NOT NULL DEFAULT 'Payment Gateway',
    `gateway_provider` VARCHAR(40) NULL DEFAULT NULL COMMENT 'midtrans|xendit|tripay|duitku|cash|manual',
    `gateway_order_id` VARCHAR(100) NULL DEFAULT NULL COMMENT 'Order ID unik dikirim ke Payment Gateway',
    `gateway_reference` VARCHAR(120) NULL DEFAULT NULL COMMENT 'Transaction ID / Reference dari Payment Gateway',
    `gateway_payment_url` TEXT NULL DEFAULT NULL COMMENT 'URL Snap / Invoice pembayaran online',
    `gateway_status` VARCHAR(40) NULL DEFAULT NULL COMMENT 'pending|settlement|capture|paid|expire|cancel|deny',
    `gateway_payload_json` JSON NULL DEFAULT NULL COMMENT 'Payload mentah callback webhook untuk audit',
    `expired_at` DATETIME NULL DEFAULT NULL COMMENT 'Batas waktu bayar invoice gateway',
    `nama_pengirim` VARCHAR(120) NULL DEFAULT NULL,
    `bank_asal` VARCHAR(80) NULL DEFAULT NULL,
    `bukti_file` VARCHAR(255) NULL DEFAULT NULL,
    `tanggal_bayar` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `status_verifikasi` ENUM('pending','verified','rejected','expired') NOT NULL DEFAULT 'pending',
    `catatan_verifikasi` VARCHAR(255) NULL DEFAULT NULL,
    `verified_by_user_id` INT(11) UNSIGNED NULL DEFAULT NULL COMMENT 'NULL jika auto-verified oleh Webhook Payment Gateway',
    `verified_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_gpay_kode` (`kode_transaksi`),
    UNIQUE KEY `uq_gpay_gw_order` (`gateway_order_id`),
    KEY `idx_gpay_tagihan` (`id_tagihan`),
    KEY `idx_gpay_status` (`status_verifikasi`, `tanggal_bayar`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Buku Mutasi Kas GSM (Audit Trail Keuangan)
CREATE TABLE IF NOT EXISTS `gsm_mutasi_kas` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `kode_mutasi` VARCHAR(45) NOT NULL,
    `id_pembayaran` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `jenis` ENUM('masuk','keluar','koreksi') NOT NULL DEFAULT 'masuk',
    `nominal` DECIMAL(12,2) NOT NULL,
    `saldo_setelah` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `keterangan` VARCHAR(255) NOT NULL,
    `dicatat_oleh` VARCHAR(120) NULL DEFAULT NULL,
    `tanggal_mutasi` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_gmk_kode` (`kode_mutasi`),
    KEY `idx_gmk_tgl` (`tanggal_mutasi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. Log Notifikasi Gmail GSM (Anti-Duplikasi Pengingat & Bukti Mutasi)
CREATE TABLE IF NOT EXISTS `gsm_notif_logs` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_tagihan` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `id_pembayaran` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
    `email_tujuan` VARCHAR(150) NOT NULL,
    `notif_type` ENUM('reminder_h3','reminder_due','reminder_overdue','payment_verified','payment_rejected') NOT NULL,
    `subject` VARCHAR(200) NOT NULL,
    `send_channel` ENUM('google_relay','smtp','failed') NOT NULL DEFAULT 'google_relay',
    `status` ENUM('sent','failed') NOT NULL DEFAULT 'sent',
    `error_message` TEXT NULL DEFAULT NULL,
    `sent_date` DATE NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_gnl_dedup` (`id_tagihan`, `notif_type`, `sent_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- KLASTER 4: ABSENSI HARIAN SEKOLAH (NON-MAPEL), KIOSK SCAN & KARTU PELAJAR
-- ==============================================================================

-- 14. Log Absensi Harian Siswa (Masuk & Pulang — QR / USB / RFID / ACS / Piket)
CREATE TABLE IF NOT EXISTS `absensi_harian` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `id_kelas` INT(11) UNSIGNED NOT NULL,
    `tanggal` DATE NOT NULL,
    `status` ENUM('H','T','I','S','A') NOT NULL DEFAULT 'H' COMMENT 'H=Hadir, T=Terlambat, I=Izin, S=Sakit, A=Alpa',
    `jam_masuk` TIME NULL DEFAULT NULL,
    `jam_pulang` TIME NULL DEFAULT NULL,
    `durasi_terlambat_menit` INT(11) NOT NULL DEFAULT 0,
    `surat_terlambat_dicetak` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Surat izin masuk terlambat sudah dicetak di kiosk',
    `is_special_checkout` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Check-out pada rentang waktu khusus',
    `metode` ENUM('QR Kamera','USB Barcode','RFID Card','ACS ACR122U','GPS Mandiri','Wali Kelas','Piket') NOT NULL DEFAULT 'QR Kamera',
    `scan_device_info` VARCHAR(120) NULL DEFAULT NULL,
    `latitude` DECIMAL(10,7) NULL DEFAULT NULL,
    `longitude` DECIMAL(10,7) NULL DEFAULT NULL,
    `keterangan` VARCHAR(255) NULL DEFAULT NULL,
    `recorded_by_user_id` INT(11) UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ah_siswa_tgl` (`id_siswa`, `tanggal`),
    KEY `idx_ah_kelas_tgl` (`id_kelas`, `tanggal`),
    KEY `idx_ah_status_tgl` (`status`, `tanggal`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Manajemen Mapping & Penulisan Kartu RFID (ACS ACR122U WebUSB 13.56MHz)
CREATE TABLE IF NOT EXISTS `rfid_mappings` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `rfid_number` VARCHAR(64) NOT NULL COMMENT 'UID / Nomor RFID 10-14 digit atau Hex UID MIFARE',
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `student_nis` VARCHAR(30) NOT NULL,
    `student_nisn` VARCHAR(30) NULL DEFAULT NULL,
    `student_name` VARCHAR(150) NOT NULL,
    `student_class` VARCHAR(100) NOT NULL,
    `card_type` VARCHAR(60) NULL DEFAULT 'MIFARE Classic 1K',
    `write_method` ENUM('acr122u','webnfc','manual','simulation') NOT NULL DEFAULT 'acr122u',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `registered_by` VARCHAR(120) NOT NULL DEFAULT 'System Admin',
    `registered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    `notes` TEXT NULL DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rfid_number` (`rfid_number`),
    KEY `idx_rfid_siswa_active` (`id_siswa`, `is_active`),
    KEY `idx_rfid_nis` (`student_nis`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- KLASTER 5: INTEGRASI NILAI LMS, E-RAPOR & ADMINISTRASI KESISWAAN
-- ==============================================================================

-- 18. Rekap Nilai Sinkron dari Ilmuna Learn (untuk Leger & E-Rapor)
CREATE TABLE IF NOT EXISTS `erapor_nilai_sync` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `id_kelas` INT(11) UNSIGNED NOT NULL,
    `learn_mapel_id` INT(11) UNSIGNED NOT NULL,
    `nama_mapel` VARCHAR(150) NOT NULL,
    `kktp` DECIMAL(5,2) NULL DEFAULT 75.00,
    `tahun_pelajaran` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `semester` ENUM('Ganjil','Genap') NOT NULL DEFAULT 'Ganjil',
    `rata_tugas` DECIMAL(5,2) NULL DEFAULT NULL,
    `nilai_proyek` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_lkpd` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_diagnostik` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_formatif` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_sumatif_materi` DECIMAL(5,2) NULL DEFAULT NULL,
    `nilai_sts` DECIMAL(5,2) NULL DEFAULT NULL,
    `nilai_asas` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_kognitif` DECIMAL(5,2) NULL DEFAULT NULL,
    `rata_afektif` DECIMAL(5,2) NULL DEFAULT NULL,
    `predikat_afektif` VARCHAR(10) NULL DEFAULT NULL,
    `deskripsi_afektif` TEXT NULL DEFAULT NULL,
    `rata_psikomotorik` DECIMAL(5,2) NULL DEFAULT NULL,
    `predikat_psikomotorik` VARCHAR(10) NULL DEFAULT NULL,
    `deskripsi_psikomotorik` TEXT NULL DEFAULT NULL,
    `nilai_akhir` DECIMAL(5,2) NULL DEFAULT NULL,
    `nilai_toleransi` DECIMAL(5,2) NULL DEFAULT 0.00,
    `predikat` VARCHAR(10) NULL DEFAULT NULL,
    `status_kktp` VARCHAR(30) NULL DEFAULT NULL,
    `deskripsi_capaian_tertinggi` TEXT NULL DEFAULT NULL,
    `deskripsi_capaian_perlu_bimbingan` TEXT NULL DEFAULT NULL,
    `synced_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ens_key` (`id_siswa`, `learn_mapel_id`, `tahun_pelajaran`, `semester`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. Catatan Wali Kelas, Ekstrakurikuler & Keputusan Kenaikan Kelas (E-Rapor)
CREATE TABLE IF NOT EXISTS `erapor_catatan_wali` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `id_kelas` INT(11) UNSIGNED NOT NULL,
    `tahun_pelajaran` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `semester` ENUM('Ganjil','Genap') NOT NULL DEFAULT 'Ganjil',
    `ekstrakurikuler_json` JSON NULL DEFAULT NULL,
    `prestasi_json` JSON NULL DEFAULT NULL,
    `catatan_wali` TEXT NULL DEFAULT NULL,
    `keputusan_kenaikan` VARCHAR(80) NULL DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ecw_siswa` (`id_siswa`, `tahun_pelajaran`, `semester`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. Log Mutasi Siswa (Masuk, Pindah, Keluar, Lulus, Kenaikan Kelas)
CREATE TABLE IF NOT EXISTS `mutasi_siswa` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_siswa` INT(11) UNSIGNED NOT NULL,
    `jenis_mutasi` ENUM('Masuk','Naik Kelas','Pindah','Keluar','Lulus') NOT NULL,
    `kelas_asal` VARCHAR(100) NULL DEFAULT NULL,
    `kelas_tujuan` VARCHAR(100) NULL DEFAULT NULL,
    `tanggal_mutasi` DATE NOT NULL,
    `nomor_surat` VARCHAR(80) NULL DEFAULT NULL,
    `keterangan` TEXT NULL DEFAULT NULL,
    `created_by_user_id` INT(11) UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ms_siswa` (`id_siswa`, `tanggal_mutasi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. Log Sinkronisasi API (Learn & SSO)
CREATE TABLE IF NOT EXISTS `siakad_sync_logs` (
    `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_app` ENUM('learn','sso') NOT NULL,
    `sync_type` VARCHAR(80) NOT NULL,
    `records_synced` INT(11) NOT NULL DEFAULT 0,
    `status` ENUM('success','error') NOT NULL DEFAULT 'success',
    `message` TEXT NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ssl_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==============================================================================
-- SEED AWAL PENGATURAN & TARIF GSM DEFAULT
-- ==============================================================================
INSERT IGNORE INTO `siakad_settings` (`setting_key`, `setting_value`) VALUES
('gsm_default_nominal', '50000'),
('gsm_due_day', '10'),
('gsm_bank_info', 'BSI 7123456789 a.n. Bendahara GSM Ilmuna'),
('gsm_notif_h3_enabled', '1'),
('gsm_notif_due_enabled', '1'),
('gsm_notif_paid_enabled', '1'),
('pg_enabled', '1'),
('pg_provider', 'midtrans'),
('pg_mode', 'sandbox'),
('pg_merchant_id', ''),
('pg_client_key', ''),
('pg_server_key', ''),
('pg_webhook_secret', '');

INSERT IGNORE INTO `gsm_tarif` (`id`, `tahun_pelajaran`, `id_kelas`, `nominal_bulanan`, `tanggal_jatuh_tempo`, `keterangan`, `is_active`)
VALUES (1, '2026/2027', NULL, 50000.00, 10, 'Tarif Standar Bulanan Gerakan Sekolah Mengaji (GSM)', 1);
