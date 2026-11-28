<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — ROLE GATEWAY PORTAL (/gateway)
 * 100% Satu Tema Lumina Gold Identik dengan Ilmuna Learn
 * ==============================================================================
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
requireAuth();

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$user    = getCurrentUser();
$roles   = getUserRoles();
$metaMap = siakad_role_meta_map();

if (isset($_GET['select_role'])) {
    $selected = trim((string)$_GET['select_role']);
    if (isset($metaMap[$selected]) && hasRole($selected)) {
        setActiveRole($selected);
        header('Location: ' . getRoleDashboardUrl($selected));
        exit;
    }
}

$cards = [];
foreach ($roles as $rCode) {
    if (!isset($metaMap[$rCode])) continue;
    $m = $metaMap[$rCode];
    $cards[] = [
        'slug'  => $rCode,
        'nama'  => $m['name'],
        'desc'  => $m['desc'],
        'icon'  => $m['icon'],
        'badge' => $m['badge'],
        'color' => $m['color'],
        'url'   => BASE_URL . '/gateway?select_role=' . urlencode($rCode),
    ];
}

if (count($cards) === 1 && !isset($_GET['force'])) {
    header('Location: ' . $cards[0]['url']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pilih Peran — <?= siakad_e(APP_NAME) ?></title>
    <?= renderFavicon() ?>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <?= renderIconifyScript() ?>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif; background: #F8FAFC; color: #334155;
            min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 18px;
        }
        img { -webkit-user-drag: none; user-select: none; pointer-events: none; }
        .gw-wrap { width: 100%; max-width: 960px; display: flex; flex-direction: column; }
        @media (min-width: 820px) { .gw-wrap { flex-direction: row; align-items: stretch; } }
        .gw-left {
            background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 55%, #152C47 100%);
            border-radius: 28px; padding: 28px; color: #FFF; position: relative; overflow: hidden;
        }
        @media (min-width: 820px) { .gw-left { width: 44%; border-radius: 32px 0 100px 32px; padding: 36px 32px; } }
        .gw-logo { display: inline-flex; align-items: center; gap: 10px; background: #FFF; padding: 10px 16px; border-radius: 14px; margin-bottom: 20px; }
        .gw-logo img { height: 32px; }
        .gw-h1 { font-family: 'Outfit', sans-serif; font-size: 1.75rem; font-weight: 900; margin-bottom: 10px; }
        .gw-p { font-size: 13px; color: rgba(255,255,255,0.88); line-height: 1.6; }
        .gw-right {
            background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 28px; padding: 26px;
            margin-top: -20px; position: relative; z-index: 5; box-shadow: 0 20px 45px rgba(29,59,94,0.12);
        }
        @media (min-width: 820px) { .gw-right { width: 60%; border-radius: 90px 36px 36px 0; margin-top: 0; margin-left: -28px; padding: 34px 40px; } }
        .gw-hi { font-size: 12.5px; font-weight: 700; color: #0D7A87; margin-bottom: 4px; }
        .gw-title { font-family: 'Outfit', sans-serif; font-size: 1.45rem; font-weight: 800; color: #1D3B5E; margin-bottom: 14px; }
        .role-list { display: flex; flex-direction: column; gap: 10px; }
        .role-card {
            display: flex; align-items: center; gap: 14px; padding: 12px 14px; border-radius: 15px;
            border: 1.5px solid #E2E8F0; background: #F8FAFC; text-decoration: none; color: inherit; transition: all 0.22s ease;
        }
        .role-card:hover { border-color: #0D7A87; background: #FFFFFF; transform: translateX(4px); box-shadow: 0 8px 20px rgba(13,122,135,0.12); }
        .role-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: #FFF; flex-shrink: 0; }
        .role-name { font-family: 'Outfit', sans-serif; font-weight: 800; font-size: 14.5px; color: #0F1D2F; }
        .role-desc { font-size: 11.8px; color: #64748B; margin-top: 2px; line-height: 1.4; }
        .role-badge { font-size: 9.5px; font-weight: 800; padding: 2px 8px; border-radius: 99px; background: rgba(13,122,135,0.10); color: #0D7A87; margin-left: 6px; }
        .gw-foot { margin-top: 18px; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
        .gw-link { font-size: 12.5px; font-weight: 700; text-decoration: none; color: #0D7A87; display: inline-flex; align-items: center; gap: 6px; }
        .gw-link.danger { color: #DC2626; }
    </style>
</head>
<body>
    <div class="gw-wrap">
        <div class="gw-left">
            <div class="gw-logo">
                <img src="<?= BASE_URL ?>/assets/images/logo-learn.png" alt="Ilmuna">
                <span style="font-family:Outfit,sans-serif;font-size:11px;font-weight:800;background:#52B2DC;color:#FFF;padding:3px 9px;border-radius:99px;">SIAKAD</span>
            </div>
            <h1 class="gw-h1">Gateway Multi-Peran</h1>
            <p class="gw-p"><?= siakad_e($sekolah['nama_sekolah']) ?> — Pilih panel peran yang ingin Anda buka sekarang. Seluruh data sinkron dengan Ilmuna Learn &amp; Margo One SSO.</p>
            <img src="<?= BASE_URL ?>/assets/img/gunungan.png" alt="" style="position:absolute;right:-20px;bottom:-16px;width:180px;opacity:0.12;">
        </div>
        <div class="gw-right">
            <div class="gw-hi">Assalamu'alaikum, <?= siakad_e($user['full_name']) ?></div>
            <h2 class="gw-title">Pilih Akses Dashboard SIAKAD</h2>
            <?php if (($_GET['error'] ?? '') === 'forbidden'): ?>
                <div style="padding:10px 14px;border-radius:12px;background:#FEF2F2;color:#B91C1C;font-size:12.5px;font-weight:600;margin-bottom:12px;">
                    Akses ditolak: peran aktif tidak memiliki izin untuk halaman tersebut.
                </div>
            <?php endif; ?>
            <div class="role-list">
                <?php foreach ($cards as $c): ?>
                    <a class="role-card" href="<?= siakad_e($c['url']) ?>">
                        <div class="role-icon" style="background: <?= siakad_e($c['color']) ?>;">
                            <iconify-icon icon="<?= siakad_e($c['icon']) ?>" width="22"></iconify-icon>
                        </div>
                        <div style="flex:1;min-width:0;">
                            <div class="role-name"><?= siakad_e($c['nama']) ?> <span class="role-badge"><?= siakad_e($c['badge']) ?></span></div>
                            <div class="role-desc"><?= siakad_e($c['desc']) ?></div>
                        </div>
                        <iconify-icon icon="solar:alt-arrow-right-bold" width="18" style="color:#94A3B8;"></iconify-icon>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="gw-foot">
                <a class="gw-link" href="<?= BASE_URL ?>/scan"><iconify-icon icon="solar:scanner-bold" width="16"></iconify-icon> Buka Kiosk Presensi</a>
                <a class="gw-link danger" href="<?= BASE_URL ?>/logout"><iconify-icon icon="solar:logout-2-bold" width="16"></iconify-icon> Keluar Akun</a>
            </div>
        </div>
    </div>
</body>
</html>
