<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PENGATURAN PDF E-RAPOR & LEGER KELAS (PURE CODE CONFIG)
 * ==============================================================================
 * Seluruh konfigurasi ukuran kertas, orientasi, margin, tipografi, warna aksen,
 * dan komponen tampilan cetak PDF untuk E-Rapor Individu maupun Leger Kelas
 * diatur langsung melalui konstanta PHP di file ini (sama seperti
 * includes/kartu-pelajar-config.php — tanpa tabel database).
 * ==============================================================================
 */

// ------------------------------------------------------------------------------
// 1. KONSTANTA PDF E-RAPOR RESMI INDIVIDU (Default: A4 Portrait 210 × 297 mm)
// ------------------------------------------------------------------------------
if (!defined('ERAPOR_PDF_PAPER_SIZE'))         define('ERAPOR_PDF_PAPER_SIZE', 'A4');
if (!defined('ERAPOR_PDF_PAPER_WIDTH_MM'))     define('ERAPOR_PDF_PAPER_WIDTH_MM', 210.0);
if (!defined('ERAPOR_PDF_PAPER_HEIGHT_MM'))    define('ERAPOR_PDF_PAPER_HEIGHT_MM', 297.0);
if (!defined('ERAPOR_PDF_ORIENTATION'))        define('ERAPOR_PDF_ORIENTATION', 'portrait');
if (!defined('ERAPOR_PDF_MARGIN_MM'))          define('ERAPOR_PDF_MARGIN_MM', 14.0);
if (!defined('ERAPOR_PDF_FONT_SIZE_PT'))       define('ERAPOR_PDF_FONT_SIZE_PT', 10.0);
if (!defined('ERAPOR_PDF_TITLE'))              define('ERAPOR_PDF_TITLE', 'LAPORAN HASIL BELAJAR (E-RAPOR PESERTA DIDIK)');
if (!defined('ERAPOR_PDF_ACCENT_COLOR'))       define('ERAPOR_PDF_ACCENT_COLOR', '#1D3B5E');
if (!defined('ERAPOR_PDF_TEAL_COLOR'))         define('ERAPOR_PDF_TEAL_COLOR', '#0D7A87');
if (!defined('ERAPOR_PDF_GOLD_COLOR'))         define('ERAPOR_PDF_GOLD_COLOR', '#52B2DC');
if (!defined('ERAPOR_PDF_SHOW_KOGNITIF'))      define('ERAPOR_PDF_SHOW_KOGNITIF', true);
if (!defined('ERAPOR_PDF_SHOW_AFEKTIF'))       define('ERAPOR_PDF_SHOW_AFEKTIF', true);
if (!defined('ERAPOR_PDF_SHOW_PRAKTIK'))       define('ERAPOR_PDF_SHOW_PRAKTIK', true);
if (!defined('ERAPOR_PDF_SHOW_KKTP'))          define('ERAPOR_PDF_SHOW_KKTP', true);
if (!defined('ERAPOR_PDF_SHOW_EKSKUL'))        define('ERAPOR_PDF_SHOW_EKSKUL', true);
if (!defined('ERAPOR_PDF_SHOW_ABSENSI'))       define('ERAPOR_PDF_SHOW_ABSENSI', true);
if (!defined('ERAPOR_PDF_SHOW_QR_VERIFY'))     define('ERAPOR_PDF_SHOW_QR_VERIFY', true);
if (!defined('ERAPOR_PDF_CITY_TTD'))           define('ERAPOR_PDF_CITY_TTD', '');

