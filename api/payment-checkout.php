<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PAYMENT GATEWAY CHECKOUT ENDPOINT (MIDTRANS CORE API + SIMULATOR)
 * ==============================================================================
 * POST : Buat invoice Payment Gateway (QRIS / Virtual Account / E-Wallet)
 * GET ?check_status=1&order_id=... : Cek & sinkronisasi status Midtrans (JSON)
 * GET ?sim_order=... : Halaman Checkout 100% Custom bertema Lumina Gold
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
// MODE 0: AJAX POLLING / CEK STATUS TRANSAKSI (GET ?check_status=1&order_id=...)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['check_status']) && !empty($_GET['order_id'])) {
    $orderId = trim((string)$_GET['order_id']);
    $res = siakad_pg_sync_midtrans_status($pdo, $orderId);
    siakad_json($res, 200);
}

// ------------------------------------------------------------------------------
// MODE 1: CHECKOUT UI 100% CUSTOM (GET ?sim_order=...)
// Mendukung: Midtrans Core API (/v2/charge) + Sandbox Simulator Built-in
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

    $isLunas         = ($trx['status_verifikasi'] === 'verified');
    $expiredAt       = (string)($trx['expired_at'] ?? '');
    $expiredTs       = $expiredAt !== '' ? strtotime($expiredAt) : false;
    $isExpired       = !$isLunas && (
        $trx['status_verifikasi'] === 'expired'
        || in_array(strtolower((string)$trx['gateway_status']), ['expire', 'expired', 'cancel', 'deny', 'failure'], true)
        || ($expiredTs !== false && $expiredTs <= time())
    );

    $payloadArr      = !empty($trx['gateway_payload_json']) ? json_decode((string)$trx['gateway_payload_json'], true) : [];
    if (!is_array($payloadArr)) $payloadArr = [];

    $isSimulatorMode = (PG_SERVER_KEY === '' || !empty($payloadArr['simulator']));
    $paymentType     = strtolower((string)($payloadArr['payment_type'] ?? ''));

    // Ekstrak data Core API (QRIS / GoPay / VA / Mandiri E-Channel)
    $coreQrUrl    = '';
    $coreDeeplink = '';
    $coreQrString = (string)($payloadArr['qr_string'] ?? '');
    if (!empty($payloadArr['actions']) && is_array($payloadArr['actions'])) {
        foreach ($payloadArr['actions'] as $act) {
            $actName = strtolower((string)($act['name'] ?? ''));
            $actUrl  = (string)($act['url'] ?? '');
            if ($actName === 'generate-qr-code' && $actUrl !== '') {
                $coreQrUrl = $actUrl;
            } elseif ($actName === 'deeplink-redirect' && $actUrl !== '') {
                $coreDeeplink = $actUrl;
            }
        }
    }

    // Jika ada qr_string dan ingin render lokal crisp (fallback jika URL gambar Midtrans terblokir)
    $localQrUri = '';
    if ($coreQrString !== '' && class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode($coreQrString, ['s' => 'qrm', 'sf' => 5, 'p' => 6, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $localQrUri = 'data:image/png;base64,' . base64_encode($png);
    }

    // Ekstrak Virtual Account
    $vaBank   = '';
    $vaNumber = '';
    $billerCode = '';
    if (!empty($payloadArr['va_numbers'][0]['va_number'])) {
        $vaBank   = strtoupper((string)($payloadArr['va_numbers'][0]['bank'] ?? 'BANK'));
        $vaNumber = (string)$payloadArr['va_numbers'][0]['va_number'];
    } elseif (!empty($payloadArr['permata_va_number'])) {
        $vaBank   = 'PERMATA';
        $vaNumber = (string)$payloadArr['permata_va_number'];
    } elseif (!empty($payloadArr['bill_key'])) {
        $vaBank     = 'MANDIRI';
        $billerCode = (string)($payloadArr['biller_code'] ?? '');
        $vaNumber   = (string)$payloadArr['bill_key'];
    }

    // Simulator QR
    $simSig = hash_hmac('sha256', $orderId . '|settlement', APP_KEY);
    $simQrUri = '';
    if ($isSimulatorMode && class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode('QRIS-SANDBOX|' . $orderId . '|' . (int)$trx['nominal_bayar'], ['s' => 'qrm', 'sf' => 5, 'p' => 6, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $simQrUri = 'data:image/png;base64,' . base64_encode($png);
    }

    $bulanLabel   = siakad_bulan_indo((int)$trx['bulan_angka']) . ' ' . (int)$trx['tahun_tagihan'];
    $nominalFmt   = siakad_format_rupiah($trx['nominal_bayar']);
    $providerName = strtoupper($trx['gateway_provider'] ?: 'MIDTRANS');
    $channelLabel = $vaBank !== '' ? ($vaBank . ' Virtual Account') : ($paymentType !== '' ? strtoupper($paymentType) : ($trx['metode_bayar'] ?? 'QRIS'));
    $expIso       = ($expiredTs !== false) ? date('c', $expiredTs) : '';
    $expDisplay   = ($expiredTs !== false) ? date('d M Y, H:i', $expiredTs) . ' WIB' : '-';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Pembayaran GSM — <?= siakad_e($orderId) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;700;800;900&family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">
<?= renderIconifyScript() ?>
<style>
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

/* TOPBAR */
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
.ck-topbar .brand-name{font-family:'Outfit',sans-serif;font-weight:800;font-size:18px;color:#FFF;line-height:1}
.ck-topbar .brand-sub{font-size:11px;color:rgba(255,255,255,0.65);font-weight:500;margin-top:2px}
.ck-topbar .spacer{flex:1}
.ck-topbar .secure-badge{display:flex;align-items:center;gap:5px;font-size:11px;color:rgba(255,255,255,0.85);font-weight:700}

/* MAIN SPLIT */
.ck-main{flex:1;display:flex;min-height:0}
.ck-left{
  width:380px;flex-shrink:0;
  background:linear-gradient(160deg,var(--navy) 0%,#1a4a6e 40%,var(--teal) 100%);
  color:#FFF;display:flex;flex-direction:column;padding:32px 28px;position:relative;overflow:hidden;
}
.ck-left::before{
  content:'';position:absolute;inset:0;
  background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
}
.ck-left-content{position:relative;z-index:1;display:flex;flex-direction:column;gap:22px;flex:1}
.school-badge{
  display:flex;align-items:center;gap:14px;background:rgba(255,255,255,0.08);
  border:1px solid rgba(255,255,255,0.15);border-radius:16px;padding:15px;backdrop-filter:blur(8px);
}
.school-badge .icon{
  width:46px;height:46px;border-radius:12px;background:linear-gradient(135deg,#52B2DC,#0D7A87);
  display:flex;align-items:center;justify-content:center;font-size:22px;color:#FFF;flex-shrink:0;
}
.school-badge .info .name{font-family:'Outfit',sans-serif;font-weight:800;font-size:15px;line-height:1.2}
.school-badge .info .sub{font-size:11.5px;color:rgba(255,255,255,0.7);margin-top:3px}

.order-summary{flex:1}
.order-summary .label{font-size:10.5px;font-weight:700;letter-spacing:1.2px;color:rgba(255,255,255,0.55);text-transform:uppercase;margin-bottom:12px}
.order-item{display:flex;justify-content:space-between;align-items:flex-start;padding:10px 0;border-bottom:1px solid rgba(255,255,255,0.1);gap:12px}
.order-item:last-child{border-bottom:none}
.order-item .oi-label{font-size:12.5px;color:rgba(255,255,255,0.7)}
.order-item .oi-val{font-size:13px;font-weight:700;text-align:right}

.total-box{
  background:rgba(255,255,255,0.1);border:1px solid rgba(255,255,255,0.2);
  border-radius:16px;padding:18px;text-align:center;backdrop-filter:blur(8px);
}
.total-box .tl{font-size:11px;font-weight:700;letter-spacing:1px;color:rgba(255,255,255,0.65);text-transform:uppercase;margin-bottom:6px}
.total-box .amount{font-family:'Outfit',sans-serif;font-weight:900;font-size:30px;color:#FFF;line-height:1}
.total-box .order-id{font-size:11px;color:rgba(255,255,255,0.6);margin-top:6px;font-family:monospace;word-break:break-all}

/* RIGHT PANEL */
.ck-right{flex:1;display:flex;flex-direction:column;overflow-y:auto;background:var(--bg)}
.ck-right-inner{max-width:600px;width:100%;margin:0 auto;padding:28px 28px 44px;display:flex;flex-direction:column;gap:18px}

/* STATUS BANNER & TIMER */
.status-banner{display:flex;align-items:center;justify-content:space-between;gap:14px;border-radius:16px;padding:15px 18px;font-weight:700;flex-wrap:wrap}
.status-banner.success{background:#D1FAE5;color:#065F46;border:1.5px solid #6EE7B7}
.status-banner.pending{background:#FEF3C7;color:#92400E;border:1.5px solid #FCD34D}
.status-banner.danger {background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5}
.sb-left{display:flex;align-items:center;gap:12px}
.sb-icon{font-size:28px;flex-shrink:0}
.sb-title{font-size:14.5px;font-weight:800}
.sb-sub{font-size:12px;font-weight:500;margin-top:2px;opacity:.85}
.timer-pill{
  background:rgba(255,255,255,0.8);color:#92400E;border:1px solid #F59E0B;
  border-radius:10px;padding:6px 12px;font-family:'Outfit',sans-serif;font-size:15px;font-weight:800;letter-spacing:.5px;
}

/* CARD */
.ck-card{background:var(--white);border:1.5px solid var(--border);border-radius:20px;overflow:hidden}
.ck-card-header{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:15px 20px;border-bottom:1px solid var(--border);background:#FAFCFF}
.ck-card-header-left{display:flex;align-items:center;gap:10px}
.ch-icon{width:34px;height:34px;border-radius:10px;background:linear-gradient(135deg,var(--navy),var(--teal));display:flex;align-items:center;justify-content:center;color:#FFF;font-size:17px;flex-shrink:0}
.ch-title{font-family:'Outfit',sans-serif;font-weight:800;font-size:15px;color:var(--navy)}
.ck-card-body{padding:20px}

/* QR & VA BOXES */
.qr-wrap{display:flex;flex-direction:column;align-items:center;gap:12px;padding:8px 0 14px}
.qr-wrap img{width:220px;height:220px;border:2px solid var(--border);border-radius:16px;padding:8px;background:#FFF;object-fit:contain}
.qr-label{font-size:12px;color:var(--muted);font-weight:600;text-align:center;line-height:1.5}

.va-box{
  background:linear-gradient(135deg,#F8FAFC,#EFF6FF);
  border:1.5px solid #BFDBFE;border-radius:16px;padding:18px;text-align:center;margin-bottom:14px;
}
.va-bank{font-size:12px;font-weight:800;color:var(--teal);letter-spacing:.8px;text-transform:uppercase;margin-bottom:6px}
.va-num-row{display:flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap}
.va-num{font-family:'Outfit',sans-serif;font-size:26px;font-weight:900;color:var(--navy);letter-spacing:1.5px}
.btn-copy{
  background:var(--navy);color:#FFF;border:none;border-radius:9px;padding:7px 12px;
  font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;
}
.btn-copy:hover{background:var(--teal)}

.guide-list{background:#F8FAFC;border:1px solid var(--border);border-radius:14px;padding:14px 16px;font-size:12.5px;color:var(--text);line-height:1.65;margin-bottom:14px}
.guide-list strong{color:var(--navy);display:block;margin-bottom:6px;font-size:13px}
.guide-list ol{padding-left:18px}

.detail-row{display:flex;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid #F1F5F9;font-size:13px}
.detail-row:last-child{border-bottom:none}
.dr-label{color:var(--muted);font-weight:500}
.dr-val{font-weight:700;text-align:right}
.dr-val.mono{font-family:monospace;font-size:12px;background:#F8FAFC;border:1px solid var(--border);border-radius:7px;padding:3px 8px}

/* BUTTONS & FORM */
.btn-primary{
  width:100%;padding:14px;border-radius:14px;border:none;
  font-family:'Outfit',sans-serif;font-size:15px;font-weight:800;cursor:pointer;
  display:flex;align-items:center;justify-content:center;gap:8px;transition:.15s;text-decoration:none;
}
.btn-primary.navy{background:linear-gradient(135deg,var(--navy),var(--teal));color:#FFF;box-shadow:0 8px 22px rgba(29,59,94,0.28)}
.btn-primary.green{background:linear-gradient(135deg,#10B981,#059669);color:#FFF;box-shadow:0 8px 22px rgba(16,185,129,0.3)}
.btn-primary:disabled{opacity:.6;cursor:not-allowed}
.btn-secondary{
  display:flex;align-items:center;justify-content:center;gap:7px;width:100%;padding:11px;border-radius:12px;
  border:1.5px solid var(--border);background:transparent;font-family:'Plus Jakarta Sans',sans-serif;
  font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;text-decoration:none;
}
.btn-secondary:hover{background:var(--bg);color:var(--text)}

.switch-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px;margin-top:10px}
.sw-btn{
  padding:9px 10px;border-radius:11px;border:1.5px solid var(--border);background:#FFF;
  font-family:'Plus Jakarta Sans',sans-serif;font-size:12px;font-weight:700;color:var(--navy);
  cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;transition:.12s;
}
.sw-btn:hover{border-color:var(--teal);background:#F0FDFA}

.spinner{width:18px;height:18px;border:2.5px solid rgba(255,255,255,0.4);border-top-color:#FFF;border-radius:50%;animation:spin .7s linear infinite;display:none}
@keyframes spin{to{transform:rotate(360deg)}}

.ck-footer{padding:14px 24px;text-align:center;font-size:11.5px;color:var(--muted);border-top:1px solid var(--border);background:var(--white);display:flex;align-items:center;justify-content:center;gap:6px}

@media(max-width:820px){
  .ck-main{flex-direction:column}
  .ck-left{width:100%;padding:24px 18px}
  .total-box .amount{font-size:26px}
  .ck-right-inner{padding:20px 14px 36px}
}
</style>
</head>
<body>

<header class="ck-topbar">
  <div class="logo-mark"><iconify-icon icon="solar:building-5-bold"></iconify-icon></div>
  <div>
    <div class="brand-name"><?= siakad_e(APP_NAME) ?></div>
    <div class="brand-sub">Portal Pembayaran GSM</div>
  </div>
  <div class="spacer"></div>
  <div class="secure-badge">
    <iconify-icon icon="solar:shield-check-bold" style="font-size:16px;color:#34D399"></iconify-icon>
    SSL Aman
  </div>
</header>

<div class="ck-main">

  <div class="ck-left">
    <div class="ck-left-content">
      <div class="school-badge">
        <div class="icon"><iconify-icon icon="solar:star-bold"></iconify-icon></div>
        <div class="info">
          <div class="name"><?= siakad_e(APP_NAME) ?></div>
          <div class="sub">Pembayaran GSM <?= siakad_e($bulanLabel) ?></div>
        </div>
      </div>

      <div class="order-summary">
        <div class="label">Rincian Tagihan</div>
        <div class="order-item">
          <div class="oi-label">Siswa</div>
          <div class="oi-val"><?= siakad_e($trx['nama_lengkap']) ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label">Kelas</div>
          <div class="oi-val"><?= siakad_e($trx['nama_kelas'] ?: '-') ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label">Periode</div>
          <div class="oi-val"><?= siakad_e($bulanLabel) ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label">Metode</div>
          <div class="oi-val"><?= siakad_e($channelLabel) ?></div>
        </div>
        <div class="order-item">
          <div class="oi-label">Batas Waktu</div>
          <div class="oi-val"><?= siakad_e($expDisplay) ?></div>
        </div>
      </div>

      <div class="total-box">
        <div class="tl">Total Pembayaran</div>
        <div class="amount"><?= $nominalFmt ?></div>
        <div class="order-id"><?= siakad_e($orderId) ?></div>
      </div>
    </div>
  </div>

  <div class="ck-right">
    <div class="ck-right-inner">

      <?php if ($isLunas): ?>
      <!-- ====== STATE 1: SUDAH LUNAS ====== -->
      <div class="status-banner success">
        <div class="sb-left">
          <div class="sb-icon"><iconify-icon icon="solar:check-circle-bold-duotone"></iconify-icon></div>
          <div>
            <div class="sb-title">Pembayaran Berhasil &amp; Lunas!</div>
            <div class="sb-sub">Tagihan GSM <?= siakad_e($bulanLabel) ?> telah terverifikasi otomatis.</div>
          </div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ck-card-header-left">
            <div class="ch-icon"><iconify-icon icon="solar:document-text-bold"></iconify-icon></div>
            <div class="ch-title">Bukti Transaksi</div>
          </div>
        </div>
        <div class="ck-card-body">
          <div class="detail-row"><span class="dr-label">Order ID</span><span class="dr-val mono"><?= siakad_e($orderId) ?></span></div>
          <div class="detail-row"><span class="dr-label">Siswa</span><span class="dr-val"><?= siakad_e($trx['nama_lengkap']) ?></span></div>
          <div class="detail-row"><span class="dr-label">Periode</span><span class="dr-val"><?= siakad_e($bulanLabel) ?></span></div>
          <div class="detail-row"><span class="dr-label">Nominal</span><span class="dr-val" style="color:var(--success)"><?= $nominalFmt ?></span></div>
          <div class="detail-row"><span class="dr-label">Status</span><span class="dr-val" style="color:var(--success)">LUNAS</span></div>
        </div>
      </div>

      <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-primary navy">
        <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
        Kembali ke Portal Orang Tua
      </a>

      <?php elseif ($isExpired): ?>
      <!-- ====== STATE 2: EXPIRED (100% CUSTOM UI) ====== -->
      <div class="status-banner danger">
        <div class="sb-left">
          <div class="sb-icon"><iconify-icon icon="solar:alarm-remove-bold-duotone"></iconify-icon></div>
          <div>
            <div class="sb-title">Transaksi Telah Kadaluarsa</div>
            <div class="sb-sub">Batas waktu pembayaran untuk Order ini telah habis. Silakan buat transaksi baru.</div>
          </div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ck-card-header-left">
            <div class="ch-icon"><iconify-icon icon="solar:restart-bold"></iconify-icon></div>
            <div class="ch-title">Buat Ulang Pembayaran</div>
          </div>
        </div>
        <div class="ck-card-body">
          <p style="font-size:13px;color:var(--muted);margin-bottom:12px;">
            Pilih metode pembayaran di bawah untuk menerbitkan kode QRIS / Virtual Account baru sebesar <strong><?= $nominalFmt ?></strong>:
          </p>
          <div class="switch-grid">
            <button type="button" class="sw-btn" onclick="createNewCharge('QRIS')"><iconify-icon icon="solar:qr-code-bold"></iconify-icon> QRIS</button>
            <button type="button" class="sw-btn" onclick="createNewCharge('VA_BRI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BRI VA</button>
            <button type="button" class="sw-btn" onclick="createNewCharge('VA_BCA')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BCA VA</button>
            <button type="button" class="sw-btn" onclick="createNewCharge('VA_BNI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BNI VA</button>
            <button type="button" class="sw-btn" onclick="createNewCharge('VA_MANDIRI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> Mandiri</button>
            <button type="button" class="sw-btn" onclick="createNewCharge('GOPAY')"><iconify-icon icon="solar:smartphone-bold"></iconify-icon> GoPay</button>
          </div>
          <div id="recreateMsg" style="margin-top:12px;font-size:12.5px;font-weight:700;text-align:center;"></div>
        </div>
      </div>

      <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
        <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
        Kembali ke Portal Orang Tua
      </a>

      <?php elseif (!$isSimulatorMode): ?>
      <!-- ====== STATE 3: MIDTRANS CORE API CUSTOM CHECKOUT ====== -->
      <div id="livePendingWrap">
        <div class="status-banner pending" style="margin-bottom:18px;">
          <div class="sb-left">
            <div class="sb-icon"><iconify-icon icon="solar:clock-circle-bold-duotone"></iconify-icon></div>
            <div>
              <div class="sb-title">Menunggu Pembayaran</div>
              <div class="sb-sub">Selesaikan sebelum batas waktu berakhir. Status dicek otomatis.</div>
            </div>
          </div>
          <?php if ($expIso !== ''): ?>
          <div class="timer-pill" id="countdownTimer">--:--:--</div>
          <?php endif; ?>
        </div>

        <div class="ck-card" style="margin-bottom:18px;">
          <div class="ck-card-header">
            <div class="ck-card-header-left">
              <div class="ch-icon"><iconify-icon icon="solar:wallet-bold"></iconify-icon></div>
              <div class="ch-title"><?= siakad_e($channelLabel) ?></div>
            </div>
            <span style="font-size:11px;font-weight:800;color:var(--teal);background:#E0F2FE;padding:4px 10px;border-radius:8px;"><?= $providerName ?></span>
          </div>
          <div class="ck-card-body">

            <?php if ($vaNumber !== ''): ?>
            <!-- VIRTUAL ACCOUNT / MANDIRI E-CHANNEL -->
            <div class="va-box">
              <div class="va-bank"><?= siakad_e($vaBank) ?> <?= $billerCode !== '' ? 'BILL PAYMENT' : 'VIRTUAL ACCOUNT' ?></div>
              <?php if ($billerCode !== ''): ?>
                <div style="font-size:12px;color:var(--muted);margin-bottom:4px;">Kode Perusahaan: <strong style="color:var(--navy)"><?= siakad_e($billerCode) ?></strong></div>
              <?php endif; ?>
              <div class="va-num-row">
                <span class="va-num" id="vaNumberText"><?= siakad_e($vaNumber) ?></span>
                <button type="button" class="btn-copy" onclick="copyText('<?= siakad_e($vaNumber) ?>', this)">
                  <iconify-icon icon="solar:copy-bold"></iconify-icon> Salin
                </button>
              </div>
              <div style="font-size:12px;color:var(--muted);margin-top:8px;">Nominal Transfer: <strong style="color:var(--navy)"><?= $nominalFmt ?></strong></div>
            </div>

            <div class="guide-list">
              <strong>Cara Pembayaran <?= siakad_e($vaBank) ?>:</strong>
              <ol>
                <li>Buka Mobile Banking / Internet Banking / ATM <?= siakad_e($vaBank) ?>.</li>
                <li>Pilih menu <strong>Transfer &rarr; Virtual Account<?= $billerCode !== '' ? ' / Multipayment' : '' ?></strong>.</li>
                <?php if ($billerCode !== ''): ?>
                <li>Masukkan Kode Perusahaan <strong><?= siakad_e($billerCode) ?></strong> dan Kode Bayar <strong><?= siakad_e($vaNumber) ?></strong>.</li>
                <?php else: ?>
                <li>Masukkan Nomor Virtual Account <strong><?= siakad_e($vaNumber) ?></strong>.</li>
                <?php endif; ?>
                <li>Pastikan nama dan nominal <strong><?= $nominalFmt ?></strong> sudah sesuai, lalu selesaikan pembayaran.</li>
              </ol>
            </div>

            <?php else: ?>
            <!-- QRIS / GOPAY / SHOPEEPAY -->
            <?php $qrImgSrc = $localQrUri !== '' ? $localQrUri : $coreQrUrl; ?>
            <?php if ($qrImgSrc !== ''): ?>
            <div class="qr-wrap">
              <img src="<?= siakad_e($qrImgSrc) ?>" alt="QR Pembayaran">
              <div class="qr-label">
                Scan QR Code di atas menggunakan <strong>GoPay, OVO, DANA, ShopeePay, BCA Mobile, Livin', BRImo</strong> atau aplikasi QRIS lainnya.
              </div>
            </div>
            <?php endif; ?>

            <?php if ($coreDeeplink !== ''): ?>
            <a href="<?= siakad_e($coreDeeplink) ?>" class="btn-primary green" style="margin-bottom:12px;">
              <iconify-icon icon="solar:smartphone-bold"></iconify-icon>
              Buka Aplikasi Pembayaran
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <div style="display:flex;flex-direction:column;gap:10px;margin-top:6px;">
              <button type="button" id="btnCheckStatus" class="btn-primary navy" onclick="checkPaymentStatus(true)">
                <div class="spinner" id="chkSpinner"></div>
                <iconify-icon icon="solar:refresh-bold" id="chkIcon"></iconify-icon>
                <span id="chkLabel">Cek Status Pembayaran</span>
              </button>
              <div id="chkMsg" style="text-align:center;font-size:12.5px;font-weight:700;min-height:18px;"></div>
            </div>
          </div>
        </div>

        <div class="ck-card" style="margin-bottom:18px;">
          <div class="ck-card-header">
            <div class="ck-card-header-left">
              <div class="ch-icon"><iconify-icon icon="solar:transfer-horizontal-bold"></iconify-icon></div>
              <div class="ch-title">Ganti Metode Pembayaran</div>
            </div>
          </div>
          <div class="ck-card-body">
            <div class="switch-grid" style="margin-top:0;">
              <button type="button" class="sw-btn" onclick="createNewCharge('QRIS')"><iconify-icon icon="solar:qr-code-bold"></iconify-icon> QRIS</button>
              <button type="button" class="sw-btn" onclick="createNewCharge('VA_BRI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BRI VA</button>
              <button type="button" class="sw-btn" onclick="createNewCharge('VA_BCA')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BCA VA</button>
              <button type="button" class="sw-btn" onclick="createNewCharge('VA_BNI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> BNI VA</button>
              <button type="button" class="sw-btn" onclick="createNewCharge('VA_MANDIRI')"><iconify-icon icon="solar:bank-bold"></iconify-icon> Mandiri</button>
              <button type="button" class="sw-btn" onclick="createNewCharge('GOPAY')"><iconify-icon icon="solar:smartphone-bold"></iconify-icon> GoPay</button>
            </div>
            <div id="recreateMsg" style="margin-top:10px;font-size:12.5px;font-weight:700;text-align:center;"></div>
          </div>
        </div>

        <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
          <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
          Kembali ke Portal Orang Tua
        </a>
      </div>

      <!-- Hidden Expired Fallback (otomatis muncul jika countdown habis di browser) -->
      <div id="liveExpiredWrap" style="display:none;">
        <div class="status-banner danger" style="margin-bottom:18px;">
          <div class="sb-left">
            <div class="sb-icon"><iconify-icon icon="solar:alarm-remove-bold-duotone"></iconify-icon></div>
            <div>
              <div class="sb-title">Waktu Pembayaran Habis</div>
              <div class="sb-sub">Silakan buat transaksi baru untuk melanjutkan pembayaran.</div>
            </div>
          </div>
        </div>
        <button type="button" class="btn-primary navy" onclick="location.reload()">
          <iconify-icon icon="solar:restart-bold"></iconify-icon> Buat Transaksi Baru
        </button>
      </div>

      <?php else: ?>
      <!-- ====== STATE 4: SANDBOX SIMULATOR ====== -->
      <div class="status-banner pending">
        <div class="sb-left">
          <div class="sb-icon"><iconify-icon icon="solar:test-tube-bold-duotone"></iconify-icon></div>
          <div>
            <div class="sb-title">Mode Simulator Sandbox</div>
            <div class="sb-sub">PG_SERVER_KEY kosong. Gunakan tombol di bawah untuk simulasi pelunasan.</div>
          </div>
        </div>
      </div>

      <div class="ck-card">
        <div class="ck-card-header">
          <div class="ck-card-header-left">
            <div class="ch-icon"><iconify-icon icon="solar:qr-code-bold"></iconify-icon></div>
            <div class="ch-title">QRIS Simulator</div>
          </div>
        </div>
        <div class="ck-card-body">
          <?php if ($simQrUri !== ''): ?>
          <div class="qr-wrap">
            <img src="<?= $simQrUri ?>" alt="QRIS Sandbox">
            <div class="qr-label">Simulasi QRIS — tidak ada transaksi uang sungguhan</div>
          </div>
          <?php endif; ?>
          <div style="margin-top:14px;display:flex;flex-direction:column;gap:10px;">
            <button type="button" id="btnSimPay" class="btn-primary green" onclick="simulateWebhookPaid()">
              <div class="spinner" id="simSpinner"></div>
              <iconify-icon icon="solar:check-circle-bold" id="simIcon"></iconify-icon>
              <span id="simLabel">Simulasikan Pembayaran Sukses</span>
            </button>
            <div id="simMsg" style="text-align:center;font-size:12.5px;font-weight:700;min-height:18px;"></div>
            <a href="<?= BASE_URL ?>/dashboard/orang-tua" class="btn-secondary">
              <iconify-icon icon="solar:arrow-left-bold"></iconify-icon>
              Batal — Kembali ke Portal
            </a>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </div>
  </div>
</div>

<footer class="ck-footer">
  <iconify-icon icon="solar:shield-check-bold" style="color:var(--teal)"></iconify-icon>
  Transaksi Aman &amp; Terenkripsi &mdash; <?= siakad_e(APP_NAME) ?> &copy; <?= date('Y') ?>
  <?php if (PG_MODE !== 'production'): ?>
  &nbsp;<span style="background:#FEF3C7;color:#92400E;border-radius:6px;padding:2px 8px;font-size:10.5px;font-weight:700">SANDBOX</span>
  <?php endif; ?>
</footer>

<script>
function copyText(txt, btn) {
  if (navigator.clipboard) {
    navigator.clipboard.writeText(txt).then(function() {
      var old = btn.innerHTML;
      btn.textContent = 'Tersalin!';
      setTimeout(function(){ btn.innerHTML = old; }, 1500);
    });
  }
}

async function createNewCharge(channel) {
  var msg = document.getElementById('recreateMsg');
  if (msg) { msg.style.color = 'var(--teal)'; msg.textContent = 'Membuat transaksi ' + channel + '...'; }
  try {
    var fd = new FormData();
    fd.append('id_tagihan', '<?= (int)$trx['id_tagihan'] ?>');
    fd.append('channel', channel);
    var res = await fetch('<?= BASE_URL ?>/api/payment-checkout.php', { method: 'POST', body: fd });
    var data = await res.json();
    if (data.success && data.payment_url) {
      window.location.href = data.payment_url;
    } else {
      if (msg) { msg.style.color = 'var(--danger)'; msg.textContent = data.message || 'Gagal membuat transaksi baru.'; }
    }
  } catch (e) {
    if (msg) { msg.style.color = 'var(--danger)'; msg.textContent = e.message; }
  }
}

<?php if (!$isLunas && !$isExpired && !$isSimulatorMode): ?>
(function() {
  var expIso = <?= json_encode($expIso) ?>;
  var timerEl = document.getElementById('countdownTimer');
  if (expIso && timerEl) {
    var expTime = new Date(expIso).getTime();
    function tick() {
      var diff = Math.floor((expTime - Date.now()) / 1000);
      if (diff <= 0) {
        timerEl.textContent = '00:00:00';
        var pw = document.getElementById('livePendingWrap');
        var ew = document.getElementById('liveExpiredWrap');
        if (pw) pw.style.display = 'none';
        if (ew) ew.style.display = 'block';
        return;
      }
      var h = String(Math.floor(diff / 3600)).padStart(2, '0');
      var m = String(Math.floor((diff % 3600) / 60)).padStart(2, '0');
      var s = String(diff % 60).padStart(2, '0');
      timerEl.textContent = h + ':' + m + ':' + s;
      setTimeout(tick, 1000);
    }
    tick();
  }
  setInterval(function() { checkPaymentStatus(false); }, 5000);
})();

async function checkPaymentStatus(manual) {
  var btn = document.getElementById('btnCheckStatus');
  var sp  = document.getElementById('chkSpinner');
  var ic  = document.getElementById('chkIcon');
  var lbl = document.getElementById('chkLabel');
  var msg = document.getElementById('chkMsg');
  if (manual && btn) {
    btn.disabled = true; sp.style.display = 'block'; ic.style.display = 'none'; lbl.textContent = 'Memeriksa Status...';
  }
  try {
    var res = await fetch('<?= BASE_URL ?>/api/payment-checkout.php?check_status=1&order_id=<?= urlencode($orderId) ?>');
    var data = await res.json();
    if (data.settled) {
      if (msg) { msg.style.color = 'var(--success)'; msg.textContent = 'Pembayaran LUNAS! Memuat ulang...'; }
      setTimeout(function() { location.reload(); }, 600);
      return;
    }
    if (data.status && ['expire','expired','cancel','deny','failure'].indexOf(data.status) !== -1) {
      location.reload();
      return;
    }
    if (manual && msg) {
      msg.style.color = 'var(--warn)';
      msg.textContent = data.message || 'Menunggu pembayaran diselesaikan.';
    }
  } catch (e) {
    if (manual && msg) { msg.style.color = 'var(--danger)'; msg.textContent = e.message; }
  } finally {
    if (manual && btn) {
      btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Cek Status Pembayaran';
    }
  }
}
<?php endif; ?>

<?php if ($isSimulatorMode && !$isLunas): ?>
async function simulateWebhookPaid() {
  var btn = document.getElementById('btnSimPay');
  var sp  = document.getElementById('simSpinner');
  var ic  = document.getElementById('simIcon');
  var lbl = document.getElementById('simLabel');
  var msg = document.getElementById('simMsg');
  btn.disabled = true; sp.style.display = 'block'; ic.style.display = 'none'; lbl.textContent = 'Mengirim Webhook...';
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
      msg.textContent = 'LUNAS! Mengalihkan...';
      setTimeout(function(){ window.location.href = '<?= BASE_URL ?>/dashboard/orang-tua?pg_paid=1'; }, 1000);
    } else {
      msg.style.color = 'var(--danger)'; msg.textContent = data.message || 'Gagal';
      btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Simulasikan Pembayaran Sukses';
    }
  } catch(e) {
    msg.style.color = 'var(--danger)'; msg.textContent = e.message;
    btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Simulasikan Pembayaran Sukses';
  }
}
<?php endif; ?>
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
