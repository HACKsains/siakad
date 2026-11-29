<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — KUITANSI RESMI PEMBAYARAN GSM (PRINT-TO-PDF + QR VERIFIKASI)
 * ==============================================================================
 * Akses: /includes/gsm-kuitansi-pdf.php?id_pembayaran=X  atau ?id_tagihan=Y
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once BASE_PATH . '/includes/qrcode_engine.php';
require_once BASE_PATH . '/includes/pdf-engine.php';

requireAuth();

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$idPay   = (int)($_GET['id_pembayaran'] ?? 0);
$idTag   = (int)($_GET['id_tagihan'] ?? 0);

if ($idPay > 0) {
    $st = $pdo->prepare("
        SELECT p.*, t.kode_tagihan, t.tahun_pelajaran, t.bulan_angka, t.tahun_tagihan, t.nominal_dasar, t.potongan,
               s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, m.kode_mutasi, m.dicatat_oleh
        FROM gsm_pembayaran p
        JOIN gsm_tagihan t ON t.id = p.id_tagihan
        JOIN siakad_siswa s ON s.id = p.id_siswa
        LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
        LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
        WHERE p.id = :pid AND p.status_verifikasi = 'verified'
        LIMIT 1
    ");
    $st->execute(['pid' => $idPay]);
} elseif ($idTag > 0) {
    $st = $pdo->prepare("
        SELECT p.*, t.kode_tagihan, t.tahun_pelajaran, t.bulan_angka, t.tahun_tagihan, t.nominal_dasar, t.potongan,
               s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, m.kode_mutasi, m.dicatat_oleh
        FROM gsm_pembayaran p
        JOIN gsm_tagihan t ON t.id = p.id_tagihan
        JOIN siakad_siswa s ON s.id = p.id_siswa
        LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
        LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
        WHERE p.id_tagihan = :tid AND p.status_verifikasi = 'verified'
        ORDER BY p.id DESC LIMIT 1
    ");
    $st->execute(['tid' => $idTag]);
} else {
    http_response_code(400);
    exit('Parameter kuitansi tidak lengkap.');
}

$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    http_response_code(404);
    exit('Data kuitansi pembayaran GSM lunas tidak ditemukan.');
}

// Mode unduh langsung berkas PDF biner asli (sama persis dengan lampiran Gmail!)
$downloadMode = strtolower(trim((string)($_GET['download'] ?? '')));
if ($downloadMode === 'pdf' || $downloadMode === 'kuitansi') {
    $pdfDoc = siakad_build_gsm_kuitansi_pdf_bytes($pdo, ['id_pembayaran' => (int)$row['id']]);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $pdfDoc['filename'] . '"');
    header('Content-Length: ' . strlen($pdfDoc['bytes']));
    echo $pdfDoc['bytes'];
    exit;
}
if ($downloadMode === 'mutasi') {
    $pdfDoc = siakad_build_gsm_mutasi_pdf_bytes($pdo, ['id_pembayaran' => (int)$row['id']]);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $pdfDoc['filename'] . '"');
    header('Content-Length: ' . strlen($pdfDoc['bytes']));
    echo $pdfDoc['bytes'];
    exit;
}

