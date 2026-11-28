<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PENGATURAN TARIF GSM, PAYMENT GATEWAY, BEASISWA & GMAIL
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/mail-engine.php';

requireRole(['admin', 'bendahara']);

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$tpAktif = (string)($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027');

// AJAX Handlers (100% Zero Page Reload)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!siakad_verify_csrf()) {
        siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    }
    $action = (string)$_POST['action'];

    if ($action === 'save_tarif') {
        $id       = (int)($_POST['id'] ?? 0);
        $tp       = trim((string)($_POST['tahun_pelajaran'] ?? $tpAktif));
        $idKelas  = ($_POST['id_kelas'] ?? '') !== '' ? (int)$_POST['id_kelas'] : null;
        $nominal  = max(0, (float)($_POST['nominal_bulanan'] ?? 50000));
        $dueDay   = max(1, min(28, (int)($_POST['tanggal_jatuh_tempo'] ?? 10)));
        $ket      = trim((string)($_POST['keterangan'] ?? 'Iuran Bulanan GSM'));
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if ($id > 0) {
            $st = $pdo->prepare("
                UPDATE gsm_tarif
                SET tahun_pelajaran = :tp, id_kelas = :ik, nominal_bulanan = :nom, tanggal_jatuh_tempo = :dd, keterangan = :ket, is_active = :act
                WHERE id = :id
            ");
            $st->execute(['tp' => $tp, 'ik' => $idKelas, 'nom' => $nominal, 'dd' => $dueDay, 'ket' => $ket, 'act' => $isActive, 'id' => $id]);
        } else {
            $st = $pdo->prepare("
                INSERT INTO gsm_tarif (tahun_pelajaran, id_kelas, nominal_bulanan, tanggal_jatuh_tempo, keterangan, is_active)
                VALUES (:tp, :ik, :nom, :dd, :ket, :act)
            ");
            $st->execute(['tp' => $tp, 'ik' => $idKelas, 'nom' => $nominal, 'dd' => $dueDay, 'ket' => $ket, 'act' => $isActive]);
        }
        if ($idKelas === null && $isActive) {
            siakad_set_setting($pdo, 'gsm_default_nominal', (string)(int)$nominal);
            siakad_set_setting($pdo, 'gsm_due_day', (string)$dueDay);
        }
        siakad_json(['success' => true, 'message' => 'Tarif GSM berhasil disimpan.']);
    }

    if ($action === 'delete_tarif') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM gsm_tarif WHERE id = :id")->execute(['id' => $id]);
        siakad_json(['success' => true, 'message' => 'Aturan tarif berhasil dihapus.']);
    }

    if ($action === 'save_gateway') {
        $keys = [
            'pg_enabled'        => !empty($_POST['pg_enabled']) ? '1' : '0',
            'pg_provider'       => trim((string)($_POST['pg_provider'] ?? 'midtrans')),
            'pg_mode'           => trim((string)($_POST['pg_mode'] ?? 'sandbox')),
            'pg_merchant_id'    => trim((string)($_POST['pg_merchant_id'] ?? '')),
            'pg_client_key'     => trim((string)($_POST['pg_client_key'] ?? '')),
            'pg_server_key'     => trim((string)($_POST['pg_server_key'] ?? '')),
            'pg_webhook_secret' => trim((string)($_POST['pg_webhook_secret'] ?? '')),
            'gsm_bank_info'     => trim((string)($_POST['gsm_bank_info'] ?? '')),
        ];
        foreach ($keys as $k => $v) {
            siakad_set_setting($pdo, $k, $v);
        }
        siakad_json(['success' => true, 'message' => 'Pengaturan Payment Gateway & Rekening berhasil disimpan.']);
    }

    if ($action === 'save_beasiswa') {
        $idSiswa  = (int)($_POST['id_siswa'] ?? 0);
        $potongan = max(0, (float)($_POST['potongan_gsm_nominal'] ?? 0));
        $ket      = trim((string)($_POST['keterangan_beasiswa'] ?? ''));
        $st = $pdo->prepare("UPDATE siakad_siswa SET potongan_gsm_nominal = :pot, keterangan_beasiswa = :ket WHERE id = :sid");
        $st->execute(['pot' => $potongan, 'ket' => $ket ?: null, 'sid' => $idSiswa]);
        siakad_json(['success' => true, 'message' => 'Potongan/Beasiswa GSM siswa diperbarui.']);
    }

    if ($action === 'save_notif_settings') {
        siakad_set_setting($pdo, 'gsm_notif_h3_enabled', !empty($_POST['gsm_notif_h3_enabled']) ? '1' : '0');
        siakad_set_setting($pdo, 'gsm_notif_due_enabled', !empty($_POST['gsm_notif_due_enabled']) ? '1' : '0');
        siakad_set_setting($pdo, 'gsm_notif_paid_enabled', !empty($_POST['gsm_notif_paid_enabled']) ? '1' : '0');
        siakad_json(['success' => true, 'message' => 'Preferensi notifikasi Gmail GSM berhasil disimpan.']);
    }

    if ($action === 'test_email') {
        $to = trim((string)($_POST['test_email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            siakad_json(['success' => false, 'message' => 'Alamat Gmail uji coba tidak valid.']);
        }

        // Ambil pembayaran GSM lunas terbaru untuk contoh lampiran PDF (atau contoh demo jika belum ada transaksi)
        $latestPayId = (int)$pdo->query("SELECT id FROM gsm_pembayaran WHERE status_verifikasi = 'verified' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $pdfCtx = $latestPayId > 0
            ? ['id_pembayaran' => $latestPayId]
            : [
                'is_demo'         => true,
                'kode_mutasi'     => 'GSM-TEST-' . date('Ymd'),
                'nama_siswa'      => 'Peserta Didik Uji Coba',
                'nis'             => '20260001',
                'nisn'            => '0088123456',
                'nama_kelas'      => 'X-1',
                'tahun_pelajaran' => $sekolah['tahun_pelajaran_aktif'] ?? '2026/2027',
                'bulan_label'     => siakad_bulan_indo((int)date('n')) . ' ' . date('Y'),
                'nominal_bayar'   => 150000,
                'metode_bayar'    => 'QRIS',
                'verified_by'     => $user['full_name'] ?? 'Administrator SIAKAD',
                'verified_at'     => date('Y-m-d H:i:s'),
            ];

        $testAttachments = [];
        try {
            $kPdf = siakad_build_gsm_kuitansi_pdf_bytes($pdo, $pdfCtx);
            $mPdf = siakad_build_gsm_mutasi_pdf_bytes($pdo, $pdfCtx);
            $testAttachments[] = [
                'filename'      => $kPdf['filename'],
                'mimeType'      => 'application/pdf',
                'bytes'         => $kPdf['bytes'],
                'contentBase64' => base64_encode($kPdf['bytes']),
            ];
            $testAttachments[] = [
                'filename'      => $mPdf['filename'],
                'mimeType'      => 'application/pdf',
                'bytes'         => $mPdf['bytes'],
                'contentBase64' => base64_encode($mPdf['bytes']),
            ];
        } catch (Throwable $e) {
            error_log('[SIAKAD test_email PDF] ' . $e->getMessage());
        }

        $html = siakad_mail_wrap_html(
            'UJI KONEKSI GMAIL SIAKAD',
            'Konfigurasi Email & Lampiran PDF GSM Aktif',
            '<p>Halo Administrator,</p>'
            . '<p>Ini adalah email uji coba dari <strong>Ilmuna SIAKAD</strong> pada <strong>' . date('d/m/Y H:i:s') . ' WIB</strong>. '
            . 'Lampiran pada email ini adalah <strong>Kuitansi Pembayaran GSM (.pdf)</strong> dan <strong>Bukti Mutasi GSM (.pdf)</strong> (tanpa lampiran logo).</p>',
            $sekolah
        );
        $res = siakad_send_email($to, '[UJI COBA] Kuitansi & Mutasi GSM Ilmuna SIAKAD', $html, '', $testAttachments);
        siakad_json($res);
    }

    siakad_json(['success' => false, 'message' => 'Aksi tidak dikenali.'], 400);
}

$settings  = siakad_get_all_settings($pdo);
$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$tarifList = $pdo->query("
    SELECT t.*, k.nama_kelas
    FROM gsm_tarif t
    LEFT JOIN siakad_kelas k ON k.id = t.id_kelas
    ORDER BY t.is_active DESC, t.tahun_pelajaran DESC, t.id_kelas ASC
")->fetchAll(PDO::FETCH_ASSOC);
$siswaList = $pdo->query("
    SELECT s.id, s.nis, s.nisn, s.nama_lengkap, s.potongan_gsm_nominal, s.keterangan_beasiswa, k.nama_kelas
    FROM siakad_siswa s
    LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
    WHERE s.status_siswa = 'Aktif'
    ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC
")->fetchAll(PDO::FETCH_ASSOC);
$notifLogs = $pdo->query("SELECT * FROM gsm_notif_logs ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);

$webhookUrl = BASE_URL . '/api/payment-webhook.php';
$pageTitle = 'Tarif GSM & Payment Gateway';
require_once BASE_PATH . '/includes/header.php';
?>

<!-- Segmented Tabs Data-First -->
<div class="siakad-tabs" role="tablist">
    <button type="button" class="siakad-tab-btn is-active" data-tab="tabTarif" onclick="switchGsmTab('tabTarif', this)">
        <iconify-icon icon="solar:tag-price-bold" width="16"></iconify-icon> Tarif Bulanan GSM
    </button>
    <button type="button" class="siakad-tab-btn" data-tab="tabGateway" onclick="switchGsmTab('tabGateway', this)">
        <iconify-icon icon="solar:card-transfer-bold" width="16"></iconify-icon> Payment Gateway
    </button>
    <button type="button" class="siakad-tab-btn" data-tab="tabBeasiswa" onclick="switchGsmTab('tabBeasiswa', this)">
        <iconify-icon icon="solar:hand-heart-bold" width="16"></iconify-icon> Beasiswa &amp; Potongan
    </button>
    <button type="button" class="siakad-tab-btn" data-tab="tabGmail" onclick="switchGsmTab('tabGmail', this)">
        <iconify-icon icon="solar:letter-bold" width="16"></iconify-icon> Notifikasi Gmail
    </button>
</div>

<!-- TAB 1: TARIF BULANAN GSM -->
<div id="tabTarif" class="siakad-tab-pane">
    <div class="siakad-toolbar">
        <div class="siakad-toolbar-group">
            <span class="siakad-badge info">Tarif Default: <?= siakad_format_rupiah($settings['gsm_default_nominal'] ?? 50000) ?> / bulan</span>
            <span class="siakad-badge warning">Jatuh Tempo: Tanggal <?= (int)($settings['gsm_due_day'] ?? 10) ?> setiap bulan</span>
        </div>
        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openTarifModal()">
            <iconify-icon icon="solar:add-circle-bold" width="16"></iconify-icon> Tambah Aturan Tarif
        </button>
    </div>

    <div class="siakad-card">
        <div class="siakad-table-wrap">
            <table class="siakad-table">
                <thead>
                    <tr>
                        <th>Tahun Pelajaran</th>
                        <th>Berlaku Untuk</th>
                        <th>Nominal / Bulan</th>
                        <th>Jatuh Tempo</th>
                        <th>Keterangan</th>
                        <th>Status</th>
                        <th style="text-align:right;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tarifList as $tf): ?>
                    <tr>
                        <td><strong><?= siakad_e($tf['tahun_pelajaran']) ?></strong></td>
                        <td>
                            <?php if (empty($tf['id_kelas'])): ?>
                                <span class="siakad-badge info">Semua Kelas (Umum)</span>
                            <?php else: ?>
                                <span class="siakad-badge warning"><?= siakad_e($tf['nama_kelas'] ?: ('Kelas #' . $tf['id_kelas'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td style="font-weight:800;color:var(--lumina-navy);"><?= siakad_format_rupiah($tf['nominal_bulanan']) ?></td>
                        <td>Tgl <?= (int)$tf['tanggal_jatuh_tempo'] ?></td>
                        <td><?= siakad_e($tf['keterangan']) ?></td>
                        <td><span class="siakad-badge <?= $tf['is_active'] ? 'success' : 'muted' ?>"><?= $tf['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                        <td style="text-align:right;white-space:nowrap;">
                            <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick='openTarifModal(<?= json_encode($tf, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                <iconify-icon icon="solar:pen-new-square-bold" width="14"></iconify-icon> Edit
                            </button>
                            <button type="button" class="siakad-btn siakad-btn-danger siakad-btn-sm" onclick="deleteTarif(<?= (int)$tf['id'] ?>)">
                                <iconify-icon icon="solar:trash-bin-trash-bold" width="14"></iconify-icon>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB 2: PAYMENT GATEWAY -->
<div id="tabGateway" class="siakad-tab-pane" style="display:none;">
    <div class="siakad-card" style="max-width:820px;">
        <form id="formGateway" onsubmit="saveGateway(event)">
            <div class="siakad-form-grid">
                <div class="siakad-form-group full" style="background:#F0F9FF;border:1px solid #BAE6FD;padding:12px 14px;border-radius:12px;">
                    <label style="color:#0369A1;">URL Callback / Webhook Resmi (Pasang di Dashboard Payment Gateway)</label>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="text" class="siakad-input" id="webhookUrlBox" value="<?= siakad_e($webhookUrl) ?>" readonly style="flex:1;font-family:monospace;font-size:12px;">
                        <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('webhookUrlBox').value);Ilmuna.success('Disalin','URL Webhook disalin ke clipboard.')">
                            <iconify-icon icon="solar:copy-bold" width="15"></iconify-icon> Salin
                        </button>
                    </div>
                </div>
                <div class="siakad-form-group">
                    <label>Aktifkan Bayar Online (Payment Gateway)</label>
                    <select name="pg_enabled" class="siakad-select">
                        <option value="1" <?= ($settings['pg_enabled'] ?? '1') === '1' ? 'selected' : '' ?>>Aktif (Orang Tua bisa bayar QRIS / VA / E-Wallet)</option>
                        <option value="0" <?= ($settings['pg_enabled'] ?? '1') !== '1' ? 'selected' : '' ?>>Nonaktif (Hanya Tunai di Sekolah)</option>
                    </select>
                </div>
                <div class="siakad-form-group">
                    <label>Provider Payment Gateway</label>
                    <select name="pg_provider" class="siakad-select">
                        <?php foreach (['midtrans' => 'Midtrans (Snap / QRIS / VA)', 'xendit' => 'Xendit (Invoice API v2)', 'tripay' => 'Tripay (QRIS / Virtual Account)', 'duitku' => 'Duitku (POP v2)'] as $pv => $pl): ?>
                            <option value="<?= $pv ?>" <?= ($settings['pg_provider'] ?? 'midtrans') === $pv ? 'selected' : '' ?>><?= $pl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="siakad-form-group">
                    <label>Mode Lingkungan</label>
                    <select name="pg_mode" class="siakad-select">
                        <option value="sandbox" <?= ($settings['pg_mode'] ?? 'sandbox') === 'sandbox' ? 'selected' : '' ?>>Sandbox (Uji Coba &amp; Simulator Built-in)</option>
                        <option value="production" <?= ($settings['pg_mode'] ?? 'sandbox') === 'production' ? 'selected' : '' ?>>Production (Transaksi Nyata)</option>
                    </select>
                </div>
                <div class="siakad-form-group">
                    <label>Merchant ID / Code</label>
                    <input type="text" name="pg_merchant_id" class="siakad-input" value="<?= siakad_e($settings['pg_merchant_id'] ?? '') ?>" placeholder="Opsional untuk Sandbox Simulator">
                </div>
                <div class="siakad-form-group">
                    <label>Client Key / Public Key</label>
                    <input type="text" name="pg_client_key" class="siakad-input" value="<?= siakad_e($settings['pg_client_key'] ?? '') ?>" placeholder="SB-Mid-client-...">
                </div>
                <div class="siakad-form-group">
                    <label>Server Key / Secret API Key</label>
                    <input type="password" name="pg_server_key" class="siakad-input" value="<?= siakad_e($settings['pg_server_key'] ?? '') ?>" placeholder="Kosongkan untuk pakai Sandbox Simulator">
                </div>
                <div class="siakad-form-group full">
                    <label>Webhook Callback Token / Private Secret</label>
                    <input type="password" name="pg_webhook_secret" class="siakad-input" value="<?= siakad_e($settings['pg_webhook_secret'] ?? '') ?>" placeholder="Digunakan untuk verifikasi X-Callback-Token / HMAC">
                </div>
                <div class="siakad-form-group full">
                    <label>Info Rekening Sekolah (Ditampilkan di Email &amp; Portal Orang Tua)</label>
                    <input type="text" name="gsm_bank_info" class="siakad-input" value="<?= siakad_e($settings['gsm_bank_info'] ?? '') ?>" placeholder="BSI 7123456789 a.n. Bendahara GSM">
                </div>
            </div>
            <div style="margin-top:16px;display:flex;justify-content:flex-end;">
                <button type="submit" class="siakad-btn siakad-btn-primary">
                    <iconify-icon icon="solar:disk-bold" width="16"></iconify-icon> Simpan Pengaturan Gateway
                </button>
            </div>
        </form>
    </div>
</div>

<!-- TAB 3: BEASISWA & POTONGAN SISWA -->
<div id="tabBeasiswa" class="siakad-tab-pane" style="display:none;">
    <div class="siakad-toolbar">
        <div class="siakad-toolbar-group">
            <input type="text" id="searchBeasiswa" class="siakad-input" placeholder="Cari nama siswa / NIS..." oninput="filterBeasiswa()">
        </div>
        <span class="siakad-badge info">Potongan otomatis memotong nominal saat Generate Tagihan GSM</span>
    </div>
    <div class="siakad-card">
        <div class="siakad-table-wrap">
            <table class="siakad-table" id="tblBeasiswa">
                <thead>
                    <tr><th>NIS</th><th>Nama Siswa</th><th>Kelas</th><th>Potongan / Bulan</th><th>Keterangan Beasiswa</th><th style="text-align:right;">Aksi</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($siswaList as $sw): ?>
                    <tr data-search="<?= siakad_e(strtolower($sw['nama_lengkap'] . ' ' . $sw['nis'] . ' ' . ($sw['nama_kelas'] ?? ''))) ?>">
                        <td style="font-family:monospace;"><?= siakad_e($sw['nis']) ?></td>
                        <td><strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td>
                        <td><?= siakad_e($sw['nama_kelas'] ?: '-') ?></td>
                        <td style="font-weight:800;color:<?= (float)$sw['potongan_gsm_nominal'] > 0 ? '#059669' : '#64748B' ?>;">
                            <?= siakad_format_rupiah($sw['potongan_gsm_nominal']) ?>
                        </td>
                        <td><?= siakad_e($sw['keterangan_beasiswa'] ?: '-') ?></td>
                        <td style="text-align:right;">
                            <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick='openBeasiswaModal(<?= json_encode($sw, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                <iconify-icon icon="solar:pen-new-square-bold" width="14"></iconify-icon> Atur Potongan
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB 4: NOTIFIKASI GMAIL -->
<div id="tabGmail" class="siakad-tab-pane" style="display:none;">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-bottom:16px;">
        <div class="siakad-card">
            <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:block;margin-bottom:12px;">Pengaturan Pemicu Otomatis Gmail</strong>
            <form onsubmit="saveNotifPref(event)">
                <label style="display:flex;align-items:center;gap:10px;padding:8px 0;font-size:13px;font-weight:600;">
                    <input type="checkbox" name="gsm_notif_h3_enabled" value="1" <?= ($settings['gsm_notif_h3_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                    Pengingat H-3 Jatuh Tempo (Multi-Anak digabung 1 email)
                </label>
                <label style="display:flex;align-items:center;gap:10px;padding:8px 0;font-size:13px;font-weight:600;">
                    <input type="checkbox" name="gsm_notif_due_enabled" value="1" <?= ($settings['gsm_notif_due_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                    Pengingat Hari Jatuh Tempo Pembayaran GSM
                </label>
                <label style="display:flex;align-items:center;gap:10px;padding:8px 0;font-size:13px;font-weight:600;">
                    <input type="checkbox" name="gsm_notif_paid_enabled" value="1" <?= ($settings['gsm_notif_paid_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                    Bukti Mutasi &amp; Pelunasan Real-Time (Cash &amp; Payment Gateway)
                </label>
                <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" class="siakad-btn siakad-btn-primary siakad-btn-sm"><iconify-icon icon="solar:disk-bold" width="15"></iconify-icon> Simpan</button>
                    <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" onclick="runCronNow()"><iconify-icon icon="solar:plain-bold" width="15"></iconify-icon> Jalankan Pengingat Sekarang</button>
                </div>
            </form>
        </div>

        <div class="siakad-card">
            <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:block;margin-bottom:12px;">Uji Kirim Email (Google Relay + SMTP Fallback)</strong>
            <form onsubmit="sendTestEmail(event)" style="display:flex;flex-direction:column;gap:10px;">
                <input type="email" name="test_email" id="testEmailInput" class="siakad-input" placeholder="Masukkan alamat Gmail tujuan uji..." required>
                <button type="submit" class="siakad-btn siakad-btn-emerald siakad-btn-sm">
                    <iconify-icon icon="solar:plain-bold" width="15"></iconify-icon> Kirim Email Uji Coba
                </button>
            </form>
        </div>
    </div>

    <div class="siakad-card">
        <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:block;margin-bottom:12px;">Riwayat Pengiriman Notifikasi Gmail (gsm_notif_logs)</strong>
        <div class="siakad-table-wrap">
            <table class="siakad-table">
                <thead><tr><th>Waktu</th><th>Tujuan Gmail</th><th>Jenis</th><th>Kanal</th><th>Status</th><th>Subjek</th></tr></thead>
                <tbody>
                    <?php if (empty($notifLogs)): ?>
                        <tr><td colspan="6" style="text-align:center;padding:20px;color:var(--lumina-text-muted);">Belum ada log pengiriman email.</td></tr>
                    <?php else: foreach ($notifLogs as $nl): ?>
                        <tr>
                            <td style="white-space:nowrap;font-size:12px;"><?= date('d/m/Y H:i', strtotime($nl['created_at'])) ?></td>
                            <td style="font-family:monospace;font-size:12px;"><?= siakad_e($nl['email_tujuan']) ?></td>
                            <td><span class="siakad-badge info"><?= siakad_e($nl['notif_type']) ?></span></td>
                            <td><span class="siakad-badge muted"><?= siakad_e($nl['send_channel']) ?></span></td>
                            <td><span class="siakad-badge <?= $nl['status'] === 'sent' ? 'success' : 'danger' ?>"><?= strtoupper(siakad_e($nl['status'])) ?></span></td>
                            <td style="font-size:12px;"><?= siakad_e($nl['subject']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL TAMBAH / EDIT TARIF GSM -->
<div class="ilm-modal-backdrop" id="modalTarif">
    <div class="ilm-modal-dialog" style="max-width:540px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:tag-price-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title" id="modalTarifTitle">Tambah Tarif GSM</h3>
                    <p class="ilm-modal-header__subtitle">Atur nominal bulanan umum atau override khusus kelas</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalTarif')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form id="formTarif" onsubmit="submitTarif(event)">
            <input type="hidden" name="id" id="tf_id" value="0">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group">
                        <label>Tahun Pelajaran</label>
                        <input type="text" name="tahun_pelajaran" id="tf_tp" class="siakad-input" value="<?= siakad_e($tpAktif) ?>" required>
                    </div>
                    <div class="siakad-form-group">
                        <label>Kelas (Kosong = Semua Kelas)</label>
                        <select name="id_kelas" id="tf_kelas" class="siakad-select">
                            <option value="">-- Berlaku Umum Semua Kelas --</option>
                            <?php foreach ($kelasList as $k): ?>
                                <option value="<?= (int)$k['id'] ?>"><?= siakad_e($k['nama_kelas']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Nominal Bulanan (Rp)</label>
                        <input type="number" name="nominal_bulanan" id="tf_nominal" class="siakad-input" min="0" step="1000" value="50000" required>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tanggal Jatuh Tempo (1-28)</label>
                        <input type="number" name="tanggal_jatuh_tempo" id="tf_due" class="siakad-input" min="1" max="28" value="10" required>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Keterangan</label>
                        <input type="text" name="keterangan" id="tf_ket" class="siakad-input" value="Iuran Bulanan Gerakan Sekolah Mengaji (GSM)">
                    </div>
                    <div class="siakad-form-group full">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" name="is_active" id="tf_active" value="1" checked> Aktifkan aturan tarif ini
                        </label>
                    </div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalTarif')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Tarif</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL POTONGAN / BEASISWA SISWA -->
<div class="ilm-modal-backdrop" id="modalBeasiswa">
    <div class="ilm-modal-dialog" style="max-width:480px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:hand-heart-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Atur Beasiswa / Potongan GSM</h3>
                    <p class="ilm-modal-header__subtitle" id="beaSiswaNama">-</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalBeasiswa')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitBeasiswa(event)">
            <input type="hidden" name="id_siswa" id="bea_id">
            <div class="ilm-modal-body">
                <div class="siakad-form-group" style="margin-bottom:12px;">
                    <label>Potongan Nominal per Bulan (Rp)</label>
                    <input type="number" name="potongan_gsm_nominal" id="bea_nom" class="siakad-input" min="0" step="1000" required>
                    <small style="color:var(--lumina-text-muted);">Isi sama dengan tarif bulanan (misal 50000) untuk gratis 100% (Dibebaskan).</small>
                </div>
                <div class="siakad-form-group">
                    <label>Keterangan Beasiswa / Keringanan</label>
                    <input type="text" name="keterangan_beasiswa" id="bea_ket" class="siakad-input" placeholder="Contoh: Beasiswa Yatim 100% / Keringanan Dhuafa">
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalBeasiswa')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Potongan</button>
            </div>
        </form>
    </div>
</div>

<script>
function switchGsmTab(id, btn) {
    document.querySelectorAll('.siakad-tab-pane').forEach(p => p.style.display = 'none');
    document.querySelectorAll('.siakad-tab-btn').forEach(b => b.classList.remove('is-active'));
    document.getElementById(id).style.display = 'block';
    if (btn) btn.classList.add('is-active');
}
function openTarifModal(data = null) {
    document.getElementById('modalTarifTitle').textContent = data ? 'Edit Tarif GSM' : 'Tambah Tarif GSM';
    document.getElementById('tf_id').value      = data ? data.id : 0;
    document.getElementById('tf_tp').value      = data ? data.tahun_pelajaran : '<?= siakad_e($tpAktif) ?>';
    document.getElementById('tf_kelas').value   = (data && data.id_kelas) ? data.id_kelas : '';
    document.getElementById('tf_nominal').value = data ? Number(data.nominal_bulanan) : 50000;
    document.getElementById('tf_due').value     = data ? Number(data.tanggal_jatuh_tempo) : 10;
    document.getElementById('tf_ket').value     = data ? (data.keterangan || '') : 'Iuran Bulanan Gerakan Sekolah Mengaji (GSM)';
    document.getElementById('tf_active').checked = data ? Number(data.is_active) === 1 : true;
    openIlmunaModal('modalTarif');
}
async function submitTarif(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'save_tarif');
    fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Berhasil', res.message); closeIlmunaModal('modalTarif'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
async function deleteTarif(id) {
    const ok = await Ilmuna.confirm('error', 'Hapus Aturan Tarif?', 'Aturan tarif ini akan dihapus dari daftar.');
    if (!ok) return;
    const fd = new FormData();
    fd.append('action', 'delete_tarif'); fd.append('id', id); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Terhapus', res.message); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
async function saveGateway(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'save_gateway'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) Ilmuna.success('Tersimpan', res.message);
    else Ilmuna.error('Gagal', res.message);
}
function openBeasiswaModal(sw) {
    document.getElementById('bea_id').value = sw.id;
    document.getElementById('beaSiswaNama').textContent = sw.nama_lengkap + ' (' + (sw.nama_kelas || '-') + ')';
    document.getElementById('bea_nom').value = Number(sw.potongan_gsm_nominal || 0);
    document.getElementById('bea_ket').value = sw.keterangan_beasiswa || '';
    openIlmunaModal('modalBeasiswa');
}
async function submitBeasiswa(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'save_beasiswa'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Tersimpan', res.message); closeIlmunaModal('modalBeasiswa'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
function filterBeasiswa() {
    const q = (document.getElementById('searchBeasiswa').value || '').toLowerCase();
    document.querySelectorAll('#tblBeasiswa tbody tr').forEach(tr => {
        tr.style.display = (tr.dataset.search || '').includes(q) ? '' : 'none';
    });
}
async function saveNotifPref(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'save_notif_settings'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) Ilmuna.success('Tersimpan', res.message);
    else Ilmuna.error('Gagal', res.message);
}
async function sendTestEmail(e) {
    e.preventDefault();
    Ilmuna.toast('info', 'Mengirim Email', 'Menghubungi Google Apps Script Relay / SMTP...');
    const fd = new FormData(e.target);
    fd.append('action', 'test_email'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-tarif', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Email Terkirim', res.message + ' [' + (res.channel || '') + ']'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal Kirim', res.message);
}
async function runCronNow() {
    Ilmuna.toast('info', 'Memproses Pengingat', 'Memeriksa tagihan H-3 & Jatuh Tempo hari ini...');
    const res = await siakadFetch('<?= BASE_URL ?>/workers/gsm-reminder-cron.php');
    if (res.success && res.report) {
        Ilmuna.success('Cron Selesai', 'Terkirim: ' + res.report.sent_emails + ' email, Gagal: ' + res.report.failed_emails + ', Tanpa email: ' + res.report.skipped_no_email);
        await siakadRefreshView();
    } else Ilmuna.error('Gagal', res.message || 'Cron gagal dijalankan.');
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