// ------------------------------------------------------------------------------
// 2. KONSTANTA PDF LEGER NILAI KELAS (Default: A4 Landscape 297 × 210 mm)
// ------------------------------------------------------------------------------
if (!defined('LEGER_PDF_PAPER_SIZE'))          define('LEGER_PDF_PAPER_SIZE', 'A4');
if (!defined('LEGER_PDF_PAPER_WIDTH_MM'))      define('LEGER_PDF_PAPER_WIDTH_MM', 297.0);
if (!defined('LEGER_PDF_PAPER_HEIGHT_MM'))     define('LEGER_PDF_PAPER_HEIGHT_MM', 210.0);
if (!defined('LEGER_PDF_ORIENTATION'))         define('LEGER_PDF_ORIENTATION', 'landscape');
if (!defined('LEGER_PDF_MARGIN_MM'))           define('LEGER_PDF_MARGIN_MM', 10.0);
if (!defined('LEGER_PDF_FONT_SIZE_PT'))        define('LEGER_PDF_FONT_SIZE_PT', 8.5);
if (!defined('LEGER_PDF_TITLE'))               define('LEGER_PDF_TITLE', 'LEGER NILAI HASIL BELAJAR PESERTA DIDIK');
if (!defined('LEGER_PDF_SHOW_RANKING'))        define('LEGER_PDF_SHOW_RANKING', true);
if (!defined('LEGER_PDF_SHOW_ABSENSI'))        define('LEGER_PDF_SHOW_ABSENSI', true);
if (!defined('LEGER_PDF_SHOW_KEPUTUSAN'))      define('LEGER_PDF_SHOW_KEPUTUSAN', true);

if (!function_exists('siakad_get_erapor_pdf_config')) {
    function siakad_get_erapor_pdf_config(): array {
        return [
            'paper_size'      => ERAPOR_PDF_PAPER_SIZE,
            'paper_width_mm'  => ERAPOR_PDF_PAPER_WIDTH_MM,
            'paper_height_mm' => ERAPOR_PDF_PAPER_HEIGHT_MM,
            'orientation'     => ERAPOR_PDF_ORIENTATION,
            'margin_mm'       => ERAPOR_PDF_MARGIN_MM,
            'font_size_pt'    => ERAPOR_PDF_FONT_SIZE_PT,
            'title'           => ERAPOR_PDF_TITLE,
            'accent_color'    => ERAPOR_PDF_ACCENT_COLOR,
            'teal_color'      => ERAPOR_PDF_TEAL_COLOR,
            'gold_color'      => ERAPOR_PDF_GOLD_COLOR,
            'show_kognitif'   => ERAPOR_PDF_SHOW_KOGNITIF,
            'show_afektif'    => ERAPOR_PDF_SHOW_AFEKTIF,
            'show_praktik'    => ERAPOR_PDF_SHOW_PRAKTIK,
            'show_kktp'       => ERAPOR_PDF_SHOW_KKTP,
            'show_ekskul'     => ERAPOR_PDF_SHOW_EKSKUL,
            'show_absensi'    => ERAPOR_PDF_SHOW_ABSENSI,
            'show_qr_verify'  => ERAPOR_PDF_SHOW_QR_VERIFY,
            'city_ttd'        => ERAPOR_PDF_CITY_TTD,
        ];
    }
}

if (!function_exists('siakad_get_leger_pdf_config')) {
    function siakad_get_leger_pdf_config(): array {
        return [
            'paper_size'      => LEGER_PDF_PAPER_SIZE,
            'paper_width_mm'  => LEGER_PDF_PAPER_WIDTH_MM,
            'paper_height_mm' => LEGER_PDF_PAPER_HEIGHT_MM,
            'orientation'     => LEGER_PDF_ORIENTATION,
            'margin_mm'       => LEGER_PDF_MARGIN_MM,
            'font_size_pt'    => LEGER_PDF_FONT_SIZE_PT,
            'title'           => LEGER_PDF_TITLE,
            'accent_color'    => ERAPOR_PDF_ACCENT_COLOR,
            'teal_color'      => ERAPOR_PDF_TEAL_COLOR,
            'gold_color'      => ERAPOR_PDF_GOLD_COLOR,
            'show_ranking'    => LEGER_PDF_SHOW_RANKING,
            'show_absensi'    => LEGER_PDF_SHOW_ABSENSI,
            'show_keputusan'  => LEGER_PDF_SHOW_KEPUTUSAN,
            'city_ttd'        => ERAPOR_PDF_CITY_TTD,
        ];
    }
}
