<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PORTAL ORANG TUA (MULTI-ANAK): TAGIHAN GSM, BAYAR ONLINE/CASH & MUTASI
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/parent-context.php';
require_once BASE_PATH . '/includes/payment-gateway.php';

requireRole(['orang_tua', 'siswa', 'admin']);

$pdo       = getDBConnection();
$user      = getCurrentUser();
$cycleInfo = siakad_gsm_ensure_cycle_and_bills($pdo);
$sekolah   = siakad_get_sekolah($pdo);
$baseTp    = (string)($cycleInfo['active_tp'] ?? $sekolah['tahun_pelajaran_aktif'] ?? '2026/2027');
$tpAktif   = trim((string)($_GET['tp'] ?? $baseTp));

$ctx         = siakad_resolve_parent_children($pdo, $user);
$children    = $ctx['children'];
$activeChild = $ctx['active'];

$completedPrevTp = null;
$availableTps    = [$baseTp];
if ($activeChild) {
    // Jika siswa sudah lunas 12 bulan penuh (1 tahun) di TP berjalan, otomatis gulirkan & alihkan tampilan ke TP berikutnya
    $rolledNext = siakad_gsm_auto_rollover_student_if_completed($pdo, (int)$activeChild['id'], $baseTp);
    if ($rolledNext !== null) {
        $completedPrevTp = $baseTp;
        if (!in_array($rolledNext, $availableTps, true)) {
            $availableTps[] = $rolledNext;
        }
        if (!isset($_GET['tp'])) {
            $tpAktif = $rolledNext;
        }
    }
    $stTps = $pdo->prepare("SELECT DISTINCT tahun_pelajaran FROM gsm_tagihan WHERE id_siswa = :sid ORDER BY tahun_pelajaran DESC");
    $stTps->execute(['sid' => (int)$activeChild['id']]);
    foreach ($stTps->fetchAll(PDO::FETCH_COLUMN) as $tRow) {
        if (!in_array($tRow, $availableTps, true)) $availableTps[] = (string)$tRow;
    }
    rsort($availableTps);
}

// Helper: arahkan URL order pending yang masih aktif langsung ke Langkah 2 (Bayar)
function ortu_resolve_pay_url(string $url): string {
    if ($url === '') return '';
    if (strpos($url, 'payment-checkout.php') !== false && strpos($url, 'pay=1') === false) {
        return $url . (strpos($url, '?') === false ? '?pay=1' : '&pay=1');
    }
    return $url;
}

