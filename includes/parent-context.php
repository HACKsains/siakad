<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — MULTI-ANAK CONTEXT RESOLVER UNTUK PORTAL ORANG TUA / SISWA
 * ==============================================================================
 */
if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/../config.php';
}

function siakad_resolve_parent_children(PDO $pdo, array $user): array {
    $role  = getActiveRole();
    $uid   = (int)$user['id'];
    $email = strtolower(trim((string)($user['email'] ?? '')));
    $uname = trim((string)($user['username'] ?? ''));

    $children = [];

    if ($role === 'orang_tua' || hasRole('orang_tua')) {
        // Cari via id_user atau email_gmail di siakad_orang_tua
        $stO = $pdo->prepare("
            SELECT id FROM siakad_orang_tua
            WHERE id_user = :uid OR (:em != '' AND LOWER(email_gmail) = :em2)
            LIMIT 1
        ");
        $stO->execute(['uid' => $uid, 'em' => $email, 'em2' => $email]);
        $ortuId = (int)$stO->fetchColumn();

        if ($ortuId > 0) {
            $stC = $pdo->prepare("
                SELECT s.*, k.nama_kelas, k.tingkat, r.hubungan
                FROM siakad_orang_tua_siswa r
                JOIN siakad_siswa s ON s.id = r.id_siswa
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                WHERE r.id_orang_tua = :oid
                ORDER BY s.nama_lengkap ASC
            ");
            $stC->execute(['oid' => $ortuId]);
            $children = $stC->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if (empty($children) && ($role === 'siswa' || hasRole('siswa'))) {
        $stS = $pdo->prepare("
            SELECT s.*, k.nama_kelas, k.tingkat, 'Peserta Didik' AS hubungan
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.nis = :un1 OR s.nisn = :un2 OR (:em1 != '' AND LOWER(s.gmail) = :em2)
            LIMIT 1
        ");
        $stS->execute(['un1' => $uname, 'un2' => $uname, 'em1' => $email, 'em2' => $email]);
        $one = $stS->fetch(PDO::FETCH_ASSOC);
        if ($one) $children[] = $one;
    }

    // Fallback preview khusus admin agar admin bisa meninjau Portal Orang Tua
    if (empty($children) && hasRole('admin')) {
        $children = $pdo->query("
            SELECT s.*, k.nama_kelas, k.tingkat, 'Preview Admin' AS hubungan
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.status_siswa = 'Aktif'
            ORDER BY s.nama_lengkap ASC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    $selectedId = (int)($_GET['anak'] ?? $_SESSION['siakad_selected_child_id'] ?? 0);
    $activeChild = null;
    foreach ($children as $ch) {
        if ((int)$ch['id'] === $selectedId) {
            $activeChild = $ch;
            break;
        }
    }
    if (!$activeChild && !empty($children)) {
        $activeChild = $children[0];
    }
    if ($activeChild) {
        $_SESSION['siakad_selected_child_id'] = (int)$activeChild['id'];
    }

    return ['children' => $children, 'active' => $activeChild];
}

function siakad_render_child_switcher(array $children, ?array $activeChild, string $basePageUrl): void {
    if (empty($children)) {
        echo '<div class="siakad-card" style="text-align:center;padding:34px;">'
           . '<iconify-icon icon="solar:users-group-two-rounded-bold-duotone" width="48" style="color:var(--lumina-gold);"></iconify-icon>'
           . '<h3 style="margin:10px 0 6px;color:var(--lumina-navy);">Data Anak Belum Terhubung</h3>'
           . '<p style="font-size:13px;color:var(--lumina-text-muted);">Hubungi Admin Sekolah agar akun Orang Tua Anda ditautkan pada master siswa di Ilmuna Learn lalu disinkronkan ke SIAKAD.</p>'
           . '</div>';
        return;
    }
    $activeId = (int)($activeChild['id'] ?? 0);
    echo '<div class="siakad-toolbar" style="margin-bottom:16px;">';
    echo '<div class="siakad-toolbar-group" style="gap:8px;">';
    echo '<span style="font-size:11.5px;font-weight:800;color:var(--lumina-text-muted);text-transform:uppercase;">Pilih Anak (' . count($children) . '):</span>';
    foreach ($children as $ch) {
        $isAct = ((int)$ch['id'] === $activeId);
        $url   = $basePageUrl . '?anak=' . (int)$ch['id'];
        $chFoto = !empty($ch['foto']) ? ilmuna_resolve_media_url($ch['foto']) : '';
        $avatarHtml = $chFoto !== ''
            ? '<img src="' . siakad_e($chFoto) . '" alt="" loading="lazy" decoding="async" style="width:20px;height:20px;border-radius:50%;object-fit:cover;border:1px solid rgba(255,255,255,0.6);" onerror="this.style.display=\'none\'">'
            : '<iconify-icon icon="solar:user-id-bold" width="15"></iconify-icon>';
        echo '<a href="' . siakad_e($url) . '" class="siakad-btn siakad-btn-sm ' . ($isAct ? 'siakad-btn-primary' : 'siakad-btn-outline') . '">'
           . $avatarHtml . ' '
           . siakad_e($ch['nama_lengkap'])
           . ' <span style="opacity:0.8;font-size:10.5px;">(' . siakad_e($ch['nama_kelas'] ?: '-') . ')</span>'
           . '</a>';
    }
    echo '</div>';
    if ($activeChild) {
        echo '<span class="siakad-badge info">NIS: ' . siakad_e($activeChild['nis']) . ' · NISN: ' . siakad_e($activeChild['nisn']) . '</span>';
    }
    echo '</div>';
}
