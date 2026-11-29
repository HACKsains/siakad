<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — ENGINE SINKRONISASI MASTER DATA & NILAI DARI ILMUNA LEARN
 * ==============================================================================
 * Mode 1 (Utama)    : Signed REST API HMAC-SHA256 ke learn/api/siakad-sync.php
 * Mode 2 (Fallback) : Koneksi Read-Only langsung ke DB uofruaju_learn_ilmuna
 *                     (berguna saat CLI / Cron / Apache lokal belum aktif)
 * 100% Idempoten (Upsert) tanpa menimpa data mandiri SIAKAD (RFID UID, Beasiswa GSM, Status Mutasi)
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/../config.php';
}

/**
 * Ambil payload data dari Ilmuna Learn (utamakan Signed HMAC REST API, fallback DB Read-Only lokal)
 */
function siakad_fetch_from_learn(string $scope = 'all', string $tahunPelajaran = '', string $semester = ''): array {
    // 1. Coba Signed HMAC-SHA256 HTTP API terlebih dulu
    $apiUrl = defined('LEARN_API_SYNC_URL') ? LEARN_API_SYNC_URL : '';
    if ($apiUrl !== '' && function_exists('curl_init')) {
        $q = ['scope' => $scope];
        if ($tahunPelajaran !== '') $q['tahun_pelajaran'] = $tahunPelajaran;
        if ($semester !== '') $q['semester'] = $semester;
        $fullUrl = $apiUrl . '?' . http_build_query($q);

        $ts        = (string)time();
        $nonce     = bin2hex(random_bytes(16));
        $canonical = implode("\n", ['GET', '/api/siakad-sync', $ts, $nonce, hash('sha256', '')]);
        $signature = hash_hmac('sha256', $canonical, LEARN_SYNC_PRIVATE_KEY);

        $ch = curl_init($fullUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'X-Siakad-Public-Key: ' . LEARN_SYNC_PUBLIC_KEY,
                'X-Siakad-Timestamp: ' . $ts,
                'X-Siakad-Nonce: ' . $nonce,
                'X-Siakad-Signature: ' . $signature,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && is_string($resp) && $resp !== '') {
            $decoded = json_decode($resp, true);
            if (is_array($decoded) && !empty($decoded['success']) && isset($decoded['data'])) {
                $apiData = $decoded['data'];
                if (in_array($scope, ['all', 'master', 'orang_tua'], true) && empty($apiData['orang_tua']) && function_exists('getLearnDBConnection')) {
                    $lpdoFallback = getLearnDBConnection();
                    if ($lpdoFallback) {
                        try {
                            $apiData['orang_tua'] = $lpdoFallback->query("
                                SELECT id, id_user, nama_ayah, no_hp_ayah, pekerjaan_ayah, nama_ibu, no_hp_ibu, pekerjaan_ibu, nama_wali, no_hp_wali, email_gmail, alamat
                                FROM orang_tua ORDER BY id ASC
                            ")->fetchAll(PDO::FETCH_ASSOC);
                            $apiData['orang_tua_siswa'] = $lpdoFallback->query("
                                SELECT id, id_orang_tua, id_siswa, hubungan, is_primary FROM orang_tua_siswa ORDER BY id ASC
                            ")->fetchAll(PDO::FETCH_ASSOC);
                        } catch (Throwable $e) {}
                    }
                }
                return ['ok' => true, 'transport' => 'hmac_api', 'data' => $apiData];
            }
        }
    }

    // 2. Fallback Read-Only langsung ke DB uofruaju_learn_ilmuna (satu server / Laragon)
    $learnPdo = getLearnDBConnection();
    if (!$learnPdo) {
        return ['ok' => false, 'transport' => 'none', 'message' => 'Tidak dapat menghubungi API Ilmuna Learn maupun database lokal uofruaju_learn_ilmuna.'];
    }

    $data = [];

    if (in_array($scope, ['all', 'master', 'sekolah'], true)) {
        $sek = $learnPdo->query("SELECT * FROM identitas_sekolah ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($sek) {
            $alamatParts = array_filter([
                trim((string)($sek['alamat_jalan'] ?? '')),
                !empty($sek['desa_kelurahan']) ? ('Kel. ' . $sek['desa_kelurahan']) : '',
                !empty($sek['kecamatan']) ? ('Kec. ' . $sek['kecamatan']) : '',
                trim((string)($sek['kabupaten_kota'] ?? '')),
                trim((string)($sek['provinsi'] ?? '')),
            ]);
            $data['identitas_sekolah'] = [
                'id'                    => (int)$sek['id'],
                'nama_sekolah'          => (string)($sek['nama_sekolah'] ?? 'Ilmuna Academy'),
                'npsn'                  => (string)($sek['npsn'] ?? ''),
                'alamat'                => implode(', ', $alamatParts),
                'logo_sekolah'          => $sek['logo_sekolah'] ?? null,
                'nama_kepala_sekolah'   => trim((string)($sek['nama_kepala_sekolah'] ?? '') . (!empty($sek['gelar_kepala_sekolah']) ? ', ' . $sek['gelar_kepala_sekolah'] : '')),
                'nip_kepala_sekolah'    => $sek['nip_kepala_sekolah'] ?? null,
                'tahun_pelajaran_aktif' => (string)($sek['tahun_pelajaran_aktif'] ?? '2026/2027'),
                'semester_aktif'        => (string)($sek['semester_aktif'] ?? 'Ganjil'),
            ];
        }
    }

    if (in_array($scope, ['all', 'master', 'users'], true)) {
        $data['users'] = $learnPdo->query("
            SELECT u.id, u.username, COALESCE(NULLIF(TRIM(u.email_google),''), u.email) AS email,
                   u.full_name, u.password_hash, u.foto_profil AS avatar, u.is_active,
                   GROUP_CONCAT(DISTINCT r.code ORDER BY ur.is_primary DESC, r.id ASC SEPARATOR ',') AS roles_csv
            FROM users u
            LEFT JOIN user_roles ur ON ur.user_id = u.id
            LEFT JOIN roles r ON r.id = ur.role_id
            GROUP BY u.id
            ORDER BY u.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($scope, ['all', 'master', 'kelas'], true)) {
        $data['kelas'] = $learnPdo->query("SELECT id, nama_kelas, kode_kelas, tahun_pelajaran FROM kelas ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($scope, ['all', 'master', 'guru'], true)) {
        $data['guru'] = $learnPdo->query("SELECT id, id_user, nama_guru, nip, nuptk, jenis_kelamin, no_hp, email, status_kepegawaian FROM guru ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($scope, ['all', 'master', 'siswa'], true)) {
        $learnDir = dirname(BASE_PATH) . '/learn';
        $resolveLocalLearnStudentPhoto = function (?string $raw) use ($learnDir): ?string {
            $s = trim((string)$raw);
            if ($s === '' || stripos($s, 'uploads/profiles/') !== false) return null;
            if (strpos($s, 'data:image/') === 0 || preg_match('#^https?://#i', $s)) return $s;
            $rel = ltrim(str_replace('\\', '/', $s), '/');
            if (strpos($rel, '/') === false) {
                foreach (['uploads/students/', 'uploads/siswa/'] as $sub) {
                    if (is_dir($learnDir) && is_file($learnDir . '/' . $sub . $rel)) {
                        return $sub . $rel;
                    }
                }
                return null;
            }
            if (!is_dir($learnDir) || is_file($learnDir . '/' . $rel)) {
                return $rel;
            }
            return null;
        };

        $swRows = $learnPdo->query("
            SELECT id, id_kelas, nisn, nis, nama_lengkap, tempat_lahir, tanggal_lahir,
                   alamat, no_hp, gmail, foto
            FROM siswa
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($swRows as &$swr) {
            $swr['foto'] = $resolveLocalLearnStudentPhoto($swr['foto'] ?? null);
        }
        unset($swr);
        $data['siswa'] = $swRows;
    }

    if (in_array($scope, ['all', 'master', 'orang_tua'], true)) {
        $data['orang_tua'] = $learnPdo->query("
            SELECT id, id_user, nama_ayah, no_hp_ayah, pekerjaan_ayah,
                   nama_ibu, no_hp_ibu, pekerjaan_ibu, nama_wali, no_hp_wali, email_gmail, alamat
            FROM orang_tua ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        $data['orang_tua_siswa'] = $learnPdo->query("SELECT id, id_orang_tua, id_siswa, hubungan, is_primary FROM orang_tua_siswa ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($scope, ['all', 'nilai'], true)) {
        // Jalankan generator rekap nilai akhir resmi Learn terlebih dahulu agar seluruh nilai tugas, proyek, formatif, sumatif, afektif & psikomotorik terhitung
        $calcFile = dirname(BASE_PATH) . '/learn/includes/rekap-nilai-calculator.php';
        if (is_file($calcFile)) {
            require_once $calcFile;
            if (function_exists('ilmuna_generate_rekap_nilai_akhir')) {
                $targetSem = ($semester !== '' && in_array($semester, ['Ganjil', 'Genap'], true)) ? $semester : 'Ganjil';
                $allKmps   = $learnPdo->query("
                    SELECT kmp.id AS id_kmp, kmp.id_kelas, k.tahun_pelajaran
                    FROM kelas_mata_pelajaran kmp
                    JOIN kelas k ON k.id = kmp.id_kelas
                    ORDER BY kmp.id ASC
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($allKmps as $kmRow) {
                    $targetTp = $tahunPelajaran !== '' ? $tahunPelajaran : ($kmRow['tahun_pelajaran'] ?: '2026/2027');
                    try {
                        ilmuna_generate_rekap_nilai_akhir($learnPdo, (int)$kmRow['id_kelas'], (int)$kmRow['id_kmp'], $targetSem, $targetTp, null, true);
                    } catch (Throwable $eCalc) {}
                }
            }
        }

        $where = [];
        $params = [];
        if ($tahunPelajaran !== '') {
            $where[] = 'rn.tahun_pelajaran = :tp_f';
            $params['tp_f'] = $tahunPelajaran;
        }
        if ($semester !== '' && in_array($semester, ['Ganjil', 'Genap'], true)) {
            $where[] = 'rn.semester = :sem_f';
            $params['sem_f'] = $semester;
        }
        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
        $st = $learnPdo->prepare("
            SELECT rn.id_siswa, kmp.id AS learn_kmp_id, kmp.id_kelas,
                   mp.id AS learn_mapel_id, mp.nama_mata_pelajaran AS nama_mapel,
                   COALESCE(mp.kktp, 75.00) AS kktp,
                   rn.tahun_pelajaran, rn.semester,
                   rn.rata_tugas,
                   rn.nilai_proyek,
                   rn.rata_lkpd,
                   rn.rata_diagnostik,
                   rn.rata_formatif,
                   rn.rata_sumatif_materi,
                   rn.nilai_sts,
                   rn.nilai_asas,
                   ROUND(
                       (
                           COALESCE(rn.rata_tugas, 0) +
                           COALESCE(rn.nilai_proyek, 0) +
                           COALESCE(rn.rata_lkpd, 0) +
                           COALESCE(rn.rata_formatif, 0) +
                           COALESCE(rn.rata_sumatif_materi, 0) +
                           COALESCE(rn.nilai_sts, 0) +
                           COALESCE(rn.nilai_asas, 0)
                       ) /
                       NULLIF(
                           (CASE WHEN rn.rata_tugas IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.nilai_proyek IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.rata_lkpd IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.rata_formatif IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.rata_sumatif_materi IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.nilai_sts IS NOT NULL THEN 1 ELSE 0 END) +
                           (CASE WHEN rn.nilai_asas IS NOT NULL THEN 1 ELSE 0 END),
                           0
                       ), 2
                   ) AS rata_kognitif,
                   rn.rata_afektif,
                   rn.predikat_afektif,
                   rn.deskripsi_afektif,
                   rn.rata_psikomotorik,
                   rn.predikat_psikomotorik,
                   rn.deskripsi_psikomotorik,
                   rn.nilai_akhir_semester AS nilai_akhir,
                   rn.nilai_toleransi,
                   rn.predikat_akhir AS predikat,
                   rn.status_kelulusan_kktp AS status_kktp,
                   rn.deskripsi_capaian_tertinggi,
                   rn.deskripsi_capaian_perlu_bimbingan
            FROM rekap_nilai_siswa_mapel rn
            JOIN kelas_mata_pelajaran kmp ON kmp.id = rn.id_kelas_mata_pelajaran
            JOIN mata_pelajaran mp ON mp.id = kmp.id_mata_pelajaran
            {$whereSql}
            ORDER BY rn.id_siswa ASC, mp.id ASC
        ");
        $st->execute($params);
        $data['rekap_nilai'] = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    return ['ok' => true, 'transport' => 'local_db_readonly', 'data' => $data];
}

function siakad_detect_tingkat(string $namaKelas): string {
    if (preg_match('/\b(XII|12)\b/i', $namaKelas)) return 'XII';
    if (preg_match('/\b(XI|11)\b/i', $namaKelas)) return 'XI';
    if (preg_match('/\b(X|10)\b/i', $namaKelas)) return 'X';
    if (preg_match('/\b(IX|9)\b/i', $namaKelas)) return 'IX';
    if (preg_match('/\b(VIII|8)\b/i', $namaKelas)) return 'VIII';
    if (preg_match('/\b(VII|7)\b/i', $namaKelas)) return 'VII';
    return 'Umum';
}

/**
 * Pastikan tabel erapor_nilai_sync di SIAKAD memiliki seluruh kolom rincian nilai dari LMS Ilmuna Learn
 * (Tugas, Proyek, LKPD, Diagnostik, Formatif, Sumatif LM, STS, SAS, Afektif, Psikomotorik, KKTP, Deskripsi Capaian)
 */
function siakad_ensure_erapor_nilai_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $existingCols = $pdo->query("SHOW COLUMNS FROM erapor_nilai_sync")->fetchAll(PDO::FETCH_COLUMN);
        $addCols = [
            'kktp'                              => "DECIMAL(5,2) NULL DEFAULT 75.00 AFTER `nama_mapel`",
            'rata_tugas'                        => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `semester`",
            'nilai_proyek'                      => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `rata_tugas`",
            'rata_lkpd'                         => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `nilai_proyek`",
            'rata_diagnostik'                   => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `rata_lkpd`",
            'rata_formatif'                     => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `rata_diagnostik`",
            'rata_sumatif_materi'               => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `rata_formatif`",
            'nilai_sts'                         => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `rata_sumatif_materi`",
            'nilai_asas'                        => "DECIMAL(5,2) NULL DEFAULT NULL AFTER `nilai_sts`",
            'predikat_afektif'                  => "VARCHAR(10) NULL DEFAULT NULL AFTER `rata_afektif`",
            'deskripsi_afektif'                 => "TEXT NULL DEFAULT NULL AFTER `predikat_afektif`",
            'predikat_psikomotorik'             => "VARCHAR(10) NULL DEFAULT NULL AFTER `rata_psikomotorik`",
            'deskripsi_psikomotorik'            => "TEXT NULL DEFAULT NULL AFTER `predikat_psikomotorik`",
            'nilai_toleransi'                   => "DECIMAL(5,2) NULL DEFAULT 0.00 AFTER `nilai_akhir`",
            'deskripsi_capaian_tertinggi'       => "TEXT NULL DEFAULT NULL AFTER `status_kktp`",
            'deskripsi_capaian_perlu_bimbingan' => "TEXT NULL DEFAULT NULL AFTER `deskripsi_capaian_tertinggi`",
        ];
        foreach ($addCols as $col => $def) {
            if (!in_array($col, $existingCols, true)) {
                try {
                    $pdo->exec("ALTER TABLE `erapor_nilai_sync` ADD COLUMN `{$col}` {$def}");
                } catch (Throwable $eCol) {}
            }
        }
    } catch (Throwable $e) {}
}

/**
 * Ambil Rincian Butir Penilaian Individual Siswa Langsung dari Database LMS Ilmuna Learn
 * (Murni 100% dari tabel nilai_tugas, nilai_proyek, nilai_lkpd, nilai_asesmen_diagnostik,
 *  nilai_asesmen_formatif, nilai_asesmen_sumatif, nilai_asesmen_afektif, nilai_asesmen_psikomotorik)
 */
function siakad_fetch_student_learn_grade_details(PDO $pdo, int $idSiswaSiakad, string $tp = '', string $sem = ''): array {
    $stSw = $pdo->prepare("SELECT id, learn_siswa_id, id_kelas, nis, nisn, nama_lengkap FROM siakad_siswa WHERE id = :id LIMIT 1");
    $stSw->execute(['id' => $idSiswaSiakad]);
    $sw = $stSw->fetch(PDO::FETCH_ASSOC);
    if (!$sw) {
        return ['success' => false, 'message' => 'Data siswa SIAKAD tidak ditemukan.'];
    }

    $learnPdo = getLearnDBConnection();
    if (!$learnPdo) {
        return ['success' => false, 'message' => 'Database LMS Ilmuna Learn tidak terjangkau.'];
    }

    // Temukan ID siswa di Learn
    $lSw = null;
    if (!empty($sw['learn_siswa_id'])) {
        $stL = $learnPdo->prepare("SELECT id, id_kelas, nis, nisn, nama_lengkap FROM siswa WHERE id = :id LIMIT 1");
        $stL->execute(['id' => (int)$sw['learn_siswa_id']]);
        $lSw = $stL->fetch(PDO::FETCH_ASSOC);
    }
    if (!$lSw) {
        $stL = $learnPdo->prepare("SELECT id, id_kelas, nis, nisn, nama_lengkap FROM siswa WHERE nis = :nis OR nisn = :nisn LIMIT 1");
        $stL->execute(['nis' => (string)$sw['nis'], 'nisn' => (string)$sw['nisn']]);
        $lSw = $stL->fetch(PDO::FETCH_ASSOC);
    }
    if (!$lSw) {
        return ['success' => false, 'message' => 'Siswa belum tertaut di database LMS Ilmuna Learn.'];
    }

    $idSiswaLearn = (int)$lSw['id'];
    $idKelasLearn = (int)$lSw['id_kelas'];

    // Ambil seluruh Mata Pelajaran di kelas siswa pada LMS Ilmuna Learn
    $stKmp = $learnPdo->prepare("
        SELECT kmp.id AS id_kmp, kmp.id_mata_pelajaran,
               mp.nama_mata_pelajaran, mp.kode_mapel, COALESCE(mp.kktp, 75.00) AS kktp,
               COALESCE(g.nama_guru, 'Guru Pengampu') AS nama_guru
        FROM kelas_mata_pelajaran kmp
        JOIN mata_pelajaran mp ON mp.id = kmp.id_mata_pelajaran
        LEFT JOIN guru_mata_pelajaran gmp ON gmp.id = kmp.id_guru_mata_pelajaran
        LEFT JOIN guru g ON g.id = gmp.id_guru
        WHERE kmp.id_kelas = :ik
        ORDER BY mp.nama_mata_pelajaran ASC
    ");
    $stKmp->execute(['ik' => $idKelasLearn]);
    $kmpList = $stKmp->fetchAll(PDO::FETCH_ASSOC);

    // Ambil rekap_nilai_siswa_mapel di Learn
    $stRek = $learnPdo->prepare("
        SELECT * FROM rekap_nilai_siswa_mapel
        WHERE id_siswa = :sid
        ORDER BY id DESC
    ");
    $stRek->execute(['sid' => $idSiswaLearn]);
    $rekapByKmp = [];
    foreach ($stRek->fetchAll(PDO::FETCH_ASSOC) as $rk) {
        $kid = (int)$rk['id_kelas_mata_pelajaran'];
        if (!isset($rekapByKmp[$kid])) {
            $rekapByKmp[$kid] = $rk;
        }
    }

    // 1. Tugas & Proyek dari nilai_tugas
    $stTgs = $learnPdo->prepare("
        SELECT nt.id_kelas_mata_pelajaran, t.judul_tugas, t.jenis_penugasan, t.pertemuan_ke,
               nt.nilai AS nilai_asli, nt.nilai_remedial, nt.nilai_akhir_remedial,
               COALESCE(nt.nilai_akhir_remedial, nt.nilai_remedial, nt.nilai) AS nilai_efektif,
               nt.predikat, nt.catatan_guru
        FROM nilai_tugas nt
        JOIN tugas t ON t.id = nt.id_tugas
        WHERE nt.id_siswa = :sid
        ORDER BY t.pertemuan_ke ASC, t.id ASC
    ");
    $stTgs->execute(['sid' => $idSiswaLearn]);
    $tugasByKmp  = [];
    $proyekByKmp = [];
    foreach ($stTgs->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $kid = (int)$r['id_kelas_mata_pelajaran'];
        $isPr = (stripos((string)$r['jenis_penugasan'], 'proyek') !== false || stripos((string)$r['judul_tugas'], 'proyek') !== false);
        if ($isPr) $proyekByKmp[$kid][] = $r;
        else $tugasByKmp[$kid][] = $r;
    }

    // 2. Proyek dari tabel nilai_proyek (jika ada)
    try {
        $stPry = $learnPdo->prepare("
            SELECT np.id_kelas_mata_pelajaran, p.judul_proyek AS judul_tugas, 'Proyek' AS jenis_penugasan,
                   p.pertemuan_ke, np.nilai AS nilai_asli, np.nilai_remedial, np.nilai_akhir_remedial,
                   COALESCE(np.nilai_akhir_remedial, np.nilai_remedial, np.nilai) AS nilai_efektif,
                   np.predikat, np.catatan_guru
            FROM nilai_proyek np
            JOIN proyek p ON p.id = np.id_proyek
            WHERE np.id_siswa = :sid
            ORDER BY p.id ASC
        ");
        $stPry->execute(['sid' => $idSiswaLearn]);
        foreach ($stPry->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $proyekByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
        }
    } catch (Throwable $e) {}

    // 3. Formatif dari nilai_asesmen_formatif
    $stFmt = $learnPdo->prepare("
        SELECT nf.id_kelas_mata_pelajaran, asf.judul_asesmen, asf.teknik_asesmen, asf.pertemuan_ke,
               nf.nilai_angka AS nilai_asli, nf.nilai_remedial, nf.nilai_akhir_remedial,
               COALESCE(nf.nilai_akhir_remedial, nf.nilai_remedial, nf.nilai_angka) AS nilai_efektif,
               nf.predikat, nf.status_tuntas
        FROM nilai_asesmen_formatif nf
        JOIN asesmen_formatif asf ON asf.id = nf.id_asesmen_formatif
        WHERE nf.id_siswa = :sid
        ORDER BY asf.pertemuan_ke ASC, asf.id ASC
    ");
    $stFmt->execute(['sid' => $idSiswaLearn]);
    $fmtByKmp = [];
    foreach ($stFmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fmtByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
    }

    // 4. Diagnostik dari nilai_asesmen_diagnostik
    $stDig = $learnPdo->prepare("
        SELECT nd.id_kelas_mata_pelajaran, asd.judul_asesmen, asd.jenis_diagnostik, asd.pertemuan_ke,
               nd.nilai_angka AS nilai_efektif, nd.predikat, nd.status_tuntas
        FROM nilai_asesmen_diagnostik nd
        JOIN asesmen_diagnostik asd ON asd.id = nd.id_asesmen_diagnostik
        WHERE nd.id_siswa = :sid
        ORDER BY asd.pertemuan_ke ASC, asd.id ASC
    ");
    $stDig->execute(['sid' => $idSiswaLearn]);
    $digByKmp = [];
    foreach ($stDig->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $digByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
    }

    // 5. Sumatif (Lingkup Materi, STS, SAS) dari nilai_asesmen_sumatif
    $stSum = $learnPdo->prepare("
        SELECT ns.id_kelas_mata_pelajaran, asum.judul_asesmen, asum.jenis_sumatif, asum.pertemuan_ke,
               ns.nilai_angka AS nilai_asli, ns.nilai_remedial, ns.nilai_akhir_remedial,
               COALESCE(ns.nilai_akhir_remedial, ns.nilai_remedial, ns.nilai_angka) AS nilai_efektif,
               ns.predikat, ns.status_tuntas
        FROM nilai_asesmen_sumatif ns
        JOIN asesmen_sumatif asum ON asum.id = ns.id_asesmen_sumatif
        WHERE ns.id_siswa = :sid
        ORDER BY asum.pertemuan_ke ASC, asum.id ASC
    ");
    $stSum->execute(['sid' => $idSiswaLearn]);
    $sumByKmp = [];
    foreach ($stSum->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sumByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
    }

    // 6. Afektif dari nilai_asesmen_afektif
    $stAfk = $learnPdo->prepare("
        SELECT na.id_kelas_mata_pelajaran, aa.judul_asesmen, aa.teknik_asesmen, na.pertemuan_ke,
               na.nilai_angka AS nilai_efektif, na.skor_rata_skala, na.predikat, na.status_tuntas, na.catatan_perilaku
        FROM nilai_asesmen_afektif na
        JOIN asesmen_afektif aa ON aa.id = na.id_asesmen_afektif
        WHERE na.id_siswa = :sid
        ORDER BY na.pertemuan_ke ASC, na.id ASC
    ");
    $stAfk->execute(['sid' => $idSiswaLearn]);
    $afkByKmp = [];
    foreach ($stAfk->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $afkByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
    }

    // 7. Psikomotorik dari nilai_asesmen_psikomotorik
    $stPsk = $learnPdo->prepare("
        SELECT np.id_kelas_mata_pelajaran, ap.judul_asesmen, ap.teknik_asesmen, np.pertemuan_ke,
               np.nilai_angka AS nilai_asli, np.nilai_remedial, np.nilai_akhir_remedial,
               COALESCE(np.nilai_akhir_remedial, np.nilai_remedial, np.nilai_angka) AS nilai_efektif,
               np.predikat, np.status_tuntas, np.catatan_kinerja
        FROM nilai_asesmen_psikomotorik np
        JOIN asesmen_psikomotorik ap ON ap.id = np.id_asesmen_psikomotorik
        WHERE np.id_siswa = :sid
        ORDER BY np.pertemuan_ke ASC, np.id ASC
    ");
    $stPsk->execute(['sid' => $idSiswaLearn]);
    $pskByKmp = [];
    foreach ($stPsk->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pskByKmp[(int)$r['id_kelas_mata_pelajaran']][] = $r;
    }

    $mapels = [];
    foreach ($kmpList as $km) {
        $kid = (int)$km['id_kmp'];
        $rk  = $rekapByKmp[$kid] ?? null;
        $mapels[] = [
            'id_kmp'              => $kid,
            'nama_mapel'          => $km['nama_mata_pelajaran'],
            'kode_mapel'          => $km['kode_mapel'],
            'kktp'                => (float)$km['kktp'],
            'nama_guru'           => $km['nama_guru'],
            'rekap'               => $rk,
            'items_tugas'         => $tugasByKmp[$kid] ?? [],
            'items_proyek'        => $proyekByKmp[$kid] ?? [],
            'items_formatif'      => $fmtByKmp[$kid] ?? [],
            'items_diagnostik'    => $digByKmp[$kid] ?? [],
            'items_sumatif'       => $sumByKmp[$kid] ?? [],
            'items_afektif'       => $afkByKmp[$kid] ?? [],
            'items_psikomotorik'  => $pskByKmp[$kid] ?? [],
        ];
    }

    return [
        'success' => true,
        'student' => $sw,
        'mapels'  => $mapels,
    ];
}

/**
 * Eksekusi Sinkronisasi Penuh / Parsial ke uofruaju_siakad_ilmuna + catat siakad_sync_logs
 */
function siakad_run_learn_sync(PDO $pdo, string $scope = 'all', string $tahunPelajaran = '', string $semester = ''): array {
    $fetched = siakad_fetch_from_learn($scope, $tahunPelajaran, $semester);
    if (empty($fetched['ok'])) {
        $msg = (string)($fetched['message'] ?? 'Gagal menarik data dari Ilmuna Learn.');
        siakad_log_sync($pdo, 'learn', $scope, 0, 'error', $msg);
        return ['success' => false, 'message' => $msg];
    }

    $data      = $fetched['data'];
    $transport = $fetched['transport'];
    $counts    = [
        'sekolah'         => 0,
        'users'           => 0,
        'kelas'           => 0,
        'guru'            => 0,
        'siswa'           => 0,
        'orang_tua'       => 0,
        'orang_tua_siswa' => 0,
        'nilai'           => 0,
    ];

    try {
        $pdo->beginTransaction();

        // 1. Identitas Sekolah (100% Read-Only dari Learn)
        if (!empty($data['identitas_sekolah'])) {
            $s = $data['identitas_sekolah'];
            $st = $pdo->prepare("
                INSERT INTO siakad_sekolah
                (learn_sekolah_id, nama_sekolah, npsn, alamat, logo_sekolah, nama_kepala_sekolah, nip_kepala_sekolah, tahun_pelajaran_aktif, semester_aktif, synced_at)
                VALUES (:lid, :nama, :npsn, :alm, :logo, :kep, :nip, :tp, :sem, NOW())
                ON DUPLICATE KEY UPDATE
                    nama_sekolah = VALUES(nama_sekolah),
                    npsn = VALUES(npsn),
                    alamat = VALUES(alamat),
                    logo_sekolah = VALUES(logo_sekolah),
                    nama_kepala_sekolah = VALUES(nama_kepala_sekolah),
                    nip_kepala_sekolah = VALUES(nip_kepala_sekolah),
                    tahun_pelajaran_aktif = VALUES(tahun_pelajaran_aktif),
                    semester_aktif = VALUES(semester_aktif),
                    synced_at = NOW()
            ");
            $st->execute([
                'lid'  => (int)($s['id'] ?? 1),
                'nama' => (string)($s['nama_sekolah'] ?? 'Ilmuna Academy'),
                'npsn' => $s['npsn'] ?: null,
                'alm'  => $s['alamat'] ?: null,
                'logo' => $s['logo_sekolah'] ?: null,
                'kep'  => $s['nama_kepala_sekolah'] ?: null,
                'nip'  => $s['nip_kepala_sekolah'] ?: null,
                'tp'   => (string)($s['tahun_pelajaran_aktif'] ?? '2026/2027'),
                'sem'  => in_array($s['semester_aktif'] ?? 'Ganjil', ['Ganjil', 'Genap'], true) ? $s['semester_aktif'] : 'Ganjil',
            ]);
            $counts['sekolah'] = 1;
        }

        // 2. Akun Pengguna (Upsert via username)
        $userMap = []; // learn_user_id => siakad_users.id
        if (!empty($data['users'])) {
            $stU = $pdo->prepare("
                INSERT INTO siakad_users
                (learn_user_id, username, email, full_name, password_hash, roles_csv, avatar, is_active, synced_at)
                VALUES (:luid, :uname, :email, :fname, :phash, :rcsv, :av, :act, NOW())
                ON DUPLICATE KEY UPDATE
                    learn_user_id = VALUES(learn_user_id),
                    email = COALESCE(VALUES(email), email),
                    full_name = VALUES(full_name),
                    password_hash = COALESCE(NULLIF(VALUES(password_hash), ''), password_hash),
                    roles_csv = VALUES(roles_csv),
                    avatar = COALESCE(VALUES(avatar), avatar),
                    is_active = VALUES(is_active),
                    synced_at = NOW()
            ");
            foreach ($data['users'] as $u) {
                $rawRoles = (string)($u['roles_csv'] ?? 'orang_tua');
                $rolesArr = array_filter(array_map('trim', explode(',', strtolower($rawRoles))));
                // Petakan ke maksimal 4 peran resmi SIAKAD: admin, bendahara, guru_bk, orang_tua
                $mapped4  = [];
                $isSuper  = in_array('superadmin', $rolesArr, true) || (in_array('admin', $rolesArr, true) && in_array('guru_bk', $rolesArr, true));
                if ($isSuper) {
                    $mapped4 = ['admin', 'bendahara', 'guru_bk', 'orang_tua'];
                } else {
                    if (in_array('admin', $rolesArr, true)) {
                        $mapped4[] = 'admin';
                        $mapped4[] = 'bendahara';
                    }
                    if (in_array('bendahara', $rolesArr, true)) {
                        $mapped4[] = 'bendahara';
                    }
                    if (in_array('guru_bk', $rolesArr, true) || in_array('guru', $rolesArr, true) || in_array('wali_kelas', $rolesArr, true)) {
                        $mapped4[] = 'guru_bk';
                    }
                    if (in_array('orang_tua', $rolesArr, true) || in_array('siswa', $rolesArr, true) || in_array('ketua_kelas', $rolesArr, true)) {
                        $mapped4[] = 'orang_tua';
                    }
                }
                $order4   = ['admin', 'bendahara', 'guru_bk', 'orang_tua'];
                $finalArr = array_values(array_intersect($order4, array_unique($mapped4)));
                $rolesCsv = implode(',', $finalArr) ?: 'orang_tua';

                $stU->execute([
                    'luid'  => (int)$u['id'],
                    'uname' => (string)$u['username'],
                    'email' => !empty($u['email']) ? (string)$u['email'] : null,
                    'fname' => (string)($u['full_name'] ?: $u['username']),
                    'phash' => (string)($u['password_hash'] ?? ''),
                    'rcsv'  => $rolesCsv,
                    'av'    => !empty($u['avatar']) ? (string)$u['avatar'] : null,
                    'act'   => isset($u['is_active']) ? (int)$u['is_active'] : 1,
                ]);
                $counts['users']++;
            }
        }
        // Build map learn_user_id => local id
        foreach ($pdo->query("SELECT id, learn_user_id FROM siakad_users WHERE learn_user_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $userMap[(int)$r['learn_user_id']] = (int)$r['id'];
        }

        // 3. Kelas
        if (!empty($data['kelas'])) {
            $stK = $pdo->prepare("
                INSERT INTO siakad_kelas (learn_kelas_id, nama_kelas, kode_kelas, tingkat, tahun_pelajaran, synced_at)
                VALUES (:lkid, :nama, :kode, :tingkat, :tp, NOW())
                ON DUPLICATE KEY UPDATE
                    nama_kelas = VALUES(nama_kelas),
                    kode_kelas = VALUES(kode_kelas),
                    tingkat = VALUES(tingkat),
                    tahun_pelajaran = VALUES(tahun_pelajaran),
                    synced_at = NOW()
            ");
            foreach ($data['kelas'] as $k) {
                $stK->execute([
                    'lkid'    => (int)$k['id'],
                    'nama'    => (string)$k['nama_kelas'],
                    'kode'    => !empty($k['kode_kelas']) ? (string)$k['kode_kelas'] : null,
                    'tingkat' => siakad_detect_tingkat((string)$k['nama_kelas']),
                    'tp'      => (string)($k['tahun_pelajaran'] ?? '2026/2027'),
                ]);
                $counts['kelas']++;
            }
        }
        $kelasMap = []; // learn_kelas_id => siakad_kelas.id
        foreach ($pdo->query("SELECT id, learn_kelas_id FROM siakad_kelas")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $kelasMap[(int)$r['learn_kelas_id']] = (int)$r['id'];
        }

        // 4. Guru
        if (!empty($data['guru'])) {
            $stG = $pdo->prepare("
                INSERT INTO siakad_guru (learn_guru_id, id_user, nama_guru, nip, nuptk, jenis_kelamin, no_hp, email, status_kepegawaian, synced_at)
                VALUES (:lgid, :uid, :nama, :nip, :nuptk, :jk, :hp, :em, :st, NOW())
                ON DUPLICATE KEY UPDATE
                    id_user = VALUES(id_user),
                    nama_guru = VALUES(nama_guru),
                    nip = VALUES(nip),
                    nuptk = VALUES(nuptk),
                    jenis_kelamin = VALUES(jenis_kelamin),
                    no_hp = VALUES(no_hp),
                    email = VALUES(email),
                    status_kepegawaian = VALUES(status_kepegawaian),
                    synced_at = NOW()
            ");
            foreach ($data['guru'] as $g) {
                $localUid = !empty($g['id_user']) ? ($userMap[(int)$g['id_user']] ?? null) : null;
                $stG->execute([
                    'lgid'  => (int)$g['id'],
                    'uid'   => $localUid,
                    'nama'  => (string)$g['nama_guru'],
                    'nip'   => $g['nip'] ?: null,
                    'nuptk' => $g['nuptk'] ?: null,
                    'jk'    => in_array($g['jenis_kelamin'] ?? 'L', ['L', 'P'], true) ? $g['jenis_kelamin'] : 'L',
                    'hp'    => $g['no_hp'] ?: null,
                    'em'    => $g['email'] ?: null,
                    'st'    => $g['status_kepegawaian'] ?: 'Tetap Yayasan',
                ]);
                $counts['guru']++;
            }
        }

        // 5. Siswa (TIDAK menimpa rfid_uid, potongan_gsm_nominal, keterangan_beasiswa, status_siswa!)
        if (!empty($data['siswa'])) {
            $stS = $pdo->prepare("
                INSERT INTO siakad_siswa
                (learn_siswa_id, id_kelas, nisn, nis, foto, nama_lengkap, tempat_lahir, tanggal_lahir, alamat, no_hp, gmail, synced_at)
                VALUES (:lsid, :kid, :nisn, :nis, :foto, :nama, :tmpl, :tgll, :alm, :hp, :gm, NOW())
                ON DUPLICATE KEY UPDATE
                    id_kelas = VALUES(id_kelas),
                    nisn = VALUES(nisn),
                    nis = VALUES(nis),
                    foto = VALUES(foto),
                    nama_lengkap = VALUES(nama_lengkap),
                    tempat_lahir = VALUES(tempat_lahir),
                    tanggal_lahir = VALUES(tanggal_lahir),
                    alamat = VALUES(alamat),
                    no_hp = VALUES(no_hp),
                    gmail = VALUES(gmail),
                    synced_at = NOW()
            ");
            foreach ($data['siswa'] as $sw) {
                $localKid = !empty($sw['id_kelas']) ? ($kelasMap[(int)$sw['id_kelas']] ?? null) : null;
                $fotoSync = !empty($sw['foto']) ? (string)$sw['foto'] : (!empty($sw['foto_url']) ? (string)$sw['foto_url'] : null);
                if ($fotoSync !== null && stripos($fotoSync, 'uploads/profiles/') !== false) {
                    $fotoSync = null;
                }
                $stS->execute([
                    'lsid' => (int)$sw['id'],
                    'kid'  => $localKid,
                    'nisn' => (string)($sw['nisn'] ?? ''),
                    'nis'  => (string)($sw['nis'] ?? ''),
                    'foto' => $fotoSync,
                    'nama' => (string)$sw['nama_lengkap'],
                    'tmpl' => $sw['tempat_lahir'] ?: null,
                    'tgll' => !empty($sw['tanggal_lahir']) ? $sw['tanggal_lahir'] : null,
                    'alm'  => $sw['alamat'] ?: null,
                    'hp'   => $sw['no_hp'] ?: null,
                    'gm'   => $sw['gmail'] ?: null,
                ]);
                $counts['siswa']++;
            }
        }
        $siswaMap = []; // learn_siswa_id => siakad_siswa.id
        foreach ($pdo->query("SELECT id, learn_siswa_id FROM siakad_siswa")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $siswaMap[(int)$r['learn_siswa_id']] = (int)$r['id'];
        }

        // 6. Orang Tua & Relasi Multi-Anak
        if (!empty($data['orang_tua'])) {
            $stO = $pdo->prepare("
                INSERT INTO siakad_orang_tua
                (learn_ortu_id, id_user, nama_ayah, no_hp_ayah, pekerjaan_ayah, nama_ibu, no_hp_ibu, pekerjaan_ibu, nama_wali, no_hp_wali, email_gmail, alamat, synced_at)
                VALUES (:loid, :uid, :na, :hpa, :pka, :ni, :hpi, :pki, :nw, :hpw, :em, :alm, NOW())
                ON DUPLICATE KEY UPDATE
                    id_user = VALUES(id_user),
                    nama_ayah = VALUES(nama_ayah),
                    no_hp_ayah = VALUES(no_hp_ayah),
                    pekerjaan_ayah = VALUES(pekerjaan_ayah),
                    nama_ibu = VALUES(nama_ibu),
                    no_hp_ibu = VALUES(no_hp_ibu),
                    pekerjaan_ibu = VALUES(pekerjaan_ibu),
                    nama_wali = VALUES(nama_wali),
                    no_hp_wali = VALUES(no_hp_wali),
                    email_gmail = VALUES(email_gmail),
                    alamat = VALUES(alamat),
                    synced_at = NOW()
            ");
            foreach ($data['orang_tua'] as $o) {
                $localUid = !empty($o['id_user']) ? ($userMap[(int)$o['id_user']] ?? null) : null;
                $stO->execute([
                    'loid' => (int)$o['id'],
                    'uid'  => $localUid,
                    'na'   => $o['nama_ayah'] ?: null,
                    'hpa'  => $o['no_hp_ayah'] ?: null,
                    'pka'  => $o['pekerjaan_ayah'] ?: null,
                    'ni'   => $o['nama_ibu'] ?: null,
                    'hpi'  => $o['no_hp_ibu'] ?: null,
                    'pki'  => $o['pekerjaan_ibu'] ?: null,
                    'nw'   => $o['nama_wali'] ?: null,
                    'hpw'  => $o['no_hp_wali'] ?: null,
                    'em'   => $o['email_gmail'] ?: null,
                    'alm'  => $o['alamat'] ?: null,
                ]);
                $counts['orang_tua']++;
            }
        }
        $ortuMap = [];
        foreach ($pdo->query("SELECT id, learn_ortu_id FROM siakad_orang_tua")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ortuMap[(int)$r['learn_ortu_id']] = (int)$r['id'];
        }

        if (!empty($data['orang_tua_siswa'])) {
            $stRel = $pdo->prepare("
                INSERT INTO siakad_orang_tua_siswa (id_orang_tua, id_siswa, hubungan, is_primary)
                VALUES (:oid, :sid, :hub, :prim)
                ON DUPLICATE KEY UPDATE hubungan = VALUES(hubungan), is_primary = VALUES(is_primary)
            ");
            foreach ($data['orang_tua_siswa'] as $rel) {
                $oid = $ortuMap[(int)$rel['id_orang_tua']] ?? null;
                $sid = $siswaMap[(int)$rel['id_siswa']] ?? null;
                if ($oid && $sid) {
                    $stRel->execute([
                        'oid'  => $oid,
                        'sid'  => $sid,
                        'hub'  => (string)($rel['hubungan'] ?? 'Orang Tua Kandung'),
                        'prim' => isset($rel['is_primary']) ? (int)$rel['is_primary'] : 1,
                    ]);
                    $counts['orang_tua_siswa']++;
                }
            }
        }

        // 7. Rekap Nilai Mapel Lengkap (E-Rapor — 100% Murni dari Ilmuna Learn: Tugas, Proyek, LKPD, Diagnostik, Formatif, Sumatif LM, STS, SAS, Afektif, Psikomotorik, Deskripsi)
        siakad_ensure_erapor_nilai_schema($pdo);
        if (!empty($data['rekap_nilai'])) {
            $stN = $pdo->prepare("
                INSERT INTO erapor_nilai_sync
                (id_siswa, id_kelas, learn_mapel_id, nama_mapel, kktp, tahun_pelajaran, semester,
                 rata_tugas, nilai_proyek, rata_lkpd, rata_diagnostik, rata_formatif, rata_sumatif_materi, nilai_sts, nilai_asas,
                 rata_kognitif, rata_afektif, predikat_afektif, deskripsi_afektif,
                 rata_psikomotorik, predikat_psikomotorik, deskripsi_psikomotorik,
                 nilai_akhir, nilai_toleransi, predikat, status_kktp,
                 deskripsi_capaian_tertinggi, deskripsi_capaian_perlu_bimbingan, synced_at)
                VALUES
                (:sid, :kid, :mid, :nmap, :kktp, :tp, :sem,
                 :tgs, :pry, :lkp, :dig, :fmt, :sml, :sts, :sas,
                 :kog, :afe, :pafe, :dafe,
                 :psi, :ppsi, :dpsi,
                 :na, :tol, :pred, :st_kktp,
                 :dtop, :dbim, NOW())
                ON DUPLICATE KEY UPDATE
                    id_kelas = VALUES(id_kelas),
                    nama_mapel = VALUES(nama_mapel),
                    kktp = VALUES(kktp),
                    rata_tugas = VALUES(rata_tugas),
                    nilai_proyek = VALUES(nilai_proyek),
                    rata_lkpd = VALUES(rata_lkpd),
                    rata_diagnostik = VALUES(rata_diagnostik),
                    rata_formatif = VALUES(rata_formatif),
                    rata_sumatif_materi = VALUES(rata_sumatif_materi),
                    nilai_sts = VALUES(nilai_sts),
                    nilai_asas = VALUES(nilai_asas),
                    rata_kognitif = VALUES(rata_kognitif),
                    rata_afektif = VALUES(rata_afektif),
                    predikat_afektif = VALUES(predikat_afektif),
                    deskripsi_afektif = VALUES(deskripsi_afektif),
                    rata_psikomotorik = VALUES(rata_psikomotorik),
                    predikat_psikomotorik = VALUES(predikat_psikomotorik),
                    deskripsi_psikomotorik = VALUES(deskripsi_psikomotorik),
                    nilai_akhir = VALUES(nilai_akhir),
                    nilai_toleransi = VALUES(nilai_toleransi),
                    predikat = VALUES(predikat),
                    status_kktp = VALUES(status_kktp),
                    deskripsi_capaian_tertinggi = VALUES(deskripsi_capaian_tertinggi),
                    deskripsi_capaian_perlu_bimbingan = VALUES(deskripsi_capaian_perlu_bimbingan),
                    synced_at = NOW()
            ");
            foreach ($data['rekap_nilai'] as $rn) {
                $sid = $siswaMap[(int)$rn['id_siswa']] ?? null;
                $kid = $kelasMap[(int)$rn['id_kelas']] ?? null;
                if (!$sid || !$kid) continue;
                $stN->execute([
                    'sid'     => $sid,
                    'kid'     => $kid,
                    'mid'     => (int)$rn['learn_mapel_id'],
                    'nmap'    => (string)$rn['nama_mapel'],
                    'kktp'    => isset($rn['kktp']) && $rn['kktp'] !== null ? (float)$rn['kktp'] : 75.00,
                    'tp'      => (string)($rn['tahun_pelajaran'] ?? '2026/2027'),
                    'sem'     => in_array($rn['semester'] ?? 'Ganjil', ['Ganjil', 'Genap'], true) ? $rn['semester'] : 'Ganjil',
                    'tgs'     => isset($rn['rata_tugas']) && $rn['rata_tugas'] !== null ? (float)$rn['rata_tugas'] : null,
                    'pry'     => isset($rn['nilai_proyek']) && $rn['nilai_proyek'] !== null ? (float)$rn['nilai_proyek'] : null,
                    'lkp'     => isset($rn['rata_lkpd']) && $rn['rata_lkpd'] !== null ? (float)$rn['rata_lkpd'] : null,
                    'dig'     => isset($rn['rata_diagnostik']) && $rn['rata_diagnostik'] !== null ? (float)$rn['rata_diagnostik'] : null,
                    'fmt'     => isset($rn['rata_formatif']) && $rn['rata_formatif'] !== null ? (float)$rn['rata_formatif'] : null,
                    'sml'     => isset($rn['rata_sumatif_materi']) && $rn['rata_sumatif_materi'] !== null ? (float)$rn['rata_sumatif_materi'] : null,
                    'sts'     => isset($rn['nilai_sts']) && $rn['nilai_sts'] !== null ? (float)$rn['nilai_sts'] : null,
                    'sas'     => isset($rn['nilai_asas']) && $rn['nilai_asas'] !== null ? (float)$rn['nilai_asas'] : null,
                    'kog'     => isset($rn['rata_kognitif']) && $rn['rata_kognitif'] !== null ? (float)$rn['rata_kognitif'] : null,
                    'afe'     => isset($rn['rata_afektif']) && $rn['rata_afektif'] !== null ? (float)$rn['rata_afektif'] : null,
                    'pafe'    => !empty($rn['predikat_afektif']) ? (string)$rn['predikat_afektif'] : null,
                    'dafe'    => !empty($rn['deskripsi_afektif']) ? (string)$rn['deskripsi_afektif'] : null,
                    'psi'     => isset($rn['rata_psikomotorik']) && $rn['rata_psikomotorik'] !== null ? (float)$rn['rata_psikomotorik'] : null,
                    'ppsi'    => !empty($rn['predikat_psikomotorik']) ? (string)$rn['predikat_psikomotorik'] : null,
                    'dpsi'    => !empty($rn['deskripsi_psikomotorik']) ? (string)$rn['deskripsi_psikomotorik'] : null,
                    'na'      => isset($rn['nilai_akhir']) && $rn['nilai_akhir'] !== null ? (float)$rn['nilai_akhir'] : null,
                    'tol'     => isset($rn['nilai_toleransi']) && $rn['nilai_toleransi'] !== null ? (float)$rn['nilai_toleransi'] : 0.00,
                    'pred'    => !empty($rn['predikat']) ? (string)$rn['predikat'] : null,
                    'st_kktp' => !empty($rn['status_kktp']) ? (string)$rn['status_kktp'] : null,
                    'dtop'    => !empty($rn['deskripsi_capaian_tertinggi']) ? (string)$rn['deskripsi_capaian_tertinggi'] : null,
                    'dbim'    => !empty($rn['deskripsi_capaian_perlu_bimbingan']) ? (string)$rn['deskripsi_capaian_perlu_bimbingan'] : null,
                ]);
                $counts['nilai']++;
            }
        }

        $pdo->commit();

        $totalSynced = array_sum($counts);
        $summaryMsg  = sprintf(
            'Sinkronisasi (%s) selesai via %s: Sekolah=%d, Users=%d, Kelas=%d, Guru=%d, Siswa=%d, Ortu=%d, Relasi=%d, Nilai=%d.',
            $scope, $transport,
            $counts['sekolah'], $counts['users'], $counts['kelas'], $counts['guru'],
            $counts['siswa'], $counts['orang_tua'], $counts['orang_tua_siswa'], $counts['nilai']
        );
        siakad_log_sync($pdo, 'learn', $scope, $totalSynced, 'success', $summaryMsg);

        return [
            'success'   => true,
            'transport' => $transport,
            'counts'    => $counts,
            'total'     => $totalSynced,
            'message'   => $summaryMsg,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        siakad_log_sync($pdo, 'learn', $scope, 0, 'error', $e->getMessage());
        return ['success' => false, 'message' => 'Gagal menyimpan hasil sinkronisasi: ' . $e->getMessage()];
    }
}

function siakad_log_sync(PDO $pdo, string $source, string $syncType, int $records, string $status, string $message): void {
    try {
        $st = $pdo->prepare("
            INSERT INTO siakad_sync_logs (source_app, sync_type, records_synced, status, message)
            VALUES (:src, :typ, :rec, :stt, :msg)
        ");
        $st->execute([
            'src' => in_array($source, ['learn', 'sso'], true) ? $source : 'learn',
            'typ' => substr($syncType, 0, 80),
            'rec' => $records,
            'stt' => $status === 'error' ? 'error' : 'success',
            'msg' => $message,
        ]);
    } catch (Throwable $e) {}
}

/**
 * Kirim Signed HMAC-SHA256 POST request ke Ilmuna Learn API (/api/siakad-sync.php)
 */
function siakad_post_to_learn_api(array $payload): array {
    $apiUrl = defined('LEARN_API_SYNC_URL') ? LEARN_API_SYNC_URL : '';
    if ($apiUrl === '' || !function_exists('curl_init')) {
        return ['ok' => false, 'transport' => 'none'];
    }
    $bodyJson  = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ts        = (string)time();
    $nonce     = bin2hex(random_bytes(16));
    $canonical = implode("\n", ['POST', '/api/siakad-sync', $ts, $nonce, hash('sha256', $bodyJson)]);
    $signature = hash_hmac('sha256', $canonical, LEARN_SYNC_PRIVATE_KEY);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $bodyJson,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json; charset=UTF-8',
            'Accept: application/json',
            'X-Siakad-Public-Key: ' . LEARN_SYNC_PUBLIC_KEY,
            'X-Siakad-Timestamp: ' . $ts,
            'X-Siakad-Nonce: ' . $nonce,
            'X-Siakad-Signature: ' . $signature,
        ],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code === 200 && is_string($resp) && $resp !== '') {
        $decoded = json_decode($resp, true);
        if (is_array($decoded) && !empty($decoded['success'])) {
            return ['ok' => true, 'transport' => 'hmac_api', 'response' => $decoded];
        }
    }
    return ['ok' => false, 'transport' => 'none'];
}

/**
 * Format Tanggal Hijriyah (Kalender Islami Umm al-Qura) — Identik dengan Kurikulum & Kalender di Ilmuna Learn
 */
function siakad_get_tanggal_hijriyah(string $dateStr, string $format = 'd MMM'): string {
    static $fmtShort = null;
    static $fmtFull  = null;

    if (!class_exists('IntlDateFormatter')) {
        return '';
    }
    try {
        if ($format === 'full') {
            if ($fmtFull === null) {
                $fmtFull = new IntlDateFormatter(
                    'id_ID@calendar=islamic-umalqura',
                    IntlDateFormatter::NONE,
                    IntlDateFormatter::NONE,
                    'Asia/Jakarta',
                    IntlDateFormatter::TRADITIONAL,
                    'd MMMM y'
                );
            }
            return (string)$fmtFull->format(new DateTime($dateStr));
        }
        if ($fmtShort === null) {
            $fmtShort = new IntlDateFormatter(
                'id_ID@calendar=islamic-umalqura',
                IntlDateFormatter::NONE,
                IntlDateFormatter::NONE,
                'Asia/Jakarta',
                IntlDateFormatter::TRADITIONAL,
                'd MMM'
            );
        }
        return (string)$fmtShort->format(new DateTime($dateStr));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Deteksi Peristiwa / Hari Besar Islam dari Tanggal Hijriyah (Identik dengan getEventIslami di learn/dashboard/admin/curriculum.php)
 */
function siakad_get_event_islami(string $dateStr): ?array {
    $hijriFull = siakad_get_tanggal_hijriyah($dateStr, 'full');
    if ($hijriFull === '') return null;

    if (!preg_match('/^(\d+)\s+([a-zA-Z\']+)\s+(\d+)/', trim($hijriFull), $m)) {
        return null;
    }

    $day   = (int)$m[1];
    $month = strtolower($m[2]);
    $year  = (int)$m[3];

    if ($month === 'muharam') {
        if ($day === 1)  return ['nama' => "Tahun Baru Islam 1 Muharram {$year} H (Kalender Islam NU Online)", 'status' => 'Libur Nasional'];
        if ($day === 10) return ['nama' => "Hari Asyura 10 Muharram {$year} H (Kalender Islam Falakiyah NU)", 'status' => 'Libur Khusus Keagamaan'];
    }
    if ($month === 'rabiulawal' && $day === 12) {
        return ['nama' => 'Maulid Nabi Muhammad SAW (Kalender Islam NU Online)', 'status' => 'Libur Nasional'];
    }
    if ($month === 'rajab' && $day === 27) {
        return ['nama' => "Isra' Mi'raj Nabi Muhammad SAW (Kalender Islam NU Online)", 'status' => 'Libur Nasional'];
    }
    if (($month === 'syakban' || $month === 'syaban' || strpos($month, 'ban') !== false) && $day === 15) {
        return ['nama' => "Malam Nisfu Sya'ban (Kalender Islam Falakiyah NU)", 'status' => 'Libur Khusus Keagamaan'];
    }
    if ($month === 'ramadan') {
        if ($day === 1)  return ['nama' => "Awal Puasa Ramadhan {$year} H (Kalender Islam Falakiyah NU Online)", 'status' => 'Libur Khusus Keagamaan'];
        if ($day === 17) return ['nama' => "Peringatan Nuzulul Qur'an 17 Ramadhan (Kalender Islam NU Online)", 'status' => 'Libur Khusus Keagamaan'];
        if ($day >= 28)  return ['nama' => 'Libur Akhir Ramadhan & Persiapan Hari Raya (Kalender Islam NU)', 'status' => 'Libur Khusus Keagamaan'];
    }
    if ($month === 'syawal') {
        if ($day === 1) return ['nama' => "Hari Raya Idul Fitri {$year} H (Kalender Islam NU Online)", 'status' => 'Libur Nasional'];
        if ($day === 2) return ['nama' => 'Hari Raya Idul Fitri Hari ke-2 (Kalender Islam NU Online)', 'status' => 'Libur Nasional'];
        if ($day >= 3 && $day <= 5) return ['nama' => 'Cuti Bersama Hari Raya Idul Fitri (Kalender Islam NU)', 'status' => 'Libur Nasional'];
    }
    if ($month === 'zulhijah') {
        if ($day === 10) return ['nama' => "Hari Raya Idul Adha {$year} H (Kalender Islam NU Online)", 'status' => 'Libur Nasional'];
        if ($day >= 11 && $day <= 13) return ['nama' => 'Hari Tasyrik (Kalender Islam Falakiyah NU)', 'status' => 'Libur Khusus Keagamaan'];
    }

    return null;
}

/**
 * Ambil Libur Nasional & Cuti Bersama dari Tanggal Merah API (https://tanggalmerah.upset.dev/api/holidays?year=YYYY)
 * Sama persis dengan fetchLiburNasionalFromAPI($year) pada Kurikulum & Kalender di Ilmuna Learn,
 * dilengkapi cache lokal dan auto-sync ke tabel kalender_pendidikan di database Learn.
 */
function siakad_fetch_tanggal_merah_api_year(int $year): array {
    static $memCache = [];
    if (isset($memCache[$year])) {
        return $memCache[$year];
    }

    $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ilmuna_tanggalmerah_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'holidays_' . $year . '.json';

    // Gunakan file cache jika masih segar (24 jam)
    if (is_file($cacheFile) && (time() - (int)@filemtime($cacheFile)) < 86400) {
        $cachedRaw = @file_get_contents($cacheFile);
        $decoded   = $cachedRaw ? json_decode($cachedRaw, true) : null;
        if (is_array($decoded)) {
            $memCache[$year] = $decoded;
            return $decoded;
        }
    }

    // Jika tahun tersebut sudah memiliki >= 10 baris Libur Nasional di kalender_pendidikan Learn, tidak perlu memblokir request dengan HTTP keluar kecuali cache belum ada
    $learnPdo = getLearnDBConnection();
    $existingDbCount = 0;
    if ($learnPdo) {
        try {
            $stCnt = $learnPdo->prepare("SELECT COUNT(*) FROM kalender_pendidikan WHERE YEAR(tanggal) = :yr AND status_hari = 'Libur Nasional'");
            $stCnt->execute(['yr' => $year]);
            $existingDbCount = (int)$stCnt->fetchColumn();
        } catch (Throwable $e) {}
    }

    $url  = 'https://tanggalmerah.upset.dev/api/holidays?year=' . $year;
    $resp = false;
    $timeoutSec = ($existingDbCount >= 8) ? 3 : 8;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Ilmuna-SIAKAD-Kaldik/2.0',
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
    }
    if (!$resp && $existingDbCount < 8) {
        $ctx = stream_context_create([
            'http' => ['timeout' => $timeoutSec, 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'ignore_errors' => true],
            'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
    }

    $results = [];
    if ($resp) {
        $payload = json_decode((string)$resp, true);
        if (is_array($payload) && !empty($payload['success']) && !empty($payload['data']) && is_array($payload['data'])) {
            $hariMap = [
                'Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
                'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu',
            ];
            $stUpLearn = null;
            if ($learnPdo) {
                try {
                    $stUpLearn = $learnPdo->prepare("
                        INSERT INTO kalender_pendidikan
                            (tahun_pelajaran, semester, tanggal, hari, status_hari, keterangan)
                        VALUES (:tp, :sem, :tgl, :hr, 'Libur Nasional', :ket)
                        ON DUPLICATE KEY UPDATE
                            status_hari = CASE WHEN status_hari = 'Efektif KBM' THEN 'Libur Nasional' ELSE status_hari END,
                            keterangan  = CASE WHEN status_hari = 'Efektif KBM' OR keterangan = '' OR keterangan IS NULL THEN VALUES(keterangan) ELSE keterangan END
                    ");
                } catch (Throwable $e) {}
            }

            foreach ($payload['data'] as $item) {
                $rawDate = trim((string)($item['date'] ?? ''));
                if (!preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $rawDate, $mD)) {
                    continue;
                }
                $type   = strtolower(trim((string)($item['type'] ?? 'holiday')));
                $isCuti = ($type === 'leave');
                $ket    = trim((string)($item['name'] ?? 'Libur Nasional'));
                if ($isCuti && stripos($ket, 'cuti bersama') === false) {
                    $ket .= ' (Cuti Bersama)';
                }
                $results[$rawDate] = [
                    'tanggal'     => $rawDate,
                    'status_hari' => 'Libur Nasional',
                    'keterangan'  => $ket . ' [Tanggal Merah API]',
                    'source'      => 'tanggalmerah.upset.dev',
                ];

                // Sinkronkan juga ke tabel kalender_pendidikan di DB Learn agar Kaldik Learn & SIAKAD selalu 100% identik
                if ($stUpLearn) {
                    try {
                        $yr  = (int)$mD[1];
                        $mon = (int)$mD[2];
                        $tp  = ($mon >= 7) ? ($yr . '/' . ($yr + 1)) : (($yr - 1) . '/' . $yr);
                        $sem = ($mon >= 7) ? 'Ganjil' : 'Genap';
                        $hr  = $hariMap[date('l', strtotime($rawDate))] ?? 'Senin';
                        $stUpLearn->execute([
                            'tp'  => $tp,
                            'sem' => $sem,
                            'tgl' => $rawDate,
                            'hr'  => $hr,
                            'ket' => $ket,
                        ]);
                    } catch (Throwable $e) {}
                }
            }
        }
    }

    @file_put_contents($cacheFile, json_encode($results, JSON_UNESCAPED_UNICODE), LOCK_EX);
    $memCache[$year] = $results;
    return $results;
}

/**
 * Ambil daftar Tanggal Merah / Hari Libur terpadu yang 100% SAMA dengan Kurikulum & Kalender di Ilmuna Learn:
 *   1. Tabel `kalender_pendidikan` & `hari_efektif` di LMS Ilmuna Learn (`Libur Nasional`, `Libur Khusus Keagamaan`, `Libur Semester`)
 *   2. Tanggal Merah API (`https://tanggalmerah.upset.dev/api/holidays?year=YYYY`)
 *   3. Kalender Hijriyah / Hari Besar Islam (`siakad_get_event_islami`: Tahun Baru Islam, Maulid Nabi, Isra Mi'raj, Ramadhan, Idul Fitri, Idul Adha, Hari Tasyrik)
 *   4. Hari Minggu (Libur Akhir Pekan)
 */
function siakad_get_kaldik_holidays(?string $startDate = null, ?string $endDate = null): array {
    static $cachedDb = null;

    if ($cachedDb === null) {
        $cachedDb = [];
        // 1. Ambil dari DB lokal uofruaju_learn_ilmuna (kalender_pendidikan & hari_efektif) atau API HMAC
        $learnPdo = getLearnDBConnection();
        if ($learnPdo) {
            try {
                $rows = $learnPdo->query("
                    SELECT tanggal, hari, status_hari, keterangan
                    FROM kalender_pendidikan
                    WHERE status_hari IN ('Libur Nasional', 'Libur Khusus Keagamaan', 'Libur Semester')
                    ORDER BY tanggal ASC
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $cachedDb[(string)$r['tanggal']] = [
                        'tanggal'     => (string)$r['tanggal'],
                        'status_hari' => (string)$r['status_hari'],
                        'keterangan'  => (string)($r['keterangan'] ?: $r['status_hari']),
                    ];
                }
            } catch (Throwable $e) {}
        } else {
            $fetched = siakad_fetch_from_learn('kaldik');
            if (!empty($fetched['ok']) && !empty($fetched['data']['kalender_libur'])) {
                foreach ($fetched['data']['kalender_libur'] as $r) {
                    $cachedDb[(string)$r['tanggal']] = [
                        'tanggal'     => (string)$r['tanggal'],
                        'status_hari' => (string)$r['status_hari'],
                        'keterangan'  => (string)($r['keterangan'] ?: $r['status_hari']),
                    ];
                }
            }
        }
    }

    if ($startDate === null || $endDate === null) {
        $curY = (int)date('Y');
        $apiHolidays = siakad_fetch_tanggal_merah_api_year($curY);
        return array_replace($apiHolidays, $cachedDb);
    }

    // Pastikan Tanggal Merah API untuk tahun pada rentang tanggal ini ikut dimuat
    $y1 = (int)substr($startDate, 0, 4);
    $y2 = (int)substr($endDate, 0, 4);
    $apiByDate = [];
    for ($yr = $y1; $yr <= $y2; $yr++) {
        if ($yr >= 2020 && $yr <= 2100) {
            foreach (siakad_fetch_tanggal_merah_api_year($yr) as $dKey => $dVal) {
                $apiByDate[$dKey] = $dVal;
            }
        }
    }

    $result = [];
    $curTs  = strtotime($startDate);
    $endTs  = strtotime($endDate);
    while ($curTs !== false && $endTs !== false && $curTs <= $endTs) {
        $ymd = date('Y-m-d', $curTs);
        $dow = (int)date('N', $curTs);
        if (isset($cachedDb[$ymd])) {
            $result[$ymd] = $cachedDb[$ymd];
        } elseif (isset($apiByDate[$ymd])) {
            $result[$ymd] = $apiByDate[$ymd];
        } else {
            $islami = siakad_get_event_islami($ymd);
            if ($islami) {
                $result[$ymd] = [
                    'tanggal'     => $ymd,
                    'status_hari' => (string)$islami['status'],
                    'keterangan'  => (string)$islami['nama'],
                ];
            } elseif ($dow === 7) {
                $result[$ymd] = [
                    'tanggal'     => $ymd,
                    'status_hari' => 'Libur Akhir Pekan',
                    'keterangan'  => 'Hari Minggu (Tanggal Merah)',
                ];
            }
        }
        $curTs = strtotime('+1 day', $curTs);
    }
    return $result;
}

/**
 * Cek apakah sebuah tanggal adalah Tanggal Merah / Hari Libur (Minggu atau Kalender Pendidikan LMS)
 */
function siakad_is_holiday_date(string $tanggal): ?array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) return null;
    $all = siakad_get_kaldik_holidays($tanggal, $tanggal);
    return $all[$tanggal] ?? null;
}

/**
 * Sinkronisasi & Ambil Daftar Perizinan Siswa dari LMS Ilmuna Learn (dan otomatis upsert yang Disetujui ke absensi_harian SIAKAD)
 */
function siakad_fetch_and_sync_learn_perizinan(PDO $pdo, int $idKelasSiakad = 0, int $bulan = 0, int $tahun = 0): array {
    $rawList   = [];
    $transport = 'local_db';
    $learnBase = rtrim((string)preg_replace('#/api/siakad-sync\.php$#i', '', defined('LEARN_API_SYNC_URL') ? LEARN_API_SYNC_URL : 'http://localhost/learn'), '/');

    // Coba via Signed HMAC API terlebih dulu jika tersedia, fallback ke getLearnDBConnection()
    $learnPdo = getLearnDBConnection();
    if ($learnPdo) {
        try {
            $rawList = $learnPdo->query("
                SELECT pz.*,
                       s.nis, s.nisn, s.nama_lengkap AS nama_siswa, s.foto AS foto_siswa, s.id_kelas AS learn_kelas_id,
                       k.nama_kelas,
                       mp.nama_mata_pelajaran,
                       jp.hari AS jadwal_hari, jp.jam_ke, jp.jam_mulai AS waktu_mulai, jp.jam_selesai AS waktu_selesai
                FROM perizinan pz
                JOIN siswa s ON s.id = pz.id_siswa
                LEFT JOIN kelas k ON k.id = s.id_kelas
                LEFT JOIN kelas_mata_pelajaran kmp ON kmp.id = pz.id_kelas_mata_pelajaran
                LEFT JOIN mata_pelajaran mp ON mp.id = kmp.id_mata_pelajaran
                LEFT JOIN jadwal_pelajaran jp ON jp.id = pz.id_jadwal
                ORDER BY
                    CASE WHEN pz.approval_guru = 'Pending' THEN 0 ELSE 1 END ASC,
                    pz.tanggal_izin DESC, pz.created_at DESC
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
    } else {
        $apiRes = siakad_fetch_from_learn('perizinan');
        if (!empty($apiRes['ok']) && isset($apiRes['data']['perizinan'])) {
            $rawList   = $apiRes['data']['perizinan'];
            $transport = 'hmac_api';
        }
    }

    // Peta siswa SIAKAD berdasarkan learn_siswa_id, nis, dan nisn
    $byLearnId = [];
    $byNis     = [];
    $byNisn    = [];
    foreach ($pdo->query("SELECT id, learn_siswa_id, id_kelas, nis, nisn, nama_lengkap FROM siakad_siswa")->fetchAll(PDO::FETCH_ASSOC) as $sw) {
        if (!empty($sw['learn_siswa_id'])) $byLearnId[(int)$sw['learn_siswa_id']] = $sw;
        if (!empty($sw['nis'])) $byNis[(string)$sw['nis']] = $sw;
        if (!empty($sw['nisn'])) $byNisn[(string)$sw['nisn']] = $sw;
    }

    $stUpAbs = $pdo->prepare("
        INSERT INTO absensi_harian
        (id_siswa, id_kelas, tanggal, status, durasi_terlambat_menit, metode, keterangan)
        VALUES (:sid, :kid, :tgl, :st, 0, 'Wali Kelas', :ket)
        ON DUPLICATE KEY UPDATE
            status = CASE WHEN status IN ('H', 'T') AND jam_masuk IS NOT NULL THEN status ELSE VALUES(status) END,
            keterangan = COALESCE(NULLIF(keterangan, ''), VALUES(keterangan))
    ");

    $filtered    = [];
    $pendingCnt  = 0;
    $approvedCnt = 0;

    foreach ($rawList as $row) {
        $swLocal = $byLearnId[(int)($row['id_siswa'] ?? 0)]
            ?? ($byNis[(string)($row['nis'] ?? '')] ?? ($byNisn[(string)($row['nisn'] ?? '')] ?? null));
        if (!$swLocal) continue;

        $sidLocal = (int)$swLocal['id'];
        $kidLocal = (int)($swLocal['id_kelas'] ?? 0);
        $tglIzin  = (string)($row['tanggal_izin'] ?? '');

        // Jika perizinan sudah disetujui di LMS & bukan hari libur, otomatis sinkronkan ke absensi_harian SIAKAD
        $isApproved = (($row['status_perizinan'] ?? '') === 'Disetujui' || ($row['approval_guru'] ?? '') === 'Approved');
        if ($isApproved && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglIzin) && !siakad_is_holiday_date($tglIzin)) {
            $stCode = (($row['jenis_izin'] ?? '') === 'Sakit') ? 'S' : 'I';
            $ketTxt = '[Perizinan LMS: ' . ($row['jenis_izin'] ?? 'Izin') . '] ' . trim((string)($row['alasan'] ?? ''));
            try {
                $stUpAbs->execute([
                    'sid' => $sidLocal,
                    'kid' => $kidLocal ?: null,
                    'tgl' => $tglIzin,
                    'st'  => $stCode,
                    'ket' => $ketTxt,
                ]);
            } catch (Throwable $e) {}
        }

        // Filter tampilan berdasarkan kelas & bulan/tahun jika diminta
        if ($idKelasSiakad > 0 && $kidLocal !== $idKelasSiakad) {
            continue;
        }
        if ($bulan > 0 && $tahun > 0 && preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $tglIzin, $mTgl)) {
            if ((int)$mTgl[1] !== $tahun || (int)$mTgl[2] !== $bulan) {
                // Tetap tampilkan yang masih Pending agar admin/guru tidak melewatkan izin yang belum diproses
                if (($row['approval_guru'] ?? '') !== 'Pending') {
                    continue;
                }
            }
        }

        if (($row['approval_guru'] ?? '') === 'Pending') {
            $pendingCnt++;
        } elseif ($isApproved) {
            $approvedCnt++;
        }

        $buktiRaw = trim((string)($row['bukti_perizinan'] ?? ''));
        $buktiUrl = '';
        if ($buktiRaw !== '') {
            $buktiUrl = preg_match('#^https?://#i', $buktiRaw) ? $buktiRaw : ($learnBase . '/' . ltrim($buktiRaw, '/'));
        }

        $row['siakad_siswa_id'] = $sidLocal;
        $row['siakad_kelas_id'] = $kidLocal;
        $row['bukti_url']       = $buktiUrl;
        $filtered[]             = $row;
    }

    return [
        'transport'      => $transport,
        'items'          => $filtered,
        'pending_count'  => $pendingCnt,
        'approved_count' => $approvedCnt,
        'total_count'    => count($filtered),
    ];
}

/**
 * Proses Approval / Reject Perizinan LMS dari SIAKAD (Sinkron 2 Arah ke Ilmuna Learn + absensi_harian SIAKAD)
 */
function siakad_approve_or_reject_learn_izin(PDO $pdo, int $idIzinLearn, string $keputusan, string $catatanGuru = ''): array {
    $keputusan = strtolower(trim($keputusan));
    if ($idIzinLearn <= 0 || !in_array($keputusan, ['approve', 'reject'], true)) {
        return ['success' => false, 'message' => 'Parameter approval perizinan tidak valid.'];
    }

    $izinData = null;

    // 1. Coba via Signed HMAC-SHA256 API ke Ilmuna Learn
    $apiRes = siakad_post_to_learn_api([
        'post_action'  => 'proses_approval_izin',
        'id_izin'      => $idIzinLearn,
        'keputusan'    => $keputusan,
        'catatan_guru' => $catatanGuru,
    ]);
    if (!empty($apiRes['ok']) && !empty($apiRes['response']['data'])) {
        $izinData = $apiRes['response']['data'];
    }

    // 2. Fallback langsung ke DB lokal uofruaju_learn_ilmuna jika curl lokal tidak aktif
    if (!$izinData) {
        $learnPdo = getLearnDBConnection();
        if (!$learnPdo) {
            return ['success' => false, 'message' => 'Gagal menghubungi Ilmuna Learn API maupun database uofruaju_learn_ilmuna.'];
        }
        $stIz = $learnPdo->prepare("
            SELECT pz.*, s.nis, s.nisn
            FROM perizinan pz
            JOIN siswa s ON s.id = pz.id_siswa
            WHERE pz.id = :id LIMIT 1
        ");
        $stIz->execute(['id' => $idIzinLearn]);
        $izin = $stIz->fetch(PDO::FETCH_ASSOC);
        if (!$izin) {
            return ['success' => false, 'message' => 'Data perizinan tidak ditemukan di Ilmuna Learn.'];
        }

        $learnPdo->beginTransaction();
        if ($keputusan === 'approve') {
            $statusAbs = ($izin['jenis_izin'] === 'Sakit') ? 'S' : 'I';
            $ketAbs    = '[' . $izin['jenis_izin'] . ' Disetujui via SIAKAD] ' . $izin['alasan'];
            $stCek     = $learnPdo->prepare("SELECT id FROM absensi WHERE id_siswa = :s AND id_kelas_mata_pelajaran = :kmp AND pertemuan_ke = :p LIMIT 1");
            $stCek->execute(['s' => (int)$izin['id_siswa'], 'kmp' => (int)$izin['id_kelas_mata_pelajaran'], 'p' => (int)$izin['pertemuan_ke']]);
            $idAbs = (int)$stCek->fetchColumn();

            if ($idAbs > 0) {
                $learnPdo->prepare("UPDATE absensi SET status = :st, id_perizinan = :idz, metode_absen = 'Sistem Perizinan', keterangan = :ket, waktu_absen = NOW() WHERE id = :id")
                         ->execute(['st' => $statusAbs, 'idz' => $idIzinLearn, 'ket' => $ketAbs, 'id' => $idAbs]);
            } else {
                $learnPdo->prepare("
                    INSERT INTO absensi (id_siswa, id_kelas_mata_pelajaran, id_jadwal, id_modul_ajar, pertemuan_ke, status, latitude, longitude, waktu_absen, id_perizinan, metode_absen, keterangan)
                    VALUES (:s, :kmp, :j, :m, :p, :st, :lat, :lng, NOW(), :idz, 'Sistem Perizinan', :ket)
                ")->execute([
                    's' => (int)$izin['id_siswa'], 'kmp' => (int)$izin['id_kelas_mata_pelajaran'],
                    'j' => $izin['id_jadwal'] ?: null, 'm' => $izin['id_modul_ajar'] ?: null,
                    'p' => (int)$izin['pertemuan_ke'], 'st' => $statusAbs,
                    'lat' => $izin['latitude'] ?: null, 'lng' => $izin['longitude'] ?: null,
                    'idz' => $idIzinLearn, 'ket' => $ketAbs,
                ]);
                $idAbs = (int)$learnPdo->lastInsertId();
            }

            $learnPdo->prepare("
                UPDATE perizinan
                SET approval_ketua_kelas = CASE WHEN approval_ketua_kelas = 'Pending' THEN 'Approved' ELSE approval_ketua_kelas END,
                    approval_guru = 'Approved', waktu_approval_guru = NOW(), catatan_guru = :cat,
                    status_perizinan = 'Disetujui', is_sync_to_absensi = 1, id_absensi = :ida
                WHERE id = :id
            ")->execute(['cat' => $catatanGuru ?: 'Disetujui melalui SIAKAD.', 'ida' => $idAbs, 'id' => $idIzinLearn]);
        } else {
            $learnPdo->prepare("
                UPDATE perizinan
                SET approval_guru = 'Rejected', waktu_approval_guru = NOW(), catatan_guru = :cat,
                    status_perizinan = 'Ditolak', is_sync_to_absensi = 0
                WHERE id = :id
            ")->execute(['cat' => $catatanGuru ?: 'Ditolak melalui SIAKAD.', 'id' => $idIzinLearn]);
        }
        $learnPdo->commit();

        $izinData = [
            'id_izin'      => $idIzinLearn,
            'id_siswa'     => (int)$izin['id_siswa'],
            'nis'          => (string)$izin['nis'],
            'nisn'         => (string)$izin['nisn'],
            'tanggal_izin' => (string)$izin['tanggal_izin'],
            'jenis_izin'   => (string)$izin['jenis_izin'],
            'alasan'       => (string)$izin['alasan'],
        ];
    }

    // 3. Sinkronkan ke absensi_harian SIAKAD jika disetujui & bukan tanggal merah
    $swSiakad = null;
    $stSw = $pdo->prepare("SELECT id, id_kelas FROM siakad_siswa WHERE learn_siswa_id = :lid OR nis = :nis OR nisn = :nisn LIMIT 1");
    $stSw->execute([
        'lid'  => (int)($izinData['id_siswa'] ?? 0),
        'nis'  => (string)($izinData['nis'] ?? ''),
        'nisn' => (string)($izinData['nisn'] ?? ''),
    ]);
    $swSiakad = $stSw->fetch(PDO::FETCH_ASSOC);

    $tglIzin  = (string)($izinData['tanggal_izin'] ?? '');
    $stCode   = (($izinData['jenis_izin'] ?? '') === 'Sakit') ? 'S' : 'I';

    if ($swSiakad && $keputusan === 'approve' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglIzin) && !siakad_is_holiday_date($tglIzin)) {
        $ketSia = '[Perizinan LMS Disetujui: ' . ($izinData['jenis_izin'] ?? 'Izin') . '] ' . ($izinData['alasan'] ?? '');
        $pdo->prepare("
            INSERT INTO absensi_harian
            (id_siswa, id_kelas, tanggal, status, jam_masuk, jam_pulang, durasi_terlambat_menit, metode, keterangan)
            VALUES (:sid, :kid, :tgl, :st, NULL, NULL, 0, 'Wali Kelas', :ket)
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                jam_masuk = NULL,
                jam_pulang = NULL,
                durasi_terlambat_menit = 0,
                metode = 'Wali Kelas',
                keterangan = VALUES(keterangan)
        ")->execute([
            'sid' => (int)$swSiakad['id'],
            'kid' => !empty($swSiakad['id_kelas']) ? (int)$swSiakad['id_kelas'] : null,
            'tgl' => $tglIzin,
            'st'  => $stCode,
            'ket' => $ketSia,
        ]);
    }

    return [
        'success'         => true,
        'message'         => $keputusan === 'approve'
            ? 'Perizinan disetujui & langsung tercatat pada Matrix Absensi Harian SIAKAD serta LMS Ilmuna Learn.'
            : 'Perizinan siswa telah ditolak & disinkronkan ke LMS Ilmuna Learn.',
        'siakad_siswa_id' => $swSiakad ? (int)$swSiakad['id'] : 0,
        'tanggal_izin'    => $tglIzin,
        'status_code'     => $keputusan === 'approve' ? $stCode : '',
        'alasan'          => (string)($izinData['alasan'] ?? ''),
    ];
}

/**
 * Dorong (Push/Upsert) Status Izin (I) atau Sakit (S) dari SIAKAD ke Tabel perizinan & absensi di LMS Ilmuna Learn
 */
function siakad_push_izin_to_learn(PDO $pdo, int $idSiswaSiakad, string $tanggal, string $statusIS, string $alasan = ''): array {
    $statusIS = strtoupper(trim($statusIS));
    if (!in_array($statusIS, ['I', 'S'], true)) {
        return ['success' => false, 'message' => 'Bukan status Izin/Sakit.'];
    }

    $stSw = $pdo->prepare("SELECT id, learn_siswa_id, nis, nisn, nama_lengkap FROM siakad_siswa WHERE id = :id LIMIT 1");
    $stSw->execute(['id' => $idSiswaSiakad]);
    $sw = $stSw->fetch(PDO::FETCH_ASSOC);
    if (!$sw) {
        return ['success' => false, 'message' => 'Siswa SIAKAD tidak ditemukan.'];
    }

    $jenisIzin = ($statusIS === 'S') ? 'Sakit' : 'Izin';
    $alasanFix = trim($alasan) !== '' ? trim($alasan) : ($jenisIzin . ' dicatat melalui Presensi Harian SIAKAD');

    // 1. Coba via Signed HMAC-SHA256 POST API ke Ilmuna Learn
    $apiRes = siakad_post_to_learn_api([
        'post_action'    => 'upsert_perizinan_from_siakad',
        'learn_siswa_id' => (int)($sw['learn_siswa_id'] ?? 0),
        'nis'            => (string)($sw['nis'] ?? ''),
        'nisn'           => (string)($sw['nisn'] ?? ''),
        'tanggal_izin'   => $tanggal,
        'jenis_izin'     => $jenisIzin,
        'alasan'         => $alasanFix,
    ]);
    if (!empty($apiRes['ok'])) {
        return ['success' => true, 'transport' => 'hmac_api', 'data' => $apiRes['response']['data'] ?? []];
    }

    // 2. Fallback langsung ke DB uofruaju_learn_ilmuna
    $learnPdo = getLearnDBConnection();
    if (!$learnPdo) {
        return ['success' => false, 'message' => 'Database Ilmuna Learn tidak terjangkau.'];
    }

    try {
        $lSw = null;
        if (!empty($sw['learn_siswa_id'])) {
            $stL = $learnPdo->prepare("SELECT id, id_kelas FROM siswa WHERE id = :id LIMIT 1");
            $stL->execute(['id' => (int)$sw['learn_siswa_id']]);
            $lSw = $stL->fetch(PDO::FETCH_ASSOC);
        }
        if (!$lSw) {
            $stL = $learnPdo->prepare("SELECT id, id_kelas FROM siswa WHERE nis = :nis OR nisn = :nisn LIMIT 1");
            $stL->execute(['nis' => (string)$sw['nis'], 'nisn' => (string)$sw['nisn']]);
            $lSw = $stL->fetch(PDO::FETCH_ASSOC);
        }
        if (!$lSw) {
            return ['success' => false, 'message' => 'Siswa belum terdaftar di LMS Ilmuna Learn.'];
        }

        $idSiswaLearn = (int)$lSw['id'];
        $idKelasLearn = (int)($lSw['id_kelas'] ?? 0);

        $stKmp = $learnPdo->prepare("SELECT id FROM kelas_mata_pelajaran WHERE id_kelas = :ik ORDER BY id ASC LIMIT 1");
        $stKmp->execute(['ik' => $idKelasLearn]);
        $idKmp = (int)$stKmp->fetchColumn();
        if ($idKmp <= 0) {
            $idKmp = (int)$learnPdo->query("SELECT id FROM kelas_mata_pelajaran ORDER BY id ASC LIMIT 1")->fetchColumn();
        }
        if ($idKmp <= 0) {
            return ['success' => false, 'message' => 'KMP tidak ditemukan di LMS.'];
        }

        $stJad = $learnPdo->prepare("SELECT id FROM jadwal_pelajaran WHERE id_kelas_mata_pelajaran = :kmp ORDER BY id ASC LIMIT 1");
        $stJad->execute(['kmp' => $idKmp]);
        $idJadwal = (int)$stJad->fetchColumn() ?: null;

        $learnPdo->beginTransaction();
        $stEx = $learnPdo->prepare("SELECT id, id_kelas_mata_pelajaran, pertemuan_ke FROM perizinan WHERE id_siswa = :sid AND tanggal_izin = :tgl ORDER BY id DESC LIMIT 1");
        $stEx->execute(['sid' => $idSiswaLearn, 'tgl' => $tanggal]);
        $ex = $stEx->fetch(PDO::FETCH_ASSOC);

        if ($ex) {
            $idIzin = (int)$ex['id'];
            $idKmp  = (int)$ex['id_kelas_mata_pelajaran'] ?: $idKmp;
            $pertKe = (int)$ex['pertemuan_ke'] ?: 1;
            $learnPdo->prepare("
                UPDATE perizinan
                SET jenis_izin = :jns, alasan = :als,
                    approval_ketua_kelas = 'Approved', approval_guru = 'Approved',
                    waktu_approval_guru = NOW(), catatan_guru = 'Sinkron Otomatis dari SIAKAD',
                    status_perizinan = 'Disetujui', is_sync_to_absensi = 1
                WHERE id = :id
            ")->execute(['jns' => $jenisIzin, 'als' => $alasanFix, 'id' => $idIzin]);
        } else {
            $pertKe = 1;
            $learnPdo->prepare("
                INSERT INTO perizinan
                (id_siswa, id_kelas_mata_pelajaran, id_jadwal, pertemuan_ke, tanggal_izin, jenis_izin,
                 alasan, bukti_perizinan, approval_ketua_kelas, waktu_approval_ketua, catatan_ketua_kelas,
                 approval_guru, waktu_approval_guru, catatan_guru, status_perizinan, is_sync_to_absensi)
                VALUES (:sid, :kmp, :jad, :prt, :tgl, :jns, :als, '', 'Approved', NOW(),
                        'Disetujui via SIAKAD', 'Approved', NOW(), 'Disetujui & Sinkron dari SIAKAD', 'Disetujui', 1)
            ")->execute([
                'sid' => $idSiswaLearn, 'kmp' => $idKmp, 'jad' => $idJadwal,
                'prt' => $pertKe, 'tgl' => $tanggal, 'jns' => $jenisIzin, 'als' => $alasanFix,
            ]);
            $idIzin = (int)$learnPdo->lastInsertId();
        }

        $ketAbs   = '[' . $jenisIzin . ' Sinkron SIAKAD] ' . $alasanFix;
        $stCekAbs = $learnPdo->prepare("SELECT id FROM absensi WHERE id_siswa = :s AND id_kelas_mata_pelajaran = :kmp AND pertemuan_ke = :p LIMIT 1");
        $stCekAbs->execute(['s' => $idSiswaLearn, 'kmp' => $idKmp, 'p' => $pertKe]);
        $idAbs = (int)$stCekAbs->fetchColumn();

        if ($idAbs > 0) {
            $learnPdo->prepare("UPDATE absensi SET status = :st, id_perizinan = :idz, metode_absen = 'Sistem Perizinan', keterangan = :ket, waktu_absen = NOW() WHERE id = :id")
                     ->execute(['st' => $statusIS, 'idz' => $idIzin, 'ket' => $ketAbs, 'id' => $idAbs]);
        } else {
            $learnPdo->prepare("
                INSERT INTO absensi (id_siswa, id_kelas_mata_pelajaran, id_jadwal, pertemuan_ke, status, waktu_absen, id_perizinan, metode_absen, keterangan)
                VALUES (:s, :kmp, :j, :p, :st, NOW(), :idz, 'Sistem Perizinan', :ket)
            ")->execute([
                's' => $idSiswaLearn, 'kmp' => $idKmp, 'j' => $idJadwal, 'p' => $pertKe,
                'st' => $statusIS, 'idz' => $idIzin, 'ket' => $ketAbs,
            ]);
            $idAbs = (int)$learnPdo->lastInsertId();
        }
        $learnPdo->prepare("UPDATE perizinan SET id_absensi = :ida WHERE id = :id")->execute(['ida' => $idAbs, 'id' => $idIzin]);
        $learnPdo->commit();

        return ['success' => true, 'transport' => 'local_db', 'data' => ['id_izin' => $idIzin, 'id_absensi' => $idAbs]];
    } catch (Throwable $e) {
        if ($learnPdo->inTransaction()) $learnPdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}
