<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PDO SINGLETON & AUTO-MIGRASI 21 TABEL MANDIRI
 * ==============================================================================
 * Database: uofruaju_siakad_ilmuna (InnoDB, utf8mb4, time_zone = +07:00)
 * 100% PDO Native Prepared Statements (ATTR_EMULATE_PREPARES => false)
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/config.php';
}

function getDBConnection(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $errors = [];
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
        $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'";
    }

    // 1. Koneksi utama ke database mandiri uofruaju_siakad_ilmuna
    try {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        $pdo->exec("SET time_zone = '+07:00'");
    } catch (PDOException $e1) {
        $errors[] = 'Primary MySQL: ' . $e1->getMessage();

        // 2. Coba buat database jika kredensial punya izin CREATE DATABASE
        try {
            $tmpPdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            $tmpPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, $options);
            $pdo->exec("SET time_zone = '+07:00'");
        } catch (PDOException $e2) {
            $errors[] = 'Create DB Primary: ' . $e2->getMessage();

            // 3. Fallback Laragon / XAMPP lokal (127.0.0.1 root tanpa password)
            try {
                $localTmp = new PDO('mysql:host=127.0.0.1;port=' . DB_PORT . ';charset=' . DB_CHARSET, 'root', '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 3,
                ]);
                // Gunakan database lokal yang sudah memiliki data (uofruaju_siakad_ilmuna atau DB_NAME)
                $localDbName = DB_NAME;
                $hasLegacyLocal = (bool)$localTmp->query("SHOW DATABASES LIKE 'uofruaju_siakad_ilmuna'")->fetchColumn();
                $hasTargetLocal = (bool)$localTmp->query("SHOW DATABASES LIKE '" . addslashes(DB_NAME) . "'")->fetchColumn();
                if ($hasLegacyLocal && !$hasTargetLocal) {
                    $localDbName = 'uofruaju_siakad_ilmuna';
                } else {
                    $localTmp->exec("CREATE DATABASE IF NOT EXISTS `" . $localDbName . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                }
                $pdo = new PDO('mysql:host=127.0.0.1;port=' . DB_PORT . ';dbname=' . $localDbName . ';charset=' . DB_CHARSET, 'root', '', $options);
                $pdo->exec("SET time_zone = '+07:00'");
            } catch (PDOException $e3) {
                $errors[] = 'Local Laragon MySQL: ' . $e3->getMessage();
                throw new RuntimeException('Koneksi Database Ilmuna SIAKAD gagal: ' . implode(' | ', $errors));
            }
        }
    }

    autoInitializeSiakadDatabase($pdo);
    return $pdo;
}

/**
 * Koneksi READ-ONLY opsional langsung ke DB Ilmuna Learn (jika satu server / Laragon)
 */
function getLearnDBConnection(): ?PDO {
    static $learnPdo = false;
    if ($learnPdo !== false) {
        return $learnPdo;
    }
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $candidates = [
        [DB_HOST, LEARN_DB_USER, LEARN_DB_PASS],
        ['127.0.0.1', 'root', ''],
    ];
    foreach ($candidates as [$host, $user, $pass]) {
        try {
            $dsn = 'mysql:host=' . $host . ';port=' . DB_PORT . ';dbname=' . LEARN_DB_NAME . ';charset=' . DB_CHARSET;
            $learnPdo = new PDO($dsn, $user, $pass, $options);
            $learnPdo->exec("SET time_zone = '+07:00'");
            return $learnPdo;
        } catch (Throwable $e) {}
    }
    $learnPdo = null;
    return null;
}

/**
 * Auto-migrasi idempoten 21 tabel resmi SIAKAD dari DATABASE_SCHEMA.sql + seed default
 */
