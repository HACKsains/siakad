<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — KONSTANTA CETAK KARTU PELAJAR B5 LANDSCAPE (1 KARTU = 1 B5)
 * ==============================================================================
 * Cetak Kartu Pelajar dikunci langsung pada ukuran kertas B5 LANDSCAPE
 * (250 × 176 mm), 1 siswa = 1 lembar kertas B5 penuh.
 * QR Code & RFID menggunakan Token Hash + Salt (NISN + NIS + SALT).
 * Pengaturan murni di file kode PHP ini (tanpa tabel database).
 * ==============================================================================
 */

// KONSTANTA KERTAS B5 LANDSCAPE (250 x 176 mm — 1 KARTU = 1 HALAMAN B5)
if (!defined('KARTU_PAPER_SIZE'))        define('KARTU_PAPER_SIZE', 'B5');
if (!defined('KARTU_PAPER_WIDTH_MM'))    define('KARTU_PAPER_WIDTH_MM', 250.0);
if (!defined('KARTU_PAPER_HEIGHT_MM'))   define('KARTU_PAPER_HEIGHT_MM', 176.0);
if (!defined('KARTU_PAPER_ORIENTATION')) define('KARTU_PAPER_ORIENTATION', 'landscape');
if (!defined('KARTU_PER_PAGE'))          define('KARTU_PER_PAGE', 1);
if (!defined('KARTU_PADDING_MM'))        define('KARTU_PADDING_MM', 9.0);

// KONSTANTA KONTEN & TEMA LUMINA GOLD
if (!defined('KARTU_QR_PAYLOAD_MODE'))   define('KARTU_QR_PAYLOAD_MODE', 'HASH_SALT'); // Hash + Salt (NISN + NIS)
if (!defined('KARTU_SHOW_NIS'))          define('KARTU_SHOW_NIS', true);
if (!defined('KARTU_SHOW_NISN'))         define('KARTU_SHOW_NISN', true);
if (!defined('KARTU_SHOW_QR'))           define('KARTU_SHOW_QR', true);
if (!defined('KARTU_SHOW_BARCODE'))      define('KARTU_SHOW_BARCODE', true);
if (!defined('KARTU_SHOW_RFID_BADGE'))   define('KARTU_SHOW_RFID_BADGE', true);
if (!defined('KARTU_HEADER_TITLE'))      define('KARTU_HEADER_TITLE', 'KARTU TANDA PELAJAR');
if (!defined('KARTU_HEADER_SUBTITLE'))   define('KARTU_HEADER_SUBTITLE', 'Presensi Digital & Identitas Resmi Peserta Didik');
if (!defined('KARTU_ACCENT_COLOR'))      define('KARTU_ACCENT_COLOR', '#1D3B5E');
if (!defined('KARTU_TEAL_COLOR'))        define('KARTU_TEAL_COLOR', '#0D7A87');
if (!defined('KARTU_GOLD_ACCENT_COLOR')) define('KARTU_GOLD_ACCENT_COLOR', '#52B2DC');

if (!function_exists('siakad_get_kartu_config')) {
    function siakad_get_kartu_config(): array {
        return [
            'paper_size'        => KARTU_PAPER_SIZE,
            'paper_width_mm'    => KARTU_PAPER_WIDTH_MM,
            'paper_height_mm'   => KARTU_PAPER_HEIGHT_MM,
            'paper_orientation' => KARTU_PAPER_ORIENTATION,
            'per_page'          => KARTU_PER_PAGE,
            'padding_mm'        => KARTU_PADDING_MM,
            'qr_payload_mode'   => KARTU_QR_PAYLOAD_MODE,
            'show_nis'          => KARTU_SHOW_NIS ? 1 : 0,
            'show_nisn'         => KARTU_SHOW_NISN ? 1 : 0,
            'show_qr'           => KARTU_SHOW_QR ? 1 : 0,
            'show_barcode'      => KARTU_SHOW_BARCODE ? 1 : 0,
            'show_rfid_badge'   => KARTU_SHOW_RFID_BADGE ? 1 : 0,
            'header_title'      => KARTU_HEADER_TITLE,
            'header_subtitle'   => KARTU_HEADER_SUBTITLE,
            'accent_color'      => KARTU_ACCENT_COLOR,
            'teal_color'        => KARTU_TEAL_COLOR,
            'gold_accent_color' => KARTU_GOLD_ACCENT_COLOR,
        ];
    }
}
