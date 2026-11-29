<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — OFFICIAL PAYMENT GATEWAY WEBHOOK CALLBACK
 * ==============================================================================
 * Endpoint : /api/payment-webhook.php
 * Fungsi   : Validasi signature kriptografis (Midtrans/Xendit/Tripay/Duitku/Sandbox)
 *            -> Idempotent settlement -> Update gsm_tagihan='lunas' -> Catat gsm_mutasi_kas
 *            -> Kirim Bukti Mutasi ke Gmail Orang Tua otomatis!
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once BASE_PATH . '/includes/payment-gateway.php';

header('Content-Type: application/json; charset=UTF-8');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    siakad_json(['success' => false, 'message' => 'POST required.'], 405);
}

$rawBody = (string)file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$headers = [];
if (function_exists('getallheaders')) {
    foreach ((array)@getallheaders() as $k => $v) {
        $headers[strtolower(trim((string)$k))] = trim((string)$v);
    }
}
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') === 0) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = trim((string)$v);
    }
}

$pdo = getDBConnection();
$cfg = siakad_pg_config($pdo);

// Deteksi provider & order_id lintas gateway
$provider = strtolower(trim((string)($payload['provider'] ?? $_GET['provider'] ?? $cfg['provider'] ?: 'midtrans')));
$orderId  = trim((string)(
    $payload['order_id']
    ?? $payload['external_id']
    ?? $payload['merchant_ref']
    ?? $payload['merchantOrderId']
    ?? ''
));

if ($orderId === '') {
    siakad_json(['success' => false, 'code' => 'MISSING_ORDER_ID', 'message' => 'Order ID tidak ditemukan pada payload webhook.'], 400);
}

// 1. Verifikasi Signature Kriptografis
if (!siakad_pg_verify_webhook($pdo, $provider, $rawBody, $headers, $payload)) {
    siakad_json(['success' => false, 'code' => 'INVALID_SIGNATURE', 'message' => 'Signature webhook Payment Gateway tidak valid.'], 401);
}

// 1b. Handle Midtrans "Test notification URL" (order_id: payment_notif_test_*)
if (strpos($orderId, 'payment_notif_test_') === 0) {
    siakad_json(['success' => true, 'code' => 'WEBHOOK_TEST_OK', 'message' => 'Test notification Midtrans diterima dengan signature valid.']);
}

// 2. Cari transaksi berdasarkan gateway_order_id
$stPay = $pdo->prepare("SELECT * FROM gsm_pembayaran WHERE gateway_order_id = :oid LIMIT 1");
$stPay->execute(['oid' => $orderId]);
$pay = $stPay->fetch(PDO::FETCH_ASSOC);

if (!$pay) {
    siakad_json(['success' => false, 'code' => 'ORDER_NOT_FOUND', 'message' => 'Transaksi tidak ditemukan: ' . $orderId], 404);
}

// 3. Normalisasi status transaksi dari berbagai Payment Gateway
$rawStatus = strtolower(trim((string)(
    $payload['transaction_status']
    ?? $payload['status']
    ?? $payload['resultCode']
    ?? ''
)));
$isPaid = in_array($rawStatus, ['settlement', 'capture', 'paid', 'completed', '00', 'success'], true);
$isExpired = in_array($rawStatus, ['expire', 'expired', 'cancel', 'cancelled', 'deny', 'failed', '01'], true);

if ($isPaid) {
    $res = siakad_gsm_settle_payment($pdo, (int)$pay['id_tagihan'], [
        'id_pembayaran'        => (int)$pay['id'],
        'metode_bayar'         => $pay['metode_bayar'] ?: 'Payment Gateway',
        'gateway_provider'     => $provider,
        'gateway_status'       => $rawStatus,
        'gateway_reference'    => (string)($payload['transaction_id'] ?? $payload['reference'] ?? $payload['id'] ?? $pay['gateway_reference']),
        'gateway_payload_json' => $payload,
        'verified_by_user_id'  => null,
        'verified_by_name'     => 'Auto-Webhook (' . strtoupper($provider) . ')',
        'catatan'              => 'Pelunasan otomatis via Webhook ' . strtoupper($provider),
        'send_email'           => true,
    ]);
    siakad_json($res, !empty($res['success']) ? 200 : 500);
}

if ($isExpired) {
    $pdo->prepare("UPDATE gsm_pembayaran SET status_verifikasi = 'expired', gateway_status = :gst, gateway_payload_json = :gjson WHERE id = :pid")
        ->execute(['gst' => $rawStatus, 'gjson' => json_encode($payload), 'pid' => (int)$pay['id']]);
    $pdo->prepare("UPDATE gsm_tagihan SET status = 'belum_bayar' WHERE id = :tid AND status = 'menunggu_verifikasi'")
        ->execute(['tid' => (int)$pay['id_tagihan']]);
    siakad_json(['success' => true, 'message' => 'Status transaksi diperbarui menjadi kadaluarsa/dibatalkan.']);
}

// Status masih pending
$pdo->prepare("UPDATE gsm_pembayaran SET gateway_status = :gst, gateway_payload_json = :gjson WHERE id = :pid")
    ->execute(['gst' => $rawStatus ?: 'pending', 'gjson' => json_encode($payload), 'pid' => (int)$pay['id']]);
siakad_json(['success' => true, 'message' => 'Webhook diterima (status: ' . ($rawStatus ?: 'pending') . ').']);
