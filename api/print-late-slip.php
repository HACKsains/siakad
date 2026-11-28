<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — ENDPOINT CETAK SURAT IZIN MASUK TERLAMBAT (DELEGASI KE INCLUDES)
 * ==============================================================================
 * Seluruh pengaturan kertas termal & template cetak diatur terpusat di:
 *   - includes/late-slip-config.php
 *   - includes/late-slip-pdf.php
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once BASE_PATH . '/includes/late-slip-pdf.php';

$pdo     = getDBConnection();
$idSiswa = (int)($_GET['id_siswa'] ?? 0);
$lateMin = max(1, (int)($_GET['late_minutes'] ?? 1));
$jamIn   = trim((string)($_GET['jam'] ?? date('H:i')));
$tanggal = trim((string)($_GET['tanggal'] ?? date('Y-m-d')));

siakad_render_late_slip_pdf($pdo, $idSiswa, $lateMin, $jamIn, $tanggal);
