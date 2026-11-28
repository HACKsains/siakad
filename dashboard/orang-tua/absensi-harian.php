<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PORTAL ORANG TUA: MONITORING ABSENSI HARIAN ANAK (MULTI-ANAK)
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/parent-context.php';

requireRole(['orang_tua', 'siswa', 'admin']);

$pdo  = getDBConnection();
$user = getCurrentUser();
$ctx  = siakad_resolve_parent_children($pdo, $user);
$children    = $ctx['children'];
$activeChild = $ctx['active'];

$bulanPick = (int)($_GET['bulan'] ?? date('n'));
$tahunPick = (int)($_GET['tahun'] ?? date('Y'));

$logs = [];
$counts = ['H' => 0, 'T' => 0, 'I' => 0, 'S' => 0, 'A' => 0];
$todayRow = null;

if ($activeChild) {
    $stToday = $pdo->prepare("SELECT * FROM absensi_harian WHERE id_siswa = :sid AND tanggal = CURDATE() LIMIT 1");
    $stToday->execute(['sid' => (int)$activeChild['id']]);
    $todayRow = $stToday->fetch(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("
        SELECT * FROM absensi_harian
        WHERE id_siswa = :sid AND MONTH(tanggal) = :bln AND YEAR(tanggal) = :thn
        ORDER BY tanggal DESC
    ");
    $st->execute(['sid' => (int)$activeChild['id'], 'bln' => $bulanPick, 'thn' => $tahunPick]);
    $logs = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($logs as $l) {
        if (isset($counts[$l['status']])) $counts[$l['status']]++;
    }
}

$pageTitle = 'Absensi Harian Anak';
require_once BASE_PATH . '/includes/header.php';
siakad_render_child_switcher($children, $activeChild, BASE_URL . '/dashboard/orang-tua/absensi-harian');
?>

<?php if ($activeChild): ?>
<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group">
        <input type="hidden" name="anak" value="<?= (int)$activeChild['id'] ?>">
        <select name="bulan" class="siakad-select">
            <?php for ($b = 1; $b <= 12; $b++): ?>
                <option value="<?= $b ?>" <?= $b === $bulanPick ? 'selected' : '' ?>><?= siakad_bulan_indo($b) ?></option>
            <?php endfor; ?>
        </select>
        <input type="number" name="tahun" class="siakad-input" value="<?= $tahunPick ?>" style="width:95px;">
        <button type="submit" class="siakad-btn siakad-btn-primary siakad-btn-sm"><iconify-icon icon="solar:filter-bold" width="15"></iconify-icon> Tampilkan</button>
    </form>
    <span class="siakad-badge info">Tercatat Real-Time dari Kiosk QR / RFID / Wali Kelas</span>
</div>

<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead><tr><th>Tanggal</th><th>Status</th><th>Jam Masuk</th><th>Jam Pulang</th><th>Terlambat</th><th>Metode</th><th>Keterangan</th></tr></thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--lumina-text-muted);">Belum ada riwayat absensi harian pada bulan ini.</td></tr>
                <?php else: foreach ($logs as $l):
                    $m = ['H' => ['success', 'Hadir (Tepat Waktu)'], 'T' => ['danger', 'Terlambat'], 'I' => ['warning', 'Izin (LMS)'], 'S' => ['purple', 'Sakit (LMS)'], 'A' => ['danger', 'Alpa']];
                    [$cls, $txt] = $m[$l['status']] ?? ['muted', $l['status']];
                ?>
                <tr>
                    <td style="font-weight:700;"><?= siakad_tanggal_indo($l['tanggal']) ?></td>
                    <td><span class="siakad-badge <?= $cls ?>"><?= $txt ?></span></td>
                    <td style="font-family:monospace;font-weight:700;"><?= $l['jam_masuk'] ? substr($l['jam_masuk'], 0, 5) . ' WIB' : '-' ?></td>
                    <td style="font-family:monospace;font-weight:700;"><?= $l['jam_pulang'] ? substr($l['jam_pulang'], 0, 5) . ' WIB' : '-' ?></td>
                    <td style="font-weight:700;color:<?= (int)$l['durasi_terlambat_menit'] > 0 ? '#DC2626' : '#64748B' ?>;"><?= (int)$l['durasi_terlambat_menit'] > 0 ? ('Terlambat ' . (int)$l['durasi_terlambat_menit'] . ' mnt' . ($l['surat_terlambat_dicetak'] ? ' (Surat Tercetak)' : '')) : '-' ?></td>
                    <td><span class="siakad-badge muted"><?= siakad_e($l['metode']) ?></span></td>
                    <td style="font-size:12px;color:#475569;"><?= siakad_e($l['keterangan'] ?: '-') ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
