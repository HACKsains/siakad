<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — KIOSK ATTENDANCE SCANNER API (QR / USB / RFID / ACS ACR122U)
 * ==============================================================================
 * Endpoints:
 *   GET  ?action=state             -> Config 6 batas waktu, mode aktif, stat hari ini, feed terbaru
 *   POST action=lookup             -> Lookup siswa (NISN / NIS / RFID UID), cek duplikasi & keterlambatan
 *   POST action=submit             -> Simpan absensi_harian + update rfid_mappings.last_used_at
 *   POST action=verify_logout_pin  -> Verifikasi PIN/Password sebelum keluar kiosk
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once BASE_PATH . '/utils/time-utils.php';
require_once BASE_PATH . '/utils/card-token-utils.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$pdo = getDBConnection();

function siakad_get_waktu_config(PDO $pdo): array {
    return getKioskTimeConfig();
}

function siakad_resolve_kiosk_mode(array $cfg, ?string $nowTime = null): array {
    return resolveKioskTimeMode($nowTime);
}

function siakad_kiosk_stats_and_feed(PDO $pdo): array {
    $today = date('Y-m-d');
    $totalSiswa = (int)$pdo->query("SELECT COUNT(*) FROM siakad_siswa WHERE status_siswa = 'Aktif'")->fetchColumn();
    $stS = $pdo->prepare("
        SELECT
            SUM(CASE WHEN jam_masuk IS NOT NULL THEN 1 ELSE 0 END) AS checkin,
            SUM(CASE WHEN jam_pulang IS NOT NULL THEN 1 ELSE 0 END) AS checkout,
            SUM(CASE WHEN status = 'T' THEN 1 ELSE 0 END) AS terlambat
        FROM absensi_harian WHERE tanggal = :tgl
    ");
    $stS->execute(['tgl' => $today]);
    $stRow = $stS->fetch(PDO::FETCH_ASSOC) ?: [];

    $stFeed = $pdo->prepare("
        SELECT a.id, a.id_siswa, a.status, a.jam_masuk, a.jam_pulang, a.durasi_terlambat_menit,
               a.surat_terlambat_dicetak, a.metode, a.updated_at,
               s.nama_lengkap, s.nis, s.nisn, s.foto, k.nama_kelas
        FROM absensi_harian a
        JOIN siakad_siswa s ON s.id = a.id_siswa
        LEFT JOIN siakad_kelas k ON k.id = a.id_kelas
        WHERE a.tanggal = :tgl
        ORDER BY a.updated_at DESC
        LIMIT 15
    ");
    $stFeed->execute(['tgl' => $today]);
    $feed = $stFeed->fetchAll(PDO::FETCH_ASSOC);
    foreach ($feed as &$fr) {
        $fr['foto_url'] = !empty($fr['foto']) ? ilmuna_resolve_media_url($fr['foto']) : '';
    }
    unset($fr);

    return [
        'stats' => [
            'checkin'     => (int)($stRow['checkin'] ?? 0),
            'checkout'    => (int)($stRow['checkout'] ?? 0),
            'terlambat'   => (int)($stRow['terlambat'] ?? 0),
            'total_siswa' => $totalSiswa,
        ],
        'recent' => $feed,
    ];
}

function siakad_find_student_by_code(PDO $pdo, string $rawCode, string $metode = 'QR Kamera'): ?array {
    $code = trim($rawCode);
    if ($code === '') return null;

    $cleanUpper = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

    // 1. Cocokkan Token Hash+Salt (NISN + NIS + SALT) pada tabel rfid_mappings aktif
    if ($cleanUpper !== '') {
        $stR = $pdo->prepare("
            SELECT s.*, k.nama_kelas, rm.id AS rfid_mapping_id
            FROM rfid_mappings rm
            JOIN siakad_siswa s ON s.id = rm.id_siswa
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.status_siswa = 'Aktif' AND rm.is_active = 1 AND UPPER(rm.rfid_number) = :rc
            LIMIT 1
        ");
        $stR->execute(['rc' => $cleanUpper]);
        $rRow = $stR->fetch(PDO::FETCH_ASSOC);
        if ($rRow && siakad_verify_student_card_token($cleanUpper, $rRow['nisn'] ?? '', $rRow['nis'] ?? '')) {
            return $rRow;
        }

        // 2. Cocokkan dengan kolom siakad_siswa.rfid_uid yang sudah diverifikasi hash+salt
        $stUid = $pdo->prepare("
            SELECT s.*, k.nama_kelas
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.status_siswa = 'Aktif' AND UPPER(s.rfid_uid) = :ruid
            LIMIT 1
        ");
        $stUid->execute(['ruid' => $cleanUpper]);
        $uRow = $stUid->fetch(PDO::FETCH_ASSOC);
        if ($uRow && siakad_verify_student_card_token($cleanUpper, $uRow['nisn'] ?? '', $uRow['nis'] ?? '')) {
            return $uRow;
        }

        // 3. Verifikasi Kriptografis Constant-Time Token Hash+Salt (NISN + NIS + SALT) terhadap seluruh siswa aktif
        //    (Menjamin QR Code & RFID Card yang membawa hash+salt cocok 100% dengan data siswa di database!)
        if (strlen($cleanUpper) === 16 || strlen($cleanUpper) === 64) {
            $allActive = $pdo->query("
                SELECT s.*, k.nama_kelas
                FROM siakad_siswa s
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                WHERE s.status_siswa = 'Aktif'
            ")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($allActive as $sw) {
                if (siakad_verify_student_card_token($cleanUpper, $sw['nisn'] ?? '', $sw['nis'] ?? '')) {
                    return $sw;
                }
            }
        }
    }

    // 4. Input Piket Manual: izinkan pencarian langsung menggunakan NIS / NISN oleh petugas piket
    if ($metode === 'Piket') {
        $stP = $pdo->prepare("
            SELECT s.*, k.nama_kelas
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.status_siswa = 'Aktif' AND (s.nisn = :c1 OR s.nis = :c2)
            LIMIT 1
        ");
        $stP->execute(['c1' => $code, 'c2' => $code]);
        $pRow = $stP->fetch(PDO::FETCH_ASSOC);
        if ($pRow) return $pRow;
    }

    return null;
}

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'state'));
$cfg    = siakad_get_waktu_config($pdo);

// 1. STATE (Config + Mode + Holiday Kalender Pendidikan Learn + Stats + Feed)
if ($action === 'state') {
    $today       = date('Y-m-d');
    $holidayInfo = siakad_is_holiday_date($today);
    $hijriToday  = siakad_get_tanggal_hijriyah($today, 'full');
    $modeInfo    = siakad_resolve_kiosk_mode($cfg);

    if ($holidayInfo) {
        $modeInfo['mode']       = 'LIBUR';
        $modeInfo['is_holiday'] = true;
        $modeInfo['label']      = 'HARI LIBUR / TANGGAL MERAH (' . $holidayInfo['status_hari'] . ': ' . $holidayInfo['keterangan'] . ')';
    } else {
        $modeInfo['is_holiday'] = false;
    }

    $live   = siakad_kiosk_stats_and_feed($pdo);
    $pubCfg = $cfg;
    unset($pubCfg['kiosk_logout_pin'], $pubCfg['kiosk_logout_pin_hash']);
    siakad_json([
        'success'      => true,
        'server_time'  => date('Y-m-d H:i:s'),
        'hijri_date'   => $hijriToday,
        'is_holiday'   => $holidayInfo !== null,
        'holiday_info' => $holidayInfo,
        'config'       => $pubCfg,
        'mode_info'    => $modeInfo,
        'stats'        => $live['stats'],
        'recent'       => $live['recent'],
    ]);
}

// 2. VERIFY LOGOUT PIN
if ($action === 'verify_logout_pin' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pin = trim((string)($_POST['pin'] ?? ''));
    $ok  = verifyKioskLogoutPin($pin);
    siakad_json(['success' => $ok, 'message' => $ok ? 'PIN valid. Mengalihkan keluar kiosk...' : 'PIN/Password logout kiosk salah!']);
}

// 3. LOOKUP / SUBMIT PRESENSI (100% MODE OTOMATIS BERDASARKAN 6 BATAS WAKTU DI KODE PHP)
if (in_array($action, ['lookup', 'submit'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawCode     = trim((string)($_POST['code'] ?? ''));
    $metode      = trim((string)($_POST['metode'] ?? 'QR Kamera'));
    $slipPrinted = !empty($_POST['late_slip_printed']) ? 1 : 0;
    $deviceInfo  = trim((string)($_POST['device_info'] ?? 'Kiosk Web'));
    $lat         = isset($_POST['latitude']) && $_POST['latitude'] !== '' ? (float)$_POST['latitude'] : null;
    $lng         = isset($_POST['longitude']) && $_POST['longitude'] !== '' ? (float)$_POST['longitude'] : null;

    $allowedMetode = ['QR Kamera', 'USB Barcode', 'RFID Card', 'ACS ACR122U', 'GPS Mandiri', 'Wali Kelas', 'Piket'];
    if (!in_array($metode, $allowedMetode, true)) $metode = 'QR Kamera';

    // 1. Tolak presensi terlebih dahulu jika hari ini adalah Tanggal Merah / Hari Libur
    //    (Sesuai Kalender Pendidikan LMS Ilmuna Learn + Tanggal Merah API upset.dev + Kalender Hijriyah + Hari Minggu)
    $today   = date('Y-m-d');
    $holiday = siakad_is_holiday_date($today);
    if ($holiday) {
        siakad_json([
            'success'      => false,
            'code'         => 'HOLIDAY',
            'holiday_info' => $holiday,
            'message'      => 'Hari ini adalah Tanggal Merah / Hari Libur (' . $holiday['status_hari'] . ': ' . $holiday['keterangan'] . '). Presensi Kiosk ditutup dan tidak diabsenkan.',
        ], 400);
    }

    $student = siakad_find_student_by_code($pdo, $rawCode, $metode);
    if (!$student) {
        siakad_json(['success' => false, 'code' => 'NOT_FOUND', 'message' => 'Token kartu RFID/QR tidak valid atau tidak cocok dengan data siswa (' . $rawCode . ').'], 404);
    }

    $modeInfo   = siakad_resolve_kiosk_mode($cfg);
    $activeMode = $modeInfo['mode'];

    if ($activeMode === 'TUTUP') {
        siakad_json([
            'success' => false,
            'code'    => 'OUTSIDE_HOURS',
            'message' => 'Waktu presensi saat ini DITUTUP (' . date('H:i') . ' WIB).',
            'student' => $student,
        ], 400);
    }

    $today = date('Y-m-d');
    $stEx = $pdo->prepare("SELECT * FROM absensi_harian WHERE id_siswa = :sid AND tanggal = :tgl LIMIT 1");
    $stEx->execute(['sid' => (int)$student['id'], 'tgl' => $today]);
    $existing = $stEx->fetch(PDO::FETCH_ASSOC);

    // Cek duplikasi hari ini
    if ($activeMode === 'CHECK-IN' && $existing && !empty($existing['jam_masuk'])) {
        siakad_json([
            'success' => false,
            'code'    => 'DUPLICATE',
            'message' => $student['nama_lengkap'] . ' sudah melakukan CHECK-IN hari ini pukul ' . substr($existing['jam_masuk'], 0, 5) . ' WIB.',
            'student' => $student,
        ]);
    }
    if ($activeMode === 'CHECK-OUT' && $existing && !empty($existing['jam_pulang'])) {
        siakad_json([
            'success' => false,
            'code'    => 'DUPLICATE',
            'message' => $student['nama_lengkap'] . ' sudah melakukan CHECK-OUT hari ini pukul ' . substr($existing['jam_pulang'], 0, 5) . ' WIB.',
            'student' => $student,
        ]);
    }

    $isLate      = ($activeMode === 'CHECK-IN' && !empty($modeInfo['is_late']));
    $lateMinutes = $isLate ? (int)$modeInfo['late_minutes'] : 0;
    $requireSlip = ($isLate && !empty($cfg['require_late_slip']));

    // Pada action=lookup atau jika terlambat & wajib surat tapi belum dicetak, minta cetak surat dulu!
    if ($action === 'lookup' || ($requireSlip && !$slipPrinted)) {
        siakad_json([
            'success'            => true,
            'needs_late_slip'    => $requireSlip && !$slipPrinted,
            'mode'               => $activeMode,
            'is_late'            => $isLate,
            'late_minutes'       => $lateMinutes,
            'current_time'       => date('H:i:s'),
            'student'            => [
                'id'           => (int)$student['id'],
                'nis'          => $student['nis'],
                'nisn'         => $student['nisn'],
                'nama_lengkap' => $student['nama_lengkap'],
                'nama_kelas'   => $student['nama_kelas'] ?: '-',
                'alamat'       => $student['alamat'] ?: '-',
                'foto_url'     => !empty($student['foto']) ? ilmuna_resolve_media_url($student['foto']) : '',
            ],
            'late_slip_url'      => BASE_URL . '/api/print-late-slip.php?id_siswa=' . (int)$student['id'] . '&late_minutes=' . $lateMinutes . '&jam=' . urlencode(date('H:i')),
        ]);
    }

    // Simpan Presensi (CHECK-IN atau CHECK-OUT)
    $nowTime = date('H:i:s');
    $kelasId = (int)($student['id_kelas'] ?? 0);

    if ($activeMode === 'CHECK-IN') {
        $status   = $isLate ? 'T' : 'H';
        $lateText = $modeInfo['late_duration_text'] ?: ($lateMinutes . ' menit');
        $ket      = $isLate ? ("Terlambat {$lateText}" . ($slipPrinted ? ' (Surat Izin Tercetak)' : '')) : 'Hadir tepat waktu via Kiosk';
        $stSave = $pdo->prepare("
            INSERT INTO absensi_harian
            (id_siswa, id_kelas, tanggal, status, jam_masuk, durasi_terlambat_menit, surat_terlambat_dicetak, metode, scan_device_info, latitude, longitude, keterangan)
            VALUES (:sid, :kid, :tgl, :stt, :jm, :lm, :slp, :met, :dev, :lat, :lng, :ket)
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                jam_masuk = COALESCE(jam_masuk, VALUES(jam_masuk)),
                durasi_terlambat_menit = VALUES(durasi_terlambat_menit),
                surat_terlambat_dicetak = GREATEST(surat_terlambat_dicetak, VALUES(surat_terlambat_dicetak)),
                metode = VALUES(metode),
                keterangan = VALUES(keterangan)
        ");
        $stSave->execute([
            'sid' => (int)$student['id'], 'kid' => $kelasId, 'tgl' => $today, 'stt' => $status,
            'jm' => $nowTime, 'lm' => $lateMinutes, 'slp' => $slipPrinted, 'met' => $metode,
            'dev' => substr($deviceInfo, 0, 120), 'lat' => $lat, 'lng' => $lng, 'ket' => $ket,
        ]);
    } else {
        // CHECK-OUT
        $isSpecial = (int)($modeInfo['is_special_checkout'] ?? 0);
        if ($existing) {
            $stUpd = $pdo->prepare("
                UPDATE absensi_harian
                SET jam_pulang = :jp, is_special_checkout = :sp, metode = :met, updated_at = NOW()
                WHERE id = :aid
            ");
            $stUpd->execute(['jp' => $nowTime, 'sp' => $isSpecial, 'met' => $metode, 'aid' => (int)$existing['id']]);
        } else {
            $stIns = $pdo->prepare("
                INSERT INTO absensi_harian
                (id_siswa, id_kelas, tanggal, status, jam_pulang, is_special_checkout, metode, scan_device_info, keterangan)
                VALUES (:sid, :kid, :tgl, 'H', :jp, :sp, :met, :dev, 'Check-out tanpa scan masuk')
            ");
            $stIns->execute([
                'sid' => (int)$student['id'], 'kid' => $kelasId, 'tgl' => $today,
                'jp' => $nowTime, 'sp' => $isSpecial, 'met' => $metode, 'dev' => substr($deviceInfo, 0, 120),
            ]);
        }
    }

    // Update last_used_at di rfid_mappings jika siswa memiliki kartu RFID
    if (in_array($metode, ['RFID Card', 'ACS ACR122U'], true) || !empty($student['rfid_uid'])) {
        try {
            $pdo->prepare("UPDATE rfid_mappings SET last_used_at = NOW() WHERE id_siswa = :sid AND is_active = 1")
                ->execute(['sid' => (int)$student['id']]);
        } catch (Throwable $e) {}
    }

    $student['foto_url'] = !empty($student['foto']) ? ilmuna_resolve_media_url($student['foto']) : '';
    $live = siakad_kiosk_stats_and_feed($pdo);
    siakad_json([
        'success'      => true,
        'mode'         => $activeMode,
        'is_late'      => $isLate,
        'late_minutes' => $lateMinutes,
        'time'         => substr($nowTime, 0, 5),
        'student'      => $student,
        'message'      => ($activeMode === 'CHECK-IN'
            ? ($isLate ? ($student['nama_lengkap'] . " tercatat TERLAMBAT {$lateMinutes} menit.") : ($student['nama_lengkap'] . ' berhasil CHECK-IN pukul ' . substr($nowTime, 0, 5) . ' WIB.'))
            : ($student['nama_lengkap'] . ' berhasil CHECK-OUT pukul ' . substr($nowTime, 0, 5) . ' WIB.')),
        'stats'        => $live['stats'],
        'recent'       => $live['recent'],
    ]);
}

siakad_json(['success' => false, 'message' => 'Aksi Kiosk tidak dikenal.'], 400);
