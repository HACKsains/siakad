<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — SINKRONISASI 1-KLIK MASTER DATA & NILAI DARI LMS & SSO
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';

requireRole('admin');

$pdo = getDBConnection();

// AJAX Handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!siakad_verify_csrf()) {
        siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    }
    $action = (string)$_POST['action'];
    if ($action === 'run_sync') {
        $scope = trim((string)($_POST['scope'] ?? 'all'));
        $tp    = trim((string)($_POST['tahun_pelajaran'] ?? ''));
        $sem   = trim((string)($_POST['semester'] ?? ''));
        $res   = siakad_run_learn_sync($pdo, $scope, $tp, $sem);
        siakad_json($res);
    }
    if ($action === 'get_logs') {
        $logs = $pdo->query("SELECT * FROM siakad_sync_logs ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
        $stats = [
            'kelas' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_kelas")->fetchColumn(),
            'guru'  => (int)$pdo->query("SELECT COUNT(*) FROM siakad_guru")->fetchColumn(),
            'siswa' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_siswa")->fetchColumn(),
            'ortu'  => (int)$pdo->query("SELECT COUNT(*) FROM siakad_orang_tua")->fetchColumn(),
            'users' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_users")->fetchColumn(),
            'nilai' => (int)$pdo->query("SELECT COUNT(*) FROM erapor_nilai_sync")->fetchColumn(),
        ];
        $sek = $pdo->query("SELECT * FROM siakad_sekolah ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        siakad_json(['success' => true, 'logs' => $logs, 'stats' => $stats, 'sekolah' => $sek]);
    }
    siakad_json(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}

$sekolah = siakad_get_sekolah($pdo);
$stats = [
    'kelas' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_kelas")->fetchColumn(),
    'guru'  => (int)$pdo->query("SELECT COUNT(*) FROM siakad_guru")->fetchColumn(),
    'siswa' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_siswa")->fetchColumn(),
    'ortu'  => (int)$pdo->query("SELECT COUNT(*) FROM siakad_orang_tua")->fetchColumn(),
    'users' => (int)$pdo->query("SELECT COUNT(*) FROM siakad_users")->fetchColumn(),
    'nilai' => (int)$pdo->query("SELECT COUNT(*) FROM erapor_nilai_sync")->fetchColumn(),
];
$logs = $pdo->query("SELECT * FROM siakad_sync_logs ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Sinkron Master Data LMS & SSO';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <div class="siakad-toolbar-group">
        <span class="siakad-badge info">
            <iconify-icon icon="solar:link-circle-bold" width="14"></iconify-icon>
            Sumber LMS: <?= siakad_e(LEARN_BASE_URL) ?>
        </span>
        <span class="siakad-badge success">
            <iconify-icon icon="solar:shield-keyhole-bold" width="14"></iconify-icon>
            Zero-Trust HMAC-SHA256 + Margo One SSO
        </span>
    </div>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="triggerSync('master')">
            <iconify-icon icon="solar:users-group-two-rounded-bold" width="15"></iconify-icon> Sinkron Master Saja
        </button>
        <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" onclick="triggerSync('nilai')">
            <iconify-icon icon="solar:diploma-verified-bold" width="15"></iconify-icon> Tarik Nilai E-Rapor
        </button>
        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" id="btnSyncAll" onclick="triggerSync('all')">
            <iconify-icon icon="solar:refresh-circle-bold" width="16"></iconify-icon> Sinkron Semua Sekarang
        </button>
    </div>
</div>

<!-- Identitas Sekolah Read-Only dari LMS -->
<div class="siakad-card" style="margin-bottom:16px;background:linear-gradient(135deg, rgba(29,59,94,0.03), rgba(13,122,135,0.06));">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;">
        <div>
            <div style="font-size:11px;font-weight:800;text-transform:uppercase;color:var(--lumina-teal);letter-spacing:0.06em;">
                Identitas Sekolah (100% Sinkron Read-Only dari Ilmuna Learn)
            </div>
            <div id="syncSekolahNama" style="font-family:Outfit,sans-serif;font-size:20px;font-weight:800;color:var(--lumina-navy);margin-top:3px;">
                <?= siakad_e($sekolah['nama_sekolah']) ?>
            </div>
            <div id="syncSekolahMeta" style="font-size:12.5px;color:var(--lumina-text-muted);margin-top:4px;">
                NPSN: <strong><?= siakad_e($sekolah['npsn'] ?: '-') ?></strong> ·
                Kepala Sekolah: <strong><?= siakad_e($sekolah['nama_kepala_sekolah'] ?: '-') ?></strong> ·
                TP Aktif: <strong><?= siakad_e($sekolah['tahun_pelajaran_aktif']) ?> (<?= siakad_e($sekolah['semester_aktif']) ?>)</strong>
            </div>
        </div>
        <span class="siakad-badge info">
            <iconify-icon icon="solar:lock-bold" width="13"></iconify-icon>
            Dikelola Tunggal di Ilmuna Learn
        </span>
    </div>
</div>

<div class="siakad-card">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
        <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);">Riwayat Log Sinkronisasi (siakad_sync_logs)</strong>
        <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="refreshSyncLogs()">
            <iconify-icon icon="solar:restart-bold" width="14"></iconify-icon> Segarkan
        </button>
    </div>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr><th>Waktu</th><th>Sumber</th><th>Cakupan</th><th>Data</th><th>Status</th><th>Detail</th></tr>
            </thead>
            <tbody id="syncLogBody">
                <?php if (empty($logs)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--lumina-text-muted);">Belum ada riwayat sinkronisasi. Klik <strong>Sinkron Semua Sekarang</strong> di atas.</td></tr>
                <?php else: foreach ($logs as $l): ?>
                    <tr>
                        <td style="white-space:nowrap;font-size:12px;"><?= date('d/m/Y H:i:s', strtotime($l['created_at'])) ?></td>
                        <td><span class="siakad-badge info"><?= strtoupper(siakad_e($l['source_app'])) ?></span></td>
                        <td><strong><?= siakad_e($l['sync_type']) ?></strong></td>
                        <td><?= (int)$l['records_synced'] ?></td>
                        <td><span class="siakad-badge <?= $l['status'] === 'success' ? 'success' : 'danger' ?>"><?= strtoupper(siakad_e($l['status'])) ?></span></td>
                        <td style="font-size:12px;color:var(--lumina-text-body);"><?= siakad_e($l['message']) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
async function triggerSync(scope) {
    const btn = document.getElementById('btnSyncAll');
    if (btn) btn.disabled = true;
    Ilmuna.toast('info', 'Sinkronisasi Berjalan', 'Menarik data terbaru dari Ilmuna Learn (' + scope + ')...');
    try {
        const fd = new FormData();
        fd.append('action', 'run_sync');
        fd.append('scope', scope);
        fd.append('csrf_token', window.SIAKAD_CSRF);
        const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/sync-master', { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Sinkronisasi Berhasil', res.message);
            await refreshSyncLogs();
        } else {
            Ilmuna.error('Sinkronisasi Gagal', res.message || 'Terjadi kesalahan.');
        }
    } catch (err) {
        Ilmuna.error('Kesalahan Jaringan', err.message);
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function refreshSyncLogs() {
    const fd = new FormData();
    fd.append('action', 'get_logs');
    fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/sync-master', { method: 'POST', body: fd });
    if (!res.success) return;
    if (res.sekolah) {
        document.getElementById('syncSekolahNama').textContent = res.sekolah.nama_sekolah || 'Ilmuna Academy';
        document.getElementById('syncSekolahMeta').innerHTML =
            'NPSN: <strong>' + Ilmuna.escape(res.sekolah.npsn || '-') + '</strong> · ' +
            'Kepala Sekolah: <strong>' + Ilmuna.escape(res.sekolah.nama_kepala_sekolah || '-') + '</strong> · ' +
            'TP Aktif: <strong>' + Ilmuna.escape(res.sekolah.tahun_pelajaran_aktif || '-') + ' (' + Ilmuna.escape(res.sekolah.semester_aktif || '-') + ')</strong>';
    }
    const tbody = document.getElementById('syncLogBody');
    if (!res.logs || !res.logs.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--lumina-text-muted);">Belum ada log.</td></tr>';
        return;
    }
    tbody.innerHTML = res.logs.map(l => `
        <tr>
            <td style="white-space:nowrap;font-size:12px;">${Ilmuna.escape(l.created_at)}</td>
            <td><span class="siakad-badge info">${Ilmuna.escape((l.source_app || '').toUpperCase())}</span></td>
            <td><strong>${Ilmuna.escape(l.sync_type)}</strong></td>
            <td>${Number(l.records_synced || 0)}</td>
            <td><span class="siakad-badge ${l.status === 'success' ? 'success' : 'danger'}">${Ilmuna.escape((l.status || '').toUpperCase())}</span></td>
            <td style="font-size:12px;">${Ilmuna.escape(l.message || '')}</td>
        </tr>
    `).join('');
}
</script>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
