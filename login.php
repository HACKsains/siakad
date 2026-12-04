<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — LOGIN PAGE (100% SATU TEMA LUMINA GOLD IDENTIK ILMUNA LEARN)
 * ==============================================================================
 * Mendukung:
 *   1. Margo One SSO (1-Klik OAuth2 + PKCE + RS256)
 *   2. Login Lokal (Admin / Bendahara / Wali Kelas / Orang Tua)
 *   3. Pintasan Cepat ke Kiosk Scanner Presensi Gerbang (/scan)
 * ==============================================================================
 */
if (isset($_GET['sso_login']) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/gateway');
    exit;
}

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$csrf    = siakad_csrf_token();
$error   = !empty($_GET['sso_error']) ? trim(strip_tags((string)$_GET['sso_error'])) : null;
$infoMsg = null;

if (($_GET['msg'] ?? '') === 'logged_out') {
    $infoMsg = 'Anda telah berhasil keluar dari sesi Ilmuna SIAKAD.';
} elseif (($_GET['msg'] ?? '') === 'auth_required') {
    $infoMsg = 'Silakan masuk terlebih dahulu untuk mengakses portal SIAKAD.';
}

// Redirect otomatis ke Margo One SSO jika ?sso_login=1 atau ILMUNA_SSO_ENFORCED aktif
$isLocalBypass   = isset($_GET['local']) && $_GET['local'] === '1';
$isJustLoggedOut = (($_GET['msg'] ?? '') === 'logged_out');
$shouldAutoSso   = defined('ILMUNA_SSO_ENFORCED') && ILMUNA_SSO_ENFORCED
    && !$isLocalBypass
    && !$isJustLoggedOut
    && empty($error)
    && $_SERVER['REQUEST_METHOD'] === 'GET';

