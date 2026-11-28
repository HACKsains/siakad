<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BASE TEMPLATE HEADER & TOPNAV (100% SATU TEMA ILMUNA LEARN)
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    exit;
}

$currentUser = getCurrentUser();
$activeRole  = $GLOBALS['activeRole'] ?? $activeRole ?? getActiveRole();
$userRoles   = getUserRoles();
$pageTitle   = $pageTitle ?? 'Dashboard SIAKAD';

$pdoHdr   = getDBConnection();
$sekolah  = siakad_get_sekolah($pdoHdr);
$namaSekolah = (string)($sekolah['nama_sekolah'] ?? 'Ilmuna Academy');

$user_name  = $currentUser ? ($currentUser['full_name'] ?: $currentUser['username']) : 'Pengguna';
$user_email = $currentUser['email'] ?? '';
$user_foto_url = $currentUser['avatar'] ?? '';

// Generate Inisial
$parts = preg_split('/\s+/', trim($user_name));
$inisial = '';
if (!empty($parts)) {
    $inisial .= mb_substr($parts[0], 0, 1);
    if (isset($parts[1])) $inisial .= mb_substr($parts[1], 0, 1);
}
$inisial = mb_strtoupper($inisial ?: mb_substr($user_name, 0, 2));

$roleMetaMap = siakad_role_meta_map();
$currentRoleMeta = $roleMetaMap[$activeRole] ?? [
    'name'  => ucfirst((string)$activeRole),
    'badge' => 'AKTIF',
    'icon'  => 'solar:user-bold',
    'color' => '#0D7A87',
];
$csrfTokenMeta = siakad_csrf_token();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="csrf-token" content="<?= siakad_e($csrfTokenMeta) ?>">
    <title><?= siakad_e($pageTitle) ?> — <?= siakad_e(APP_NAME) ?></title>

<?= renderFavicon() ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

<?= renderIconifyScript() ?>

    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/lumina-lms.css?v=<?= @filemtime(BASE_PATH . '/assets/css/lumina-lms.css') ?: '1' ?>">
    <script>
        window.ILMUNA_BASE_URL = '<?= BASE_URL ?>';
        window.SIAKAD_CSRF     = '<?= siakad_e($csrfTokenMeta) ?>';
        window.siakadFetch = async function (url, options = {}) {
            const opts = Object.assign({ credentials: 'same-origin' }, options);
            opts.headers = Object.assign({
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': window.SIAKAD_CSRF || ''
            }, options.headers || {});
            const res = await fetch(url, opts);
            const text = await res.text();
            try { return JSON.parse(text); } catch (e) { throw new Error('Respon server tidak valid: ' + text.slice(0, 140)); }
        };
        window.siakadRupiah = function (n) {
            return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
        };
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.getRegistrations().then(function (regs) {
                regs.forEach(function (r) { r.update(); });
            }).catch(function () {});
        }
    </script>
    <script src="<?= BASE_URL ?>/assets/js/alert.js?v=<?= @filemtime(BASE_PATH . '/assets/js/alert.js') ?: '1' ?>"></script>

