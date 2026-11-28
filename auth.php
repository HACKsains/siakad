<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — AUTHENTICATION, MULTI-ROLE RBAC & MARGO ONE SSO MIDDLEWARE
 * ==============================================================================
 * Role resmi SIAKAD (Maksimal 4 Peran):
 *   1. admin      (Administrator SIAKAD)
 *   2. bendahara  (Bendahara GSM)
 *   3. guru_bk    (Guru BK / Bimbingan Konseling)
 *   4. orang_tua  (Portal Orang Tua / Wali)
 * 100% parameter PDO unik (anti SQLSTATE[HY093])
 * ==============================================================================
 */

require_once __DIR__ . '/config.php';

/**
 * Metadata tampilan 4 role resmi SIAKAD (Maksimal 4 Peran)
 */
function siakad_role_meta_map(): array {
    return [
        'admin' => [
            'name'    => 'Administrator SIAKAD',
            'badge'   => 'ADMINISTRATOR',
            'desc'    => 'Kelola GSM bulanan, absensi kiosk, kartu pelajar, RFID, E-Rapor & sinkron LMS',
            'icon'    => 'solar:widget-5-bold',
            'color'   => '#1D3B5E',
            'variant' => 'dash-admin',
        ],
        'bendahara' => [
            'name'    => 'Bendahara GSM',
            'badge'   => 'KEUANGAN GSM',
            'desc'    => 'Kelola tarif GSM, pantau matriks pembayaran, catat bayar tunai & mutasi kas',
            'icon'    => 'solar:wallet-money-bold',
            'color'   => '#0D7A87',
            'variant' => 'ketua',
        ],
        'guru_bk' => [
            'name'    => 'Guru BK',
            'badge'   => 'BIMBINGAN KONSELING',
            'desc'    => 'Monitoring kedisiplinan, keterlambatan, perizinan LMS & absensi harian siswa',
            'icon'    => 'solar:shield-warning-bold',
            'color'   => '#52B2DC',
            'variant' => 'ketua',
        ],
        'orang_tua' => [
            'name'    => 'Portal Orang Tua / Wali',
            'badge'   => 'ORANG TUA (MULTI-ANAK)',
            'desc'    => 'Bayar GSM online, pantau mutasi & kuitansi, absensi harian, dan E-Rapor anak',
            'icon'    => 'solar:users-group-two-rounded-bold',
            'color'   => '#059669',
            'variant' => 'siswa',
        ],
    ];
}

function isLoggedIn(): bool {
    if (empty($_SESSION['siakad_user_id'])) {
        return false;
    }

    static $sloChecked = false;
    if (!$sloChecked) {
        $sloChecked = true;
        if (siakad_is_session_revoked_by_sso()) {
            logoutUser();
            return false;
        }
    }

    return true;
}

/**
 * Verifikasi Global Single Logout (SLO) Margo One SSO
 */
function siakad_is_session_revoked_by_sso(): bool {
    $ssoUid  = (int)($_SESSION['margo_sso_user_id'] ?? 0);
    $sid     = (int)($_SESSION['margo_sso_sid'] ?? 0);
    $loginTs = (int)($_SESSION['login_timestamp'] ?? 0);
    if ($ssoUid <= 0 && $sid <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();
        $prefixes = ['', '`uofruaju_margo-one`.', '`uofruaju_margo_one`.'];

        if ($sid > 0) {
            foreach ($prefixes as $pfx) {
                try {
                    $stS = $pdo->prepare("SELECT revoked_at, expires_at FROM {$pfx}`sso_sessions` WHERE id = :sid_chk LIMIT 1");
                    $stS->execute(['sid_chk' => $sid]);
                    $row = $stS->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        if (!empty($row['revoked_at']) || (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) <= time())) {
                            return true;
                        }
                        return false;
                    }
                } catch (Throwable $e) {}
            }
        }

        foreach ($prefixes as $pfx) {
            try {
                if ($sid > 0) {
                    $st = $pdo->prepare("SELECT id FROM {$pfx}`margo_slo_revocations` WHERE sso_session_id = :sid_rev LIMIT 1");
                    $st->execute(['sid_rev' => $sid]);
                    if ($st->fetchColumn()) return true;
                }
                if ($ssoUid > 0 && $loginTs > 0) {
                    $stU = $pdo->prepare("SELECT id FROM {$pfx}`margo_slo_revocations` WHERE user_id = :uid_rev AND UNIX_TIMESTAMP(revoked_at) > :ts_rev LIMIT 1");
                    $stU->execute(['uid_rev' => $ssoUid, 'ts_rev' => $loginTs]);
                    if ($stU->fetchColumn()) return true;
                }
            } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {
        return false;
    }
    return false;
}

