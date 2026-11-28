<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PENGATURAN CETAK SURAT IZIN MASUK TERLAMBAT (THERMAL RECEIPT)
 * ==============================================================================
 * Seluruh konfigurasi ukuran kertas printer termal kecil (58mm / 80mm), margin,
 * tipografi, warna tema Navy/Teal/Sky Blue (#1D3B5E, #0D7A87, #52B2DC), dan
 * komponen struk surat terlambat diatur langsung di kode PHP ini (tanpa DB).
 * ==============================================================================
 */

if (!defined('LATE_SLIP_PAPER_WIDTH_MM'))   define('LATE_SLIP_PAPER_WIDTH_MM', 58.0); // Standar printer termal 58mm (bisa diubah ke 80.0)
if (!defined('LATE_SLIP_MARGIN_MM'))        define('LATE_SLIP_MARGIN_MM', 2.0);
if (!defined('LATE_SLIP_FONT_SIZE_PT'))     define('LATE_SLIP_FONT_SIZE_PT', 8.5);
if (!defined('LATE_SLIP_TITLE'))            define('LATE_SLIP_TITLE', 'SURAT IZIN MASUK KELAS');
if (!defined('LATE_SLIP_SUBTITLE'))         define('LATE_SLIP_SUBTITLE', 'BUKTI PRESENSI TERLAMBAT KIOSK');
if (!defined('LATE_SLIP_NAVY_COLOR'))       define('LATE_SLIP_NAVY_COLOR', '#1D3B5E');
if (!defined('LATE_SLIP_TEAL_COLOR'))       define('LATE_SLIP_TEAL_COLOR', '#0D7A87');
if (!defined('LATE_SLIP_SKY_COLOR'))        define('LATE_SLIP_SKY_COLOR', '#52B2DC');
if (!defined('LATE_SLIP_SHOW_QR'))          define('LATE_SLIP_SHOW_QR', true);
if (!defined('LATE_SLIP_SHOW_TTD'))         define('LATE_SLIP_SHOW_TTD', true);
if (!defined('LATE_SLIP_AUTO_PRINT'))       define('LATE_SLIP_AUTO_PRINT', true);

if (!function_exists('siakad_get_late_slip_config')) {
    function siakad_get_late_slip_config(): array {
        return [
            'paper_width_mm' => LATE_SLIP_PAPER_WIDTH_MM,
            'margin_mm'      => LATE_SLIP_MARGIN_MM,
            'font_size_pt'   => LATE_SLIP_FONT_SIZE_PT,
            'title'          => LATE_SLIP_TITLE,
            'subtitle'       => LATE_SLIP_SUBTITLE,
            'navy_color'     => LATE_SLIP_NAVY_COLOR,
            'teal_color'     => LATE_SLIP_TEAL_COLOR,
            'sky_color'      => LATE_SLIP_SKY_COLOR,
            'show_qr'        => LATE_SLIP_SHOW_QR,
            'show_ttd'       => LATE_SLIP_SHOW_TTD,
            'auto_print'     => LATE_SLIP_AUTO_PRINT,
        ];
    }
}
