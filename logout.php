<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — GLOBAL SINGLE LOGOUT (SLO)
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$ssoUid = (int)($_SESSION['margo_sso_user_id'] ?? 0);
$sid    = (int)($_SESSION['margo_sso_sid'] ?? 0);
$wasSso = !empty($_SESSION['margo_sso_authenticated']) || $sid > 0;

$sloRedirect = BASE_URL . '/login?msg=logged_out';

if ($wasSso && defined('ILMUNA_SSO_ENABLED') && ILMUNA_SSO_ENABLED && file_exists(__DIR__ . '/sdk/ilmuna-sso-client.php')) {
    require_once __DIR__ . '/sdk/ilmuna-sso-client.php';
    $currHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost'));
    $isLocal  = ($currHost === 'localhost' || $currHost === '127.0.0.1');
    $ssoUrl   = ($isLocal && is_dir(dirname(__DIR__) . '/SSO'))
        ? ((strpos(BASE_URL, 'https://') === 0 ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/SSO')
        : ILMUNA_SSO_URL;
    try {
        $client = new MargoOneSsoClient([
            'sso_url'     => $ssoUrl,
            'public_key'  => ILMUNA_SSO_PUBLIC_KEY,
            'private_key' => ILMUNA_SSO_PRIVATE_KEY,
            'ssl_verify'  => !$isLocal,
        ]);
        if ($ssoUid > 0 || $sid > 0) {
            @$client->triggerBackchannelLogout($sid, $ssoUid > 0 ? $ssoUid : null, true);
        }
        $sloRedirect = $client->buildLogoutUrl(BASE_URL . '/login?msg=logged_out', true, $ssoUid, $sid);
    } catch (Throwable $e) {
        $sloRedirect = BASE_URL . '/login?msg=logged_out';
    }
}

logoutUser();
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Location: ' . $sloRedirect);
exit;
