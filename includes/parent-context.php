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
        $unameLower = strtolower($uname);
        // Cari semua record siakad_orang_tua yang cocok via id_user, username akun, atau email_gmail
        $stO = $pdo->prepare("
            SELECT DISTINCT o.id
            FROM siakad_orang_tua o
            LEFT JOIN siakad_users u ON u.id = o.id_user
            WHERE o.id_user = :uid
               OR (:em1 != '' AND LOWER(o.email_gmail) = :em2)
               OR (:em3 != '' AND LOWER(u.email) = :em4)
               OR (:un1 != '' AND LOWER(u.username) = :un2)
        ");
        $stO->execute([
            'uid' => $uid,
            'em1' => $email,
            'em2' => $email,
            'em3' => $email,
            'em4' => $email,
            'un1' => $unameLower,
            'un2' => $unameLower,
        ]);
        $ortuIds = array_map('intval', $stO->fetchAll(PDO::FETCH_COLUMN));

        if (!empty($ortuIds)) {
            $ph = implode(',', array_fill(0, count($ortuIds), '?'));
            $stC = $pdo->prepare("
                SELECT DISTINCT s.*, k.nama_kelas, k.tingkat, r.hubungan
                FROM siakad_orang_tua_siswa r
                JOIN siakad_siswa s ON s.id = r.id_siswa
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                WHERE r.id_orang_tua IN ($ph)
                ORDER BY s.nama_lengkap ASC
            ");
            $stC->execute($ortuIds);
            $children = $stC->fetchAll(PDO::FETCH_ASSOC);
        }

        // Jika belum tersinkron ke siakad_orang_tua_siswa, cek langsung ke Ilmuna Learn (tanpa hardcode)
        if (empty($children) && ($email !== '' || $unameLower !== '') && function_exists('getLearnDBConnection')) {
            try {
                $lpdo = getLearnDBConnection();
                if ($lpdo) {
                    $stL = $lpdo->prepare("
                        SELECT DISTINCT ls.id AS learn_siswa_id, ls.nis, ls.nisn, os.hubungan
                        FROM orang_tua o
                        LEFT JOIN users u ON u.id = o.id_user
                        JOIN orang_tua_siswa os ON os.id_orang_tua = o.id
                        JOIN siswa ls ON ls.id = os.id_siswa
                        WHERE (:un1 != '' AND LOWER(u.username) = :un2)
                           OR (:em1 != '' AND (LOWER(o.email_gmail) = :em2 OR LOWER(u.email) = :em3))
                    ");
                    $stL->execute([
                        'un1' => $unameLower,
                        'un2' => $unameLower,
                        'em1' => $email,
                        'em2' => $email,
                        'em3' => $email,
                    ]);
                    $lRows = $stL->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($lRows as $lr) {
                        $stMap = $pdo->prepare("
                            SELECT s.*, k.nama_kelas, k.tingkat
                            FROM siakad_siswa s
                            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                            WHERE s.learn_siswa_id = :lsid OR (s.nis != '' AND s.nis = :nis)
                            LIMIT 1
                        ");
                        $stMap->execute([
                            'lsid' => (int)$lr['learn_siswa_id'],
                            'nis'  => (string)($lr['nis'] ?? ''),
                        ]);
                        $sw = $stMap->fetch(PDO::FETCH_ASSOC);
                        if ($sw) {
                            $sw['hubungan'] = (string)($lr['hubungan'] ?? 'Orang Tua');
                            $children[] = $sw;
                        }
                    }
                }
            } catch (Throwable $e) {}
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
        echo '<a href="' . siakad_e($url) . '" onclick="if(window.siakadLazyLoad){event.preventDefault();window.siakadLazyLoad(this.href,{preserveScroll:true,pushState:true});return false;}" class="siakad-btn siakad-btn-sm ' . ($isAct ? 'siakad-btn-primary' : 'siakad-btn-outline') . '">'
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
