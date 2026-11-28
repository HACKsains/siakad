<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — CRUD API MAPPING KARTU RFID 13.56MHz (ACS ACR122U)
 * ==============================================================================
 * Otomatis sinkron ke siakad_siswa.rfid_uid agar langsung dikenali oleh scan.php
 * ==============================================================================
 */
if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once BASE_PATH . '/utils/card-token-utils.php';

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_name('ILMUNA_SIAKAD_SID');
    session_start();
}
requireRole(['admin', 'wali_kelas']);

$pdo  = getDBConnection();
$user = getCurrentUser();

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$input  = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
$action = trim((string)($_GET['action'] ?? $input['action'] ?? ''));

// 1. GET — Daftar seluruh siswa beserta status mapping RFID
if ($method === 'GET') {
    $idKelas = (int)($_GET['id_kelas'] ?? 0);
    $sql = "
        SELECT s.id AS id_siswa, s.nis, s.nisn, s.nama_lengkap, s.rfid_uid, k.id AS id_kelas, k.nama_kelas,
               rm.id AS mapping_id, rm.rfid_number, rm.card_type, rm.write_method, rm.is_active,
               rm.registered_by, rm.registered_at, rm.last_used_at, rm.notes
        FROM siakad_siswa s
        LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
        LEFT JOIN rfid_mappings rm ON rm.id_siswa = s.id AND rm.is_active = 1
        WHERE s.status_siswa = 'Aktif'
    ";
    $params = [];
    if ($idKelas > 0) { $sql .= " AND s.id_kelas = :ik"; $params['ik'] = $idKelas; }
    $sql .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $mapped = 0;
    foreach ($rows as &$r) {
        $r['hashed_card_token'] = siakad_card_token($r['nisn'] ?? '', $r['nis'] ?? '');
        if (!empty($r['rfid_number']) || !empty($r['rfid_uid'])) $mapped++;
    }
    unset($r);
    siakad_json([
        'success' => true,
        'stats'   => ['total' => count($rows), 'mapped' => $mapped, 'unmapped' => count($rows) - $mapped],
        'data'    => $rows,
    ]);
}

