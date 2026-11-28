<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — WORKER CRON PENGINGAT GMAIL GSM (H-3, HARI-H & TUNGGAKAN)
 * ==============================================================================
 * Jadwal Disarankan : Setiap hari pukul 07:00 WIB
 *   php C:\laragon\www\siakad\workers\gsm-reminder-cron.php
 * Fitur:
 *   - Menggabungkan tagihan 2+ anak dari orang tua yang sama ke dalam 1 email ringkas
 *   - Anti-spam / Idempotency via tabel gsm_notif_logs (id_tagihan, notif_type, sent_date)
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once BASE_PATH . '/includes/mail-engine.php';
require_once BASE_PATH . '/includes/payment-gateway.php';

$pdo = getDBConnection();

// Otomatis cek pergantian siklus Tahun Pelajaran (lewat Juni -> Juli TP baru) & terbitkan tagihan bulan berjalan
$cycleSync = siakad_gsm_ensure_cycle_and_bills($pdo);

// Jika dipanggil via HTTP, pastikan login admin atau pakai cron token
if (php_sapi_name() !== 'cli') {
    require_once BASE_PATH . '/auth.php';
    $cronKey = trim((string)($_GET['key'] ?? ''));
    $expectedKey = hash('sha256', APP_KEY . '|gsm_cron');
    if ($cronKey === '' || !hash_equals($expectedKey, $cronKey)) {
        requireRole(['admin', 'bendahara']);
    }
}

$today     = date('Y-m-d');
$h3Target  = date('Y-m-d', strtotime('+3 days'));
$enableH3  = siakad_get_setting($pdo, 'gsm_notif_h3_enabled', '1') === '1';
$enableDue = siakad_get_setting($pdo, 'gsm_notif_due_enabled', '1') === '1';

$batches = [
    'reminder_h3'      => $enableH3  ? $h3Target : null,
    'reminder_due'     => $enableDue ? $today    : null,
];

$report = ['date' => $today, 'sent_emails' => 0, 'failed_emails' => 0, 'skipped_no_email' => 0, 'details' => []];

foreach ($batches as $notifType => $targetDate) {
    if ($targetDate === null) continue;

    $st = $pdo->prepare("
        SELECT t.*, s.nama_lengkap, s.gmail AS siswa_gmail, k.nama_kelas,
               o.id AS id_ortu, o.email_gmail AS ortu_gmail,
               COALESCE(NULLIF(o.nama_ayah,''), NULLIF(o.nama_ibu,''), NULLIF(o.nama_wali,''), 'Orang Tua / Wali') AS nama_ortu
        FROM gsm_tagihan t
        JOIN siakad_siswa s ON s.id = t.id_siswa
        LEFT JOIN siakad_kelas k ON k.id = t.id_kelas
        LEFT JOIN siakad_orang_tua_siswa r ON r.id_siswa = s.id AND r.is_primary = 1
        LEFT JOIN siakad_orang_tua o ON o.id = r.id_orang_tua
        WHERE t.status IN ('belum_bayar','ditolak')
          AND t.jatuh_tempo = :td
          AND NOT EXISTS (
              SELECT 1 FROM gsm_notif_logs nl
              WHERE nl.id_tagihan = t.id AND nl.notif_type = :nt AND nl.sent_date = CURDATE() AND nl.status = 'sent'
          )
        ORDER BY o.email_gmail ASC, s.nama_lengkap ASC
    ");
    $st->execute(['td' => $targetDate, 'nt' => $notifType]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Kelompokkan per alamat email orang tua (Multi-Anak dalam 1 Email)
    $grouped = [];
    foreach ($rows as $r) {
        $email = strtolower(trim((string)($r['ortu_gmail'] ?: $r['siswa_gmail'] ?: '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $report['skipped_no_email']++;
            continue;
        }
        if (!isset($grouped[$email])) {
            $grouped[$email] = ['nama_ortu' => $r['nama_ortu'], 'items' => []];
        }
        $grouped[$email]['items'][] = $r;
    }

    foreach ($grouped as $email => $grp) {
        $res = siakad_send_gsm_reminder_email($pdo, $email, $grp['nama_ortu'], $grp['items'], $notifType);
        if (!empty($res['success'])) {
            $report['sent_emails']++;
        } else {
            $report['failed_emails']++;
        }
        $report['details'][] = [
            'email'      => $email,
            'notif_type' => $notifType,
            'children'   => count($grp['items']),
            'success'    => !empty($res['success']),
            'channel'    => $res['channel'] ?? 'failed',
            'message'    => $res['message'] ?? '',
        ];
    }
}

if (php_sapi_name() === 'cli') {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    siakad_json(['success' => true, 'report' => $report]);
}
