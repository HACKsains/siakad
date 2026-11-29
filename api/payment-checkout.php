<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PAYMENT GATEWAY CHECKOUT ENDPOINT & SANDBOX SIMULATOR
 * ==============================================================================
 * POST : Buat invoice Payment Gateway (QRIS / Virtual Account / E-Wallet)
 * GET ?sim_order=... : Halaman Checkout bertema Lumina Gold (Midtrans Snap / Simulator)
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
// MODE 1: CHECKOUT UI (GET ?sim_order=...)
// Mendukung: Midtrans Snap (Production/Sandbox) + Sandbox Simulator Built-in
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

    // --- Snap token / mode detection
    $isLunas         = ($trx['status_verifikasi'] === 'verified');
    $snapToken       = $trx['gateway_reference'] ?? '';    // real Snap token if real Midtrans
    $isSimulatorMode = (PG_SERVER_KEY === '' || PG_MODE === 'sandbox_sim');
    // If gateway_reference looks like a Snap token (uuid-ish / 36+ chars), use Snap.js
    $useSnapJs       = (!$isSimulatorMode && strlen($snapToken) > 32);
    $snapJsUrl       = PG_MODE === 'production'
        ? 'https://app.midtrans.com/snap/snap.js'
        : 'https://app.sandbox.midtrans.com/snap/snap.js';
    $clientKey       = PG_CLIENT_KEY;
    $payloadArr      = !empty($trx['gateway_payload_json']) ? json_decode((string)$trx['gateway_payload_json'], true) : null;
    $snapRedirectUrl = is_array($payloadArr) ? (string)($payloadArr['redirect_url'] ?? '') : '';

    // --- QR code for simulator / QRIS fallback
    $simSig = hash_hmac('sha256', $orderId . '|settlement', APP_KEY);
    $qrUri  = '';
    if (!$useSnapJs && class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode('QRIS-SANDBOX|' . $orderId . '|' . (int)$trx['nominal_bayar'], ['s' => 'qrm', 'sf' => 5, 'p' => 6, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $qrUri = 'data:image/png;base64,' . base64_encode($png);
    }

    $bulanLabel   = siakad_bulan_indo((int)$trx['bulan_angka']) . ' ' . (int)$trx['tahun_tagihan'];
    $nominalFmt   = siakad_format_rupiah($trx['nominal_bayar']);
    $providerName = strtoupper($trx['gateway_provider'] ?: 'MIDTRANS');
    $channel      = siakad_e($trx['metode_bayar'] ?? 'QRIS');
    $noRef        = siakad_e($snapToken ?: '-');
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Pembayaran GSM — <?= siakad_e($orderId) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;700;800;900&family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">
<?= renderIconifyScript() ?>
<?php if ($useSnapJs && $clientKey): ?>
<script src="<?= $snapJsUrl ?>" data-client-key="<?= siakad_e($clientKey) ?>"></script>
<?php endif; ?>
<style>
/* ============================================================
   LUMINA GOLD — CHECKOUT PAGE
   Navy #1D3B5E | Teal #0D7A87 | Sky #52B2DC | Bg #F1F5F9
   ============================================================ */
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --navy:#1D3B5E;--teal:#0D7A87;--sky:#52B2DC;--gold:#D4A93A;
  --bg:#F1F5F9;--white:#FFFFFF;
  --success:#059669;--warn:#D97706;--danger:#DC2626;
  --text:#1E293B;--muted:#64748B;--border:#E2E8F0;
}
html,body{height:100%}
body{
  font-family:'Plus Jakarta Sans',sans-serif;
  background:var(--bg);
  min-height:100vh;
  display:flex;
  flex-direction:column;
  color:var(--text);
}

/* ---- TOPBAR ---- */
.ck-topbar{
  background:linear-gradient(135deg,var(--navy) 0%,#174470 60%,var(--teal) 100%);
  padding:12px 24px;
  display:flex;align-items:center;gap:12px;
  border-bottom:3px solid var(--sky);
  position:sticky;top:0;z-index:100;
}
.ck-topbar .logo-mark{
  width:38px;height:38px;border-radius:10px;
  background:rgba(255,255,255,0.15);
  display:flex;align-items:center;justify-content:center;
  color:#FFF;font-size:20px;flex-shrink:0;
}
.ck-topbar .brand-name{
  font-family:'Outfit',sans-serif;font-weight:800;font-size:18px;color:#FFF;line-height:1;
}
.ck-topbar .brand-sub{
  font-size:11px;color:rgba(255,255,255,0.65);font-weight:500;margin-top:1px;
}
.ck-topbar .spacer{flex:1}
.ck-topbar .secure-badge{
  display:flex;align-items:center;gap:5px;font-size:11px;
  color:rgba(255,255,255,0.75);font-weight:600;letter-spacing:.3px;
}

/* ---- MAIN LAYOUT ---- */
.ck-main{flex:1;display:flex;min-height:0}

/* LEFT PANEL */
.ck-left{
  width:380px;flex-shrink:0;
  background:linear-gradient(160deg,var(--navy) 0%,#1a4a6e 40%,var(--teal) 100%);
  color:#FFF;
  display:flex;flex-direction:column;
  padding:36px 32px 32px;
  position:relative;overflow:hidden;
}
.ck-left::before{
  content:'';position:absolute;inset:0;
  background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
}
.ck-left-content{position:relative;z-index:1;display:flex;flex-direction:column;gap:24px;flex:1}

.school-badge{
  display:flex;align-items:center;gap:14px;
  background:rgba(255,255,255,0.08);
  border:1px solid rgba(255,255,255,0.15);
  border-radius:16px;padding:16px;
  backdrop-filter:blur(8px);
}
.school-badge .icon{
  width:48px;height:48px;border-radius:12px;
  background:linear-gradient(135deg,#52B2DC,#0D7A87);
  display:flex;align-items:center;justify-content:center;
  font-size:24px;color:#FFF;flex-shrink:0;
}
.school-badge .info .name{font-family:'Outfit',sans-serif;font-weight:800;font-size:15px;line-height:1.2}
.school-badge .info .sub{font-size:11.5px;color:rgba(255,255,255,0.65);margin-top:3px}

.order-summary{flex:1}
.order-summary .label{
  font-size:10.5px;font-weight:700;letter-spacing:1.2px;
  color:rgba(255,255,255,0.5);text-transform:uppercase;margin-bottom:16px;
}
.order-item{
  display:flex;justify-content:space-between;align-items:flex-start;
  padding:12px 0;border-bottom:1px solid rgba(255,255,255,0.1);gap:12px;
}
.order-item:last-child{border-bottom:none}
.order-item .oi-label{font-size:12.5px;color:rgba(255,255,255,0.65)}
.order-item .oi-val{font-size:13px;font-weight:700;text-align:right}

.total-box{
  background:rgba(255,255,255,0.1);
  border:1px solid rgba(255,255,255,0.2);
  border-radius:16px;padding:20px;text-align:center;
  backdrop-filter:blur(8px);
}
.total-box .tl{font-size:11px;font-weight:700;letter-spacing:1px;color:rgba(255,255,255,0.6);text-transform:uppercase;margin-bottom:6px}
.total-box .amount{
  font-family:'Outfit',sans-serif;font-weight:900;font-size:32px;
  color:#FFF;text-shadow:0 2px 8px rgba(0,0,0,0.3);
  line-height:1;
}
.total-box .order-id{font-size:11px;color:rgba(255,255,255,0.5);margin-top:6px;font-family:monospace}

/* RIGHT PANEL */
.ck-right{
  flex:1;display:flex;flex-direction:column;
  overflow-y:auto;
  background:var(--bg);
}
.ck-right-inner{
  max-width:580px;width:100%;
  margin:0 auto;
  padding:36px 32px 48px;
  display:flex;flex-direction:column;gap:24px;
}

/* STATUS BANNER */
.status-banner{
  display:flex;align-items:center;gap:14px;
  border-radius:16px;padding:16px 20px;font-weight:700;
}
.status-banner.success{background:#D1FAE5;color:#065F46;border:1.5px solid #6EE7B7}
.status-banner.pending{background:#FEF3C7;color:#92400E;border:1.5px solid #FCD34D}
.status-banner.danger {background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5}
.status-banner .sb-icon{font-size:28px;flex-shrink:0}
.status-banner .sb-text .sb-title{font-size:15px}
.status-banner .sb-text .sb-sub{font-size:12px;font-weight:500;margin-top:2px;opacity:.8}

/* SECTION CARD */
.ck-card{
  background:var(--white);
  border:1.5px solid var(--border);
  border-radius:20px;
  overflow:hidden;
}
.ck-card-header{
  display:flex;align-items:center;gap:10px;
  padding:16px 20px;
  border-bottom:1px solid var(--border);
  background:#FAFCFF;
}
.ck-card-header .ch-icon{
  width:36px;height:36px;border-radius:10px;
  background:linear-gradient(135deg,var(--navy),var(--teal));
  display:flex;align-items:center;justify-content:center;
  color:#FFF;font-size:18px;flex-shrink:0;
}
.ck-card-header .ch-title{font-family:'Outfit',sans-serif;font-weight:800;font-size:15px;color:var(--navy)}
.ck-card-body{padding:20px}

/* QR DISPLAY */
.qr-wrap{
  display:flex;flex-direction:column;align-items:center;gap:14px;
  padding:12px 0;
}
.qr-wrap img{
  width:200px;height:200px;
  border:2px solid var(--border);
  border-radius:16px;padding:8px;
  background:#FFF;
}
.qr-wrap .qr-label{
  font-size:12px;color:var(--muted);font-weight:600;text-align:center;line-height:1.5;
}

/* CHANNEL TABS */
.channel-tabs{
  display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;
}
.ch-tab{
  flex:1;min-width:80px;
  padding:9px 12px;border-radius:12px;
  border:2px solid var(--border);
  background:transparent;cursor:pointer;
  font-family:'Plus Jakarta Sans',sans-serif;font-size:12px;font-weight:700;color:var(--muted);
  display:flex;align-items:center;justify-content:center;gap:5px;
  transition:.15s;
}
.ch-tab.active{border-color:var(--teal);background:rgba(13,122,135,0.07);color:var(--teal)}
.ch-tab:hover:not(.active){background:var(--bg);border-color:#CBD5E1}

/* DETAIL ROW */
.detail-row{
  display:flex;justify-content:space-between;align-items:center;
  padding:9px 0;border-bottom:1px solid #F1F5F9;font-size:13px;
}
.detail-row:last-child{border-bottom:none}
.detail-row .dr-label{color:var(--muted);font-weight:500}
.detail-row .dr-val{font-weight:700;text-align:right}
.detail-row .dr-val.mono{font-family:monospace;font-size:12.5px;background:#F8FAFC;border:1px solid var(--border);border-radius:7px;padding:3px 8px}

/* SNAP / ACTION BUTTONS */
.btn-snap{
  width:100%;padding:15px;border-radius:14px;border:none;
  font-family:'Outfit',sans-serif;font-size:16px;font-weight:900;
  cursor:pointer;letter-spacing:.3px;
  display:flex;align-items:center;justify-content:center;gap:9px;
  transition:.15s;
}
.btn-snap:hover{transform:translateY(-1px)}
.btn-snap:active{transform:translateY(0)}
.btn-snap.green{
  background:linear-gradient(135deg,#10B981,#059669);
  color:#FFF;
  box-shadow:0 8px 24px rgba(16,185,129,0.35);
}
.btn-snap.navy{
  background:linear-gradient(135deg,var(--navy),var(--teal));
  color:#FFF;
  box-shadow:0 8px 24px rgba(29,59,94,0.3);
}
.btn-snap:disabled{opacity:.6;cursor:not-allowed;transform:none}

.btn-secondary{
  display:flex;align-items:center;justify-content:center;gap:7px;
  width:100%;padding:11px;border-radius:12px;border:1.5px solid var(--border);
  background:transparent;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;
  text-decoration:none;transition:.12s;
}
.btn-secondary:hover{background:var(--bg);border-color:#CBD5E1;color:var(--text)}

/* SPINNER */
.spinner{
  width:20px;height:20px;border:2.5px solid rgba(255,255,255,0.4);
  border-top-color:#FFF;border-radius:50%;
  animation:spin .7s linear infinite;display:none;
}
@keyframes spin{to{transform:rotate(360deg)}}

/* FOOTER */
.ck-footer{
  padding:16px 24px;text-align:center;
  font-size:11.5px;color:var(--muted);
  border-top:1px solid var(--border);
  background:var(--white);
  display:flex;align-items:center;justify-content:center;gap:6px;
}

/* ============================================================
   RESPONSIVE — stack on mobile
   ============================================================ */
@media(max-width:820px){
  .ck-main{flex-direction:column}
  .ck-left{width:100%;padding:28px 20px 24px}
  .total-box .amount{font-size:26px}
  .ck-right-inner{padding:24px 16px 40px}
}
@media(max-width:480px){
  .ck-topbar .brand-name{font-size:15px}
  .ck-left{padding:22px 16px 20px}
  .ck-right-inner{padding:18px 12px 36px}
  .ck-card-body{padding:14px}
}
</style>
</head>
<body>

<!-- =========================================================
     TOP BAR
     ========================================================= -->
<header class="ck-topbar">
  <div class="logo-mark"><iconify-icon icon="solar:building-5-bold"></iconify-icon></div>
  <div>
    <div class="brand-name">Ilmuna SIAKAD</div>
    <div class="brand-sub">Portal Pembayaran GSM</div>
  </div>
  <div class="spacer"></div>
  <div class="secure-badge">
    <iconify-icon icon="solar:shield-check-bold" style="font-size:16px;color:#34D399"></iconify-icon>
    SSL Aman
  </div>
</header>

<!-- =========================================================
     MAIN
     ========================================================= -->
<div class="ck-main">

  <!-- === LEFT: ORDER SUMMARY === -->
  <div class="ck-left">
    <div class="ck-left-content">

      <div class="school-badge">
        <div class="icon"><iconify-icon icon="solar:star-bold"></iconify-icon></div>
        <div class="info">
          <div class="name"><?= siakad_e(APP_NAME) ?></div>
          <div class="sub">Pembayaran GSM <?= $bulanLabel ?></div>
        </div>
      </div>

      <div class="order-summary">
        <div class="label">Rincian Tagihan</div>

        <div class="order-item">
          <div class="oi-label"><iconify-icon icon="solar:user-bold-duotone" style="vertical-align:middle"></iconify-icon> Siswa</div>
          <div class="oi-val"><?= siakad_e($trx['nama_lengkap']) ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label"><iconify-icon icon="solar:users-group-rounded-bold-duotone" style="vertical-align:middle"></iconify-icon> Kelas</div>
          <div class="oi-val"><?= siakad_e($trx['nama_kelas'] ?: '-') ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label"><iconify-icon icon="solar:calendar-bold-duotone" style="vertical-align:middle"></iconify-icon> Periode</div>
          <div class="oi-val"><?= $bulanLabel ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label"><iconify-icon icon="solar:tag-bold-duotone" style="vertical-align:middle"></iconify-icon> Kategori</div>
          <div class="oi-val">GSM Bulanan</div>
        </div>
        <div class="order-item">
          <div class="oi-label"><iconify-icon icon="solar:card-bold-duotone" style="vertical-align:middle"></iconify-icon> Metode</div>
          <div class="oi-val"><?= $channel ?></div>
        </div>
      </div>

      <div class="total-box">
        <div class="tl">Total Pembayaran</div>
        <div class="amount"><?= $nominalFmt ?></div>
        <div class="order-id"><?= siakad_e($orderId) ?></div>
      </div>

    </div>
  </div><!-- /ck-left -->

  <!-- === RIGHT: CHECKOUT FORM === -->
  <div class="ck-right">
    <div class="ck-right-inner">

      <?php if ($isLunas): ?>
      <!-- ---- ALREADY PAID ---- -->
      <div class="status-banner success">
        <div class="sb-icon"><iconify-icon icon="solar:check-circle-bold-duotone"></iconify-icon></div>
        <div class="sb-text">
          <div class="sb-title">Pembayaran Sudah Lunas!</div>
          <div class="sb-sub">Transaksi dikonfirmasi. Terima kasih telah membayar.</div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ch-icon"><iconify-icon icon="solar:document-text-bold"></iconify-icon></div>
          <div class="ch-title">Detail Transaksi</div>
        </div>
        <div class="ck-card-body">
          <div class="detail-row"><span class="dr-label">Order ID</span><span class="dr-val mono"><?= siakad_e($orderId) ?></span></div>
          <div class="detail-row"><span class="dr-label">Siswa</span><span class="dr-val"><?= siakad_e($trx['nama_lengkap']) ?></span></div>
          <div class="detail-row"><span class="dr-label">Periode</span><span class="dr-val"><?= $bulanLabel ?></span></div>
          <div class="detail-row"><span class="dr-label">Jumlah</span><span class="dr-val" style="color:var(--success)"><?= $nominalFmt ?></span></div>
          <div class="detail-row"><span class="dr-label">Status</span><span class="dr-val" style="color:var(--success)">✅ LUNAS</span></div>
        </div>
      </div>

      <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
        <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
        Kembali ke Portal Orang Tua
      </a>

      <?php elseif ($useSnapJs): ?>
      <!-- ---- REAL MIDTRANS SNAP ---- -->
      <div class="status-banner pending">
        <div class="sb-icon"><iconify-icon icon="solar:clock-circle-bold-duotone"></iconify-icon></div>
        <div class="sb-text">
          <div class="sb-title">Menunggu Pembayaran</div>
          <div class="sb-sub">Klik tombol di bawah untuk membuka halaman pembayaran Midtrans.</div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ch-icon"><iconify-icon icon="solar:wallet-bold"></iconify-icon></div>
          <div class="ch-title">Pilih Metode Pembayaran</div>
        </div>
        <div class="ck-card-body">
          <div class="channel-tabs">
            <button class="ch-tab active" onclick="setChannel(this,'QRIS')">
              <iconify-icon icon="solar:qr-code-bold"></iconify-icon> QRIS
            </button>
            <button class="ch-tab" onclick="setChannel(this,'VA')">
              <iconify-icon icon="solar:bank-bold"></iconify-icon> Virtual Account
            </button>
            <button class="ch-tab" onclick="setChannel(this,'Ewallet')">
              <iconify-icon icon="solar:smartphone-bold"></iconify-icon> E-Wallet
            </button>
          </div>

          <div class="detail-row"><span class="dr-label">Total</span><span class="dr-val" style="color:var(--navy);font-size:16px"><?= $nominalFmt ?></span></div>
          <div class="detail-row"><span class="dr-label">Order ID</span><span class="dr-val mono"><?= siakad_e($orderId) ?></span></div>

          <div style="margin-top:18px;display:flex;flex-direction:column;gap:10px">
            <button type="button" id="btnSnap" class="btn-snap navy" onclick="openSnapPayment()">
              <div class="spinner" id="snapSpinner"></div>
              <iconify-icon icon="solar:card-bold" id="snapIcon"></iconify-icon>
              <span id="snapLabel">Bayar Sekarang</span>
            </button>
            <div id="snapMsg" style="text-align:center;font-size:12.5px;font-weight:700;min-height:20px"></div>
            <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
              <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
              Kembali ke Portal
            </a>
          </div>
        </div>
      </div>

      <script>
      function setChannel(el, ch) {
        document.querySelectorAll('.ch-tab').forEach(t => t.classList.remove('active'));
        el.classList.add('active');
      }
      function openSnapPayment() {
        var btn = document.getElementById('btnSnap');
        var sp  = document.getElementById('snapSpinner');
        var ic  = document.getElementById('snapIcon');
        var lbl = document.getElementById('snapLabel');
        var msg = document.getElementById('snapMsg');
        btn.disabled = true;
        sp.style.display = 'block';
        ic.style.display = 'none';
        lbl.textContent = 'Membuka Pembayaran...';
        try {
          if (typeof snap === 'undefined') {
            var fallbackUrl = <?= json_encode($snapRedirectUrl) ?>;
            if (fallbackUrl) {
              window.location.href = fallbackUrl;
              return;
            }
            throw new Error('Snap.js belum termuat. Pastikan PG_CLIENT_KEY sudah diisi di config.');
          }
          snap.pay('<?= siakad_e($snapToken) ?>', {
            onSuccess: function(result) {
              msg.style.color = 'var(--success)';
              msg.textContent = '✅ Pembayaran berhasil! Mengalihkan...';
              setTimeout(function(){ window.location.href = '<?= BASE_URL ?>/dashboard/orang-tua?pg_finish=1&status=settlement'; }, 1500);
            },
            onPending: function(result) {
              msg.style.color = 'var(--warn)';
              msg.textContent = '⏳ Menunggu konfirmasi pembayaran...';
              btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Coba Lagi';
            },
            onError: function(result) {
              msg.style.color = 'var(--danger)';
              msg.textContent = '❌ Pembayaran gagal: ' + (result.status_message || 'Terjadi kesalahan.');
              btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Coba Lagi';
            },
            onClose: function() {
              msg.style.color = 'var(--muted)';
              msg.textContent = 'Jendela pembayaran ditutup.';
              btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Bayar Sekarang';
            }
          });
        } catch(e) {
          msg.style.color = 'var(--danger)';
          msg.textContent = 'Gagal membuka Snap: ' + e.message;
          btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Bayar Sekarang';
        }
      }
      </script>

      <?php else: ?>
      <!-- ---- SANDBOX SIMULATOR ---- -->
      <div class="status-banner pending">
        <div class="sb-icon"><iconify-icon icon="solar:test-tube-bold-duotone"></iconify-icon></div>
        <div class="sb-text">
          <div class="sb-title">Mode Simulator Sandbox</div>
          <div class="sb-sub">Ini lingkungan uji coba. Gunakan tombol di bawah untuk simulasi pembayaran.</div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ch-icon"><iconify-icon icon="solar:qr-code-bold"></iconify-icon></div>
          <div class="ch-title">QRIS Simulator</div>
        </div>
        <div class="ck-card-body">

          <?php if ($qrUri !== ''): ?>
          <div class="qr-wrap">
            <img src="<?= $qrUri ?>" alt="QRIS Sandbox">
            <div class="qr-label">
              Scan QR ini dengan aplikasi dompet digital<br>
              <strong>(Hanya Simulasi — tidak ada uang sungguhan)</strong>
            </div>
          </div>
          <?php endif; ?>

          <div style="margin:12px 0 4px">
            <div class="detail-row"><span class="dr-label">Siswa</span><span class="dr-val"><?= siakad_e($trx['nama_lengkap']) ?></span></div>
            <div class="detail-row"><span class="dr-label">Kelas</span><span class="dr-val"><?= siakad_e($trx['nama_kelas'] ?: '-') ?></span></div>
            <div class="detail-row"><span class="dr-label">Periode</span><span class="dr-val"><?= $bulanLabel ?></span></div>
            <div class="detail-row"><span class="dr-label">Jumlah</span><span class="dr-val" style="color:var(--navy);font-size:15px"><?= $nominalFmt ?></span></div>
            <div class="detail-row"><span class="dr-label">Provider</span><span class="dr-val"><?= $providerName ?></span></div>
            <?php if ($noRef !== '-'): ?>
            <div class="detail-row"><span class="dr-label">Referensi</span><span class="dr-val mono"><?= $noRef ?></span></div>
            <?php endif; ?>
          </div>

          <div style="margin-top:20px;display:flex;flex-direction:column;gap:10px">
            <button type="button" id="btnSimPay" class="btn-snap green" onclick="simulateWebhookPaid()">
              <div class="spinner" id="simSpinner"></div>
              <iconify-icon icon="solar:check-circle-bold" id="simIcon"></iconify-icon>
              <span id="simLabel">Simulasikan Pembayaran Sukses</span>
            </button>
            <div id="simMsg" style="text-align:center;font-size:12.5px;font-weight:700;min-height:20px"></div>
            <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
              <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
              Batal — Kembali ke Portal
            </a>
          </div>
        </div>
      </div>

      <script>
      async function simulateWebhookPaid() {
        var btn = document.getElementById('btnSimPay');
        var sp  = document.getElementById('simSpinner');
        var ic  = document.getElementById('simIcon');
        var lbl = document.getElementById('simLabel');
        var msg = document.getElementById('simMsg');
        btn.disabled = true; sp.style.display = 'block'; ic.style.display = 'none';
        lbl.textContent = 'Mengirim Webhook ke SIAKAD...';
        try {
          var res = await fetch('<?= BASE_URL ?>/api/payment-webhook.php', {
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
          var data = await res.json();
          if (data.success) {
            msg.style.color = 'var(--success)';
            msg.textContent = '✅ LUNAS! ' + (data.message || '') + ' Mengalihkan...';
            setTimeout(function(){ window.location.href = '<?= BASE_URL ?>/dashboard/orang-tua?pg_paid=1'; }, 1200);
          } else {
            msg.style.color = 'var(--danger)';
            msg.textContent = '❌ Gagal: ' + (data.message || 'Unknown error');
            btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Simulasikan Pembayaran Sukses';
          }
        } catch(e) {
          msg.style.color = 'var(--danger)'; msg.textContent = e.message;
          btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Simulasikan Pembayaran Sukses';
        }
      }
      </script>
      <?php endif; ?>

    </div>
  </div><!-- /ck-right -->

</div><!-- /ck-main -->

<!-- =========================================================
     FOOTER
     ========================================================= -->
<footer class="ck-footer">
  <iconify-icon icon="solar:shield-check-bold" style="color:var(--teal)"></iconify-icon>
  Transaksi Aman &amp; Terenkripsi &mdash; <?= siakad_e(APP_NAME) ?> &copy; <?= date('Y') ?>
  <?php if (PG_MODE !== 'production'): ?>
  &nbsp;<span style="background:#FEF3C7;color:#92400E;border-radius:6px;padding:2px 8px;font-size:10.5px;font-weight:700">SANDBOX</span>
  <?php endif; ?>
</footer>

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