// 2. DELETE / Hapus Mapping
if ($method === 'DELETE' || $action === 'delete') {
    $idSiswa   = (int)($input['id_siswa'] ?? $_GET['id_siswa'] ?? 0);
    $mappingId = (int)($input['mapping_id'] ?? $_GET['mapping_id'] ?? 0);

    $pdo->beginTransaction();
    try {
        if ($mappingId > 0) {
            $stGet = $pdo->prepare("SELECT id_siswa FROM rfid_mappings WHERE id = :mid LIMIT 1");
            $stGet->execute(['mid' => $mappingId]);
            $foundSid = (int)$stGet->fetchColumn();
            if ($foundSid > 0) $idSiswa = $foundSid;
            $pdo->prepare("DELETE FROM rfid_mappings WHERE id = :mid")->execute(['mid' => $mappingId]);
        } elseif ($idSiswa > 0) {
            $pdo->prepare("DELETE FROM rfid_mappings WHERE id_siswa = :sid")->execute(['sid' => $idSiswa]);
        }
        if ($idSiswa > 0) {
            $pdo->prepare("UPDATE siakad_siswa SET rfid_uid = NULL WHERE id = :sid")->execute(['sid' => $idSiswa]);
        }
        $pdo->commit();
        siakad_json(['success' => true, 'message' => 'Mapping kartu RFID siswa berhasil dihapus.']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        siakad_json(['success' => false, 'message' => $e->getMessage()], 500);
    }
}

// 3. POST / PUT — Simpan / Update Mapping RFID (Nomor Unik = Hash + Salt NISN + NIS) & Sinkron ke siakad_siswa.rfid_uid
if ($method === 'POST' || $method === 'PUT') {
    $idSiswa     = (int)($input['id_siswa'] ?? 0);
    $cardType    = trim((string)($input['card_type'] ?? 'MIFARE Classic 1K'));
    $writeMethod = trim((string)($input['write_method'] ?? 'acr122u'));
    $notes       = trim((string)($input['notes'] ?? ''));

    if (!in_array($writeMethod, ['acr122u', 'webnfc', 'manual', 'simulation'], true)) {
        $writeMethod = 'manual';
    }
    if ($idSiswa <= 0) {
        siakad_json(['success' => false, 'message' => 'Data siswa tidak valid.'], 400);
    }

    $stSw = $pdo->prepare("
        SELECT s.*, k.nama_kelas
        FROM siakad_siswa s
        LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
        WHERE s.id = :sid LIMIT 1
    ");
    $stSw->execute(['sid' => $idSiswa]);
    $sw = $stSw->fetch(PDO::FETCH_ASSOC);
    if (!$sw) {
        siakad_json(['success' => false, 'message' => 'Data siswa tidak ditemukan.'], 404);
    }

    // Nomor unik kartu RFID SELALU dibentuk dari Hash + Salt (NISN + NIS)
    $rfidNumber = siakad_card_token($sw['nisn'] ?? '', $sw['nis'] ?? '');
    if ($rfidNumber === '') {
        siakad_json(['success' => false, 'message' => 'NISN dan NIS siswa kosong sehingga token hash kartu tidak dapat dibuat.'], 400);
    }

    // Pastikan RFID tidak dipakai siswa lain
    $stDup = $pdo->prepare("SELECT id, student_name FROM rfid_mappings WHERE UPPER(rfid_number) = :rn AND id_siswa != :sid LIMIT 1");
    $stDup->execute(['rn' => $rfidNumber, 'sid' => $idSiswa]);
    $dup = $stDup->fetch(PDO::FETCH_ASSOC);
    if ($dup) {
        siakad_json(['success' => false, 'message' => 'Nomor RFID ' . $rfidNumber . ' sudah terdaftar atas nama ' . $dup['student_name'] . '.'], 409);
    }

    $pdo->beginTransaction();
    try {
        // Hapus mapping lama milik siswa ini agar 1 siswa = 1 kartu aktif bersih
        $pdo->prepare("DELETE FROM rfid_mappings WHERE id_siswa = :sid")->execute(['sid' => $idSiswa]);

        $stIns = $pdo->prepare("
            INSERT INTO rfid_mappings
            (rfid_number, id_siswa, student_nis, student_nisn, student_name, student_class, card_type, write_method, is_active, registered_by, registered_at, notes)
            VALUES (:rn, :sid, :nis, :nisn, :sname, :scls, :ctype, :wmet, 1, :regby, NOW(), :notes)
        ");
        $stIns->execute([
            'rn'    => $rfidNumber,
            'sid'   => $idSiswa,
            'nis'   => (string)$sw['nis'],
            'nisn'  => (string)$sw['nisn'],
            'sname' => (string)$sw['nama_lengkap'],
            'scls'  => (string)($sw['nama_kelas'] ?: '-'),
            'ctype' => $cardType,
            'wmet'  => $writeMethod,
            'regby' => (string)($user['full_name'] ?: 'Admin SIAKAD'),
            'notes' => $notes ?: null,
        ]);

        // Sinkron otomatis ke siakad_siswa.rfid_uid
        $pdo->prepare("UPDATE siakad_siswa SET rfid_uid = :uid WHERE id = :sid")
            ->execute(['uid' => $rfidNumber, 'sid' => $idSiswa]);

        $pdo->commit();
        siakad_json([
            'success'     => true,
            'rfid_number' => $rfidNumber,
            'message'     => 'Kartu RFID ' . $rfidNumber . ' berhasil ditautkan ke ' . $sw['nama_lengkap'] . ' dan langsung aktif di Kiosk.',
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        siakad_json(['success' => false, 'message' => 'Gagal menyimpan mapping RFID: ' . $e->getMessage()], 500);
    }
}

siakad_json(['success' => false, 'message' => 'Method tidak didukung.'], 405);