function autoInitializeSiakadDatabase(PDO $pdo, bool $force = false): void {
    static $checked = false;
    if ($checked && !$force) {
        return;
    }
    $checked = true;

    try {
        $hasTables = (bool)$pdo->query("SHOW TABLES LIKE 'siakad_sync_logs'")->fetchColumn();
        if (!$hasTables || $force) {
            runSiakadDatabaseMigration($pdo);
        }

        // Pastikan seed minimal tersedia (Admin default & Sekolah default)
        $userCnt = (int)$pdo->query("SELECT COUNT(*) FROM siakad_users")->fetchColumn();
        if ($userCnt === 0) {
            $defaultPass = password_hash('admin123', PASSWORD_DEFAULT);
            $st = $pdo->prepare("
                INSERT IGNORE INTO siakad_users
                (username, email, full_name, password_hash, roles_csv, is_active)
                VALUES (:uname, :uemail, :fname, :phash, :roles, 1)
            ");
            $st->execute([
                'uname'  => 'admin',
                'uemail' => 'admin@ilmuna.my.id',
                'fname'  => 'Administrator SIAKAD',
                'phash'  => $defaultPass,
                'roles'  => 'admin,bendahara',
            ]);
        }

        // Pastikan akun pemilik syahriel.andika28@gmail.com tersedia di server
        $ownerHash = '$2y$10$nJ9DdJDa3ZXd4YE.n1cyvuvhf.//5XybJXxulxxrHkC9BhJiqdwbW';
        $stOwner = $pdo->prepare("SELECT id, password_hash, roles_csv, is_active FROM siakad_users WHERE username = :uname OR email = :uemail LIMIT 1");
        $stOwner->execute(['uname' => 'syahriel.andika28@gmail.com', 'uemail' => 'syahriel.andika28@gmail.com']);
        $ownerRow = $stOwner->fetch(PDO::FETCH_ASSOC);
        if (!$ownerRow) {
            $pdo->prepare("
                INSERT IGNORE INTO siakad_users
                (username, email, full_name, password_hash, roles_csv, is_active)
                VALUES (:uname, :uemail, :fname, :phash, :roles, 1)
            ")->execute([
                'uname'  => 'syahriel.andika28@gmail.com',
                'uemail' => 'syahriel.andika28@gmail.com',
                'fname'  => 'Syahriel Andika',
                'phash'  => $ownerHash,
                'roles'  => 'admin,bendahara,orang_tua',
            ]);
        } elseif (empty($ownerRow['password_hash']) || !(int)$ownerRow['is_active'] || strpos((string)($ownerRow['roles_csv'] ?? ''), 'orang_tua') === false) {
            $pdo->prepare("UPDATE siakad_users SET password_hash = COALESCE(NULLIF(password_hash, ''), :phash), roles_csv = 'admin,bendahara,orang_tua', is_active = 1 WHERE id = :id")
                ->execute(['phash' => $ownerHash, 'id' => (int)$ownerRow['id']]);
        }

        $sekCnt = (int)$pdo->query("SELECT COUNT(*) FROM siakad_sekolah")->fetchColumn();
        if ($sekCnt === 0) {
            $pdo->exec("
                INSERT IGNORE INTO siakad_sekolah
                (id, learn_sekolah_id, nama_sekolah, tahun_pelajaran_aktif, semester_aktif)
                VALUES (1, 1, 'Ilmuna Academy', '2026/2027', 'Ganjil')
            ");
        }
    } catch (Throwable $e) {
        error_log('[Ilmuna SIAKAD AutoInit] ' . $e->getMessage());
    }
}

/**
 * Jalankan DATABASE_SCHEMA.sql statement-by-statement
 */
function runSiakadDatabaseMigration(PDO $pdo): bool {
    $schemaPath = BASE_PATH . '/DATABASE_SCHEMA.sql';
    if (!file_exists($schemaPath)) {
        return false;
    }
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        return false;
    }

    // Hapus komentar baris "-- ..."
    $lines = preg_split('/\R/', $sql);
    $clean = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || strpos($trimmed, '--') === 0) {
            continue;
        }
        $clean[] = $line;
    }
    $cleanSql = implode("\n", $clean);
    $statements = preg_split('/;\s*(?:\r?\n|$)/', $cleanSql);

    foreach ($statements as $stmt) {
        $stmt = trim((string)$stmt);
        if ($stmt === '') continue;
        $pdo->exec($stmt);
    }

    return true;
}