// AJAX Pengajuan Pembayaran Cash / Tunai (serta dukungan opsional unggah bukti transfer manual)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['pay_cash', 'upload_bukti'], true)) {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);

    $idTag = (int)($_POST['id_tagihan'] ?? 0);
    $peng  = trim((string)($_POST['nama_pengirim'] ?? $user['full_name']));
    $bank  = trim((string)($_POST['bank_asal'] ?? ''));

    $stT = $pdo->prepare("SELECT * FROM gsm_tagihan WHERE id = :tid LIMIT 1");
    $stT->execute(['tid' => $idTag]);
    $tag = $stT->fetch(PDO::FETCH_ASSOC);
    if (!$tag) siakad_json(['success' => false, 'message' => 'Tagihan tidak ditemukan.']);
    if ($tag['status'] === 'lunas') siakad_json(['success' => false, 'message' => 'Tagihan ini sudah lunas.']);

    $buktiRelPath = null;
    $hasUpload    = !empty($_FILES['bukti_file']['tmp_name']) && (int)($_FILES['bukti_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

    if ($hasUpload) {
        if ((int)$_FILES['bukti_file']['size'] > 3 * 1024 * 1024) {
            siakad_json(['success' => false, 'message' => 'Ukuran berkas melebihi batas maksimal 3 MB.']);
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($_FILES['bukti_file']['tmp_name']);
        $allowedMimes = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
            'application/pdf' => 'pdf',
        ];
        if (!isset($allowedMimes[$mime])) {
            siakad_json(['success' => false, 'message' => 'Format file tidak didukung (' . $mime . '). Gunakan JPG, PNG, WEBP, atau PDF.']);
        }

        $dir = BASE_PATH . '/uploads/gsm_bukti';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $newName = 'gsm_bukti_' . bin2hex(random_bytes(8)) . '.' . $allowedMimes[$mime];
        $dest    = $dir . '/' . $newName;
        if (!move_uploaded_file($_FILES['bukti_file']['tmp_name'], $dest)) {
            siakad_json(['success' => false, 'message' => 'Gagal menyimpan file bukti ke server.']);
        }
        $buktiRelPath = 'uploads/gsm_bukti/' . $newName;
    }

    $metodeLabel = $hasUpload ? 'Transfer Bank' : 'Tunai';
    $gwProvider  = $hasUpload ? 'manual' : 'cash';
    $kode        = siakad_generate_gsm_kode('GSM');

    $stP = $pdo->prepare("
        INSERT INTO gsm_pembayaran
        (kode_transaksi, id_tagihan, id_siswa, nominal_bayar, metode_bayar, gateway_provider, nama_pengirim, bank_asal, bukti_file, status_verifikasi)
        VALUES (:kd, :tid, :sid, :nom, :met, :prov, :png, :bnk, :fl, 'pending')
    ");
    $stP->execute([
        'kd'   => $kode,
        'tid'  => $idTag,
        'sid'  => (int)$tag['id_siswa'],
        'nom'  => (float)$tag['nominal_tagihan'],
        'met'  => $metodeLabel,
        'prov' => $gwProvider,
        'png'  => $peng ?: $user['full_name'],
        'bnk'  => $bank !== '' ? $bank : ($hasUpload ? 'Transfer Manual' : 'Loket Bendahara'),
        'fl'   => $buktiRelPath,
    ]);
    $pdo->prepare("UPDATE gsm_tagihan SET status = 'menunggu_verifikasi' WHERE id = :tid")->execute(['tid' => $idTag]);

    $msgSukses = $hasUpload
        ? 'Pengajuan transfer manual berhasil dikirim (' . $kode . '). Menunggu verifikasi Bendahara.'
        : 'Pengajuan pembayaran Cash / Tunai berhasil dicatat (' . $kode . '). Silakan lakukan pembayaran tunai ke Bendahara sekolah.';
    siakad_json(['success' => true, 'message' => $msgSukses]);
}

$pgCfg           = siakad_pg_config($pdo);
$bankInfo        = siakad_gsm_bank_info();
$pgFinishSettled = false;
$pgFinishOrderId = trim((string)($_GET['order_id'] ?? ''));

if ($activeChild && $pgCfg['provider'] === 'midtrans' && $pgCfg['server_key'] !== '' && (isset($_GET['pg_finish']) || $pgFinishOrderId !== '')) {
    if ($pgFinishOrderId !== '') {
        $syncRes = siakad_pg_sync_midtrans_status($pdo, $pgFinishOrderId);
        if (!empty($syncRes['settled'])) {
            $pgFinishSettled = true;
        }
    } else {
        $stPend = $pdo->prepare("SELECT gateway_order_id FROM gsm_pembayaran WHERE id_siswa = :sid AND gateway_provider = 'midtrans' AND status_verifikasi = 'pending' AND gateway_order_id IS NOT NULL ORDER BY id DESC LIMIT 5");
        $stPend->execute(['sid' => (int)$activeChild['id']]);
        foreach ($stPend->fetchAll(PDO::FETCH_COLUMN) as $pOid) {
            $syncRes = siakad_pg_sync_midtrans_status($pdo, (string)$pOid);
            if (!empty($syncRes['settled'])) {
                $pgFinishSettled = true;
            }
        }
    }
}

$tagihanList = [];
$mutasiList  = [];
$sum = ['lunas_cnt' => 0, 'belum_cnt' => 0, 'total_tagihan' => 0, 'total_lunas' => 0];

if ($activeChild) {
    $curYmOrtu = ((int)date('Y') * 100) + (int)date('n');
    $stG = $pdo->prepare("
        SELECT t.*,
               (SELECT p.id FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'verified' ORDER BY p.id DESC LIMIT 1) AS verified_pay_id,
               (SELECT p.gateway_payment_url FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'pending' AND p.gateway_payment_url IS NOT NULL AND (p.expired_at IS NULL OR p.expired_at > NOW()) ORDER BY p.id DESC LIMIT 1) AS pending_gw_url
        FROM gsm_tagihan t
        WHERE t.id_siswa = :sid
          AND t.tahun_pelajaran = :tp
          AND (((t.tahun_tagihan * 100) + t.bulan_angka) <= :cur_ym OR t.status IN ('lunas','dibebaskan','menunggu_verifikasi'))
        ORDER BY t.tahun_tagihan ASC, t.bulan_angka ASC
    ");
    $stG->execute(['sid' => (int)$activeChild['id'], 'tp' => $tpAktif, 'cur_ym' => $curYmOrtu]);
    $tagihanList = $stG->fetchAll(PDO::FETCH_ASSOC);

    // Jika ini adalah TP berikutnya hasil rollover otomatis (sebelum Juli tiba), tampilkan bulan pertama (Juli) dari awal TP baru
    if (empty($tagihanList)) {
        $stFirst = $pdo->prepare("
            SELECT t.*,
                   (SELECT p.id FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'verified' ORDER BY p.id DESC LIMIT 1) AS verified_pay_id,
                   (SELECT p.gateway_payment_url FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'pending' AND p.gateway_payment_url IS NOT NULL AND (p.expired_at IS NULL OR p.expired_at > NOW()) ORDER BY p.id DESC LIMIT 1) AS pending_gw_url
            FROM gsm_tagihan t
            WHERE t.id_siswa = :sid AND t.tahun_pelajaran = :tp
            ORDER BY t.tahun_tagihan ASC, t.bulan_angka ASC
            LIMIT 1
        ");
        $stFirst->execute(['sid' => (int)$activeChild['id'], 'tp' => $tpAktif]);
        $tagihanList = $stFirst->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($tagihanList as $t) {
        if ($t['status'] === 'lunas' || $t['status'] === 'dibebaskan') {
            $sum['lunas_cnt']++;
            $sum['total_lunas'] += (float)$t['nominal_tagihan'];
        } else {
            $sum['belum_cnt']++;
            $sum['total_tagihan'] += (float)$t['nominal_tagihan'];
        }
    }

    $stM = $pdo->prepare("
        SELECT p.*, t.bulan_angka, t.tahun_tagihan, m.kode_mutasi
        FROM gsm_pembayaran p
        JOIN gsm_tagihan t ON t.id = p.id_tagihan
        LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
        WHERE p.id_siswa = :sid
        ORDER BY p.id DESC LIMIT 20
    ");
    $stM->execute(['sid' => (int)$activeChild['id']]);
    $mutasiList = $stM->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'Portal Orang Tua — Tagihan & Mutasi GSM';
require_once BASE_PATH . '/includes/header.php';

siakad_render_child_switcher($children, $activeChild, BASE_URL . '/dashboard/orang-tua');
?>

<style>
.ortu-actions {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 6px;
    flex-wrap: wrap;
}
.pay-mode-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 14px;
}
.pay-mode-card {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
    padding: 14px;
    border-radius: 16px;
    border: 1.5px solid #E2E8F0;
    background: #FFFFFF;
    cursor: pointer;
    text-align: left;
    transition: all 0.18s ease;
    font-family: inherit;
    min-height: 112px;
}
.pay-mode-card:hover:not(:disabled) {
    border-color: #52B2DC;
    background: #F8FAFC;
    transform: translateY(-1px);
}
.pay-mode-card.is-selected {
    border-color: #0D7A87;
    background: linear-gradient(135deg, #F0FDFA 0%, #ECFEFF 100%);
    box-shadow: 0 0 0 3px rgba(13, 122, 135, 0.14);
}
.pay-mode-card:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    background: #F8FAFC;
}
.pay-mode-head {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.pay-mode-ico {
    width: 38px;
    height: 38px;
    border-radius: 11px;
    background: #F1F5F9;
    color: #1D3B5E;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    transition: all 0.18s ease;
}
.pay-mode-card.is-selected .pay-mode-ico {
    background: linear-gradient(135deg, #1D3B5E, #0D7A87);
    color: #FFFFFF;
}
.pay-mode-check {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    border: 2px solid #CBD5E1;
    background: #FFFFFF;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #FFFFFF;
    font-size: 12px;
    transition: all 0.18s ease;
}
.pay-mode-card.is-selected .pay-mode-check {
    border-color: #0D7A87;
    background: #0D7A87;
}
.pay-mode-title {
    font-family: 'Outfit', sans-serif;
    font-size: 14.5px;
    font-weight: 800;
    color: #1D3B5E;
    line-height: 1.2;
}
.pay-mode-desc {
    font-size: 11.5px;
    color: #64748B;
    line-height: 1.4;
}
.pay-mode-pill {
    display: inline-block;
    margin-top: auto;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.pay-mode-pill.online { background: #CCFBF1; color: #0F766E; }
.pay-mode-pill.cash   { background: #FEF3C7; color: #B45309; }

.pay-info-box {
    border-radius: 12px;
    padding: 11px 13px;
    font-size: 12px;
    line-height: 1.5;
    margin-bottom: 12px;
}
.pay-info-box.online {
    background: #F0F9FF;
    border-left: 4px solid #0D7A87;
    color: #0F172A;
}
.pay-info-box.cash {
    background: #FFFBEB;
    border-left: 4px solid #F59E0B;
    color: #78350F;
}
.is-hidden { display: none !important; }

@media (max-width: 480px) {
    .pay-mode-grid {
        grid-template-columns: 1fr;
    }
    .pay-mode-card {
        min-height: auto;
    }
    .ortu-actions {
        justify-content: flex-start;
    }
    .ortu-actions .siakad-btn {
        min-height: 38px;
    }
}
</style>

<?php if ($activeChild): ?>
<?php if (isset($_GET['pg_paid']) || $pgFinishSettled): ?>
<script>window.addEventListener('load', () => { if (window.Ilmuna) Ilmuna.success('Pembayaran Lunas!', 'Pembayaran online GSM Anda berhasil diverifikasi otomatis oleh Payment Gateway & bukti mutasi dikirim ke Gmail.'); });</script>
<?php endif; ?>

<!-- Daftar Tagihan Bulanan Anak -->
<div class="siakad-card" style="margin-bottom:16px;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
        <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:flex;align-items:center;gap:8px;">
            <iconify-icon icon="solar:calendar-bold" width="18" style="color:var(--lumina-sky);"></iconify-icon>
            Tagihan GSM Bulanan — <?= siakad_e($activeChild['nama_lengkap']) ?>
        </strong>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <?php if ($completedPrevTp !== null): ?>
                <span class="siakad-badge success">TP <?= siakad_e($completedPrevTp) ?> Lunas 1 Tahun Penuh (12/12)</span>
            <?php endif; ?>
            <?php if (count($availableTps) > 1): ?>
                <form method="GET" style="margin:0;">
                    <input type="hidden" name="anak" value="<?= (int)$activeChild['id'] ?>">
                    <select name="tp" class="siakad-select" style="padding:5px 10px;font-size:12px;" onchange="siakadLazySubmitForm(this.form)">
                        <?php foreach ($availableTps as $tpOpt): ?>
                            <option value="<?= siakad_e($tpOpt) ?>" <?= $tpOpt === $tpAktif ? 'selected' : '' ?>>TP <?= siakad_e($tpOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php else: ?>
                <span class="siakad-badge info">TP <?= siakad_e($tpAktif) ?></span>
            <?php endif; ?>
        </div>
    </div>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr><th>Bulan</th><th>Jatuh Tempo</th><th>Nominal</th><th>Status</th><th style="text-align:right;">Aksi Pembayaran / Kuitansi</th></tr>
            </thead>
            <tbody>
                <?php if (empty($tagihanList)): ?>
                    <tr><td colspan="5" style="text-align:center;padding:24px;color:var(--lumina-text-muted);">Belum ada tagihan GSM diterbitkan untuk tahun pelajaran ini.</td></tr>
                <?php else: foreach ($tagihanList as $t):
                    $blnNama = siakad_bulan_indo((int)$t['bulan_angka']) . ' ' . (int)$t['tahun_tagihan'];
                    $st = $t['status'];
                    $isJt = in_array($st, ['belum_bayar', 'ditolak'], true) && strtotime($t['jatuh_tempo']) < strtotime(date('Y-m-d'));
                    $bCls = $st === 'lunas' ? 'success' : ($st === 'dibebaskan' ? 'info' : ($st === 'menunggu_verifikasi' ? 'warning' : ($isJt ? 'danger' : 'muted')));
                    $bTxt = $st === 'lunas' ? 'LUNAS' : ($st === 'dibebaskan' ? 'BEASISWA 100%' : ($st === 'menunggu_verifikasi' ? 'MENUNGGU BAYAR / VERIF' : ($isJt ? 'JATUH TEMPO' : 'BELUM BAYAR')));
                    $pendingPayUrl = !empty($t['pending_gw_url']) ? ortu_resolve_pay_url((string)$t['pending_gw_url']) : '';
                ?>
                <tr>
                    <td><strong><?= siakad_e($blnNama) ?></strong><br><small style="color:#64748B;font-family:monospace;"><?= siakad_e($t['kode_tagihan']) ?></small></td>
                    <td><?= siakad_tanggal_indo($t['jatuh_tempo']) ?></td>
                    <td style="font-weight:800;color:var(--lumina-navy);">
                        <?= siakad_format_rupiah($t['nominal_tagihan']) ?>
                        <?php if ((float)$t['potongan'] > 0): ?><br><small style="color:#059669;">Potongan <?= siakad_format_rupiah($t['potongan']) ?></small><?php endif; ?>
                    </td>
                    <td><span class="siakad-badge <?= $bCls ?>"><?= $bTxt ?></span></td>
                    <td style="text-align:right;">
                        <div class="ortu-actions">
                            <?php if ($st === 'lunas' && !empty($t['verified_pay_id'])): ?>
                                <a target="_blank" href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$t['verified_pay_id'] ?>" class="siakad-btn siakad-btn-emerald siakad-btn-sm">
                                    <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> Unduh Kuitansi PDF
                                </a>
                            <?php elseif ($st === 'dibebaskan'): ?>
                                <span class="siakad-badge info">Bebas Iuran</span>
                            <?php else: ?>
                                <?php if ($pendingPayUrl !== ''): ?>
                                    <a href="<?= siakad_e($pendingPayUrl) ?>" class="siakad-btn siakad-btn-gold siakad-btn-sm">
                                        <iconify-icon icon="solar:card-transfer-bold" width="14"></iconify-icon> Lanjutkan Bayar
                                    </a>
                                <?php endif; ?>
                                <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openPayModal(<?= (int)$t['id'] ?>, '<?= siakad_e($blnNama) ?>', <?= (float)$t['nominal_tagihan'] ?>, '<?= siakad_e($pendingPayUrl) ?>')">
                                    <iconify-icon icon="solar:wallet-money-bold" width="14"></iconify-icon> <?= $pendingPayUrl !== '' ? 'Metode Lain' : 'Bayar' ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Riwayat Mutasi Pembayaran Anak -->
<div class="siakad-card">
    <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:block;margin-bottom:12px;">Riwayat Transaksi &amp; Mutasi Pembayaran</strong>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead><tr><th>Tanggal</th><th>Kode Transaksi</th><th>Bulan</th><th>Metode</th><th>Nominal</th><th>Status</th><th>Kuitansi</th></tr></thead>
            <tbody>
                <?php if (empty($mutasiList)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:20px;color:var(--lumina-text-muted);">Belum ada riwayat transaksi pembayaran.</td></tr>
                <?php else: foreach ($mutasiList as $p):
                    $isMutasiPendingAktif = (
                        $p['status_verifikasi'] === 'pending'
                        && !empty($p['gateway_payment_url'])
                        && (empty($p['expired_at']) || strtotime((string)$p['expired_at']) > time())
                    );
                ?>
                <tr>
                    <td style="font-size:12px;"><?= date('d/m/Y H:i', strtotime($p['tanggal_bayar'])) ?></td>
                    <td style="font-family:monospace;font-weight:700;"><?= siakad_e($p['kode_transaksi']) ?></td>
                    <td><?= siakad_bulan_singkat((int)$p['bulan_angka']) . ' ' . (int)$p['tahun_tagihan'] ?></td>
                    <td><?= siakad_e($p['metode_bayar']) ?></td>
                    <td style="font-weight:800;"><?= siakad_format_rupiah($p['nominal_bayar']) ?></td>
                    <td><span class="siakad-badge <?= $p['status_verifikasi'] === 'verified' ? 'success' : ($p['status_verifikasi'] === 'pending' ? 'warning' : 'danger') ?>"><?= strtoupper(siakad_e($p['status_verifikasi'])) ?></span></td>
                    <td>
                        <?php if ($p['status_verifikasi'] === 'verified'): ?>
                            <a target="_blank" href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$p['id'] ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">PDF</a>
                        <?php elseif ($isMutasiPendingAktif): ?>
                            <a href="<?= siakad_e(ortu_resolve_pay_url((string)$p['gateway_payment_url'])) ?>" class="siakad-btn siakad-btn-gold siakad-btn-sm">Bayar</a>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL PILIH METODE PEMBAYARAN (2 PILIHAN: ONLINE / CASH) -->
<div class="ilm-modal-backdrop" id="modalPayMethod">
    <div class="ilm-modal-dialog" style="max-width:500px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:wallet-money-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Pilih Metode Pembayaran</h3>
                    <p class="ilm-modal-header__subtitle" id="payModalSub">-</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalPayMethod')">
                <iconify-icon icon="solar:close-circle-bold"></iconify-icon>
            </button>
        </div>

        <form id="formPayMethod" onsubmit="submitPayMethod(event)" enctype="multipart/form-data">
            <input type="hidden" name="id_tagihan" id="pay_tag_id">
            <input type="hidden" id="pay_mode_val" value="<?= $pgCfg['enabled'] ? 'online' : 'cash' ?>">
            <input type="hidden" id="pay_pending_url" value="">

            <div class="ilm-modal-body">
                <div style="text-align:center;padding:12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:14px;margin-bottom:14px;">
                    <div style="font-size:11px;color:#64748B;font-weight:700;letter-spacing:0.06em;">TOTAL TAGIHAN GSM</div>
                    <div id="payModalAmt" style="font-family:Outfit,sans-serif;font-size:26px;font-weight:900;color:var(--lumina-navy);">Rp 0</div>
                </div>

                <!-- 2 PILIHAN UTAMA: ONLINE & CASH -->
                <div class="pay-mode-grid" role="radiogroup" aria-label="Metode Pembayaran">
                    <button
                        type="button"
                        id="cardModeOnline"
                        class="pay-mode-card <?= $pgCfg['enabled'] ? 'is-selected' : '' ?>"
                        onclick="selectPayMode('online')"
                        <?= $pgCfg['enabled'] ? '' : 'disabled' ?>
                    >
                        <div class="pay-mode-head">
                            <span class="pay-mode-ico"><iconify-icon icon="solar:qr-code-bold"></iconify-icon></span>
                            <span class="pay-mode-check"><iconify-icon icon="solar:check-read-bold"></iconify-icon></span>
                        </div>
                        <div class="pay-mode-title">Online</div>
                        <div class="pay-mode-desc">QRIS, VA Bank (BRI/BCA/BNI/Mandiri) &amp; GoPay</div>
                        <span class="pay-mode-pill online"><?= $pgCfg['enabled'] ? 'Auto-Lunas Webhook' : 'Nonaktif' ?></span>
                    </button>

                    <button
                        type="button"
                        id="cardModeCash"
                        class="pay-mode-card <?= $pgCfg['enabled'] ? '' : 'is-selected' ?>"
                        onclick="selectPayMode('cash')"
                    >
                        <div class="pay-mode-head">
                            <span class="pay-mode-ico"><iconify-icon icon="solar:banknote-2-bold"></iconify-icon></span>
                            <span class="pay-mode-check"><iconify-icon icon="solar:check-read-bold"></iconify-icon></span>
                        </div>
                        <div class="pay-mode-title">Cash / Tunai</div>
                        <div class="pay-mode-desc">Bayar langsung ke Bendahara atau transfer manual</div>
                        <span class="pay-mode-pill cash">Pengajuan ke Bendahara</span>
                    </button>
                </div>

                <!-- PANEL INFO ONLINE -->
                <div id="panelModeOnline" class="<?= $pgCfg['enabled'] ? '' : 'is-hidden' ?>">
                    <div class="pay-info-box online">
                        <strong>Pembayaran Online Instan:</strong> Anda akan diarahkan ke halaman checkout untuk memilih <strong>QRIS, BRI VA, BCA VA, BNI VA, Mandiri, atau GoPay</strong>. Status tagihan otomatis <strong>LUNAS</strong> setelah pembayaran diterima.
                    </div>
                </div>

                <!-- PANEL FORM CASH / MANUAL -->
                <div id="panelModeCash" class="<?= $pgCfg['enabled'] ? 'is-hidden' : '' ?>">
                    <div class="pay-info-box cash">
                        <strong>Pembayaran Cash / Manual:</strong> Bayar tunai langsung di loket Bendahara <strong><?= siakad_e($sekolah['nama_sekolah'] ?? APP_NAME) ?></strong><?= $bankInfo !== '' ? (' atau transfer ke rekening <strong>' . siakad_e($bankInfo) . '</strong>') : '' ?>.
                    </div>
                    <div class="siakad-form-group" style="margin-bottom:10px;">
                        <label>Nama Pembayar / Pengirim</label>
                        <input type="text" name="nama_pengirim" id="cash_nama_pengirim" class="siakad-input" value="<?= siakad_e($user['full_name']) ?>">
                    </div>
                    <div class="siakad-form-group" style="margin-bottom:10px;">
                        <label>Keterangan / Bank Asal <small style="color:#64748B;">(Opsional)</small></label>
                        <input type="text" name="bank_asal" id="cash_bank_asal" class="siakad-input" placeholder="Contoh: Tunai di Loket Bendahara / Transfer BRI">
                    </div>
                    <div class="siakad-form-group">
                        <label>Unggah Bukti Bayar / Transfer <small style="color:#64748B;">(Opsional — JPG/PNG/WEBP/PDF, maks. 3 MB)</small></label>
                        <input type="file" name="bukti_file" id="cash_bukti_file" class="siakad-input" accept=".jpg,.jpeg,.png,.webp,.pdf">
                    </div>
                </div>
            </div>

            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalPayMethod')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary" id="btnSubmitPayMethod">
                    <iconify-icon icon="solar:arrow-right-bold" id="btnPayModeIcon"></iconify-icon>
                    <span id="btnPayModeLabel"><?= $pgCfg['enabled'] ? 'Lanjut Bayar Online' : 'Ajukan Bayar Cash' ?></span>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const PG_ONLINE_ENABLED = <?= $pgCfg['enabled'] ? 'true' : 'false' ?>;

function openPayModal(idTag, blnLabel, nom, pendingUrl) {
    document.getElementById('pay_tag_id').value = idTag;
    document.getElementById('pay_pending_url').value = pendingUrl || '';
    document.getElementById('payModalSub').textContent = 'Tagihan GSM ' + blnLabel;
    document.getElementById('payModalAmt').textContent = siakadRupiah(nom);

    const fileInput = document.getElementById('cash_bukti_file');
    if (fileInput) fileInput.value = '';
    const bankInput = document.getElementById('cash_bank_asal');
    if (bankInput) bankInput.value = '';

    selectPayMode(PG_ONLINE_ENABLED ? 'online' : 'cash');
    openIlmunaModal('modalPayMethod');
}

function selectPayMode(mode) {
    if (mode === 'online' && !PG_ONLINE_ENABLED) mode = 'cash';
    document.getElementById('pay_mode_val').value = mode;

    const cardOnline  = document.getElementById('cardModeOnline');
    const cardCash    = document.getElementById('cardModeCash');
    const panelOnline = document.getElementById('panelModeOnline');
    const panelCash   = document.getElementById('panelModeCash');
    const btnLbl      = document.getElementById('btnPayModeLabel');
    const btnIco      = document.getElementById('btnPayModeIcon');
    const namaInput   = document.getElementById('cash_nama_pengirim');

    if (cardOnline)  cardOnline.classList.toggle('is-selected', mode === 'online');
    if (cardCash)    cardCash.classList.toggle('is-selected', mode === 'cash');
    if (panelOnline) panelOnline.classList.toggle('is-hidden', mode !== 'online');
    if (panelCash)   panelCash.classList.toggle('is-hidden', mode !== 'cash');
    if (namaInput)   namaInput.required = (mode === 'cash');

    if (mode === 'online') {
        if (btnLbl) btnLbl.textContent = 'Lanjut Bayar Online';
        if (btnIco) btnIco.setAttribute('icon', 'solar:arrow-right-bold');
    } else {
        if (btnLbl) btnLbl.textContent = 'Ajukan Bayar Cash';
        if (btnIco) btnIco.setAttribute('icon', 'solar:check-circle-bold');
    }
}

async function submitPayMethod(e) {
    e.preventDefault();
    const mode  = document.getElementById('pay_mode_val').value;
    const idTag = document.getElementById('pay_tag_id').value;
    const btn   = document.getElementById('btnSubmitPayMethod');

    // MODE 1: ONLINE -> Langsung ke halaman checkout Step 1 (Pilih QRIS / VA / GoPay)
    if (mode === 'online') {
        btn.disabled = true;
        window.location.href = '<?= BASE_URL ?>/api/payment-checkout.php?id_tagihan=' + encodeURIComponent(idTag);
        return;
    }

    // MODE 2: CASH / TUNAI (MANUAL KE BENDAHARA)
    btn.disabled = true;
    try {
        const fd = new FormData(e.target);
        fd.append('action', 'pay_cash');
        fd.append('csrf_token', window.SIAKAD_CSRF);
        const res = await siakadFetch('<?= BASE_URL ?>/dashboard/orang-tua', { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Berhasil', res.message);
            closeIlmunaModal('modalPayMethod');
            await siakadRefreshView();
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal mencatat pembayaran Cash.');
        }
    } catch (err) {
        Ilmuna.error('Kesalahan', err.message);
    } finally {
        btn.disabled = false;
    }
}
</script>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>