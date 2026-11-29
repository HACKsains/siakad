<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PORTAL ORANG TUA (MULTI-ANAK): TAGIHAN GSM, BAYAR ONLINE & MUTASI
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

// AJAX Upload Bukti Transfer Manual (Validasi MIME finfo + Max 3MB + Random Filename)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_bukti') {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    $idTag  = (int)($_POST['id_tagihan'] ?? 0);
    $peng   = trim((string)($_POST['nama_pengirim'] ?? $user['full_name']));
    $bank   = trim((string)($_POST['bank_asal'] ?? ''));

    $stT = $pdo->prepare("SELECT * FROM gsm_tagihan WHERE id = :tid LIMIT 1");
    $stT->execute(['tid' => $idTag]);
    $tag = $stT->fetch(PDO::FETCH_ASSOC);
    if (!$tag) siakad_json(['success' => false, 'message' => 'Tagihan tidak ditemukan.']);
    if ($tag['status'] === 'lunas') siakad_json(['success' => false, 'message' => 'Tagihan ini sudah lunas.']);

    if (empty($_FILES['bukti_file']['tmp_name'])) {
        siakad_json(['success' => false, 'message' => 'Pilih file gambar atau PDF bukti transfer terlebih dahulu.']);
    }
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

    $kode = siakad_generate_gsm_kode('GSM');
    $stP = $pdo->prepare("
        INSERT INTO gsm_pembayaran
        (kode_transaksi, id_tagihan, id_siswa, nominal_bayar, metode_bayar, gateway_provider, nama_pengirim, bank_asal, bukti_file, status_verifikasi)
        VALUES (:kd, :tid, :sid, :nom, 'Transfer Bank', 'manual', :png, :bnk, :fl, 'pending')
    ");
    $stP->execute([
        'kd'  => $kode,
        'tid' => $idTag,
        'sid' => (int)$tag['id_siswa'],
        'nom' => (float)$tag['nominal_tagihan'],
        'png' => $peng,
        'bnk' => $bank ?: null,
        'fl'  => 'uploads/gsm_bukti/' . $newName,
    ]);
    $pdo->prepare("UPDATE gsm_tagihan SET status = 'menunggu_verifikasi' WHERE id = :tid")->execute(['tid' => $idTag]);
    siakad_json(['success' => true, 'message' => 'Bukti transfer berhasil diunggah (' . $kode . '). Menunggu verifikasi Bendahara.']);
}

$pgCfg    = siakad_pg_config($pdo);
$bankInfo = siakad_gsm_bank_info();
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
               (SELECT p.gateway_payment_url FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'pending' AND p.gateway_payment_url IS NOT NULL ORDER BY p.id DESC LIMIT 1) AS pending_gw_url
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
                   (SELECT p.gateway_payment_url FROM gsm_pembayaran p WHERE p.id_tagihan = t.id AND p.status_verifikasi = 'pending' AND p.gateway_payment_url IS NOT NULL ORDER BY p.id DESC LIMIT 1) AS pending_gw_url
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
                ?>
                <tr>
                    <td><strong><?= siakad_e($blnNama) ?></strong><br><small style="color:#64748B;font-family:monospace;"><?= siakad_e($t['kode_tagihan']) ?></small></td>
                    <td><?= siakad_tanggal_indo($t['jatuh_tempo']) ?></td>
                    <td style="font-weight:800;color:var(--lumina-navy);">
                        <?= siakad_format_rupiah($t['nominal_tagihan']) ?>
                        <?php if ((float)$t['potongan'] > 0): ?><br><small style="color:#059669;">Potongan <?= siakad_format_rupiah($t['potongan']) ?></small><?php endif; ?>
                    </td>
                    <td><span class="siakad-badge <?= $bCls ?>"><?= $bTxt ?></span></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php if ($st === 'lunas' && !empty($t['verified_pay_id'])): ?>
                            <a target="_blank" href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$t['verified_pay_id'] ?>" class="siakad-btn siakad-btn-emerald siakad-btn-sm">
                                <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> Unduh Kuitansi PDF
                            </a>
                        <?php elseif ($st === 'dibebaskan'): ?>
                            <span class="siakad-badge info">Bebas Iuran</span>
                        <?php else: ?>
                            <?php if (!empty($t['pending_gw_url'])): ?>
                                <a href="<?= siakad_e($t['pending_gw_url']) ?>" class="siakad-btn siakad-btn-gold siakad-btn-sm">
                                    <iconify-icon icon="solar:card-transfer-bold" width="14"></iconify-icon> Lanjutkan Bayar
                                </a>
                            <?php elseif ($pgCfg['enabled']): ?>
                                <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openPayGateway(<?= (int)$t['id'] ?>, '<?= siakad_e($blnNama) ?>', <?= (float)$t['nominal_tagihan'] ?>)">
                                    <iconify-icon icon="solar:card-transfer-bold" width="14"></iconify-icon> Bayar Online
                                </button>
                            <?php endif; ?>
                            <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="openUploadModal(<?= (int)$t['id'] ?>, '<?= siakad_e($blnNama) ?>')">
                                <iconify-icon icon="solar:cloud-upload-bold" width="14"></iconify-icon> Upload Bukti
                            </button>
                        <?php endif; ?>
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
                <?php else: foreach ($mutasiList as $p): ?>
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
                        <?php elseif (!empty($p['gateway_payment_url']) && $p['status_verifikasi'] === 'pending'): ?>
                            <a href="<?= siakad_e($p['gateway_payment_url']) ?>" class="siakad-btn siakad-btn-gold siakad-btn-sm">Bayar</a>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL PILIH CHANNEL PAYMENT GATEWAY -->
