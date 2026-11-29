<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PAYMENT GATEWAY CHECKOUT ENDPOINT (MIDTRANS CORE API + SIMULATOR)
 * ==============================================================================
 * POST : Buat invoice Payment Gateway (QRIS / Virtual Account / E-Wallet)
 * GET ?check_status=1&order_id=... : Cek & sinkronisasi status Midtrans (JSON)
 * GET ?id_tagihan=... : Langsung buka Langkah 1 (Pilih Metode) sebelum charge dibuat
 * GET ?sim_order=...  : Halaman Checkout 2 Langkah (1. Pilih Metode -> 2. Bayar)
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
// MODE 1: CHECKOUT UI 2 LANGKAH (GET ?sim_order=... ATAU GET ?id_tagihan=...)
// Langkah 1: Pilih Metode Pembayaran -> Langkah 2: Bayar (QRIS / VA / E-Wallet)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && (!empty($_GET['sim_order']) || !empty($_GET['id_tagihan']))) {
    $trx       = null;
    $hasOrder  = false;
    $orderId   = trim((string)($_GET['sim_order'] ?? ''));
    $tagihanId = (int)($_GET['id_tagihan'] ?? 0);
    $goToPay   = (isset($_GET['pay']) && $_GET['pay'] === '1');

    if ($orderId !== '') {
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
        $hasOrder  = true;
        $tagihanId = (int)$trx['id_tagihan'];
    } else {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_name('ILMUNA_SIAKAD_SID');
            session_start();
        }
        requireAuth();

        // Cek apakah sudah ada transaksi verified/terbaru untuk tagihan ini
        $stLatest = $pdo->prepare("
            SELECT p.*, t.bulan_angka, t.tahun_tagihan, t.tahun_pelajaran, s.nama_lengkap, k.nama_kelas
            FROM gsm_pembayaran p
            JOIN gsm_tagihan t ON t.id = p.id_tagihan
            JOIN siakad_siswa s ON s.id = p.id_siswa
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE p.id_tagihan = :tid AND p.status_verifikasi = 'verified'
            ORDER BY p.id DESC
            LIMIT 1
        ");
        $stLatest->execute(['tid' => $tagihanId]);
        $verifiedTrx = $stLatest->fetch(PDO::FETCH_ASSOC);

        if ($verifiedTrx) {
            $trx      = $verifiedTrx;
            $hasOrder = true;
            $orderId  = (string)$trx['gateway_order_id'];
        } else {
            $stT = $pdo->prepare("
                SELECT t.*, s.nama_lengkap, k.nama_kelas
                FROM gsm_tagihan t
                JOIN siakad_siswa s ON s.id = t.id_siswa
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                WHERE t.id = :tid
                LIMIT 1
            ");
            $stT->execute(['tid' => $tagihanId]);
            $tagihanRow = $stT->fetch(PDO::FETCH_ASSOC);
            if (!$tagihanRow) {
                http_response_code(404);
                exit('Tagihan GSM tidak ditemukan.');
            }
            $nomTagihan = (int)(
                $tagihanRow['nominal_tagihan']
                ?? $tagihanRow['nominal']
                ?? $tagihanRow['jumlah_tagihan']
                ?? $tagihanRow['jumlah']
                ?? $tagihanRow['total_tagihan']
                ?? 0
            );
            $trx = [
                'id_tagihan'           => (int)$tagihanRow['id'],
                'bulan_angka'          => (int)$tagihanRow['bulan_angka'],
                'tahun_tagihan'        => (int)$tagihanRow['tahun_tagihan'],
                'tahun_pelajaran'      => $tagihanRow['tahun_pelajaran'] ?? '',
                'nama_lengkap'         => $tagihanRow['nama_lengkap'] ?? '',
                'nama_kelas'           => $tagihanRow['nama_kelas'] ?? '',
                'nominal_bayar'        => $nomTagihan,
                'status_verifikasi'    => 'pending',
                'gateway_status'       => '',
                'gateway_provider'     => 'midtrans',
                'gateway_payload_json' => '',
                'metode_bayar'         => 'QRIS',
                'expired_at'           => '',
            ];
            $hasOrder = false;
            $goToPay  = false;
        }
    }

    $isLunas   = ($hasOrder && ($trx['status_verifikasi'] ?? '') === 'verified');
    $expiredAt = (string)($trx['expired_at'] ?? '');
    $expiredTs = $expiredAt !== '' ? strtotime($expiredAt) : false;
    $isExpired = ($hasOrder && !$isLunas) && (
        ($trx['status_verifikasi'] ?? '') === 'expired'
        || in_array(strtolower((string)($trx['gateway_status'] ?? '')), ['expire', 'expired', 'cancel', 'deny', 'failure'], true)
        || ($expiredTs !== false && $expiredTs <= time())
    );

    $payloadArr = !empty($trx['gateway_payload_json']) ? json_decode((string)$trx['gateway_payload_json'], true) : [];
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

    // Render QR lokal crisp (fallback URL Midtrans + bisa diunduh langsung di HP)
    $localQrUri = '';
    if ($coreQrString !== '' && class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode($coreQrString, ['s' => 'qrm', 'sf' => 6, 'p' => 5, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $localQrUri = 'data:image/png;base64,' . base64_encode($png);
    }

    // Ekstrak Virtual Account
    $vaBank     = '';
    $vaNumber   = '';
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

    // Deteksi kanal order saat ini
    $existingChannel = 'QRIS';
    if ($vaBank !== '') {
        $existingChannel = 'VA_' . $vaBank;
    } elseif ($paymentType === 'gopay') {
        $existingChannel = 'GOPAY';
    } elseif (!empty($trx['metode_bayar'])) {
        $existingChannel = strtoupper((string)$trx['metode_bayar']);
    }

    // Simulator QR
    $simSig   = $hasOrder ? hash_hmac('sha256', $orderId . '|settlement', APP_KEY) : '';
    $simQrUri = '';
    if ($hasOrder && $isSimulatorMode && class_exists('QRCode') && function_exists('imagepng')) {
        $qr = new QRCode('QRIS-SANDBOX|' . $orderId . '|' . (int)$trx['nominal_bayar'], ['s' => 'qrm', 'sf' => 6, 'p' => 5, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        $simQrUri = 'data:image/png;base64,' . base64_encode($png);
    }

    $channels = [
        ['code' => 'QRIS',       'label' => 'QRIS',    'full' => 'QRIS (Semua Bank & E-Wallet)', 'sub' => 'Semua Bank & E-Wallet', 'tag' => 'Instan',  'icon' => 'solar:qr-code-bold'],
        ['code' => 'VA_BRI',     'label' => 'BRI VA',  'full' => 'BRI Virtual Account',          'sub' => 'BRImo / ATM BRI',       'tag' => 'Bank VA', 'icon' => 'solar:buildings-2-bold'],
        ['code' => 'VA_BCA',     'label' => 'BCA VA',  'full' => 'BCA Virtual Account',          'sub' => 'myBCA / BCA Mobile',    'tag' => 'Bank VA', 'icon' => 'solar:buildings-2-bold'],
        ['code' => 'VA_BNI',     'label' => 'BNI VA',  'full' => 'BNI Virtual Account',          'sub' => 'wondr / BNI Mobile',    'tag' => 'Bank VA', 'icon' => 'solar:buildings-2-bold'],
        ['code' => 'VA_MANDIRI', 'label' => 'Mandiri', 'full' => 'Mandiri Bill Payment',         'sub' => "Livin' / Bill Payment", 'tag' => 'Bank VA', 'icon' => 'solar:buildings-2-bold'],
        ['code' => 'GOPAY',      'label' => 'GoPay',   'full' => 'GoPay E-Wallet',               'sub' => 'Bayar Instan App',      'tag' => 'Instan',  'icon' => 'solar:smartphone-bold'],
    ];

    $channelMap = [];
    foreach ($channels as $c) {
        $channelMap[$c['code']] = $c;
    }
    $selectedChannel = isset($channelMap[$existingChannel]) ? $existingChannel : 'QRIS';

    $logoUrl      = BASE_URL . '/assets/images/logo-learn.png';
    $gununganUrl  = BASE_URL . '/assets/img/gunungan.png';
    $bulanLabel   = siakad_bulan_indo((int)$trx['bulan_angka']) . ' ' . (int)$trx['tahun_tagihan'];
    $nominalRaw   = (int)$trx['nominal_bayar'];
    $nominalFmt   = siakad_format_rupiah($nominalRaw);
    $providerName = strtoupper($trx['gateway_provider'] ?: 'MIDTRANS');
    $channelLabel = $channelMap[$selectedChannel]['full'] ?? $selectedChannel;
    $expIso       = ($expiredTs !== false) ? date('c', $expiredTs) : '';
    $expDisplay   = ($expiredTs !== false) ? date('d M Y, H:i', $expiredTs) . ' WIB' : '24 Jam setelah lanjut';
    $qrImgSrc     = $localQrUri !== '' ? $localQrUri : $coreQrUrl;
    $backUrl      = BASE_URL . '/dashboard/orang-tua';

    // Tentukan step awal:
    // - Jika sudah LUNAS -> langsung tampilan Bukti Lunas
    // - Jika punya order aktif & parameter ?pay=1 -> Langkah 2 (Bayar)
    // - Selain itu (termasuk pertama masuk atau expired) -> Langkah 1 (Pilih Metode Pembayaran)
    $startOnPayStep = ($hasOrder && !$isLunas && !$isExpired && $goToPay);
    $initialView    = $isLunas ? 'lunas' : ($startOnPayStep ? 'pay' : 'select');

    $badgeText  = $isLunas
        ? 'Lunas Terverifikasi'
        : ($isExpired
            ? 'Transaksi Kadaluarsa'
            : ($startOnPayStep
                ? ($isSimulatorMode ? 'Mode Sandbox' : 'Menunggu Pembayaran')
                : 'Pilih Metode Pembayaran'));
    $badgeClass = $isLunas ? 'is-success' : ($isExpired ? 'is-danger' : 'is-pending');
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>Pembayaran GSM — <?= siakad_e($orderId ?: ('Tagihan #' . $tagihanId)) ?></title>
<?php if (function_exists('renderFavicon')) echo renderFavicon(); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@600;700;800&family=Outfit:wght@500;600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?= renderIconifyScript() ?>
<script>window.ILMUNA_BASE_URL = <?= json_encode(BASE_URL) ?>;</script>
<script src="<?= BASE_URL ?>/assets/js/alert.js" defer></script>
<style>
iconify-icon{display:inline-block;width:1em;height:1em;vertical-align:-0.125em}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --navy:#1D3B5E;--navy-dark:#152C47;--teal:#0D7A87;--teal-dark:#096470;
  --sky:#52B2DC;--gold:#F59E0B;--emerald:#10B981;--amber:#D97706;--rose:#EF4444;
  --text:#1E293B;--muted:#64748B;--border:#E2E8F0;
  --font-h:'Outfit',sans-serif;--font-b:'Plus Jakarta Sans',sans-serif;--font-m:'JetBrains Mono',monospace;
}

html{min-height:100%;overflow-x:hidden}
body{
  font-family:var(--font-b);background:#F8FAFC;color:var(--text);
  min-height:100vh;min-height:100dvh;overflow-x:hidden;
  -webkit-font-smoothing:antialiased;
  display:flex;align-items:center;justify-content:center;
  padding:14px 12px calc(22px + env(safe-area-inset-bottom));
  position:relative;
}
@media(min-width:900px){
  html,body{height:100%;overflow:hidden}
  body{padding:24px 20px}
}

/* ===== PAGE TRANSITION, PARTICLES & GLOW ORBS (SERASI LOGIN.PHP) ===== */
.page-transition{
  position:fixed;top:50%;left:50%;width:300vmax;height:300vmax;
  margin-top:-150vmax;margin-left:-150vmax;background:#E8EFF7;z-index:9999;
  transform-origin:center;transform:rotate(-225deg) translateY(85%);
  transition:transform .6s cubic-bezier(.4,0,.2,1);pointer-events:none;
  box-shadow:0 -20px 60px rgba(0,0,0,.1);will-change:transform;
}
.page-transition::before,.page-transition::after{content:'';position:absolute;left:0;width:100%;height:100%}
.page-transition::before{top:10vh;background:#52B2DC;box-shadow:0 -15px 35px rgba(0,0,0,.08)}
.page-transition::after{top:20vh;background:#0D7A87;box-shadow:0 -15px 35px rgba(0,0,0,.1)}
.page-transition.active{transform:rotate(135deg) translateY(-10%)}

#particleCanvas{position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:2}
.glow-orb{
  position:fixed;border-radius:50%;background:rgba(13,122,135,.10);
  filter:blur(100px);pointer-events:none;z-index:1;width:280px;height:280px;
}
@media(min-width:768px){.glow-orb{width:560px;height:560px}}
.glow-orb-1{top:-10%;left:8%}.glow-orb-2{bottom:-10%;right:8%}

/* ===== WRAPPER SPLIT OVERLAP ===== */
.checkout-wrapper{
  position:relative;z-index:10;width:100%;max-width:540px;
  margin:auto;display:flex;flex-direction:column;
}
@media(min-width:900px){
  .checkout-wrapper{
    flex-direction:row;align-items:stretch;justify-content:center;
    width:92%;max-width:1120px;max-height:calc(100dvh - 48px);min-height:580px;
  }
}

/* ===== LEFT SLIDE PANEL (Z-INDEX 1) ===== */
.slide-panel{
  width:100%;background:linear-gradient(135deg,#1D3B5E 0%,#0D7A87 52%,#152C47 100%);
  border-radius:26px;border-bottom-right-radius:56px;
  padding:14px 14px 40px;position:relative;z-index:1;overflow:hidden;flex-shrink:0;
  transform:translate(-60px,40px);opacity:0;
  animation:slideInFromBehind .95s cubic-bezier(.22,1,.36,1) forwards;
}
@media(min-width:900px){
  .slide-panel{
    width:43%;padding:28px 46px 28px 28px;border-radius:0;
    border-top-left-radius:32px;border-bottom-left-radius:32px;border-bottom-right-radius:100px;
    display:flex;flex-direction:column;justify-content:space-between;
  }
}
@keyframes slideInFromBehind{to{transform:translate(0,0);opacity:1}}
.slide-out-behind{animation:slideOutBehind .5s cubic-bezier(.4,0,.2,1) forwards}
@keyframes slideOutBehind{to{transform:translate(-100%,40%);opacity:0}}

.pixel-pattern{
  position:absolute;inset:0;z-index:0;pointer-events:none;
  background-image:radial-gradient(circle,rgba(82,178,220,.30) 1.5px,transparent 1.5px);
  background-size:20px 20px;animation:pixelPulse 8s ease-in-out infinite;opacity:.55;
}
@keyframes pixelPulse{0%,100%{opacity:.38;transform:scale(1)}50%{opacity:.68;transform:scale(1.02)}}

.slide-gunungan{
  position:absolute;right:14px;bottom:22px;width:130px;opacity:.08;pointer-events:none;z-index:1;
}
.wave-wrap{
  position:absolute;bottom:0;left:0;width:100%;overflow:hidden;line-height:0;
  z-index:3;pointer-events:none;opacity:.38;
}
.wave-wrap svg{position:relative;display:block;width:calc(100% + 800px);height:32px}
@media(min-width:900px){.wave-wrap svg{height:58px}}
.parallax>use{animation:wave-move 25s cubic-bezier(.55,.5,.45,.5) infinite;will-change:transform}
.parallax>use:nth-child(1){animation-delay:-2s;animation-duration:7s}
.parallax>use:nth-child(2){animation-delay:-3s;animation-duration:10s}
.parallax>use:nth-child(3){animation-delay:-4s;animation-duration:13s}
.parallax>use:nth-child(4){animation-delay:-5s;animation-duration:20s}
@keyframes wave-move{0%{transform:translate3d(-90px,0,0)}100%{transform:translate3d(85px,0,0)}}

.slide-inner{
  position:relative;z-index:5;display:flex;flex-direction:column;gap:14px;width:100%;height:100%;
}
.slide-glass-card{
  background:rgba(255,255,255,.10);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);
  border:1px solid rgba(255,255,255,.20);border-radius:20px;padding:16px;
  box-shadow:0 12px 30px rgba(0,0,0,.16);width:100%;
  display:flex;flex-direction:column;gap:14px;
}
@media(min-width:900px){.slide-glass-card{padding:22px;gap:16px;flex:1;justify-content:space-between}}

.logo-line{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.logo-wrap{
  position:relative;width:fit-content;padding:6px 12px;border-radius:12px;overflow:hidden;
  background:linear-gradient(135deg,rgba(255,255,255,.98),rgba(248,250,252,.95));
  border:1px solid rgba(255,255,255,.88);
  box-shadow:0 8px 20px rgba(0,0,0,.18),0 0 22px rgba(255,255,255,.26);
}
.logo-wrap::after{
  content:'';position:absolute;top:0;left:0;width:50%;height:100%;
  background:linear-gradient(to right,rgba(255,255,255,0),rgba(255,255,255,.75),rgba(255,255,255,0));
  transform:translateX(-150%) skewX(-25deg);animation:logoShine 6s infinite ease-in-out;pointer-events:none;
}
@keyframes logoShine{0%{transform:translateX(-150%) skewX(-25deg)}100%{transform:translateX(250%) skewX(-25deg)}}
.logo-wrap img{width:86px;height:auto;display:block;object-fit:contain}
@media(min-width:900px){.logo-wrap{padding:9px 15px;border-radius:14px}.logo-wrap img{width:118px}}

.secure-pill{
  display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:999px;
  background:rgba(16,185,129,.18);border:1px solid rgba(110,231,183,.45);
  color:#D1FAE5;font-size:10.5px;font-weight:700;white-space:nowrap;
}

.status-chip{
  display:inline-flex;align-items:center;gap:7px;padding:5px 12px;border-radius:999px;width:fit-content;
  background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.28);backdrop-filter:blur(8px);
}
.status-chip .dot{width:7px;height:7px;border-radius:50%;background:var(--sky);box-shadow:0 0 8px var(--sky);animation:pulseDot 2s ease-in-out infinite}
.status-chip.is-pending .dot{background:#FDE68A;box-shadow:0 0 8px #F59E0B}
.status-chip.is-success .dot{background:#34D399;box-shadow:0 0 8px #10B981}
.status-chip.is-danger .dot{background:#FCA5A5;box-shadow:0 0 8px #EF4444}
@keyframes pulseDot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.45;transform:scale(.82)}}
.status-chip span{color:#FFF;font-size:10px;font-weight:800;letter-spacing:.1em;text-transform:uppercase}

.total-hero{
  background:rgba(15,23,42,.24);border:1px solid rgba(255,255,255,.18);
  border-radius:16px;padding:14px 16px;
}
.total-kicker{font-size:10.5px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:#FDE68A;margin-bottom:4px}
.total-row{display:flex;align-items:center;justify-content:space-between;gap:10px}
.total-amount{
  font-family:var(--font-h);font-weight:900;font-size:clamp(24px,5.5vw,31px);line-height:1.1;
  background:linear-gradient(to right,#FFFFFF 0%,#BAE6FD 100%);
  -webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;
}
.btn-copy-ghost{
  min-width:38px;min-height:38px;padding:0 10px;border-radius:10px;
  border:1px solid rgba(255,255,255,.25);background:rgba(255,255,255,.12);
  color:#FFF;font-family:var(--font-b);font-size:11.5px;font-weight:700;
  cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:5px;
  flex-shrink:0;transition:background .15s;
}
.btn-copy-ghost:hover{background:rgba(255,255,255,.24)}
.total-order-row{
  display:flex;align-items:center;justify-content:space-between;gap:8px;
  margin-top:9px;padding-top:9px;border-top:1px dashed rgba(255,255,255,.2);
}
.total-order-id{font-family:var(--font-m);font-size:11px;color:rgba(255,255,255,.82);word-break:break-all}

/* Akordeon rincian di mobile */
.mobile-detail-toggle{
  width:100%;min-height:40px;padding:8px 12px;border-radius:11px;
  border:1px solid rgba(255,255,255,.22);background:rgba(255,255,255,.10);
  color:#FFF;font-family:var(--font-b);font-size:12px;font-weight:700;
  display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;
}
.mobile-detail-toggle iconify-icon.chev{transition:transform .2s}
.mobile-detail-toggle[aria-expanded="true"] iconify-icon.chev{transform:rotate(180deg)}
.order-summary-wrap{display:none;flex-direction:column;gap:2px}
.order-summary-wrap.is-open{display:flex}
@media(min-width:900px){
  .mobile-detail-toggle{display:none}
  .order-summary-wrap{display:flex;flex:1}
}

.summary-label{font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:rgba(255,255,255,.58);margin-bottom:6px}
.order-item{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:8px 0;border-bottom:1px solid rgba(255,255,255,.10)}
.order-item:last-child{border-bottom:none}
.oi-label{font-size:12px;color:rgba(255,255,255,.72)}
.oi-val{font-size:12.5px;font-weight:700;color:#FFF;text-align:right;word-break:break-word}
.oi-val.gold{color:#FDE68A}

.slide-trust{
  display:none;align-items:center;gap:9px;padding:10px 12px;border-radius:12px;
  background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.14);
  font-size:11.5px;color:rgba(255,255,255,.86);line-height:1.4;
}
@media(min-width:900px){.slide-trust{display:flex}}

/* ===== RIGHT FROSTED FORM PANEL (Z-INDEX 20, OVERLAP) ===== */
.form-panel{
  width:100%;border-radius:26px;border-top-left-radius:56px;
  padding:28px 16px 20px;margin-top:-28px;position:relative;z-index:20;
  background:rgba(255,255,255,.82);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);
  border:1px solid rgba(255,255,255,.88);
  box-shadow:0 10px 34px rgba(29,59,94,.14),-18px 12px 38px -12px rgba(29,59,94,.18);
  opacity:0;animation:fadeIn .75s cubic-bezier(.22,1,.36,1) .28s forwards;
}
@media(min-width:900px){
  .form-panel{
    width:59%;border-radius:0;border-top-right-radius:36px;border-bottom-right-radius:36px;
    border-top-left-radius:96px;padding:28px 34px 24px 48px;
    margin-top:0;margin-left:-28px;
    overflow-y:auto;overflow-x:hidden;scrollbar-width:thin;scrollbar-color:rgba(29,59,94,.2) transparent;
  }
}
@keyframes fadeIn{to{opacity:1}}

.panel-inner{width:100%;display:flex;flex-direction:column;gap:15px}

.panel-head{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;flex-wrap:wrap}
.panel-heading{font-family:var(--font-h);font-size:1.32rem;font-weight:800;color:var(--navy);letter-spacing:-.02em;line-height:1.15}
.panel-sub{font-size:.8rem;color:var(--muted);font-weight:500;margin-top:3px}
.head-pills{display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.provider-pill{
  font-family:var(--font-h);font-size:11px;font-weight:800;letter-spacing:.05em;
  color:var(--teal);background:#ECFEFF;border:1px solid #A5F3FC;padding:5px 11px;border-radius:999px;
}
.sandbox-pill{
  font-family:var(--font-h);font-size:10.5px;font-weight:800;letter-spacing:.05em;
  color:#B45309;background:#FEF3C7;border:1px solid #FCD34D;padding:5px 10px;border-radius:999px;
}

/* ===== STEPPER 2 LANGKAH ===== */
.stepper-bar{
  display:flex;align-items:center;gap:8px;padding:8px 12px;
  border-radius:14px;background:#F1F5F9;border:1px solid #E2E8F0;
}
.step-item{
  flex:1;display:flex;align-items:center;gap:8px;padding:6px 10px;border-radius:10px;
  font-family:var(--font-h);font-size:12.5px;font-weight:700;color:var(--muted);
  border:none;background:transparent;cursor:default;text-align:left;transition:.18s;
}
.step-item.is-clickable{cursor:pointer}
.step-item.is-clickable:hover{background:rgba(255,255,255,.7);color:var(--navy)}
.step-item.is-active{
  background:#FFFFFF;color:var(--navy);box-shadow:0 2px 8px rgba(15,23,42,.08);
}
.step-item.is-done{color:var(--teal)}
.step-num{
  width:24px;height:24px;border-radius:50%;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;
  font-size:12px;font-weight:800;background:#E2E8F0;color:#475569;
}
.step-item.is-active .step-num{background:linear-gradient(135deg,var(--navy),var(--teal));color:#FFF}
.step-item.is-done .step-num{background:var(--emerald);color:#FFF}
.step-divider{width:20px;height:2px;border-radius:99px;background:#CBD5E1;flex-shrink:0}

/* ===== STATUS BANNER & TIMER ===== */
.status-banner{
  display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;
  border-radius:16px;padding:13px 15px;
}
.status-banner.pending{background:linear-gradient(135deg,#FFFBEB,#FEF3C7);border:1.5px solid #FCD34D;color:#92400E}
.status-banner.success{background:linear-gradient(135deg,#ECFDF5,#D1FAE5);border:1.5px solid #6EE7B7;color:#065F46}
.status-banner.danger {background:linear-gradient(135deg,#FEF2F2,#FEE2E2);border:1.5px solid #FCA5A5;color:#991B1B}
.sb-left{display:flex;align-items:center;gap:11px;flex:1;min-width:180px}
.sb-icon{
  width:40px;height:40px;border-radius:12px;background:rgba(255,255,255,.78);
  display:flex;align-items:center;justify-content:center;font-size:23px;flex-shrink:0;
}
.sb-title{font-family:var(--font-h);font-size:14.5px;font-weight:800;line-height:1.2}
.sb-sub{font-size:12px;font-weight:500;opacity:.88;margin-top:2px;line-height:1.35}
.timer-pill{
  display:inline-flex;align-items:center;gap:7px;background:#FFF;color:#B45309;
  border:1.5px solid #F59E0B;border-radius:11px;padding:7px 13px;
  font-family:var(--font-m);font-size:15px;font-weight:800;letter-spacing:.5px;
  box-shadow:0 3px 10px rgba(245,158,11,.16);
}

/* ===== INNER SURFACE CARDS ===== */
.pay-card{
  background:rgba(255,255,255,.95);border:1.5px solid var(--border);
  border-radius:20px;padding:18px;box-shadow:0 6px 20px rgba(29,59,94,.06);
}
.pay-card-title{
  display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;
  font-family:var(--font-h);font-size:14px;font-weight:800;color:var(--navy);
  margin-bottom:14px;padding-bottom:10px;border-bottom:1px solid #F1F5F9;
}
.pay-card-title-left{display:flex;align-items:center;gap:8px}
.pay-card-title iconify-icon{font-size:18px;color:var(--teal)}
.btn-back-step{
  display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:9px;
  border:1px solid #CBD5E1;background:#F8FAFC;color:var(--navy);
  font-family:var(--font-b);font-size:11.5px;font-weight:700;cursor:pointer;transition:.15s;
}
.btn-back-step:hover{border-color:var(--teal);color:var(--teal);background:#ECFEFF}

/* ===== LANGKAH 1: KARTU PILIH METODE PEMBAYARAN (RADIO CARDS) ===== */
.method-grid{
  display:grid;grid-template-columns:1fr;gap:10px;margin-bottom:16px;
}
@media(min-width:560px){
  .method-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}
}
.method-card{
  position:relative;display:flex;align-items:center;gap:12px;
  min-height:64px;padding:12px 14px;border-radius:15px;
  border:1.5px solid var(--border);background:#FFFFFF;
  cursor:pointer;transition:all .18s ease;text-align:left;width:100%;
  font-family:var(--font-b);
}
.method-card:hover{
  border-color:var(--sky);background:#F8FAFC;transform:translateY(-1px);
  box-shadow:0 6px 16px rgba(13,122,135,.09);
}
.method-card.is-selected{
  border-color:var(--teal);background:linear-gradient(135deg,#F0FDFA 0%,#ECFEFF 100%);
  box-shadow:0 0 0 3px rgba(13,122,135,.14),0 8px 18px rgba(13,122,135,.10);
}
.method-ico{
  width:42px;height:42px;border-radius:12px;flex-shrink:0;
  background:#F1F5F9;color:var(--navy);
  display:flex;align-items:center;justify-content:center;font-size:21px;
  transition:all .18s ease;
}
.method-card.is-selected .method-ico{
  background:linear-gradient(135deg,var(--navy),var(--teal));color:#FFFFFF;
  box-shadow:0 4px 12px rgba(13,122,135,.25);
}
.method-info{flex:1;min-width:0}
.method-top{display:flex;align-items:center;gap:6px}
.method-name{
  font-family:var(--font-h);font-size:14.5px;font-weight:800;color:var(--navy);line-height:1.2;
}
.method-tag{
  font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.03em;
  padding:2px 6px;border-radius:6px;background:#F1F5F9;color:#475569;
}
.method-card.is-selected .method-tag{background:rgba(13,122,135,.14);color:var(--teal)}
.method-sub{
  font-size:11.5px;color:var(--muted);font-weight:500;margin-top:2px;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
}
.method-radio{
  width:22px;height:22px;border-radius:50%;flex-shrink:0;
  border:2px solid #CBD5E1;background:#FFFFFF;
  display:flex;align-items:center;justify-content:center;transition:.18s;
}
.method-card.is-selected .method-radio{
  border-color:var(--teal);background:var(--teal);color:#FFFFFF;
}
.method-radio iconify-icon{font-size:13px;opacity:0;transform:scale(.6);transition:.18s}
.method-card.is-selected .method-radio iconify-icon{opacity:1;transform:scale(1)}

/* ===== LANGKAH 2: QR STAGE & VA BOX ===== */
.qr-stage{
  display:flex;flex-direction:column;align-items:center;gap:12px;
  padding:16px 14px;border-radius:16px;
  background:linear-gradient(180deg,#F8FAFC 0%,#F0F9FF 100%);
  border:1px solid #E2E8F0;margin-bottom:14px;
}
.qr-frame{
  position:relative;padding:12px;background:#FFF;border-radius:18px;
  border:1px solid #CBD5E1;box-shadow:0 10px 24px -10px rgba(29,59,94,.2);
}
.qr-frame::before,.qr-frame::after{
  content:'';position:absolute;width:22px;height:22px;border-color:var(--teal);border-style:solid;pointer-events:none;
}
.qr-frame::before{top:-2px;left:-2px;border-width:3px 0 0 3px;border-top-left-radius:18px}
.qr-frame::after{bottom:-2px;right:-2px;border-width:0 3px 3px 0;border-bottom-right-radius:18px}
.qr-frame img{width:205px;height:205px;display:block;object-fit:contain;border-radius:6px}
.qr-label{font-size:12px;color:var(--muted);text-align:center;line-height:1.5;max-width:390px}
.qr-label strong{color:var(--navy)}

.va-box{
  background:linear-gradient(145deg,#F8FAFC,#EFF6FF);
  border:1.5px solid #BFDBFE;border-radius:16px;padding:14px;margin-bottom:14px;
  display:flex;flex-direction:column;gap:10px;
}
.va-head{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.va-bank-badge{
  display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;
  background:var(--navy);color:#FFF;font-family:var(--font-h);font-size:11px;font-weight:800;letter-spacing:.05em;
}
.va-field{
  background:#FFF;border:1px solid #DBEAFE;border-radius:13px;padding:11px 13px;
  display:flex;align-items:center;justify-content:space-between;gap:10px;
}
.va-field-lbl{font-size:10.5px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.va-num{font-family:var(--font-m);font-size:clamp(17px,4.6vw,23px);font-weight:800;color:var(--navy);letter-spacing:.8px;word-break:break-all;margin-top:2px}
.va-subval{font-family:var(--font-m);font-size:15px;font-weight:800;color:var(--teal);margin-top:2px}
.btn-copy{
  min-height:44px;padding:0 14px;border-radius:11px;border:none;background:var(--navy);color:#FFF;
  font-family:var(--font-b);font-size:12.5px;font-weight:700;cursor:pointer;
  display:inline-flex;align-items:center;justify-content:center;gap:6px;flex-shrink:0;transition:.15s;
}
.btn-copy:hover{background:var(--teal)}
.btn-copy.copied{background:var(--emerald)}

.guide-box{
  background:#F8FAFC;border:1px solid var(--border);border-radius:14px;padding:13px 15px;margin-bottom:14px;
}
.guide-box strong{display:flex;align-items:center;gap:6px;font-family:var(--font-h);font-size:13px;color:var(--navy);margin-bottom:8px}
.guide-box ol{padding-left:18px;font-size:12.5px;color:#334155;line-height:1.6}

.detail-row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:9px 0;border-bottom:1px solid #F1F5F9;font-size:13px}
.detail-row:last-child{border-bottom:none}
.dr-label{color:var(--muted);font-weight:500}
.dr-val{font-weight:700;text-align:right;word-break:break-word}
.dr-val.mono{font-family:var(--font-m);font-size:11.5px;background:#F8FAFC;border:1px solid var(--border);border-radius:8px;padding:3px 8px}

/* ===== BUTTONS (SERASI LOGIN.PHP + TOUCH TARGET >= 44PX) ===== */
.btn-row{display:flex;flex-direction:column;gap:10px}
.btn-submit{
  width:100%;min-height:48px;padding:12px 18px;border-radius:13px;border:none;
  background:linear-gradient(135deg,#1D3B5E 0%,#0D7A87 50%,#52B2DC 100%);
  color:#FFF;font-family:var(--font-h);font-size:.95rem;font-weight:800;letter-spacing:.02em;
  cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;
  text-decoration:none;box-shadow:0 10px 24px rgba(13,122,135,.28);
  transition:all .25s ease;position:relative;overflow:hidden;
}
.btn-submit.green{background:linear-gradient(135deg,#059669 0%,#10B981 100%);box-shadow:0 10px 24px rgba(16,185,129,.28)}
.btn-submit::after{
  content:'';position:absolute;top:0;left:-100%;width:50%;height:100%;
  background:linear-gradient(to right,rgba(255,255,255,0),rgba(255,255,255,.55),rgba(255,255,255,0));
  transform:skewX(-20deg);animation:sweepShine 3.4s cubic-bezier(.4,0,.2,1) infinite;
}
@keyframes sweepShine{0%{left:-100%}22%{left:200%}100%{left:200%}}
.btn-submit:hover{transform:translateY(-2px);box-shadow:0 14px 28px rgba(13,122,135,.38)}
.btn-submit:disabled{opacity:.68;cursor:not-allowed;transform:none}

.btn-outline{
  width:100%;min-height:44px;padding:10px 14px;border-radius:12px;
  border:1.5px solid var(--border);background:#FFF;color:var(--navy);
  font-family:var(--font-h);font-size:.88rem;font-weight:700;cursor:pointer;
  display:inline-flex;align-items:center;justify-content:center;gap:7px;
  text-decoration:none;transition:.18s;
}
.btn-outline:hover{border-color:var(--teal);background:#F0FDFA;color:var(--teal)}

.inline-msg{text-align:center;font-size:12.5px;font-weight:700;min-height:18px}
.spinner{width:17px;height:17px;border:2.5px solid rgba(255,255,255,.4);border-top-color:#FFF;border-radius:50%;animation:spin .7s linear infinite;display:none}
@keyframes spin{to{transform:rotate(360deg)}}

.panel-footer{
  margin-top:4px;padding-top:12px;border-top:1px solid rgba(226,232,240,.85);
  display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;
  font-size:11px;color:var(--muted);font-weight:600;
}
.panel-footer a{color:var(--teal);text-decoration:none;font-weight:700;display:inline-flex;align-items:center;gap:5px}
.panel-footer a:hover{color:var(--navy)}

.is-hidden{display:none !important}
.fade-view{animation:viewIn .3s cubic-bezier(.16,1,.3,1)}
@keyframes viewIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}

@media(max-width:380px){
  body{padding:10px 8px calc(18px + env(safe-area-inset-bottom))}
  .form-panel{padding:24px 12px 16px}
  .pay-card{padding:14px 12px}
  .qr-frame img{width:185px;height:185px}
  .va-field{flex-direction:column;align-items:stretch}
  .btn-copy{width:100%}
  .step-item{font-size:11.5px;padding:6px 7px}
}
@media(prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.01ms !important;transition-duration:.01ms !important}
}
</style>
</head>
<body>

<div id="pageTransition" class="page-transition active"></div>
<canvas id="particleCanvas"></canvas>
<div class="glow-orb glow-orb-1"></div>
<div class="glow-orb glow-orb-2"></div>

<div class="checkout-wrapper">

  <!-- =========== LEFT SLIDE PANEL (RINGKASAN TAGIHAN) =========== -->
  <aside class="slide-panel" id="slidePanel">
    <div class="pixel-pattern"></div>
    <img src="<?= siakad_e($gununganUrl) ?>" alt="" class="slide-gunungan" loading="lazy">

    <div class="wave-wrap">
      <svg viewBox="0 24 150 28" preserveAspectRatio="none" shape-rendering="auto">
        <defs>
          <path id="gentle-wave" d="M-160 44c30 0 58-18 88-18s 58 18 88 18 58-18 88-18 58 18 88 18 v44h-352z"/>
        </defs>
        <g class="parallax">
          <use href="#gentle-wave" x="48" y="0" fill="rgba(255,255,255,0.28)"/>
          <use href="#gentle-wave" x="48" y="3" fill="rgba(255,255,255,0.18)"/>
          <use href="#gentle-wave" x="48" y="5" fill="rgba(255,255,255,0.14)"/>
          <use href="#gentle-wave" x="48" y="7" fill="rgba(255,255,255,0.36)"/>
        </g>
      </svg>
    </div>

    <div class="slide-inner">
      <div class="slide-glass-card">
        <div class="logo-line">
          <div class="logo-wrap">
            <img src="<?= siakad_e($logoUrl) ?>" alt="<?= siakad_e(APP_NAME) ?>">
          </div>
          <span class="secure-pill">
            <iconify-icon icon="solar:shield-check-bold" width="14"></iconify-icon>
            SSL Aman
          </span>
        </div>

        <div class="status-chip <?= $badgeClass ?>" id="leftStatusChip">
          <span class="dot"></span>
          <span id="leftStatusText"><?= siakad_e($badgeText) ?></span>
        </div>

        <div class="total-hero">
          <div class="total-kicker">Total Pembayaran GSM</div>
          <div class="total-row">
            <div class="total-amount"><?= $nominalFmt ?></div>
            <button type="button" class="btn-copy-ghost" onclick="copyText('<?= $nominalRaw ?>', this, 'Nominal disalin')" title="Salin nominal">
              <iconify-icon icon="solar:copy-bold" width="14"></iconify-icon>
              <span>Salin</span>
            </button>
          </div>
          <div class="total-order-row">
            <span class="total-order-id"><?= $orderId !== '' ? siakad_e($orderId) : 'Order diterbitkan di langkah bayar' ?></span>
            <?php if ($orderId !== ''): ?>
            <button type="button" class="btn-copy-ghost" style="min-height:30px;padding:0 8px;font-size:10.5px;" onclick="copyText('<?= siakad_e($orderId) ?>', this, 'Order ID disalin')">
              <iconify-icon icon="solar:copy-bold" width="12"></iconify-icon>
            </button>
            <?php endif; ?>
          </div>
        </div>

        <button type="button" class="mobile-detail-toggle" id="btnToggleSummary" aria-expanded="false" aria-controls="orderSummaryWrap">
          <span>
            <iconify-icon icon="solar:bill-list-bold" width="15" style="margin-right:5px;color:#FDE68A"></iconify-icon>
            Rincian: <?= siakad_e($trx['nama_lengkap']) ?> &middot; <?= siakad_e($bulanLabel) ?>
          </span>
          <iconify-icon icon="solar:alt-arrow-down-bold" width="15" class="chev"></iconify-icon>
        </button>

        <div class="order-summary-wrap" id="orderSummaryWrap">
          <div class="summary-label">Rincian Tagihan</div>
          <div class="order-item">
            <span class="oi-label">Nama Siswa</span>
            <span class="oi-val"><?= siakad_e($trx['nama_lengkap']) ?></span>
          </div>
          <div class="order-item">
            <span class="oi-label">Kelas</span>
            <span class="oi-val"><?= siakad_e($trx['nama_kelas'] ?: '-') ?></span>
          </div>
          <div class="order-item">
            <span class="oi-label">Periode GSM</span>
            <span class="oi-val"><?= siakad_e($bulanLabel) ?></span>
          </div>
          <div class="order-item">
            <span class="oi-label">Metode Pilihan</span>
            <span class="oi-val gold" id="leftMethodVal"><?= siakad_e($channelLabel) ?></span>
          </div>
          <div class="order-item">
            <span class="oi-label">Batas Waktu</span>
            <span class="oi-val"><?= siakad_e($expDisplay) ?></span>
          </div>
        </div>

        <div class="slide-trust">
          <iconify-icon icon="solar:verified-check-bold" width="20" style="color:#34D399;flex-shrink:0"></iconify-icon>
          <span>Pembayaran terverifikasi otomatis ke SIAKAD <?= siakad_e(APP_NAME) ?> tanpa perlu unggah bukti manual.</span>
        </div>
      </div>
    </div>
  </aside>

  <!-- =========== RIGHT FROSTED PANEL (2-STEP CHECKOUT) =========== -->
  <main class="form-panel" id="formPanel">
    <div class="panel-inner">

      <div class="panel-head">
        <div>
          <h1 class="panel-heading">Portal Pembayaran GSM</h1>
          <p class="panel-sub"><?= siakad_e($trx['nama_lengkap']) ?> &middot; Periode <?= siakad_e($bulanLabel) ?></p>
        </div>
        <div class="head-pills">
          <span class="provider-pill"><?= siakad_e($providerName) ?></span>
          <?php if (PG_MODE !== 'production'): ?>
            <span class="sandbox-pill">SANDBOX</span>
          <?php endif; ?>
        </div>
      </div>

      <!-- STEPPER 2 LANGKAH (TAMPIL SAAT BELUM LUNAS) -->
      <?php if (!$isLunas): ?>
      <nav class="stepper-bar" id="stepperBar" aria-label="Tahapan Pembayaran">
        <button type="button" id="stepInd1" class="step-item <?= $initialView === 'select' ? 'is-active' : 'is-done is-clickable' ?>" onclick="goToSelectStep()">
          <span class="step-num" id="stepNum1">
            <?= $initialView === 'pay' ? '<iconify-icon icon="solar:check-read-bold" width="14"></iconify-icon>' : '1' ?>
          </span>
          <span>Pilih Metode</span>
        </button>
        <div class="step-divider"></div>
        <div id="stepInd2" class="step-item <?= $initialView === 'pay' ? 'is-active' : '' ?>">
          <span class="step-num">2</span>
          <span>Bayar</span>
        </div>
      </nav>
      <?php endif; ?>

      <!-- ====== VIEW 0: SUDAH LUNAS ====== -->
      <section id="viewLunas" class="fade-view <?= $initialView === 'lunas' ? '' : 'is-hidden' ?>">
        <div class="status-banner success" style="margin-bottom:14px;">
          <div class="sb-left">
            <div class="sb-icon"><iconify-icon icon="solar:check-circle-bold-duotone"></iconify-icon></div>
            <div>
              <div class="sb-title">Pembayaran Berhasil &amp; Lunas!</div>
              <div class="sb-sub">Tagihan GSM <?= siakad_e($bulanLabel) ?> telah terverifikasi otomatis.</div>
            </div>
          </div>
        </div>

        <div class="pay-card" style="margin-bottom:14px;">
          <div class="pay-card-title">
            <div class="pay-card-title-left">
              <iconify-icon icon="solar:document-text-bold"></iconify-icon>
              <span>Bukti Transaksi Resmi</span>
            </div>
          </div>
          <div class="detail-row"><span class="dr-label">Order ID</span><span class="dr-val mono"><?= siakad_e($orderId) ?></span></div>
          <div class="detail-row"><span class="dr-label">Nama Siswa</span><span class="dr-val"><?= siakad_e($trx['nama_lengkap']) ?></span></div>
          <div class="detail-row"><span class="dr-label">Kelas</span><span class="dr-val"><?= siakad_e($trx['nama_kelas'] ?: '-') ?></span></div>
          <div class="detail-row"><span class="dr-label">Periode</span><span class="dr-val"><?= siakad_e($bulanLabel) ?></span></div>
          <div class="detail-row"><span class="dr-label">Metode</span><span class="dr-val"><?= siakad_e($channelLabel) ?></span></div>
          <div class="detail-row"><span class="dr-label">Nominal</span><span class="dr-val" style="color:var(--emerald);font-size:14.5px;"><?= $nominalFmt ?></span></div>
          <div class="detail-row"><span class="dr-label">Status</span><span class="dr-val" style="color:var(--emerald);">LUNAS</span></div>
        </div>

        <a href="<?= siakad_e($backUrl) ?>" class="btn-submit" data-transition>
          <iconify-icon icon="solar:arrow-left-bold" width="18"></iconify-icon>
          <span>Kembali ke Portal Orang Tua</span>
        </a>
      </section>

      <!-- ====== VIEW 1: LANGKAH 1 — PILIH METODE PEMBAYARAN DULU ====== -->
      <section id="viewSelectMethod" class="fade-view <?= $initialView === 'select' ? '' : 'is-hidden' ?>">
        <div id="expiredNoticeBanner" class="status-banner danger <?= $isExpired ? '' : 'is-hidden' ?>" style="margin-bottom:14px;">
          <div class="sb-left">
            <div class="sb-icon"><iconify-icon icon="solar:alarm-remove-bold-duotone"></iconify-icon></div>
            <div>
              <div class="sb-title">Transaksi Sebelumnya Kadaluarsa</div>
              <div class="sb-sub">Pilih metode pembayaran di bawah untuk menerbitkan kode bayar baru sebesar <strong><?= $nominalFmt ?></strong>.</div>
            </div>
          </div>
        </div>

        <div class="pay-card">
          <div class="pay-card-title">
            <div class="pay-card-title-left">
              <iconify-icon icon="solar:card-2-bold"></iconify-icon>
              <span>1. Pilih Metode Pembayaran</span>
            </div>
            <span style="font-size:11.5px;font-weight:600;color:var(--muted);">Pilih salah satu</span>
          </div>

          <div class="method-grid" role="radiogroup" aria-label="Pilih Metode Pembayaran">
            <?php foreach ($channels as $ch):
              $isSel = ($selectedChannel === $ch['code']);
            ?>
            <button
              type="button"
              class="method-card <?= $isSel ? 'is-selected' : '' ?>"
              role="radio"
              aria-checked="<?= $isSel ? 'true' : 'false' ?>"
              data-channel="<?= siakad_e($ch['code']) ?>"
              data-label="<?= siakad_e($ch['label']) ?>"
              data-full="<?= siakad_e($ch['full']) ?>"
              onclick="selectMethodCard(this)"
            >
              <span class="method-ico">
                <iconify-icon icon="<?= siakad_e($ch['icon']) ?>"></iconify-icon>
              </span>
              <span class="method-info">
                <span class="method-top">
                  <span class="method-name"><?= siakad_e($ch['label']) ?></span>
                  <span class="method-tag"><?= siakad_e($ch['tag']) ?></span>
                </span>
                <span class="method-sub"><?= siakad_e($ch['sub']) ?></span>
              </span>
              <span class="method-radio">
                <iconify-icon icon="solar:check-read-bold"></iconify-icon>
              </span>
            </button>
            <?php endforeach; ?>
          </div>

          <div class="btn-row">
            <button type="button" id="btnProceedPay" class="btn-submit" onclick="proceedToPayment()">
              <div class="spinner" id="procSpinner"></div>
              <span id="procLabel">Lanjutkan Bayar dengan <?= siakad_e($channelMap[$selectedChannel]['label']) ?></span>
              <iconify-icon icon="solar:arrow-right-bold" id="procIcon" width="18"></iconify-icon>
            </button>
            <div id="selectMsg" class="inline-msg"></div>
          </div>
        </div>
      </section>

      <!-- ====== VIEW 2: LANGKAH 2 — SELESAIKAN PEMBAYARAN ====== -->
      <?php if ($hasOrder && !$isLunas): ?>
      <section id="viewPayInstruction" class="fade-view <?= $initialView === 'pay' ? '' : 'is-hidden' ?>">
        <?php if (!$isSimulatorMode): ?>
          <div class="status-banner pending" style="margin-bottom:14px;">
            <div class="sb-left">
              <div class="sb-icon"><iconify-icon icon="solar:clock-circle-bold-duotone"></iconify-icon></div>
              <div>
                <div class="sb-title">Menunggu Pembayaran</div>
                <div class="sb-sub">Selesaikan sebelum waktu habis. Status diperbarui otomatis tiap 5 detik.</div>
              </div>
            </div>
            <?php if ($expIso !== ''): ?>
              <div class="timer-pill">
                <iconify-icon icon="solar:stopwatch-bold" width="16"></iconify-icon>
                <span id="countdownTimer">--:--:--</span>
              </div>
            <?php endif; ?>
          </div>

          <div class="pay-card">
            <div class="pay-card-title">
              <div class="pay-card-title-left">
                <iconify-icon icon="solar:wallet-money-bold"></iconify-icon>
                <span>2. Bayar via <?= siakad_e($channelLabel) ?></span>
              </div>
              <button type="button" class="btn-back-step" onclick="goToSelectStep()">
                <iconify-icon icon="solar:arrow-left-bold" width="13"></iconify-icon>
                Pilih Metode Lain
              </button>
            </div>

            <?php if ($vaNumber !== ''): ?>
              <div class="va-box">
                <div class="va-head">
                  <span class="va-bank-badge">
                    <iconify-icon icon="solar:buildings-2-bold" width="13"></iconify-icon>
                    <?= siakad_e($vaBank) ?> <?= $billerCode !== '' ? 'BILL PAYMENT' : 'VIRTUAL ACCOUNT' ?>
                  </span>
                  <span style="font-size:12px;color:var(--muted);font-weight:600;">Nominal: <strong style="color:var(--navy);"><?= $nominalFmt ?></strong></span>
                </div>

                <?php if ($billerCode !== ''): ?>
                  <div class="va-field">
                    <div>
                      <div class="va-field-lbl">Kode Perusahaan (Biller Code)</div>
                      <div class="va-subval"><?= siakad_e($billerCode) ?></div>
                    </div>
                    <button type="button" class="btn-copy" onclick="copyText('<?= siakad_e($billerCode) ?>', this, 'Kode Perusahaan disalin')">
                      <iconify-icon icon="solar:copy-bold" width="15"></iconify-icon> Salin
                    </button>
                  </div>
                <?php endif; ?>

                <div class="va-field">
                  <div>
                    <div class="va-field-lbl"><?= $billerCode !== '' ? 'Kode Bayar (Bill Key)' : 'Nomor Virtual Account' ?></div>
                    <div class="va-num" id="vaNumberText"><?= siakad_e($vaNumber) ?></div>
                  </div>
                  <button type="button" class="btn-copy" onclick="copyText('<?= siakad_e($vaNumber) ?>', this, 'Nomor VA disalin')">
                    <iconify-icon icon="solar:copy-bold" width="15"></iconify-icon> Salin
                  </button>
                </div>
              </div>

              <div class="guide-box">
                <strong><iconify-icon icon="solar:info-circle-bold" width="16" style="color:var(--teal)"></iconify-icon> Cara Pembayaran <?= siakad_e($vaBank) ?></strong>
                <ol>
                  <li>Buka Mobile Banking / Internet Banking / ATM <?= siakad_e($vaBank) ?>.</li>
                  <li>Pilih menu <strong>Transfer &rarr; Virtual Account<?= $billerCode !== '' ? ' / Multipayment' : '' ?></strong>.</li>
                  <?php if ($billerCode !== ''): ?>
                    <li>Masukkan Kode Perusahaan <strong><?= siakad_e($billerCode) ?></strong> dan Kode Bayar <strong><?= siakad_e($vaNumber) ?></strong>.</li>
                  <?php else: ?>
                    <li>Masukkan Nomor Virtual Account <strong><?= siakad_e($vaNumber) ?></strong>.</li>
                  <?php endif; ?>
                  <li>Pastikan nama dan nominal <strong><?= $nominalFmt ?></strong> sesuai, lalu konfirmasi pembayaran.</li>
                </ol>
              </div>
            <?php else: ?>
              <?php if ($qrImgSrc !== ''): ?>
                <div class="qr-stage">
                  <div class="qr-frame">
                    <img id="qrPaymentImg" src="<?= siakad_e($qrImgSrc) ?>" alt="QR Pembayaran">
                  </div>
                  <div class="qr-label">
                    Scan QR Code menggunakan <strong>GoPay, OVO, DANA, ShopeePay, BCA Mobile, Livin', BRImo</strong> atau aplikasi QRIS lainnya.
                  </div>
                  <?php if ($localQrUri !== ''): ?>
                    <a href="<?= siakad_e($localQrUri) ?>" download="QRIS-<?= siakad_e($orderId) ?>.png" class="btn-outline" style="width:auto;min-height:38px;padding:0 14px;font-size:12px;">
                      <iconify-icon icon="solar:download-minimalistic-bold" width="15"></iconify-icon>
                      <span>Simpan Gambar QRIS</span>
                    </a>
                  <?php endif; ?>
                </div>
              <?php endif; ?>

              <?php if ($coreDeeplink !== ''): ?>
                <a href="<?= siakad_e($coreDeeplink) ?>" class="btn-submit green" style="margin-bottom:10px;">
                  <iconify-icon icon="solar:smartphone-bold" width="18"></iconify-icon>
                  <span>Buka Aplikasi Pembayaran</span>
                </a>
              <?php endif; ?>
            <?php endif; ?>

            <div class="btn-row">
              <button type="button" id="btnCheckStatus" class="btn-submit" onclick="checkPaymentStatus(true)">
                <div class="spinner" id="chkSpinner"></div>
                <iconify-icon icon="solar:refresh-bold" id="chkIcon" width="18"></iconify-icon>
                <span id="chkLabel">Cek Status Pembayaran</span>
              </button>
              <div id="chkMsg" class="inline-msg"></div>
            </div>
          </div>
        <?php else: ?>
          <!-- SIMULATOR MODE (LANGKAH 2) -->
          <div class="status-banner pending" style="margin-bottom:14px;">
            <div class="sb-left">
              <div class="sb-icon"><iconify-icon icon="solar:test-tube-bold-duotone"></iconify-icon></div>
              <div>
                <div class="sb-title">Mode Simulator Sandbox</div>
                <div class="sb-sub">PG_SERVER_KEY kosong. Gunakan tombol di bawah untuk simulasi pelunasan otomatis.</div>
              </div>
            </div>
          </div>

          <div class="pay-card">
            <div class="pay-card-title">
              <div class="pay-card-title-left">
                <iconify-icon icon="solar:qr-code-bold"></iconify-icon>
                <span>2. Simulasi Bayar — <?= siakad_e($channelLabel) ?></span>
              </div>
              <button type="button" class="btn-back-step" onclick="goToSelectStep()">
                <iconify-icon icon="solar:arrow-left-bold" width="13"></iconify-icon>
                Pilih Metode Lain
              </button>
            </div>
            <?php if ($simQrUri !== ''): ?>
              <div class="qr-stage">
                <div class="qr-frame">
                  <img src="<?= $simQrUri ?>" alt="QRIS Sandbox">
                </div>
                <div class="qr-label">Simulasi pembayaran <strong><?= siakad_e($channelLabel) ?></strong> — tidak ada penarikan dana sungguhan.</div>
              </div>
            <?php endif; ?>
            <div class="btn-row">
              <button type="button" id="btnSimPay" class="btn-submit green" onclick="simulateWebhookPaid()">
                <div class="spinner" id="simSpinner"></div>
                <iconify-icon icon="solar:check-circle-bold" id="simIcon" width="18"></iconify-icon>
                <span id="simLabel">Simulasikan Pembayaran Sukses</span>
              </button>
              <div id="simMsg" class="inline-msg"></div>
            </div>
          </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <footer class="panel-footer">
        <a href="<?= siakad_e($backUrl) ?>" data-transition>
          <iconify-icon icon="solar:arrow-left-bold" width="14"></iconify-icon>
          Kembali ke Portal Orang Tua
        </a>
        <span>&copy; <?= date('Y') ?> <?= siakad_e(APP_NAME) ?> &middot; Transaksi Terenkripsi</span>
      </footer>

    </div>
  </main>
</div>

<script>
var CHECKOUT_STATE = {
  hasOrder: <?= $hasOrder ? 'true' : 'false' ?>,
  isLunas: <?= $isLunas ? 'true' : 'false' ?>,
  isExpired: <?= $isExpired ? 'true' : 'false' ?>,
  isSimulator: <?= $isSimulatorMode ? 'true' : 'false' ?>,
  tagihanId: <?= (int)$tagihanId ?>,
  existingChannel: <?= json_encode($selectedChannel) ?>,
  selectedChannel: <?= json_encode($selectedChannel) ?>,
  selectedLabel: <?= json_encode($channelMap[$selectedChannel]['label']) ?>
};

(function () {
  'use strict';

  /* 1. Radial wave sweep-out */
  var pageTransition = document.getElementById('pageTransition');
  setTimeout(function () {
    if (pageTransition) pageTransition.classList.remove('active');
  }, 100);

  document.querySelectorAll('a[data-transition]').forEach(function (link) {
    link.addEventListener('click', function (e) {
      var href = this.getAttribute('href');
      if (!href || href === '#' || href.indexOf('javascript:') === 0) return;
      e.preventDefault();
      var sp = document.getElementById('slidePanel');
      var fp = document.getElementById('formPanel');
      if (sp) sp.classList.add('slide-out-behind');
      if (fp) { fp.style.opacity = '0'; fp.style.transition = 'opacity .45s ease'; }
      if (pageTransition) pageTransition.classList.add('active');
      setTimeout(function () { window.location.href = href; }, 480);
    });
  });

  /* 2. Particle canvas (ringan di mobile) */
  var canvas = document.getElementById('particleCanvas');
  if (canvas && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    var ctx = canvas.getContext('2d');
    function resizeCanvas() { canvas.width = window.innerWidth; canvas.height = window.innerHeight; }
    resizeCanvas();
    window.addEventListener('resize', resizeCanvas);

    var colors = ['#1D3B5E', '#0D7A87', '#52B2DC', '#10B981'];
    var count = window.innerWidth < 768 ? 22 : 42;
    var pts = [];
    for (var i = 0; i < count; i++) {
      pts.push({
        x: Math.random() * canvas.width, y: Math.random() * canvas.height,
        vx: (Math.random() - 0.5) * 0.45, vy: (Math.random() - 0.5) * 0.45,
        r: Math.random() * 2.5 + 1, c: colors[i % colors.length], o: Math.random() * 0.42 + 0.18
      });
    }
    (function draw() {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      for (var i = 0; i < pts.length; i++) {
        var a = pts[i];
        a.x += a.vx; a.y += a.vy;
        if (a.x < 0 || a.x > canvas.width) a.vx *= -1;
        if (a.y < 0 || a.y > canvas.height) a.vy *= -1;
        ctx.beginPath(); ctx.arc(a.x, a.y, a.r, 0, Math.PI * 2);
        ctx.fillStyle = a.c; ctx.globalAlpha = a.o; ctx.fill();
        for (var j = i + 1; j < pts.length; j++) {
          var b = pts[j], d = Math.hypot(a.x - b.x, a.y - b.y);
          if (d < 95) {
            ctx.beginPath(); ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y);
            ctx.strokeStyle = a.c; ctx.globalAlpha = (1 - d / 95) * 0.16; ctx.stroke();
          }
        }
      }
      ctx.globalAlpha = 1;
      requestAnimationFrame(draw);
    })();
  }

  /* 3. Mobile accordion rincian tagihan */
  var btnToggle = document.getElementById('btnToggleSummary');
  var sumWrap   = document.getElementById('orderSummaryWrap');
  if (btnToggle && sumWrap) {
    btnToggle.addEventListener('click', function () {
      var open = sumWrap.classList.toggle('is-open');
      btnToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
})();

function notifyToast(type, title, message) {
  if (window.Ilmuna && typeof window.Ilmuna.toast === 'function') {
    window.Ilmuna.toast(type, title, message);
  }
}

function setLeftStatus(type, label) {
  var chip = document.getElementById('leftStatusChip');
  var txt  = document.getElementById('leftStatusText');
  if (chip) {
    chip.classList.remove('is-pending', 'is-success', 'is-danger');
    chip.classList.add('is-' + type);
  }
  if (txt) txt.textContent = label;
}

/* ===== LOGIKA LANGKAH 1: PILIH METODE PEMBAYARAN ===== */
function selectMethodCard(el) {
  document.querySelectorAll('.method-card').forEach(function (card) {
    card.classList.remove('is-selected');
    card.setAttribute('aria-checked', 'false');
  });
  el.classList.add('is-selected');
  el.setAttribute('aria-checked', 'true');

  CHECKOUT_STATE.selectedChannel = el.getAttribute('data-channel');
  CHECKOUT_STATE.selectedLabel   = el.getAttribute('data-label');

  var procLbl = document.getElementById('procLabel');
  if (procLbl) procLbl.textContent = 'Lanjutkan Bayar dengan ' + CHECKOUT_STATE.selectedLabel;

  var leftMethod = document.getElementById('leftMethodVal');
  if (leftMethod) leftMethod.textContent = el.getAttribute('data-full') || CHECKOUT_STATE.selectedLabel;
}

function goToSelectStep() {
  if (CHECKOUT_STATE.isLunas) return;
  var vSel = document.getElementById('viewSelectMethod');
  var vPay = document.getElementById('viewPayInstruction');
  if (vSel) vSel.classList.remove('is-hidden');
  if (vPay) vPay.classList.add('is-hidden');

  var s1 = document.getElementById('stepInd1');
  var s2 = document.getElementById('stepInd2');
  var n1 = document.getElementById('stepNum1');
  if (s1) { s1.classList.add('is-active'); s1.classList.remove('is-done', 'is-clickable'); }
  if (s2) s2.classList.remove('is-active');
  if (n1) n1.textContent = '1';

  setLeftStatus(CHECKOUT_STATE.isExpired ? 'danger' : 'pending', CHECKOUT_STATE.isExpired ? 'Transaksi Kadaluarsa' : 'Pilih Metode Pembayaran');
}

function goToPayStepInPlace() {
  var vSel = document.getElementById('viewSelectMethod');
  var vPay = document.getElementById('viewPayInstruction');
  if (vSel) vSel.classList.add('is-hidden');
  if (vPay) vPay.classList.remove('is-hidden');

  var s1 = document.getElementById('stepInd1');
  var s2 = document.getElementById('stepInd2');
  var n1 = document.getElementById('stepNum1');
  if (s1) { s1.classList.remove('is-active'); s1.classList.add('is-done', 'is-clickable'); }
  if (s2) s2.classList.add('is-active');
  if (n1) n1.innerHTML = '<iconify-icon icon="solar:check-read-bold" width="14"></iconify-icon>';

  setLeftStatus('pending', CHECKOUT_STATE.isSimulator ? 'Mode Sandbox' : 'Menunggu Pembayaran');

  if (window.history && window.history.replaceState) {
    var u = new URL(window.location.href);
    u.searchParams.set('pay', '1');
    window.history.replaceState({}, '', u.toString());
  }
}

function showLunasInPlace() {
  CHECKOUT_STATE.isLunas = true;
  ['viewSelectMethod', 'viewPayInstruction', 'stepperBar'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.classList.add('is-hidden');
  });
  var vLunas = document.getElementById('viewLunas');
  if (vLunas) vLunas.classList.remove('is-hidden');
  setLeftStatus('success', 'Lunas Terverifikasi');
}

function showExpiredInPlace() {
  CHECKOUT_STATE.isExpired = true;
  var expBanner = document.getElementById('expiredNoticeBanner');
  if (expBanner) expBanner.classList.remove('is-hidden');
  goToSelectStep();
}

async function proceedToPayment() {
  // Jika sudah ada order aktif dengan metode yang sama -> langsung pindah ke Langkah 2 tanpa hit API ulang
  if (
    CHECKOUT_STATE.hasOrder &&
    !CHECKOUT_STATE.isExpired &&
    !CHECKOUT_STATE.isLunas &&
    CHECKOUT_STATE.selectedChannel === CHECKOUT_STATE.existingChannel
  ) {
    goToPayStepInPlace();
    return;
  }

  // Selain itu -> buat invoice Midtrans/Simulator sesuai metode terpilih lalu langsung masuk Langkah 2 (&pay=1)
  var btn = document.getElementById('btnProceedPay');
  var sp  = document.getElementById('procSpinner');
  var ic  = document.getElementById('procIcon');
  var lbl = document.getElementById('procLabel');
  var msg = document.getElementById('selectMsg');

  if (btn) btn.disabled = true;
  if (sp)  sp.style.display = 'block';
  if (ic)  ic.style.display = 'none';
  if (lbl) lbl.textContent = 'Menyiapkan ' + CHECKOUT_STATE.selectedLabel + '...';
  if (msg) { msg.style.color = 'var(--teal)'; msg.textContent = 'Menghubungkan ke Payment Gateway...'; }

  try {
    var fd = new FormData();
    fd.append('id_tagihan', String(CHECKOUT_STATE.tagihanId));
    fd.append('channel', CHECKOUT_STATE.selectedChannel);

    var res  = await fetch('<?= BASE_URL ?>/api/payment-checkout.php', { method: 'POST', body: fd });
    var data = await res.json();

    if (data.success && data.payment_url) {
      var targetUrl = data.payment_url + (data.payment_url.indexOf('?') === -1 ? '?pay=1' : '&pay=1');
      window.location.href = targetUrl;
    } else {
      var errText = data.message || 'Gagal menyiapkan metode pembayaran.';
      if (msg) { msg.style.color = 'var(--rose)'; msg.textContent = errText; }
      notifyToast('error', 'Gagal', errText);
      if (btn) btn.disabled = false;
      if (sp)  sp.style.display = 'none';
      if (ic)  ic.style.display = '';
      if (lbl) lbl.textContent = 'Lanjutkan Bayar dengan ' + CHECKOUT_STATE.selectedLabel;
    }
  } catch (e) {
    if (msg) { msg.style.color = 'var(--rose)'; msg.textContent = e.message; }
    notifyToast('error', 'Kesalahan Jaringan', e.message);
    if (btn) btn.disabled = false;
    if (sp)  sp.style.display = 'none';
    if (ic)  ic.style.display = '';
    if (lbl) lbl.textContent = 'Lanjutkan Bayar dengan ' + CHECKOUT_STATE.selectedLabel;
  }
}

function copyText(txt, btn, toastMsg) {
  function onCopied() {
    if (btn) {
      var old = btn.innerHTML;
      btn.classList.add('copied');
      btn.innerHTML = '<iconify-icon icon="solar:check-circle-bold" width="15"></iconify-icon> Tersalin';
      setTimeout(function () { btn.classList.remove('copied'); btn.innerHTML = old; }, 1600);
    }
    notifyToast('success', 'Berhasil Disalin', toastMsg || 'Teks telah disalin ke papan klip.');
  }
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(txt).then(onCopied);
  } else {
    var ta = document.createElement('textarea');
    ta.value = txt; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); onCopied(); } catch (e) {}
    document.body.removeChild(ta);
  }
}

<?php if ($hasOrder && !$isLunas && !$isExpired && !$isSimulatorMode): ?>
var pollTimer = null;
(function () {
  var expIso  = <?= json_encode($expIso) ?>;
  var timerEl = document.getElementById('countdownTimer');
  if (expIso && timerEl) {
    var expTime = new Date(expIso).getTime();
    (function tick() {
      var diff = Math.floor((expTime - Date.now()) / 1000);
      if (diff <= 0) {
        timerEl.textContent = '00:00:00';
        if (pollTimer) clearInterval(pollTimer);
        showExpiredInPlace();
        notifyToast('warning', 'Waktu Habis', 'Batas waktu transaksi telah berakhir. Silakan pilih metode pembayaran kembali.');
        return;
      }
      var h = String(Math.floor(diff / 3600)).padStart(2, '0');
      var m = String(Math.floor((diff % 3600) / 60)).padStart(2, '0');
      var s = String(diff % 60).padStart(2, '0');
      timerEl.textContent = h + ':' + m + ':' + s;
      setTimeout(tick, 1000);
    })();
  }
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
    var res  = await fetch('<?= BASE_URL ?>/api/payment-checkout.php?check_status=1&order_id=<?= urlencode($orderId) ?>');
    var data = await res.json();
    if (data.settled) {
      if (pollTimer) clearInterval(pollTimer);
      showLunasInPlace();
      notifyToast('success', 'Pembayaran Lunas!', 'Tagihan GSM <?= siakad_e($bulanLabel) ?> telah terverifikasi.');
      return;
    }
    if (data.status && ['expire', 'expired', 'cancel', 'deny', 'failure'].indexOf(data.status) !== -1) {
      if (pollTimer) clearInterval(pollTimer);
      showExpiredInPlace();
      return;
    }
    if (manual) {
      var info = data.message || 'Menunggu pembayaran diselesaikan.';
      if (msg) { msg.style.color = 'var(--amber)'; msg.textContent = info; }
      notifyToast('info', 'Status Pembayaran', info);
    }
  } catch (e) {
    if (manual && msg) { msg.style.color = 'var(--rose)'; msg.textContent = e.message; }
  } finally {
    if (manual && btn) {
      btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Cek Status Pembayaran';
    }
  }
}
<?php endif; ?>

<?php if ($hasOrder && $isSimulatorMode && !$isLunas): ?>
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
        gross_amount: '<?= $nominalRaw ?>',
        simulator_sig: '<?= siakad_e($simSig) ?>'
      })
    });
    var data = await res.json();
    if (data.success) {
      showLunasInPlace();
      notifyToast('success', 'Simulasi Sukses!', 'Pembayaran ditandai LUNAS.');
    } else {
      var err = data.message || 'Simulasi gagal.';
      msg.style.color = 'var(--rose)'; msg.textContent = err;
      notifyToast('error', 'Gagal', err);
      btn.disabled = false; sp.style.display = 'none'; ic.style.display = ''; lbl.textContent = 'Simulasikan Pembayaran Sukses';
    }
  } catch (e) {
    msg.style.color = 'var(--rose)'; msg.textContent = e.message;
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