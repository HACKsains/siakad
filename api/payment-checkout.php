<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PAYMENT GATEWAY CHECKOUT ENDPOINT & SANDBOX SIMULATOR
 * ==============================================================================
 * POST : Buat invoice Payment Gateway (QRIS / Virtual Account / E-Wallet)
 * GET ?sim_order=... : Halaman Sandbox Simulator untuk uji bayar online + Auto-Webhook
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once BASE_PATH . '/includes/payment-gateway.php';
require_once BASE_PATH . '/includes/qrcode_engine.php';

$pdo = getDBConnection();

// ------------------------------------------------------------------------------
// MODE 1: SANDBOX CHECKOUT SIMULATOR UI (GET ?sim_order=...)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['sim_order'])) {
    $orderId = trim((string)$_GET['sim_order']);
    $st = $pdo->prepare("
        SELECT p.*, t.bulan_angka, t.tahun_tagihan, t.tahun_pelajaran, s.nama_lengkap, k.nama_kelas
        FROM gsm_pembayaran p
        JOIN gsm_tagihan t ON t.id = p.id_tagihan
        JOIN siakad_siswa s ON s.id = p.id_siswa
        LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
        WHERE p.gateway_order_id = :oid
        LIMIT 1
    ");
    $st->execute(['oid' => $orderId]);
    $trx = $st->fetch(PDO::FETCH_ASSOC);
    if (!$trx) {
        http_response_code(404);
        exit('Order pembayaran tidak ditemukan.');
    }

    $simSig = hash_hmac('sha256', $orderId . '|settlement', APP_KEY);
    $qrUri  = '';
    if (class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode('QRIS-SANDBOX|' . $orderId . '|' . (int)$trx['nominal_bayar'], ['s' => 'qrm', 'sf' => 5, 'p' => 6, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $qrUri = 'data:image/png;base64,' . base64_encode($png);
    }
    $bulanLabel = siakad_bulan_indo((int)$trx['bulan_angka']) . ' ' . (int)$trx['tahun_tagihan'];
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
        <title>Checkout Payment Gateway — <?= siakad_e($orderId) ?></title>
        <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@700;800&family=Plus+Jakarta+Sans:wght@400;600;700&display=swap" rel="stylesheet">
        <?= renderIconifyScript() ?>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body { font-family: 'Plus Jakarta Sans', sans-serif; background: #F1F5F9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 18px; }
            .card { max-width: 440px; width: 100%; background: #FFF; border-radius: 24px; overflow: hidden; box-shadow: 0 20px 50px rgba(29,59,94,0.15); border: 1px solid #E2E8F0; }
            .head { background: linear-gradient(135deg,#1D3B5E,#0D7A87); color: #FFF; padding: 22px; text-align: center; border-bottom: 4px solid #52B2DC; }
            .head h2 { font-family: 'Outfit', sans-serif; font-size: 18px; }
            .head small { color: #BAE6FD; font-size: 12px; }
            .body { padding: 22px; text-align: center; }
            .amt { font-family: 'Outfit', sans-serif; font-size: 28px; font-weight: 900; color: #1D3B5E; margin: 8px 0; }
            .meta { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 14px; padding: 12px; text-align: left; font-size: 12.5px; margin: 14px 0; }
            .meta div { display: flex; justify-content: space-between; padding: 4px 0; }
            .btn { width: 100%; padding: 13px; border-radius: 13px; border: none; font-family: 'Outfit', sans-serif; font-size: 14.5px; font-weight: 800; cursor: pointer; }
            .btn-pay { background: linear-gradient(135deg,#10B981,#059669); color: #FFF; box-shadow: 0 8px 20px rgba(16,185,129,0.3); }
            .btn-back { margin-top: 10px; background: #F1F5F9; color: #334155; display: block; text-decoration: none; text-align: center; font-size: 13px; padding: 10px; border-radius: 12px; font-weight: 700; }
        </style>
    </head>
    <body>
    <div class="card">
        <div class="head">
            <h2>Payment Gateway Sandbox (<?= strtoupper(siakad_e($trx['gateway_provider'] ?: 'MIDTRANS')) ?>)</h2>
            <small>Channel: <?= siakad_e($trx['metode_bayar']) ?> · Order <?= siakad_e($orderId) ?></small>
        </div>
        <div class="body">
            <?php if ($trx['status_verifikasi'] === 'verified'): ?>
                <div style="padding:18px;background:#D1FAE5;color:#065F46;border-radius:14px;font-weight:800;margin-bottom:14px;">
                    Pembayaran Ini Sudah LUNAS!
                </div>
                <a class="btn-back" href="<?= BASE_URL ?>/dashboard/orang-tua">Kembali ke Portal Orang Tua</a>
            <?php else: ?>
                <div style="font-size:12px;color:#64748B;font-weight:700;">TOTAL PEMBAYARAN GSM</div>
                <div class="amt"><?= siakad_format_rupiah($trx['nominal_bayar']) ?></div>
                <?php if ($qrUri !== ''): ?>
                    <img src="<?= $qrUri ?>" alt="QRIS" style="width:170px;height:170px;border:1px solid #E2E8F0;border-radius:14px;padding:6px;margin:8px auto;">
                <?php endif; ?>
                <div class="meta">
                    <div><span style="color:#64748B;">Siswa</span><strong><?= siakad_e($trx['nama_lengkap']) ?></strong></div>
                    <div><span style="color:#64748B;">Kelas</span><strong><?= siakad_e($trx['nama_kelas'] ?: '-') ?></strong></div>
                    <div><span style="color:#64748B;">Bulan GSM</span><strong><?= siakad_e($bulanLabel) ?></strong></div>
                    <div><span style="color:#64748B;">No. VA / Ref</span><strong style="font-family:monospace;"><?= siakad_e($trx['gateway_reference']) ?></strong></div>
                </div>
                <button type="button" class="btn btn-pay" id="btnSimPay" onclick="simulateWebhookPaid()">
                    Simulasikan Pembayaran Sukses (Trigger Webhook Auto-Lunas)
                </button>
                <div id="simMsg" style="margin-top:10px;font-size:12.5px;font-weight:700;"></div>
                <a class="btn-back" href="<?= BASE_URL ?>/dashboard/orang-tua">Kembali ke Portal</a>
            <?php endif; ?>
        </div>
    </div>
    <script>
    async function simulateWebhookPaid() {
        const btn = document.getElementById('btnSimPay');
        const msg = document.getElementById('simMsg');
        btn.disabled = true; btn.textContent = 'Mengirim Webhook ke SIAKAD...';
        try {
            const res = await fetch('<?= BASE_URL ?>/api/payment-webhook.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    provider: '<?= siakad_e($trx['gateway_provider'] ?: 'midtrans') ?>',
                    order_id: '<?= siakad_e($orderId) ?>',
                    status: 'settlement',
                    transaction_id: 'SIMTRX-' + Date.now(),
                    gross_amount: '<?= (int)$trx['nominal_bayar'] ?>',
                    simulator_sig: '<?= siakad_e($simSig) ?>'
                })
            });
            const data = await res.json();
            if (data.success) {
                msg.style.color = '#059669';
                msg.textContent = 'LUNAS! ' + (data.message || '') + ' Mengalihkan...';
                setTimeout(() => { window.location.href = '<?= BASE_URL ?>/dashboard/orang-tua?pg_paid=1'; }, 1200);
            } else {
                msg.style.color = '#DC2626';
                msg.textContent = 'Gagal: ' + (data.message || 'Unknown error');
                btn.disabled = false;
            }
        } catch (e) {
            msg.style.color = '#DC2626'; msg.textContent = e.message; btn.disabled = false;
        }
    }
    </script>
    </body>
    </html>
    <?php
    exit;
}

// ------------------------------------------------------------------------------
// MODE 2: CREATE PAYMENT GATEWAY INVOICE (POST AJAX)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    siakad_json(['success' => false, 'message' => 'Method not allowed.'], 405);
}

// Start session untuk auth jika belum aktif
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_name('ILMUNA_SIAKAD_SID');
    session_start();
}
requireAuth();

$idTagihan = (int)($_POST['id_tagihan'] ?? 0);
$channel   = trim((string)($_POST['channel'] ?? 'QRIS'));

if ($idTagihan <= 0) {
    siakad_json(['success' => false, 'message' => 'ID tagihan GSM tidak valid.'], 400);
}

$st = $pdo->prepare("SELECT * FROM gsm_tagihan WHERE id = :tid LIMIT 1");
$st->execute(['tid' => $idTagihan]);
$tagihan = $st->fetch(PDO::FETCH_ASSOC);
if (!$tagihan) {
    siakad_json(['success' => false, 'message' => 'Tagihan tidak ditemukan.'], 404);
}

$stS = $pdo->prepare("SELECT * FROM siakad_siswa WHERE id = :sid LIMIT 1");
$stS->execute(['sid' => (int)$tagihan['id_siswa']]);
$siswa = $stS->fetch(PDO::FETCH_ASSOC);
if (!$siswa) {
    siakad_json(['success' => false, 'message' => 'Data siswa tidak ditemukan.'], 404);
}

$ortu = siakad_get_primary_ortu($pdo, (int)$siswa['id']);
$res  = siakad_pg_create_invoice($pdo, $tagihan, $siswa, $ortu, $channel);
siakad_json($res, !empty($res['success']) ? 200 : 400);