<?php loadCentralTemplates(['modal', 'calendar', 'table']); ?>

    <style id="ilmuna-base-template-css">
    :root {
        --lumina-navy: #1D3B5E;
        --lumina-navy-rgb: 29, 59, 94;
        --lumina-teal: #0D7A87;
        --lumina-teal-rgb: 13, 122, 135;
        --lumina-sky: #52B2DC;
        --lumina-sky-rgb: 82, 178, 220;
        --lumina-gold: #52B2DC;
        --lumina-amber: #0D7A87;
        --lumina-rose: #1D3B5E;
        --lumina-mint: #0D7A87;
        --lumina-emerald: #0D7A87;
        --lumina-bg-canvas: #F8FAFC;
        --lumina-bg-card: #FFFFFF;
        --lumina-bg-sidebar: rgba(255, 255, 255, 0.96);
        --lumina-bg-topbar: rgba(255, 255, 255, 0.90);
        --lumina-border: #E2E8F0;
        --lumina-border-subtle: #F1F5F9;
        --lumina-text-title: #1D3B5E;
        --lumina-text-body: #1D3B5E;
        --lumina-text-muted: #64748B;
        --lumina-text-light: #94A3B8;
        --lumina-shadow-xs: 0 1px 3px rgba(29, 59, 94, 0.05);
        --lumina-shadow-sm: 0 4px 12px -2px rgba(29, 59, 94, 0.06);
        --lumina-shadow-md: 0 10px 25px -4px rgba(29, 59, 94, 0.08);
        --radius-sm: 10px;
        --radius-md: 14px;
        --radius-lg: 20px;
        --radius-full: 9999px;
    }

    *, *::before, *::after { box-sizing: border-box; }
    iconify-icon { display: inline-block; width: 1em; height: 1em; vertical-align: -0.125em; fill: currentColor; }

    body {
        margin: 0; padding: 0;
        font-family: 'Plus Jakarta Sans', sans-serif;
        background-color: var(--lumina-bg-canvas);
        background-image:
            radial-gradient(at 0% 0%, rgba(82, 178, 220, 0.10) 0px, transparent 48%),
            radial-gradient(at 100% 0%, rgba(13, 122, 135, 0.08) 0px, transparent 45%),
            radial-gradient(at 50% 100%, rgba(29, 59, 94, 0.05) 0px, transparent 55%);
        background-attachment: fixed;
        color: var(--lumina-text-body);
        min-height: 100vh;
        overflow-x: hidden;
        -webkit-font-smoothing: antialiased;
    }

    /* Anti-Download Logo Protection */
    .ilmuna-logo-img, .siakad-anti-dl {
        -webkit-user-drag: none;
        user-select: none;
        -webkit-user-select: none;
        -webkit-touch-callout: none;
        pointer-events: none;
    }

    /* Global Vertical Scrollbar Wajib pada Semua Popup Modal */
    .ilm-modal-body {
        overflow-y: scroll !important;
        max-height: calc(86vh - 150px);
        scrollbar-width: thin;
        scrollbar-color: rgba(13, 122, 135, 0.35) rgba(241, 245, 249, 0.8);
    }
    .ilm-modal-body::-webkit-scrollbar { width: 7px; }
    .ilm-modal-body::-webkit-scrollbar-track { background: #F1F5F9; border-radius: 99px; }
    .ilm-modal-body::-webkit-scrollbar-thumb { background: rgba(13, 122, 135, 0.35); border-radius: 99px; }
    .ilm-modal-body::-webkit-scrollbar-thumb:hover { background: rgba(13, 122, 135, 0.6); }

    .ilmuna-loader-bar {
        position: fixed; top: 0; left: 0; height: 3px; width: 0%;
        background: linear-gradient(90deg, #1D3B5E, #0D7A87, #52B2DC, #0D7A87);
        z-index: 10001; transition: width 0.3s ease, opacity 0.3s ease;
    }
    .ilmuna-mhs { display: flex; flex-direction: column; min-height: 100vh; }

    /* TOPBAR */
    .ilmuna-topnav {
        position: fixed; top: 0; right: 0; left: 265px; height: 68px;
        background: var(--lumina-bg-topbar);
        backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
        border-bottom: 1px solid var(--lumina-border);
        display: flex; align-items: center; justify-content: space-between;
        padding: 0 26px; z-index: 900;
        box-shadow: 0 2px 14px rgba(29, 59, 94, 0.04);
        transition: left 0.3s ease;
    }
    .ilmuna-nav-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
    .ilmuna-logo-brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none !important; flex-shrink: 0; }
    .ilmuna-logo-img { height: 42px; width: auto; max-width: 170px; object-fit: contain; display: block; }
    .siakad-brand-pill {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 4px 11px; border-radius: 999px;
        background: linear-gradient(135deg, rgba(29,59,94,0.08), rgba(13,122,135,0.12));
        border: 1px solid rgba(13,122,135,0.22);
        font-family: 'Outfit', sans-serif; font-size: 11px; font-weight: 800;
        color: var(--lumina-navy); letter-spacing: 0.04em; text-transform: uppercase;
        white-space: nowrap;
    }
    .siakad-school-chip {
        display: inline-flex; align-items: center; gap: 6px;
        font-size: 12px; font-weight: 600; color: var(--lumina-text-muted);
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px;
    }
    .ilmuna-nav-right { display: flex; align-items: center; gap: 12px; }
    .ilmuna-date-chip {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 7px 13px; border-radius: var(--radius-full);
        background: #FFFFFF; border: 1px solid var(--lumina-border);
        color: #475569; font-size: 12px; font-weight: 600;
        box-shadow: var(--lumina-shadow-xs);
    }

    /* USER PILL & DROPDOWN */
    .ilmuna-user-pill-wrap { position: relative; }
    .ilmuna-user-pill {
        display: inline-flex; align-items: center; gap: 10px;
        padding: 5px 14px 5px 6px; border-radius: var(--radius-full);
        background: #FFFFFF; border: 1px solid var(--lumina-border);
        cursor: pointer; transition: all 0.2s ease; box-shadow: var(--lumina-shadow-xs);
    }
    .ilmuna-user-pill:hover { border-color: var(--lumina-teal); box-shadow: 0 4px 14px rgba(13, 122, 135, 0.12); }
    .ilmuna-user-avatar {
        position: relative; width: 34px; height: 34px; border-radius: 50%;
        background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
        border: 1.5px solid rgba(82, 178, 220, 0.4);
        display: flex; align-items: center; justify-content: center;
        font-family: 'Outfit', sans-serif; font-size: 12.5px; font-weight: 700; color: #FFFFFF;
        overflow: hidden; flex-shrink: 0;
    }
    .ilmuna-user-avatar img { width: 100%; height: 100%; object-fit: cover; }
    .ilmuna-user-dot { position: absolute; bottom: 0; right: 0; width: 9px; height: 9px; background: #10B981; border: 2px solid #FFFFFF; border-radius: 50%; }
    .ilmuna-user-name { font-size: 13px; font-weight: 700; color: var(--lumina-text-title); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .ilmuna-user-caret { color: #94A3B8; font-size: 12px; transition: transform 0.2s ease; }
    .ilmuna-user-pill.is-open .ilmuna-user-caret { transform: rotate(180deg); color: var(--lumina-teal); }

    .ilmuna-profile-dropdown {
        position: absolute; top: calc(100% + 12px); right: 0; width: 280px;
        background: #FFFFFF; border: 1px solid var(--lumina-border); border-radius: 20px;
        box-shadow: 0 22px 48px -12px rgba(29, 59, 94, 0.18);
        overflow: hidden; opacity: 0; transform: translateY(-10px) scale(0.96);
        pointer-events: none; transition: all 0.22s cubic-bezier(0.22, 1, 0.36, 1);
        transform-origin: top right; z-index: 1100;
    }
    .ilmuna-profile-dropdown.active { opacity: 1; transform: translateY(0) scale(1); pointer-events: auto; }
    .ilmuna-profile-head {
        padding: 20px 18px 16px; text-align: center;
        border-bottom: 1px solid var(--lumina-border-subtle);
        background: linear-gradient(180deg, rgba(82, 178, 220, 0.08) 0%, rgba(255, 255, 255, 0) 100%);
    }
    .ilmuna-profile-head-avatar {
        width: 56px; height: 56px; border-radius: 16px;
        background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
        color: #FFFFFF; font-family: 'Outfit', sans-serif; font-weight: 700; font-size: 20px;
        display: flex; align-items: center; justify-content: center; margin: 0 auto 10px;
        border: 2px solid #FFFFFF; box-shadow: 0 6px 16px rgba(13, 122, 135, 0.28); overflow: hidden;
    }
    .ilmuna-profile-head-avatar img { width: 100%; height: 100%; object-fit: cover; }
    .ilmuna-profile-head-name { font-family: 'Outfit', sans-serif; font-weight: 700; font-size: 14.5px; color: var(--lumina-text-title); }
    .ilmuna-profile-head-email { font-size: 11.5px; color: var(--lumina-text-muted); margin-top: 2px; }
    .ilmuna-profile-menu { padding: 8px; }
    .ilmuna-profile-item {
        display: flex; align-items: center; gap: 11px; padding: 9px 12px; border-radius: 10px;
        color: var(--lumina-text-body); font-size: 13px; font-weight: 600;
        text-decoration: none !important; cursor: pointer; transition: all 0.18s ease;
        border: none; background: transparent; width: 100%; text-align: left; font-family: inherit;
    }
    .ilmuna-profile-item:hover { background: rgba(13, 122, 135, 0.07); color: var(--lumina-teal); }
    .ilmuna-profile-item.danger { color: #DC2626; }
    .ilmuna-profile-item.danger:hover { background: rgba(239, 68, 68, 0.08); color: #DC2626; }
    .ilmuna-profile-item-icon { color: #64748B; display: flex; align-items: center; }
    .ilmuna-profile-item.danger .ilmuna-profile-item-icon { color: #DC2626; }
    .ilmuna-profile-item-arrow { margin-left: auto; color: #94A3B8; }
    .ilmuna-profile-item-divider { height: 1px; background: var(--lumina-border-subtle); margin: 6px 8px; }
    .ilmuna-profile-footer { padding: 10px 14px; border-top: 1px solid var(--lumina-border-subtle); text-align: center; font-size: 10.5px; color: var(--lumina-text-light); font-weight: 600; background: #F8FAFC; }

    .ilmuna-content-area {
        padding: 24px 26px; padding-top: 90px; padding-bottom: 36px;
        margin-left: 265px; min-height: 100vh; flex: 1;
        animation: fadeIn 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }
    @keyframes fadeIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }

    /* DATA-FIRST SIAKAD SHARED COMPONENTS (Tabs, Filter Bar, Stat Cards, Badges) */
    .siakad-stat-grid {
        display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px;
    }
    .siakad-stat-card {
        background: #FFFFFF; border: 1px solid var(--lumina-border); border-radius: 18px;
        padding: 16px 18px; display: flex; align-items: center; gap: 14px;
        box-shadow: var(--lumina-shadow-xs); transition: transform 0.2s ease, box-shadow 0.2s ease;
        position: relative; overflow: hidden;
    }
    .siakad-stat-card:hover { transform: translateY(-2px); box-shadow: var(--lumina-shadow-md); }
    .siakad-stat-icon {
        width: 46px; height: 46px; border-radius: 14px; flex-shrink: 0;
        display: flex; align-items: center; justify-content: center; font-size: 22px;
    }
    .siakad-stat-icon.navy { background: rgba(29,59,94,0.10); color: #1D3B5E; }
    .siakad-stat-icon.teal { background: rgba(13,122,135,0.12); color: #0D7A87; }
    .siakad-stat-icon.gold { background: rgba(82, 178, 220,0.14); color: #0D7A87; }
    .siakad-stat-icon.emerald { background: rgba(16,185,129,0.14); color: #059669; }
    .siakad-stat-icon.rose { background: rgba(239,68,68,0.12); color: #DC2626; }
    .siakad-stat-label { font-size: 11.5px; font-weight: 600; color: var(--lumina-text-muted); margin-bottom: 3px; }
    .siakad-stat-value { font-family: 'Outfit', sans-serif; font-size: 20px; font-weight: 800; color: var(--lumina-text-title); line-height: 1.15; }
    .siakad-stat-sub { font-size: 11px; color: var(--lumina-text-light); margin-top: 2px; }

    /* Segmented Tabs ala curriculum.php */
    .siakad-tabs {
        display: inline-flex; align-items: center; gap: 6px; padding: 5px;
        background: #FFFFFF; border: 1px solid var(--lumina-border); border-radius: 16px;
        box-shadow: var(--lumina-shadow-xs); margin-bottom: 16px; flex-wrap: wrap;
    }
    .siakad-tab-btn {
        display: inline-flex; align-items: center; gap: 7px; padding: 8px 15px; border-radius: 11px;
        border: none; background: transparent; color: var(--lumina-text-muted);
        font-family: inherit; font-size: 12.5px; font-weight: 700; cursor: pointer;
        text-decoration: none; transition: all 0.2s ease;
    }
    .siakad-tab-btn:hover { background: rgba(13,122,135,0.06); color: var(--lumina-teal); }
    .siakad-tab-btn.is-active {
        background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
        color: #FFFFFF; box-shadow: 0 4px 12px rgba(13,122,135,0.25);
    }

    /* Filter Toolbar ala assessment-access.php */
    .siakad-toolbar {
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
        background: #FFFFFF; border: 1px solid var(--lumina-border); border-radius: 18px;
        padding: 12px 16px; margin-bottom: 16px; box-shadow: var(--lumina-shadow-xs);
    }
    .siakad-toolbar-group { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
    .siakad-input, .siakad-select, .siakad-textarea {
        font-family: inherit; font-size: 13px; color: var(--lumina-text-title);
        background: #FFFFFF; border: 1.5px solid #CBD5E1; border-radius: 11px;
        padding: 8px 12px; outline: none; transition: border-color 0.2s, box-shadow 0.2s;
    }
    .siakad-input:focus, .siakad-select:focus, .siakad-textarea:focus {
        border-color: var(--lumina-teal); box-shadow: 0 0 0 3px rgba(13,122,135,0.12);
    }
    .siakad-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px;
        padding: 8px 15px; border-radius: 11px; font-family: inherit; font-size: 12.5px; font-weight: 700;
        border: 1px solid transparent; cursor: pointer; text-decoration: none; transition: all 0.2s ease;
        white-space: nowrap;
    }
    .siakad-btn-primary { background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%); color: #FFFFFF; box-shadow: 0 4px 12px rgba(13,122,135,0.22); }
    .siakad-btn-primary:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(13,122,135,0.32); }
    .siakad-btn-gold { background: linear-gradient(135deg, #0D7A87 0%, #52B2DC 100%); color: #FFFFFF; box-shadow: 0 4px 12px rgba(82,178,220,0.28); }
    .siakad-btn-gold:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(82,178,220,0.38); }
    .siakad-btn-emerald { background: linear-gradient(135deg, #0D7A87 0%, #1D3B5E 100%); color: #FFFFFF; }
    .siakad-btn-outline { background: #FFFFFF; color: var(--lumina-navy); border-color: #CBD5E1; }
    .siakad-btn-outline:hover { border-color: var(--lumina-teal); color: var(--lumina-teal); background: rgba(13,122,135,0.04); }
    .siakad-btn-danger { background: rgba(29,59,94,0.08); color: #1D3B5E; border-color: rgba(29,59,94,0.22); }
    .siakad-btn-danger:hover { background: #1D3B5E; color: #FFFFFF; }
    .siakad-btn-sm { padding: 6px 11px; font-size: 11.5px; border-radius: 9px; }

    /* Status Badges (Warna Status Jelas: Hijau Lunas/Hadir, Merah Telat/Alpa/Jatuh Tempo, Biru Izin/Proses, Ungu Sakit) */
    .siakad-badge {
        display: inline-flex; align-items: center; gap: 4px;
        padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap;
    }
    .siakad-badge.success { background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
    .siakad-badge.warning { background: #E0F2FE; color: #0284C7; border: 1px solid #7DD3FC; }
    .siakad-badge.danger  { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
    .siakad-badge.purple  { background: #F5F3FF; color: #7C3AED; border: 1px solid #DDD6FE; }
    .siakad-badge.info    { background: rgba(82, 178, 220, 0.16); color: #0D7A87; border: 1px solid rgba(82, 178, 220, 0.35); }
    .siakad-badge.muted   { background: #F1F5F9; color: #475569; border: 1px solid #CBD5E1; }

    /* Data Card with Nusantara Gunungan */
    .siakad-card {
        background: #FFFFFF; border: 1px solid var(--lumina-border); border-radius: 20px;
        padding: 18px 20px; box-shadow: var(--lumina-shadow-xs); position: relative; overflow: hidden;
    }
    .siakad-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .siakad-table { width: 100%; border-collapse: collapse; font-size: 12.8px; }
    .siakad-table th {
        background: #F8FAFC; color: var(--lumina-navy); font-weight: 800; font-size: 11px;
        text-transform: uppercase; letter-spacing: 0.04em; padding: 11px 12px;
        border-bottom: 2px solid #E2E8F0; text-align: left; white-space: nowrap;
    }
    .siakad-table td { padding: 10px 12px; border-bottom: 1px solid #F1F5F9; vertical-align: middle; }
    .siakad-table tbody tr:hover { background: rgba(13,122,135,0.03); }

    /* Form grid helpers */
    .siakad-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .siakad-form-group { display: flex; flex-direction: column; gap: 5px; }
    .siakad-form-group.full { grid-column: 1 / -1; }
    .siakad-form-group label { font-size: 12px; font-weight: 700; color: var(--lumina-navy); }

    @media (max-width: 1100px) {
        .siakad-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 768px) {
        .ilmuna-sidebar { display: none !important; }
        .ilmuna-topnav { left: 0 !important; padding: 0 14px; }
        .ilmuna-logo-img { height: 34px; max-width: 130px; }
        .siakad-school-chip, .ilmuna-date-chip, .ilmuna-user-info, .ilmuna-user-caret { display: none !important; }
        .ilmuna-content-area { margin-left: 0 !important; padding: 12px; padding-top: 78px; padding-bottom: 105px !important; }
        .siakad-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .siakad-stat-card { padding: 12px; gap: 10px; }
        .siakad-stat-value { font-size: 16px; }
        .siakad-form-grid { grid-template-columns: 1fr; }
        .ilmuna-profile-dropdown { position: fixed; top: 74px; right: 12px; width: calc(100vw - 24px); max-width: 310px; }
    }
    @media (max-width: 400px) {
        .siakad-stat-grid { grid-template-columns: 1fr; }
        .siakad-brand-pill { display: none; }
    }
    </style>

    <?php if (!empty($extraCss)): ?><style id="siakad-page-extra-css"><?= $extraCss ?></style><?php endif; ?>
    <?php if (!empty($extraHead)): ?><?= $extraHead ?><?php endif; ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/ilmuna-unified-responsive.css?v=<?= @filemtime(BASE_PATH . '/assets/css/ilmuna-unified-responsive.css') ?: '1' ?>">
</head>
<body>

<div id="ilmunaToastContainer" class="ilmuna-toast-container"></div>
<div id="ilmunaLoaderBar" class="ilmuna-loader-bar"></div>

<div class="ilmuna-mhs">
    <?php require_once BASE_PATH . '/includes/sidebar.php'; ?>

    <header class="ilmuna-topnav">
        <div class="ilmuna-nav-left">
            <a href="<?= BASE_URL ?>/gateway" class="ilmuna-logo-brand" aria-label="Ilmuna SIAKAD">
                <img src="<?= BASE_URL ?>/assets/images/logo-learn.png" alt="Ilmuna SIAKAD" class="ilmuna-logo-img" draggable="false" oncontextmenu="return false">
                <span class="siakad-brand-pill">
                    <iconify-icon icon="solar:buildings-2-bold" width="13"></iconify-icon>
                    SIAKAD
                </span>
            </a>
            <span class="siakad-school-chip" title="<?= siakad_e($namaSekolah) ?>">
                <iconify-icon icon="solar:diploma-bold" width="14" style="color:var(--lumina-gold);flex-shrink:0;"></iconify-icon>
                <span><?= siakad_e($namaSekolah) ?></span>
            </span>
        </div>

        <div class="ilmuna-nav-right">
            <div class="ilmuna-date-chip">
                <iconify-icon icon="solar:calendar-bold" width="14" style="color:var(--lumina-teal);"></iconify-icon>
                <span><?= siakad_tanggal_indo(date('Y-m-d')) ?></span>
            </div>

            <div class="ilmuna-user-pill-wrap" id="ilmunaProfileWrap">
                <div class="ilmuna-user-pill" id="ilmunaUserPill" role="button" tabindex="0" aria-haspopup="true" aria-expanded="false">
                    <div class="ilmuna-user-avatar">
                        <?php if (!empty($user_foto_url)): ?>
                            <img src="<?= siakad_e($user_foto_url) ?>" alt="Avatar">
                        <?php else: ?>
                            <?= siakad_e($inisial) ?>
                        <?php endif; ?>
                        <span class="ilmuna-user-dot"></span>
                    </div>
                    <div class="ilmuna-user-info">
                        <span class="ilmuna-user-name"><?= siakad_e($user_name) ?></span>
                    </div>
                    <iconify-icon icon="solar:alt-arrow-down-bold" width="12" class="ilmuna-user-caret"></iconify-icon>
                </div>

                <div class="ilmuna-profile-dropdown" id="ilmunaProfileDropdown" role="menu">
                    <div class="ilmuna-profile-head">
                        <div class="ilmuna-profile-head-avatar">
                            <?php if (!empty($user_foto_url)): ?>
                                <img src="<?= siakad_e($user_foto_url) ?>" alt="Avatar">
                            <?php else: ?>
                                <?= siakad_e($inisial) ?>
                            <?php endif; ?>
                        </div>
                        <div class="ilmuna-profile-head-name"><?= siakad_e($user_name) ?></div>
                        <div class="ilmuna-profile-head-email"><?= siakad_e($user_email ?: 'Akun Terverifikasi') ?></div>
                    </div>

                    <div class="ilmuna-profile-menu">
                        <button type="button" class="ilmuna-profile-item danger" id="ilmunaLogoutBtn" role="menuitem">
                            <span class="ilmuna-profile-item-icon"><iconify-icon icon="solar:logout-2-bold" width="18"></iconify-icon></span>
                            <span>Keluar (Logout)</span>
                            <iconify-icon icon="solar:alt-arrow-right-bold" width="14" class="ilmuna-profile-item-arrow"></iconify-icon>
                        </button>
                    </div>
                    <div class="ilmuna-profile-footer">Ilmuna SIAKAD · v<?= APP_VERSION ?> · Lumina Gold</div>
                </div>
            </div>
        </div>
    </header>

    <script>
    (function () {
        var wrap = document.getElementById('ilmunaProfileWrap');
        var pill = document.getElementById('ilmunaUserPill');
        var dd   = document.getElementById('ilmunaProfileDropdown');
        var btnL = document.getElementById('ilmunaLogoutBtn');
        if (!wrap || !pill || !dd) return;
        function closeDd() { dd.classList.remove('active'); pill.classList.remove('is-open'); pill.setAttribute('aria-expanded', 'false'); }
        function toggleDd() {
            var open = dd.classList.toggle('active');
            pill.classList.toggle('is-open', open);
            pill.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        pill.addEventListener('click', function (e) { e.stopPropagation(); toggleDd(); });
        document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) closeDd(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDd(); });
        if (btnL) {
            btnL.addEventListener('click', function (e) {
                e.preventDefault(); e.stopPropagation(); closeDd();
                var url = '<?= BASE_URL ?>/logout';
                if (window.Ilmuna && typeof window.Ilmuna.logout === 'function') {
                    window.Ilmuna.logout({ url: url, title: 'Keluar dari SIAKAD?', message: 'Anda akan keluar dari sesi Ilmuna SIAKAD.', confirmText: 'Ya, Keluar', cancelText: 'Batal', type: 'logout' });
                } else {
                    window.location.href = url;
                }
            });
        }
    })();
    </script>

    <main class="ilmuna-content-area">