function getCurrentUser(): ?array {
    if (!isLoggedIn()) return null;
    return [
        'id'            => (int)$_SESSION['siakad_user_id'],
        'sso_user_id'   => $_SESSION['margo_sso_user_id'] ?? null,
        'learn_user_id' => $_SESSION['siakad_learn_user_id'] ?? null,
        'username'      => (string)($_SESSION['user_username'] ?? ''),
        'full_name'     => (string)($_SESSION['user_name'] ?? ''),
        'email'         => (string)($_SESSION['user_email'] ?? ''),
        'avatar'        => $_SESSION['user_avatar'] ?? null,
        'roles'         => $_SESSION['user_roles'] ?? [],
        'active_role'   => $_SESSION['active_role'] ?? null,
    ];
}

function getUserRoles(): array {
    $raw = is_array($_SESSION['user_roles'] ?? null) ? $_SESSION['user_roles'] : [];
    // Normalisasi sesi aktif agar selalu murni maksimal 4 role SIAKAD: admin, bendahara, guru_bk, orang_tua
    $normalized = siakad_parse_roles_csv(implode(',', $raw));
    $_SESSION['user_roles'] = $normalized;
    if (empty($_SESSION['active_role']) || !in_array($_SESSION['active_role'], $normalized, true)) {
        $_SESSION['active_role'] = $normalized[0] ?? 'orang_tua';
    }
    return $normalized;
}

function hasRole(string $roleCode): bool {
    return in_array($roleCode, getUserRoles(), true);
}

function setActiveRole(string $roleCode): bool {
    if (!hasRole($roleCode)) return false;
    $_SESSION['active_role'] = $roleCode;
    return true;
}

function getActiveRole(): ?string {
    $sessRole = (string)($_SESSION['active_role'] ?? '');
    if ($sessRole !== '' && hasRole($sessRole)) {
        return $sessRole;
    }
    if (!empty($GLOBALS['activeRole']) && hasRole((string)$GLOBALS['activeRole'])) {
        return (string)$GLOBALS['activeRole'];
    }
    return $_SESSION['primary_role'] ?? (getUserRoles()[0] ?? null);
}

function getRoleDashboardUrl(string $roleCode): string {
    switch ($roleCode) {
        case 'admin':
            return BASE_URL . '/dashboard/admin';
        case 'bendahara':
            return BASE_URL . '/dashboard/admin/gsm-monitoring';
        case 'guru_bk':
            return BASE_URL . '/dashboard/admin/bk-kedisiplinan';
        case 'orang_tua':
            return BASE_URL . '/dashboard/orang-tua';
        default:
            return BASE_URL . '/gateway';
    }
}

/**
 * Parse roles_csv -> array unik maksimal 4 role resmi SIAKAD:
 *   admin | bendahara | guru_bk | orang_tua
 */
function siakad_parse_roles_csv(string $csv): array {
    $parts = preg_split('/[\s,;]+/', strtolower(trim($csv)));
    $has   = [];
    if (is_array($parts)) {
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') continue;
            if ($p === 'admin' || $p === 'superadmin') {
                $has['admin'] = true;
            } elseif ($p === 'bendahara') {
                $has['bendahara'] = true;
            } elseif ($p === 'guru_bk' || $p === 'guru' || $p === 'wali_kelas') {
                $has['guru_bk'] = true;
            } elseif ($p === 'orang_tua' || $p === 'wali' || $p === 'siswa' || $p === 'ketua_kelas') {
                $has['orang_tua'] = true;
            }
        }
    }

    // Urutan standar maksimal 4 peran di SIAKAD
    $order = ['admin', 'bendahara', 'guru_bk', 'orang_tua'];
    $out   = [];
    foreach ($order as $r) {
        if (!empty($has[$r])) {
            $out[] = $r;
        }
    }
    return $out ?: ['orang_tua'];
}

/**
 * Login lokal ke siakad_users (100% parameter unik anti HY093)
 */
