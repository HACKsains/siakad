<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — DASHBOARD EKSEKUTIF ADMIN & BENDAHARA (DATA-FIRST)
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
if (($_SESSION['active_role'] ?? '') === 'bendahara') {
    header('Location: ' . BASE_URL . '/dashboard/admin/gsm-monitoring');
    exit;
}
if (($_SESSION['active_role'] ?? '') === 'guru_bk') {
    header('Location: ' . BASE_URL . '/dashboard/admin/bk-kedisiplinan');
    exit;
}
requireRole(['admin']);

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$tpAktif = (string)($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027');
$today   = date('Y-m-d');
$bulanNow = (int)date('n');
$tahunNow = (int)date('Y');

// Statistik Real-Time Master, GSM & Absensi Harian
$totalSiswa = (int)$pdo->query("SELECT COUNT(*) FROM siakad_siswa WHERE status_siswa = 'Aktif'")->fetchColumn();
$totalKelas = (int)$pdo->query("SELECT COUNT(*) FROM siakad_kelas")->fetchColumn();
$totalOrtu  = (int)$pdo->query("SELECT COUNT(*) FROM siakad_orang_tua")->fetchColumn();
$totalRfid  = (int)$pdo->query("SELECT COUNT(*) FROM siakad_siswa WHERE rfid_uid IS NOT NULL AND TRIM(rfid_uid) != ''")->fetchColumn();

// GSM Bulan Ini & Kas Masuk
$stGsmNow = $pdo->prepare("
    SELECT
        COUNT(*) AS total_tagihan,
        SUM(CASE WHEN status IN ('lunas','dibebaskan') THEN 1 ELSE 0 END) AS jml_lunas,
        SUM(CASE WHEN status IN ('belum_bayar','ditolak') THEN 1 ELSE 0 END) AS jml_belum,
        SUM(CASE WHEN status = 'menunggu_verifikasi' THEN 1 ELSE 0 END) AS jml_pending,
        COALESCE(SUM(CASE WHEN status = 'lunas' THEN nominal_tagihan ELSE 0 END), 0) AS nominal_lunas,
        COALESCE(SUM(CASE WHEN status IN ('belum_bayar','menunggu_verifikasi','ditolak') THEN nominal_tagihan ELSE 0 END), 0) AS nominal_tunggakan
    FROM gsm_tagihan
    WHERE tahun_pelajaran = :tp AND bulan_angka = :bln AND tahun_tagihan = :thn
");
$stGsmNow->execute(['tp' => $tpAktif, 'bln' => $bulanNow, 'thn' => $tahunNow]);
$gsmNow = $stGsmNow->fetch(PDO::FETCH_ASSOC) ?: [];

$saldoKas = (float)$pdo->query("SELECT COALESCE(saldo_setelah, 0) FROM gsm_mutasi_kas ORDER BY id DESC LIMIT 1")->fetchColumn();

// Absensi Harian Hari Ini
$stAbs = $pdo->prepare("
    SELECT
        SUM(CASE WHEN status = 'H' THEN 1 ELSE 0 END) AS hadir,
        SUM(CASE WHEN status = 'T' THEN 1 ELSE 0 END) AS terlambat,
        SUM(CASE WHEN status = 'I' THEN 1 ELSE 0 END) AS izin,
        SUM(CASE WHEN status = 'S' THEN 1 ELSE 0 END) AS sakit,
        SUM(CASE WHEN status = 'A' THEN 1 ELSE 0 END) AS alpa,
        SUM(CASE WHEN jam_pulang IS NOT NULL THEN 1 ELSE 0 END) AS pulang
    FROM absensi_harian WHERE tanggal = :tgl
");
$stAbs->execute(['tgl' => $today]);
$absToday = $stAbs->fetch(PDO::FETCH_ASSOC) ?: [];

// 6 Riwayat Sinkronisasi Master LMS & SSO Terbaru
$recentSyncs = $pdo->query("
    SELECT *
    FROM siakad_sync_logs
    ORDER BY id DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// 6 Aktivitas Absensi Hari Ini
$stRecAbs = $pdo->prepare("
    SELECT a.*, s.nama_lengkap, s.nis, k.nama_kelas
    FROM absensi_harian a
    JOIN siakad_siswa s ON s.id = a.id_siswa
    LEFT JOIN siakad_kelas k ON k.id = a.id_kelas
    WHERE a.tanggal = :tgl
    ORDER BY a.updated_at DESC LIMIT 6
");
$stRecAbs->execute(['tgl' => $today]);
$recentAbs = $stRecAbs->fetchAll(PDO::FETCH_ASSOC);

$lastSync = $recentSyncs[0] ?? null;

$pageTitle = 'Dashboard SIAKAD';
require_once BASE_PATH . '/includes/header.php';
?>

<!-- Toolbar Aksi Cepat (Data-First, Zero Hero) -->
<div class="siakad-toolbar">
    <div class="siakad-toolbar-group">
        <span class="siakad-badge info">
            <iconify-icon icon="solar:calendar-bold" width="13"></iconify-icon>
            TP <?= siakad_e($tpAktif) ?> · Semester <?= siakad_e($sekolah['semester_aktif'] ?? 'Ganjil') ?>
        </span>
        <span class="siakad-badge <?= $lastSync ? 'success' : 'warning' ?>">
            <iconify-icon icon="solar:refresh-circle-bold" width="13"></iconify-icon>
            <?= $lastSync ? ('Sinkron LMS: ' . date('d/m H:i', strtotime($lastSync['created_at']))) : 'Belum Sinkron LMS' ?>
        </span>
    </div>
    <div class="siakad-toolbar-group">
        <a href="<?= BASE_URL ?>/dashboard/admin/sync-master" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:refresh-circle-bold" width="15"></iconify-icon> Sinkron Master LMS
        </a>
        <a href="<?= BASE_URL ?>/dashboard/admin/erapor" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:diploma-verified-bold" width="15"></iconify-icon> Leger &amp; E-Rapor
        </a>
        <a href="<?= BASE_URL ?>/scan" class="siakad-btn siakad-btn-primary siakad-btn-sm">
            <iconify-icon icon="solar:scanner-bold" width="15"></iconify-icon> Buka Kiosk Presensi
        </a>
    </div>
</div>

<!-- 2 Tabel Utama Real-Time: Aktivitas Presensi Hari Ini & Log Sinkronisasi Master LMS (Tanpa Kartu Statistik) -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
    <div class="siakad-card">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
            <strong style="color:var(--lumina-navy);font-family:Outfit,sans-serif;font-size:15px;display:flex;align-items:center;gap:8px;">
                <iconify-icon icon="solar:scanner-bold" width="18" style="color:var(--lumina-teal);"></iconify-icon>
                Aktivitas Presensi Hari Ini
            </strong>
            <a href="<?= BASE_URL ?>/dashboard/admin/absensi-harian" class="siakad-btn siakad-btn-outline siakad-btn-sm">Rekap Lengkap</a>
        </div>
        <div class="siakad-table-wrap">
            <table class="siakad-table">
                <thead>
                    <tr><th>Siswa</th><th>Status</th><th>Masuk / Pulang</th><th>Metode</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($recentAbs)): ?>
                        <tr><td colspan="4" style="text-align:center;color:var(--lumina-text-muted);padding:24px;">Belum ada presensi harian hari ini.</td></tr>
                    <?php else: foreach ($recentAbs as $a):
                        $badgeMap = ['H' => ['success', 'Hadir'], 'T' => ['danger', 'Terlambat'], 'I' => ['warning', 'Izin'], 'S' => ['purple', 'Sakit'], 'A' => ['danger', 'Alpa']];
                        [$bCls, $bTxt] = $badgeMap[$a['status']] ?? ['muted', $a['status']];
                    ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:var(--lumina-text-title);"><?= siakad_e($a['nama_lengkap']) ?></div>
                                <small style="color:var(--lumina-text-light);"><?= siakad_e($a['nama_kelas'] ?? '-') ?> · <?= siakad_e($a['nis']) ?></small>
                            </td>
                            <td><span class="siakad-badge <?= $bCls ?>"><?= $bTxt ?></span></td>
                            <td style="font-family:monospace;font-weight:700;font-size:12px;">
                                <?= $a['jam_masuk'] ? substr($a['jam_masuk'], 0, 5) : '--:--' ?> / <?= $a['jam_pulang'] ? substr($a['jam_pulang'], 0, 5) : '--:--' ?>
                            </td>
                            <td><span class="siakad-badge muted"><?= siakad_e($a['metode']) ?></span></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="siakad-card">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
            <strong style="color:var(--lumina-navy);font-family:Outfit,sans-serif;font-size:15px;display:flex;align-items:center;gap:8px;">
                <iconify-icon icon="solar:refresh-circle-bold" width="18" style="color:var(--lumina-sky);"></iconify-icon>
                Riwayat Sinkronisasi Master LMS &amp; SSO
            </strong>
            <a href="<?= BASE_URL ?>/dashboard/admin/sync-master" class="siakad-btn siakad-btn-outline siakad-btn-sm">Kelola Sinkron</a>
        </div>
        <div class="siakad-table-wrap">
            <table class="siakad-table">
                <thead>
                    <tr><th>Scope</th><th>Status</th><th>Rekor</th><th>Waktu</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($recentSyncs)): ?>
                        <tr><td colspan="4" style="text-align:center;color:var(--lumina-text-muted);padding:24px;">Belum ada riwayat sinkronisasi master LMS.</td></tr>
                    <?php else: foreach ($recentSyncs as $sy): ?>
                        <tr>
                            <td><code style="font-size:11.5px;font-weight:700;color:var(--lumina-navy);"><?= siakad_e(strtoupper((string)$sy['sync_type'])) ?></code></td>
                            <td>
                                <span class="siakad-badge <?= ($sy['status'] ?? '') === 'success' ? 'success' : 'danger' ?>">
                                    <?= siakad_e(strtoupper((string)($sy['status'] ?? 'SUCCESS'))) ?>
                                </span>
                            </td>
                            <td style="font-weight:700;color:var(--lumina-text-title);"><?= (int)($sy['records_synced'] ?? 0) ?> data</td>
                            <td><small style="color:var(--lumina-text-light);"><?= date('d/m/Y H:i', strtotime($sy['created_at'])) ?></small></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
