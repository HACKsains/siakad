<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BACK-CHANNEL SINGLE LOGOUT (SLO) WEBHOOK RECEIVER
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/sdk/ilmuna-sso-client.php';

header('Content-Type: application/json; charset=utf-8');
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'METHOD_NOT_ALLOWED']);
    exit;
}

try {
    $pdo = getDBConnection();
    $ssoCfg = siakad_get_sso_config($pdo);
    $client = new MargoOneSsoClient([
        'sso_url'     => $ssoCfg['sso_url'],
        'public_key'  => $ssoCfg['public_key'],
        'private_key' => $ssoCfg['private_key'],
    ]);
    $ver = $client->handleLogoutWebhook();
    if (empty($ver['ok'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => $ver['code'], 'message' => $ver['message']]);
        exit;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS margo_slo_revocations (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            sso_session_id BIGINT NULL,
            user_id INT NULL,
            revoked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_slo_sid (sso_session_id),
            INDEX idx_slo_uid (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $st = $pdo->prepare("INSERT INTO margo_slo_revocations (sso_session_id, user_id) VALUES (:sid, :uid)");
    $st->execute([
        'sid' => !empty($ver['sid']) ? (int)$ver['sid'] : null,
        'uid' => !empty($ver['user_id']) ? (int)$ver['user_id'] : null,
    ]);
    echo json_encode(['success' => true, 'message' => 'SLO revocation recorded.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'INTERNAL_ERROR', 'message' => $e->getMessage()]);
}