function loginUser(string $identifier, string $password): array {
    $pdo = getDBConnection();
    $cleanId = trim($identifier);

    $st = $pdo->prepare("
        SELECT * FROM siakad_users
        WHERE (username = :uname OR LOWER(email) = :uemail) AND is_active = 1
        LIMIT 1
    ");
    $st->execute([
        'uname'  => $cleanId,
        'uemail' => strtolower($cleanId),
    ]);
    $user = $st->fetch(PDO::FETCH_ASSOC);

    if (!$user || empty($user['password_hash']) || !password_verify($password, (string)$user['password_hash'])) {
        return ['success' => false, 'message' => 'Username, email, atau kata sandi yang Anda masukkan salah.'];
    }

    return establishSiakadSession($pdo, $user);
}

/**
 * Inisialisasi session untuk akun siakad_users
 */
function establishSiakadSession(PDO $pdo, array $user, array $ssoMeta = []): array {
    $roles = siakad_parse_roles_csv((string)($user['roles_csv'] ?? 'siswa'));

    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }

    // Update last_login_at
    try {
        $upd = $pdo->prepare("UPDATE siakad_users SET last_login_at = NOW() WHERE id = :uid");
        $upd->execute(['uid' => (int)$user['id']]);
    } catch (Throwable $e) {}

    $avatarRaw = trim((string)($user['avatar'] ?? ''));
    $avatarUrl = $avatarRaw !== '' ? ilmuna_resolve_media_url($avatarRaw) : null;

    $_SESSION['siakad_user_id']       = (int)$user['id'];
    $_SESSION['user_id']              = (int)$user['id'];
    $_SESSION['siakad_learn_user_id'] = !empty($user['learn_user_id']) ? (int)$user['learn_user_id'] : null;
    $_SESSION['margo_sso_user_id']    = !empty($ssoMeta['sso_user_id']) ? (int)$ssoMeta['sso_user_id'] : (!empty($user['sso_user_id']) ? (int)$user['sso_user_id'] : null);
    $_SESSION['user_username']        = (string)$user['username'];
    $_SESSION['user_name']            = (string)($user['full_name'] ?: $user['username']);
    $_SESSION['user_email']           = (string)($user['email'] ?? '');
    $_SESSION['user_avatar']          = $avatarUrl;
    $_SESSION['user_roles']           = $roles;
    $_SESSION['primary_role']         = $roles[0];
    $_SESSION['active_role']          = $roles[0];
    $_SESSION['login_timestamp']      = time();

    if (!empty($ssoMeta)) {
        $_SESSION['margo_sso_authenticated'] = true;
        $_SESSION['margo_sso_sid']           = (string)($ssoMeta['sid'] ?? '');
        $_SESSION['margo_sso_refresh_token'] = (string)($ssoMeta['refresh_token'] ?? '');
        $_SESSION['margo_sso_access_token']  = (string)($ssoMeta['access_token'] ?? '');
    }

    return [
        'success'      => true,
        'roles'        => $roles,
        'roles_count'  => count($roles),
        'primary_role' => $roles[0],
    ];
}

function logoutUser(): void {
    if (session_status() === PHP_SESSION_NONE && !headers_sent() && php_sapi_name() !== 'cli') {
        session_start();
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function requireAuth(): void {
    if (!isLoggedIn()) {
        if (siakad_is_ajax()) {
            siakad_json(['success' => false, 'message' => 'Sesi login telah berakhir. Silakan masuk kembali.'], 401);
        }
        header('Location: ' . BASE_URL . '/login?msg=auth_required');
        exit;
    }
}

function requireRole($requiredRole): void {
    requireAuth();
    $allowed  = is_array($requiredRole) ? $requiredRole : [$requiredRole];
    $sessRole = (string)($_SESSION['active_role'] ?? '');
    $matched  = null;

    // 1. Prioritaskan peran yang sedang dipilih pengguna di Gateway ($_SESSION['active_role'])
    if ($sessRole !== '' && in_array($sessRole, $allowed, true) && hasRole($sessRole)) {
        $matched = $sessRole;
    } else {
        // 2. Jika active_role belum di-set, cek peran yang dimiliki pengguna
        foreach ($allowed as $r) {
            if (hasRole($r)) {
                // Jika pengguna sedang secara eksplisit berada di mode bendahara atau guru_bk,
                // jangan izinkan halaman diluar tupoksi peran aktif tersebut kecuali pengguna pindah peran di Gateway!
                if ($sessRole !== '' && in_array($sessRole, ['bendahara', 'guru_bk', 'orang_tua'], true) && !in_array($sessRole, $allowed, true)) {
                    $matched = null;
                    break;
                }
                $matched = $r;
                break;
            }
        }
    }

    if ($matched === null) {
        if (siakad_is_ajax()) {
            siakad_json(['success' => false, 'message' => 'Akses ditolak untuk peran aktif Anda saat ini (' . ($sessRole ?: '-') . '). Silakan pindah peran melalui Gateway.'], 403);
        }
        header('Location: ' . BASE_URL . '/gateway?error=forbidden');
        exit;
    }
    $GLOBALS['activeRole']   = $matched;
    $_SESSION['active_role'] = $matched;
}

function siakad_csrf_token(): string {
    if (empty($_SESSION['siakad_csrf_token']) || !is_string($_SESSION['siakad_csrf_token'])) {
        $_SESSION['siakad_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['siakad_csrf_token'];
}

function siakad_verify_csrf(?string $token = null): bool {
    $provided = $token ?? ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    return is_string($provided) && $provided !== '' && isset($_SESSION['siakad_csrf_token'])
        && hash_equals($_SESSION['siakad_csrf_token'], $provided);
}