<div class="ilm-modal-backdrop" id="modalPayGw">
    <div class="ilm-modal-dialog" style="max-width:460px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:card-transfer-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title">Bayar Online Payment Gateway</h3><p class="ilm-modal-header__subtitle" id="gwSub">-</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalPayGw')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitPayGateway(event)">
            <input type="hidden" name="id_tagihan" id="gw_tag_id">
            <div class="ilm-modal-body">
                <div style="text-align:center;padding:12px;background:#F8FAFC;border-radius:14px;margin-bottom:14px;">
                    <div style="font-size:11.5px;color:#64748B;font-weight:700;">TOTAL BAYAR</div>
                    <div id="gwAmt" style="font-family:Outfit,sans-serif;font-size:26px;font-weight:900;color:var(--lumina-navy);">Rp 0</div>
                </div>
                <div class="siakad-form-group">
                    <label>Pilih Kanal Pembayaran Instan (Auto-Lunas via Webhook)</label>
                    <select name="channel" class="siakad-select">
                        <option value="QRIS">QRIS (Semua Bank &amp; E-Wallet — GoPay/OVO/DANA/ShopeePay)</option>
                        <option value="VA_BRI">Virtual Account BRI (BRIVA)</option>
                        <option value="VA_BCA">Virtual Account BCA</option>
                        <option value="VA_BNI">Virtual Account BNI</option>
                        <option value="VA_MANDIRI">Mandiri Bill Payment (E-Channel)</option>
                        <option value="VA_PERMATA">Virtual Account Permata</option>
                        <option value="GOPAY">GoPay (QR / Deeplink)</option>
                    </select>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalPayGw')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary" id="btnProcGw"><iconify-icon icon="solar:card-transfer-bold"></iconify-icon> Lanjut ke Pembayaran</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL UPLOAD BUKTI TRANSFER MANUAL -->
<div class="ilm-modal-backdrop" id="modalUploadBukti">
    <div class="ilm-modal-dialog" style="max-width:480px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:cloud-upload-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title">Unggah Bukti Transfer Bank</h3><p class="ilm-modal-header__subtitle" id="upSub">-</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalUploadBukti')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitUploadBukti(event)" enctype="multipart/form-data">
            <input type="hidden" name="id_tagihan" id="up_tag_id">
            <div class="ilm-modal-body">
                <div style="background:#F0F9FF;border-left:4px solid #0D7A87;padding:10px 12px;border-radius:8px;font-size:12px;margin-bottom:12px;">
                    Rekening Tujuan: <strong><?= siakad_e($bankInfo) ?></strong>
                </div>
                <div class="siakad-form-group" style="margin-bottom:10px;">
                    <label>Nama Pengirim</label>
                    <input type="text" name="nama_pengirim" class="siakad-input" value="<?= siakad_e($user['full_name']) ?>" required>
                </div>
                <div class="siakad-form-group" style="margin-bottom:10px;">
                    <label>Bank / E-Wallet Asal</label>
                    <input type="text" name="bank_asal" class="siakad-input" placeholder="Contoh: BSI / BRI / BCA / DANA">
                </div>
                <div class="siakad-form-group">
                    <label>File Bukti Transfer (JPG / PNG / WEBP / PDF, maks. 3 MB)</label>
                    <input type="file" name="bukti_file" class="siakad-input" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalUploadBukti')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:cloud-upload-bold"></iconify-icon> Kirim Bukti</button>
            </div>
        </form>
    </div>
</div>

<script>
function openPayGateway(idTag, blnLabel, nom) {
    document.getElementById('gw_tag_id').value = idTag;
    document.getElementById('gwSub').textContent = 'Tagihan GSM ' + blnLabel;
    document.getElementById('gwAmt').textContent = siakadRupiah(nom);
    openIlmunaModal('modalPayGw');
}
async function submitPayGateway(e) {
    e.preventDefault();
    const btn = document.getElementById('btnProcGw');
    btn.disabled = true;
    try {
        const fd = new FormData(e.target);
        const res = await siakadFetch('<?= BASE_URL ?>/api/payment-checkout.php', { method: 'POST', body: fd });
        if (res.success && res.payment_url) {
            Ilmuna.success('Invoice Dibuat', 'Mengarahkan ke halaman pembayaran online...');
            window.location.href = res.payment_url;
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal membuat invoice Payment Gateway.');
            btn.disabled = false;
        }
    } catch (err) {
        Ilmuna.error('Kesalahan', err.message);
        btn.disabled = false;
    }
}
function openUploadModal(idTag, blnLabel) {
    document.getElementById('up_tag_id').value = idTag;
    document.getElementById('upSub').textContent = 'Tagihan GSM ' + blnLabel;
    openIlmunaModal('modalUploadBukti');
}
async function submitUploadBukti(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'upload_bukti'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/orang-tua', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Terkirim', res.message); closeIlmunaModal('modalUploadBukti'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
</script>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