// Generate QR Code Verifikasi base64 PNG via qrcode_engine.php
$qrText = 'SIAKAD-GSM|' . $row['kode_transaksi'] . '|' . $row['nis'] . '|' . (int)$row['nominal_bayar'] . '|LUNAS';
$qrDataUri = '';
if (class_exists('QRCode') && function_exists('imagepng')) {
    $qr = new QRCode($qrText, ['s' => 'qrm', 'sf' => 4, 'p' => 4, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
    $im = $qr->render_image();
    ob_start();
    imagepng($im);
    $png = ob_get_clean();
    imagedestroy($im);
    $qrDataUri = 'data:image/png;base64,' . base64_encode($png);
}

$bulanLabel = siakad_bulan_indo((int)$row['bulan_angka']) . ' ' . (int)$row['tahun_tagihan'];
$isStruk    = strtolower(trim((string)($_GET['format'] ?? ''))) === 'struk';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isStruk ? 'Struk Pembayaran GSM' : 'Kuitansi GSM' ?> — <?= siakad_e($row['kode_transaksi']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        <?php if ($isStruk): ?>
        @page { size: 80mm auto; margin: 4mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Plus Jakarta Sans', monospace, sans-serif; background: #F1F5F9; padding: 18px; color: #0F1D2F; }
        .no-print { max-width: 340px; margin: 0 auto 12px; display: flex; flex-direction: column; gap: 8px; }
        .btn-p { padding: 9px 14px; border-radius: 10px; border: none; font-weight: 700; cursor: pointer; font-family: inherit; text-align: center; font-size: 12.5px; text-decoration: none; display: inline-block; }
        .btn-primary { background: linear-gradient(135deg, #1D3B5E, #0D7A87); color: #FFF; }
        .btn-back { background: #FFF; border: 1px solid #CBD5E1; color: #334155; }
        .struk {
            max-width: 320px; margin: 0 auto; background: #FFF; padding: 16px 14px;
            border: 1px dashed #94A3B8; border-radius: 8px; box-shadow: 0 8px 24px rgba(15,29,47,0.08);
            font-size: 12px; line-height: 1.5;
        }
        .struk-head { text-align: center; border-bottom: 1.5px dashed #1D3B5E; padding-bottom: 10px; margin-bottom: 10px; }
        .struk-head h1 { font-family: 'Outfit', sans-serif; font-size: 14px; font-weight: 800; color: #1D3B5E; }
        .struk-head p { font-size: 10.5px; color: #475569; }
        .struk-row { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; }
        .struk-row span:first-child { color: #64748B; }
        .struk-row span:last-child { font-weight: 700; text-align: right; }
        .struk-total {
            margin: 10px 0; padding: 8px 10px; border-top: 1.5px dashed #1D3B5E; border-bottom: 1.5px dashed #1D3B5E;
            display: flex; justify-content: space-between; align-items: center;
            font-family: 'Outfit', sans-serif; font-size: 15px; font-weight: 900; color: #1D3B5E;
        }
        .struk-qr { text-align: center; margin-top: 10px; }
        .struk-qr img { width: 96px; height: 96px; border: 1px solid #E2E8F0; padding: 3px; border-radius: 6px; }
        .struk-foot { text-align: center; font-size: 10.5px; color: #475569; margin-top: 10px; padding-top: 8px; border-top: 1px dashed #CBD5E1; }
        @media print {
            body { background: #FFF; padding: 0; }
            .no-print { display: none !important; }
            .struk { border: none; box-shadow: none; max-width: 100%; width: 100%; padding: 0; }
        }
        <?php else: ?>
        @page { size: A5 landscape; margin: 8mm; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background: #F1F5F9; padding: 20px; color: #0F1D2F; }
        .no-print { max-width: 760px; margin: 0 auto 14px; display: flex; justify-content: space-between; align-items: center; }
        .btn-p { padding: 9px 18px; border-radius: 10px; border: none; font-weight: 700; cursor: pointer; font-family: inherit; }
        .btn-primary { background: linear-gradient(135deg, #1D3B5E, #0D7A87); color: #FFF; }
        .btn-back { background: #FFF; border: 1px solid #CBD5E1; color: #334155; text-decoration: none; font-size: 13px; }
        .receipt {
            max-width: 760px; margin: 0 auto; background: #FFFFFF; border-radius: 16px;
            border: 2px solid #1D3B5E; overflow: hidden; box-shadow: 0 12px 32px rgba(29,59,94,0.12);
            position: relative;
        }
        .receipt-head {
            background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
            color: #FFF; padding: 18px 24px; display: flex; justify-content: space-between; align-items: center;
            border-bottom: 4px solid #52B2DC;
        }
        .receipt-head h1 { font-family: 'Outfit', sans-serif; font-size: 18px; font-weight: 800; }
        .receipt-head p { font-size: 11.5px; color: #BAE6FD; margin-top: 2px; }
        .receipt-badge {
            background: rgba(16,185,129,0.22); border: 1.5px solid #34D399; color: #D1FAE5;
            padding: 6px 14px; border-radius: 99px; font-family: 'Outfit', sans-serif; font-weight: 800; font-size: 13px;
        }
        .receipt-body { padding: 20px 24px; display: grid; grid-template-columns: 1fr 136px; gap: 18px; align-items: start; }
        .info-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        .info-table td { padding: 6px 4px; border-bottom: 1px dashed #E2E8F0; }
        .info-table td.lbl { width: 38%; color: #64748B; font-weight: 600; }
        .info-table td.val { font-weight: 700; color: #0F1D2F; }
        .amount-box {
            margin-top: 12px; padding: 12px 16px; border-radius: 12px;
            background: linear-gradient(135deg, #E0F2FE, #F0F9FF); border: 1.5px solid #52B2DC;
            display: flex; justify-content: space-between; align-items: center;
        }
        .amount-box .val { font-family: 'Outfit', sans-serif; font-size: 20px; font-weight: 900; color: #1D3B5E; }
        .qr-col { text-align: center; }
        .qr-col img { width: 122px; height: 122px; border: 1px solid #CBD5E1; border-radius: 10px; padding: 4px; background: #FFF; }
        .qr-col small { display: block; font-size: 10px; color: #64748B; margin-top: 5px; }
        .receipt-foot {
            padding: 14px 24px; background: #F8FAFC; border-top: 1px solid #E2E8F0;
            display: flex; justify-content: space-between; align-items: center; font-size: 11.5px; color: #475569;
        }
        .stamp {
            border: 2px solid #059669; color: #059669; padding: 3px 10px; border-radius: 6px;
            font-weight: 900; font-size: 11px; letter-spacing: 0.08em; transform: rotate(-4deg); display: inline-block;
        }
        @media print {
            body { background: #FFF; padding: 0; }
            .no-print { display: none !important; }
            .receipt { box-shadow: none; border-radius: 8px; }
        }
        <?php endif; ?>
    </style>
</head>
<body>
    <?php if ($isStruk): ?>
    <div class="no-print">
        <div style="display:flex;gap:8px;justify-content:space-between;">
            <a href="javascript:history.back()" class="btn-p btn-back">&larr; Kembali</a>
            <a href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$row['id'] ?>" class="btn-p btn-back">Tampilan Kuitansi A5</a>
        </div>
        <button type="button" class="btn-p btn-primary" onclick="window.print()">Cetak Struk Sekarang</button>
    </div>
    <div class="struk">
        <div class="struk-head">
            <h1><?= siakad_e($sekolah['nama_sekolah']) ?></h1>
            <p><?= siakad_e($sekolah['alamat'] ?: 'Ilmuna SIAKAD') ?></p>
            <p style="font-weight:800;color:#0D7A87;margin-top:4px;">STRUK PEMBAYARAN GSM</p>
        </div>
        <div class="struk-row"><span>No. Trx</span><span style="font-family:monospace;"><?= siakad_e($row['kode_transaksi']) ?></span></div>
        <?php if (!empty($row['kode_mutasi'])): ?>
        <div class="struk-row"><span>No. Mutasi</span><span style="font-family:monospace;"><?= siakad_e($row['kode_mutasi']) ?></span></div>
        <?php endif; ?>
        <div class="struk-row"><span>Tanggal</span><span><?= date('d/m/Y H:i', strtotime($row['verified_at'] ?: $row['tanggal_bayar'])) ?></span></div>
        <div class="struk-row"><span>Siswa</span><span><?= siakad_e($row['nama_lengkap']) ?></span></div>
        <div class="struk-row"><span>NIS / Kelas</span><span><?= siakad_e($row['nis']) ?> · <?= siakad_e($row['nama_kelas'] ?: '-') ?></span></div>
        <div class="struk-row"><span>Bulan GSM</span><span><?= siakad_e($bulanLabel) ?></span></div>
        <div class="struk-row"><span>Metode</span><span><?= siakad_e($row['metode_bayar']) ?></span></div>
        <div class="struk-row"><span>Status</span><span style="color:#059669;">LUNAS</span></div>
        <div class="struk-total">
            <span>TOTAL BAYAR</span>
            <span><?= siakad_format_rupiah($row['nominal_bayar']) ?></span>
        </div>
        <?php if ($qrDataUri !== ''): ?>
        <div class="struk-qr">
            <img src="<?= $qrDataUri ?>" alt="QR Struk">
        </div>
        <?php endif; ?>
        <div class="struk-foot">
            Petugas: <strong><?= siakad_e($row['dicatat_oleh'] ?: 'Bendahara GSM') ?></strong><br>
            Terima kasih — Simpan struk ini sebagai bukti sah.
        </div>
    </div>
    <?php else: ?>
    <div class="no-print">
        <a href="javascript:history.back()" class="btn-p btn-back">&larr; Kembali</a>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$row['id'] ?>&format=struk" class="btn-p btn-back">Mode Struk (80mm)</a>
            <a href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$row['id'] ?>&download=kuitansi" class="btn-p btn-back">Unduh Kuitansi (.pdf)</a>
            <a href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$row['id'] ?>&download=mutasi" class="btn-p btn-back">Unduh Mutasi (.pdf)</a>
            <button type="button" class="btn-p btn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
        </div>
    </div>

    <div class="receipt">
        <div class="receipt-head">
            <div>
                <h1>KUITANSI PEMBAYARAN GSM</h1>
                <p><?= siakad_e($sekolah['nama_sekolah']) ?> · <?= siakad_e($sekolah['alamat'] ?: 'Ilmuna SIAKAD') ?></p>
            </div>
            <div class="receipt-badge">LUNAS · TERVERIFIKASI</div>
        </div>
        <div class="receipt-body">
            <div>
                <table class="info-table">
                    <tr><td class="lbl">No. Kuitansi / Mutasi</td><td class="val" style="font-family:monospace;"><?= siakad_e($row['kode_transaksi']) ?></td></tr>
                    <tr><td class="lbl">Nama Peserta Didik</td><td class="val"><?= siakad_e($row['nama_lengkap']) ?></td></tr>
                    <tr><td class="lbl">NIS / NISN · Kelas</td><td class="val"><?= siakad_e($row['nis']) ?> / <?= siakad_e($row['nisn']) ?> · <?= siakad_e($row['nama_kelas'] ?: '-') ?></td></tr>
                    <tr><td class="lbl">Untuk Pembayaran</td><td class="val">Iuran Gerakan Sekolah Mengaji (GSM) — <?= siakad_e($bulanLabel) ?> (TP <?= siakad_e($row['tahun_pelajaran']) ?>)</td></tr>
                    <tr><td class="lbl">Metode Pembayaran</td><td class="val"><?= siakad_e($row['metode_bayar']) ?><?= !empty($row['gateway_provider']) ? ' (' . strtoupper(siakad_e($row['gateway_provider'])) . ')' : '' ?></td></tr>
                    <tr><td class="lbl">Tanggal Pelunasan</td><td class="val"><?= siakad_tanggal_indo($row['verified_at'] ?: $row['tanggal_bayar'], true) ?></td></tr>
                </table>
                <div class="amount-box">
                    <span style="font-weight:800;font-size:12px;color:#1D3B5E;">TOTAL DIBAYAR</span>
                    <span class="val"><?= siakad_format_rupiah($row['nominal_bayar']) ?></span>
                </div>
            </div>
            <div class="qr-col">
                <?php if ($qrDataUri !== ''): ?>
                    <img src="<?= $qrDataUri ?>" alt="QR Verifikasi">
                <?php endif; ?>
                <small>Scan QR untuk verifikasi keaslian kuitansi SIAKAD</small>
            </div>
        </div>
        <div class="receipt-foot">
            <div>Petugas / Verifikator: <strong><?= siakad_e($row['dicatat_oleh'] ?: 'Bendahara GSM') ?></strong></div>
            <div class="stamp">SAH &amp; LUNAS · ILMUNA SIAKAD</div>
        </div>
    </div>
    <?php endif; ?>
</body>
</html>