if ((isset($_GET['sso_login']) || $shouldAutoSso) && defined('ILMUNA_SSO_ENABLED') && ILMUNA_SSO_ENABLED) {
    try {
        require_once __DIR__ . '/sdk/ilmuna-sso-client.php';
        $ssoCfg  = siakad_get_sso_config($pdo);
        $currHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost'));
        $isLocal  = ($currHost === 'localhost' || $currHost === '127.0.0.1');
        $ssoUrl   = ($isLocal && is_dir(dirname(__DIR__) . '/SSO'))
            ? ((strpos(BASE_URL, 'https://') === 0 ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/SSO')
            : $ssoCfg['sso_url'];
        $redirectUri = $isLocal ? (BASE_URL . '/sso-callback.php') : (BASE_URL . '/sso-callback');
        $_SESSION['margo_sso_redirect_uri'] = $redirectUri;
        $_SESSION['margo_sso_resolved_url'] = $ssoUrl;

        $ssoClient = new MargoOneSsoClient([
            'sso_url'         => $ssoUrl,
            'public_key'      => $ssoCfg['public_key'],
            'private_key'     => $ssoCfg['private_key'],
            'sig_mode'        => $ssoCfg['sig_mode'],
            'rsa_private_pem' => $ssoCfg['rsa_private_pem'],
            'redirect_uri'    => $redirectUri,
            'site_host'       => $isLocal ? 'siakad.ilmuna.my.id' : ($currHost ?: APP_DOMAIN),
            'ssl_verify'      => !$isLocal,
        ]);
        header('Location: ' . $ssoClient->buildAuthorizeUrl());
        exit;
    } catch (Throwable $e) {
        $error = 'Gagal memulai Margo One SSO: ' . $e->getMessage();
    }
}

// Proses Login Lokal
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!siakad_verify_csrf($_POST['csrf_token'] ?? '')) {
        $error = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
        $identifier = trim((string)($_POST['identifier'] ?? ''));
        $password   = (string)($_POST['password'] ?? '');
        if ($identifier === '' || $password === '') {
            $error = 'Silakan masukkan username/email dan kata sandi.';
        } else {
            $res = loginUser($identifier, $password);
            if (!empty($res['success'])) {
                header('Location: ' . BASE_URL . '/gateway');
                exit;
            }
            $error = $res['message'] ?? 'Username atau kata sandi salah.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Masuk — <?= siakad_e(APP_NAME) ?></title>
    <?= renderFavicon() ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <?= renderIconifyScript() ?>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        :root { --navy: #1D3B5E; --teal: #0D7A87; --sky: #52B2DC; --gold: #52B2DC; --amber: #0D7A87; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background: #F8FAFC; color: #334155;
            min-height: 100dvh; display: flex; align-items: center; justify-content: center;
            padding: 16px; position: relative; overflow-x: hidden;
        }
        img { -webkit-user-drag: none; user-select: none; pointer-events: none; }
        .glow-orb { position: fixed; border-radius: 50%; filter: blur(110px); pointer-events: none; z-index: 0; width: 460px; height: 460px; }
        .orb-1 { top: -120px; left: -100px; background: rgba(13, 122, 135, 0.14); }
        .orb-2 { bottom: -120px; right: -100px; background: rgba(82, 178, 220, 0.12); }

        .login-wrapper {
            position: relative; z-index: 10; width: 100%; max-width: 960px;
            display: flex; flex-direction: column;
        }
        @media (min-width: 820px) { .login-wrapper { flex-direction: row; align-items: stretch; } }

        .slide-panel {
            background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 55%, #152C47 100%);
            border-radius: 28px; padding: 26px; color: #FFFFFF; position: relative; overflow: hidden;
            display: flex; flex-direction: column; justify-content: space-between;
        }
        @media (min-width: 820px) {
            .slide-panel { width: 46%; border-radius: 32px 0 100px 32px; padding: 36px 32px; }
        }
        .slide-pattern {
            position: absolute; inset: 0; opacity: 0.45; pointer-events: none;
            background-image: radial-gradient(circle, rgba(82, 178, 220, 0.32) 1.5px, transparent 1.5px);
            background-size: 20px 20px;
        }
        .slide-gunungan {
            position: absolute; right: -24px; bottom: -16px; width: 190px; opacity: 0.12; pointer-events: none;
        }
        .slide-glass {
            position: relative; z-index: 2;
            background: rgba(255, 255, 255, 0.10); backdrop-filter: blur(12px);
            border: 1px solid rgba(255, 255, 255, 0.20); border-radius: 20px; padding: 22px;
        }
        .logo-box {
            display: inline-flex; align-items: center; gap: 10px;
            background: rgba(255,255,255,0.97); padding: 10px 16px; border-radius: 14px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.18); margin-bottom: 18px;
        }
        .logo-box img { height: 34px; width: auto; }
        .logo-tag {
            font-family: 'Outfit', sans-serif; font-size: 11px; font-weight: 800;
            background: linear-gradient(135deg, #52B2DC, #0D7A87); color: #FFF;
            padding: 3px 9px; border-radius: 99px; letter-spacing: 0.05em;
        }
        .slide-badge {
            display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 99px;
            background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.28);
            font-size: 10.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; margin-bottom: 12px;
        }
        .slide-badge i { width: 7px; height: 7px; border-radius: 50%; background: #52B2DC; display: inline-block; box-shadow: 0 0 8px #52B2DC; }
        .slide-h1 { font-family: 'Outfit', sans-serif; font-size: 1.85rem; font-weight: 900; line-height: 1.15; margin-bottom: 10px; }
        .slide-h1 span { color: #52B2DC; }
        .slide-desc { font-size: 13px; color: rgba(255,255,255,0.88); line-height: 1.6; }
        .slide-features { position: relative; z-index: 2; margin-top: 18px; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .slide-feat {
            display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 12px;
            background: rgba(255,255,255,0.10); font-size: 11.5px; font-weight: 600;
        }

        .form-panel {
            background: rgba(255, 255, 255, 0.94); backdrop-filter: blur(18px);
            border: 1px solid rgba(226, 232, 240, 0.9); border-radius: 28px;
            padding: 28px 26px; margin-top: -20px; position: relative; z-index: 20;
            box-shadow: 0 18px 45px rgba(29, 59, 94, 0.14);
            display: flex; flex-direction: column; justify-content: center;
        }
        @media (min-width: 820px) {
            .form-panel { width: 58%; border-radius: 90px 36px 36px 0; margin-top: 0; margin-left: -30px; padding: 38px 42px; }
        }
        .form-inner { width: 100%; max-width: 390px; margin: 0 auto; }
        .form-heading { font-family: 'Outfit', sans-serif; font-size: 1.55rem; font-weight: 800; color: var(--navy); margin-bottom: 4px; }
        .form-sub { font-size: 13px; color: #64748B; margin-bottom: 20px; }
        .alert-box {
            padding: 11px 14px; border-radius: 12px; font-size: 12.5px; font-weight: 600;
            margin-bottom: 16px; display: flex; align-items: center; gap: 9px;
        }
        .alert-err { background: #FEF2F2; color: #B91C1C; border: 1px solid #FECACA; }
        .alert-info { background: #F0F9FF; color: #0369A1; border: 1px solid #BAE6FD; }

        .btn-sso {
            width: 100%; display: flex; align-items: center; justify-content: center; gap: 10px;
            padding: 12px 16px; border-radius: 14px; border: 1.5px solid rgba(13,122,135,0.28);
            background: linear-gradient(135deg, rgba(13,122,135,0.08), rgba(82,178,220,0.12));
            color: var(--navy); font-weight: 800; font-size: 13.5px; text-decoration: none;
            transition: all 0.2s ease; margin-bottom: 16px;
        }
        .btn-sso:hover { background: linear-gradient(135deg, #1D3B5E, #0D7A87); color: #FFF; transform: translateY(-1px); box-shadow: 0 8px 20px rgba(13,122,135,0.25); }
        .btn-sso img { height: 22px; width: auto; }

        .divider { display: flex; align-items: center; gap: 10px; color: #94A3B8; font-size: 11.5px; font-weight: 600; margin: 14px 0; }
        .divider::before, .divider::after { content: ""; flex: 1; height: 1px; background: #E2E8F0; }

        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 12px; font-weight: 700; color: var(--navy); margin-bottom: 6px; }
        .input-wrap { position: relative; }
        .input-wrap iconify-icon { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: #64748B; font-size: 18px; }
        .input-wrap input {
            width: 100%; padding: 11px 14px 11px 40px; border-radius: 12px;
            border: 1.5px solid #CBD5E1; font-family: inherit; font-size: 13.5px; color: #0F172A;
            outline: none; transition: border-color 0.2s, box-shadow 0.2s;
        }
        .input-wrap input:focus { border-color: var(--teal); box-shadow: 0 0 0 3px rgba(13,122,135,0.12); }

        .btn-submit {
            width: 100%; padding: 12.5px 18px; border-radius: 14px; border: none;
            background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
            color: #FFFFFF; font-family: 'Outfit', sans-serif; font-size: 14.5px; font-weight: 700;
            cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px;
            box-shadow: 0 8px 20px rgba(13,122,135,0.28); transition: transform 0.2s, box-shadow 0.2s;
        }
        .btn-submit:hover { transform: translateY(-1px); box-shadow: 0 12px 24px rgba(13,122,135,0.36); }

        .kiosk-link {
            margin-top: 16px; display: flex; align-items: center; justify-content: space-between;
            padding: 10px 14px; border-radius: 13px; background: #F0F9FF; border: 1px solid #BAE6FD;
            color: #1D3B5E; font-size: 12px; font-weight: 700; text-decoration: none; transition: all 0.2s;
        }
        .kiosk-link:hover { background: #E0F2FE; transform: translateY(-1px); }
    </style>
</head>
<body>
    <div class="glow-orb orb-1"></div>
    <div class="glow-orb orb-2"></div>

    <div class="login-wrapper">
        <section class="slide-panel">
            <div class="slide-pattern"></div>
            <img src="<?= BASE_URL ?>/assets/img/gunungan.png" alt="" class="slide-gunungan">

            <div class="slide-glass">
                <div class="logo-box">
                    <img src="<?= BASE_URL ?>/assets/images/logo-learn.png" alt="Ilmuna">
                    <span class="logo-tag">SIAKAD</span>
                </div>
                <div class="slide-badge"><i></i> <?= siakad_e($sekolah['nama_sekolah']) ?></div>
                <h1 class="slide-h1">Portal <span>Ilmuna SIAKAD</span></h1>
                <p class="slide-desc">Administrasi akademik terpadu: Pembayaran GSM Bulanan (Cash &amp; Payment Gateway), Absensi Harian Kiosk QR/RFID, Kartu Pelajar B5, dan E-Rapor.</p>
            </div>

            <div class="slide-features">
                <div class="slide-feat"><iconify-icon icon="solar:wallet-money-bold" width="18" style="color:#52B2DC"></iconify-icon> GSM &amp; Mutasi Gmail</div>
                <div class="slide-feat"><iconify-icon icon="solar:scanner-bold" width="18" style="color:#52B2DC"></iconify-icon> Kiosk QR / RFID</div>
                <div class="slide-feat"><iconify-icon icon="solar:diploma-verified-bold" width="18" style="color:#34D399"></iconify-icon> Leger &amp; E-Rapor</div>
                <div class="slide-feat"><iconify-icon icon="solar:refresh-circle-bold" width="18" style="color:#52B2DC"></iconify-icon> 100% Sinkron LMS</div>
            </div>
        </section>

        <section class="form-panel">
            <div class="form-inner">
                <h2 class="form-heading">Selamat Datang</h2>
                <p class="form-sub">Masuk menggunakan Margo One SSO atau akun lokal SIAKAD Anda.</p>

                <?php if ($error): ?>
                    <div class="alert-box alert-err">
                        <iconify-icon icon="solar:danger-circle-bold" width="18"></iconify-icon>
                        <span><?= siakad_e($error) ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($infoMsg): ?>
                    <div class="alert-box alert-info">
                        <iconify-icon icon="solar:info-circle-bold" width="18"></iconify-icon>
                        <span><?= siakad_e($infoMsg) ?></span>
                    </div>
                <?php endif; ?>

                <?php if (defined('ILMUNA_SSO_ENABLED') && ILMUNA_SSO_ENABLED): ?>
                    <a href="<?= BASE_URL ?>/login?sso_login=1" class="btn-sso">
                        <img src="<?= BASE_URL ?>/assets/images/logo-margo-one.png" alt="Margo One">
                        <span>Masuk 1-Klik via Margo One SSO</span>
                    </a>
                    <div class="divider">atau masuk akun lokal</div>
                <?php endif; ?>

                <form method="POST" action="<?= BASE_URL ?>/login" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= siakad_e($csrf) ?>">
                    <div class="field">
                        <label for="identifier">Username / Email</label>
                        <div class="input-wrap">
                            <iconify-icon icon="solar:user-bold"></iconify-icon>
                            <input type="text" id="identifier" name="identifier" required placeholder="Contoh: admin atau email@gmail.com" autofocus>
                        </div>
                    </div>
                    <div class="field">
                        <label for="password">Kata Sandi</label>
                        <div class="input-wrap">
                            <iconify-icon icon="solar:lock-password-bold"></iconify-icon>
                            <input type="password" id="password" name="password" required placeholder="Masukkan kata sandi">
                        </div>
                    </div>
                    <button type="submit" class="btn-submit">
                        <iconify-icon icon="solar:login-3-bold" width="19"></iconify-icon>
                        <span>Masuk ke Ilmuna SIAKAD</span>
                    </button>
                </form>

                <a href="<?= BASE_URL ?>/scan" class="kiosk-link">
                    <span style="display:flex;align-items:center;gap:8px;">
                        <iconify-icon icon="solar:scanner-bold" width="18"></iconify-icon>
                        Buka Kiosk Presensi Gerbang (QR / USB / RFID)
                    </span>
                    <iconify-icon icon="solar:alt-arrow-right-bold" width="16"></iconify-icon>
                </a>
            </div>
        </section>
    </div>
</body>
</html>
