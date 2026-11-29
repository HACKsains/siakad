<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — MARGO ONE SSO OAUTH2 + PKCE CALLBACK HANDLER
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sdk/ilmuna-sso-client.php';

if (!defined('ILMUNA_SSO_ENABLED') || !ILMUNA_SSO_ENABLED) {
    header('Location: ' . BASE_URL . '/login');
    exit;
}

if (!empty($_GET['error'])) {
    $desc = (string)($_GET['error_description'] ?? $_GET['error']);
    header('Location: ' . BASE_URL . '/login?sso_error=' . urlencode($desc));
    exit;
}

$code  = trim((string)($_GET['code'] ?? ''));
$state = trim((string)($_GET['state'] ?? ''));
if ($code === '' || $state === '') {
    header('Location: ' . BASE_URL . '/login?sso_error=' . urlencode('Parameter otorisasi Margo One SSO tidak lengkap.'));
    exit;
}

try {
    $pdo = getDBConnection();
    $ssoCfg = siakad_get_sso_config($pdo);
    $currHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost'));
    $isLocal  = ($currHost === 'localhost' || $currHost === '127.0.0.1');
    $ssoUrl   = !empty($_SESSION['margo_sso_resolved_url'])
        ? (string)$_SESSION['margo_sso_resolved_url']
        : (($isLocal && is_dir(dirname(__DIR__) . '/SSO'))
            ? ((strpos(BASE_URL, 'https://') === 0 ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/SSO')
            : $ssoCfg['sso_url']);
    $redirectUri = !empty($_SESSION['margo_sso_redirect_uri'])
        ? (string)$_SESSION['margo_sso_redirect_uri']
        : ($isLocal ? (BASE_URL . '/sso-callback.php') : (BASE_URL . '/sso-callback'));

    $client = new MargoOneSsoClient([
        'sso_url'         => $ssoUrl,
        'public_key'      => $ssoCfg['public_key'],
        'private_key'     => $ssoCfg['private_key'],
        'sig_mode'        => $ssoCfg['sig_mode'],
        'rsa_private_pem' => $ssoCfg['rsa_private_pem'],
        'redirect_uri'    => $redirectUri,
        'site_host'       => $isLocal ? 'siakad.ilmuna.my.id' : ($currHost ?: APP_DOMAIN),
        'ssl_verify'      => !$isLocal,
    ]);

    $tokenData  = $client->exchangeCode($code, $state);
    $claims     = $tokenData['id_token_claims'] ?? [];
    $ssoUserId  = (int)($claims['sub'] ?? 0);
    $claimEmail = strtolower(trim((string)($claims['email'] ?? '')));
    $claimUname = trim((string)($claims['preferred_username'] ?? $claims['username'] ?? ''));
    $claimName  = trim((string)($claims['name'] ?? $claimUname ?: 'Pengguna SSO'));
    $claimRoles = $claims['roles'] ?? [];
    if (is_string($claimRoles)) {
        $claimRoles = preg_split('/[\s,;]+/', $claimRoles);
    }

    $user = null;

    // 1. Cari user lokal berdasarkan sso_user_id, email, atau username
    if ($ssoUserId > 0) {
        $st = $pdo->prepare("SELECT * FROM siakad_users WHERE sso_user_id = :suid LIMIT 1");
        $st->execute(['suid' => $ssoUserId]);
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$user && $claimEmail !== '') {
        $st = $pdo->prepare("SELECT * FROM siakad_users WHERE LOWER(email) = :em LIMIT 1");
        $st->execute(['em' => $claimEmail]);
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$user && $claimUname !== '') {
        $st = $pdo->prepare("SELECT * FROM siakad_users WHERE username = :un LIMIT 1");
        $st->execute(['un' => $claimUname]);
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // 2. Auto-provision ke siakad_users jika login SSO valid namun belum pernah masuk SIAKAD (Maksimal 4 role: admin, bendahara, guru_bk, orang_tua)
    $mappedRoles = siakad_parse_roles_csv(implode(',', (array)$claimRoles));
    $rolesCsv = implode(',', $mappedRoles);

    if (!$user) {
        $safeUsername = $claimUname !== '' ? $claimUname : ('sso_' . ($ssoUserId ?: bin2hex(random_bytes(4))));
        $ins = $pdo->prepare("
            INSERT INTO siakad_users (sso_user_id, username, email, full_name, roles_csv, is_active, synced_at)
            VALUES (:suid, :uname, :uemail, :fname, :rcsv, 1, NOW())
        ");
        $ins->execute([
            'suid'   => $ssoUserId > 0 ? $ssoUserId : null,
            'uname'  => $safeUsername,
            'uemail' => $claimEmail !== '' ? $claimEmail : null,
            'fname'  => $claimName,
            'rcsv'   => $rolesCsv,
        ]);
        $newId = (int)$pdo->lastInsertId();
        $stNew = $pdo->prepare("SELECT * FROM siakad_users WHERE id = :nid LIMIT 1");
        $stNew->execute(['nid' => $newId]);
        $user = $stNew->fetch(PDO::FETCH_ASSOC);
    } else {
        // Sinkronkan sso_user_id dan role terbaru bila berubah
        $upd = $pdo->prepare("
            UPDATE siakad_users
            SET sso_user_id = COALESCE(sso_user_id, :suid), full_name = :fname, synced_at = NOW()
            WHERE id = :uid
        ");
        $upd->execute([
            'suid'  => $ssoUserId > 0 ? $ssoUserId : null,
            'fname' => $claimName !== '' ? $claimName : $user['full_name'],
            'uid'   => (int)$user['id'],
        ]);
    }

    establishSiakadSession($pdo, $user, [
        'sso_user_id'   => $ssoUserId,
        'sid'           => (string)($tokenData['sid'] ?? ($claims['sid'] ?? '')),
        'refresh_token' => (string)($tokenData['refresh_token'] ?? ''),
        'access_token'  => (string)($tokenData['access_token'] ?? ''),
    ]);

    if (!empty($claims['active_role']) && hasRole((string)$claims['active_role'])) {
        setActiveRole((string)$claims['active_role']);
    }

    header('Location: ' . BASE_URL . '/gateway');
    exit;
} catch (Throwable $e) {
    error_log('[Ilmuna SIAKAD SSO Callback] ' . $e->getMessage());
    header('Location: ' . BASE_URL . '/login?sso_error=' . urlencode('Login Margo One SSO gagal: ' . $e->getMessage()));
    exit;
}
