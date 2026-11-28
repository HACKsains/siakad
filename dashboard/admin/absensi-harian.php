<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — SISTEM ABSENSI & MATRIX KEHADIRAN HARIAN + PERIZINAN LMS
 * ==============================================================================
 * Fitur Utama:
 *   1. Tanggal Merah / Hari Libur TIDAK Ditulis & TIDAK Dimasukkan:
 *      - Seluruh Hari Minggu + Hari Libur di Kalender Pendidikan LMS (`kalender_pendidikan`:
 *        Libur Nasional, Libur Khusus Keagamaan, Libur Semester) otomatis dilewati dari kolom
 *        matrix, ekspor Excel, dan ditolak jika ada percobaan input presensi pada tanggal merah.
 *   2. Tampilan 2 Baris Jam (Jam Masuk & Jam Keluar) + Status di Setiap Sel Matrix:
 *      - Setiap sel menampilkan Status (`H`, `T`, `I`, `S`, `A`, `-`) beserta 2 baris waktu:
 *        `M: HH:MM` (Jam Masuk/Berangkat) dan `K: HH:MM` (Jam Keluar/Pulang) atau label
 *        status izin/sakit/alpa secara langsung tanpa harus membuka satu per satu.
 *   3. Sinkronisasi 2 Arah Perizinan Siswa dengan LMS Ilmuna Learn (`C:\laragon\www\learn`):
 *      - Tab 1: Matrix Presensi & Absensi Harian (Jam Masuk & Jam Keluar + Status H/T/I/S/A)
 *      - Tab 2: Perizinan Siswa (Sinkron LMS Ilmuna Learn via Signed HMAC-SHA256 API & DB)
 *        Menampilkan pengajuan Izin/Sakit dari LMS beserta Bukti Surat/Foto & Titik GPS,
 *        tombol Setujui / Tolak Izin, serta tombol Input Izin/Sakit Baru yang langsung masuk
 *        ke tabel `perizinan` & `absensi` di LMS Ilmuna Learn dan `absensi_harian` di SIAKAD.
 *   4. 100% Lazy-Load & In-Place DOM Update (Tanpa Reload, Tanpa Polling Berkala)
 *   5. Palet Murni Biru Tua (#1D3B5E), Teal (#0D7A87), Biru Muda (#52B2DC) — Tanpa Kuning
 * ==============================================================================
 */
if ((isset($_GET['export']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']))) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/xlsx-engine.php';
require_once BASE_PATH . '/utils/time-utils.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';

requireRole(['admin', 'guru_bk']);

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$today   = date('Y-m-d');

$hariSingkatMap = [
    1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'
];
$hariLengkapMap = [
    1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'
];

/**
 * Bangun daftar tanggal efektif KBM dalam 1 bulan.
 * TANGGAL MERAH / HARI LIBUR (Hari Minggu + Libur Nasional / Keagamaan / Semester dari Kalender Pendidikan LMS)
 * TIDAK DIMASUKKAN ke dalam kolom matrix maupun perhitungan presensi.
 */
function siakad_abs_build_dates(int $bulan, int $tahun, array &$skippedHolidaysOut = []): array {
    global $hariSingkatMap, $hariLengkapMap, $today;
    $daysInMonth = (int)date('t', strtotime(sprintf('%04d-%02d-01', $tahun, $bulan)));
    $tglAwal     = sprintf('%04d-%02d-01', $tahun, $bulan);
    $tglAkhir    = sprintf('%04d-%02d-%02d', $tahun, $bulan, $daysInMonth);

    $holidayMap         = siakad_get_kaldik_holidays($tglAwal, $tglAkhir);
    $skippedHolidaysOut = [];
    $dates              = [];

    for ($d = 1; $d <= $daysInMonth; $d++) {
        $tgl = sprintf('%04d-%02d-%02d', $tahun, $bulan, $d);
        $ts  = strtotime($tgl);
        $dow = (int)date('N', $ts);

        // Lewati (Jangan Tulis / Jangan Masukkan) Tanggal Merah & Hari Libur!
        if ($dow === 7 || isset($holidayMap[$tgl])) {
            $skippedHolidaysOut[] = [
                'tanggal'     => $tgl,
                'day_pad'     => sprintf('%02d', $d),
                'hari'        => $hariLengkapMap[$dow] ?? '',
                'status_hari' => $holidayMap[$tgl]['status_hari'] ?? 'Libur Akhir Pekan',
                'keterangan'  => $holidayMap[$tgl]['keterangan'] ?? 'Hari Minggu',
            ];
            continue;
        }

        $dates[] = [
            'day'          => $d,
            'day_pad'      => sprintf('%02d', $d),
            'tanggal'      => $tgl,
            'tgl_short'    => sprintf('%02d/%02d', $d, $bulan),
            'hari_singkat' => $hariSingkatMap[$dow] ?? '',
            'hari_lengkap' => $hariLengkapMap[$dow] ?? '',
            'is_today'     => ($tgl === $today),
            'is_sunday'    => false,
        ];
    }
    return $dates;
}

/* ==============================================================================
 * BACKEND AJAX & EXPORT HANDLERS (100% LAZY LOAD & IN-PLACE MUTATION)
 * ============================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)$_POST['action'];

    try {
        // 1. LOAD MATRIX GRID ABSENSI (DENGAN JAM MASUK & JAM KELUAR + SKIP TANGGAL MERAH + SINKRON PERIZINAN LMS)
        if ($action === 'load_grid') {
            $idKelas = (int)($_POST['id_kelas'] ?? 0);
            $bulan   = max(1, min(12, (int)($_POST['bulan'] ?? date('n'))));
            $tahun   = max(2020, min(2100, (int)($_POST['tahun'] ?? date('Y'))));

            // Sinkronkan perizinan LMS yang sudah disetujui ke absensi_harian SIAKAD & hitung badge pending
            $izinSyncInfo = siakad_fetch_and_sync_learn_perizinan($pdo, $idKelas, $bulan, $tahun);

            $kelasNama = 'Semua Kelas / Rombel';
            if ($idKelas > 0) {
                $stK = $pdo->prepare("SELECT nama_kelas FROM siakad_kelas WHERE id = :ik LIMIT 1");
                $stK->execute(['ik' => $idKelas]);
                $kelasNama = (string)($stK->fetchColumn() ?: 'Kelas');
            }

            $sqlSw = "
                SELECT s.id, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas
                FROM siakad_siswa s
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                WHERE s.status_siswa = 'Aktif'
            ";
            $pSw = [];
            if ($idKelas > 0) {
                $sqlSw .= " AND s.id_kelas = :ik";
                $pSw['ik'] = $idKelas;
            }
            $sqlSw .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
            $stSw = $pdo->prepare($sqlSw);
            $stSw->execute($pSw);
            $siswaList = $stSw->fetchAll(PDO::FETCH_ASSOC);

            $skippedHolidays = [];
            $dateList        = siakad_abs_build_dates($bulan, $tahun, $skippedHolidays);
            $periodeText     = siakad_bulan_indo($bulan) . ' ' . $tahun;

            // Bersihkan jika ada data absensi_harian yang pernah tercatat di tanggal merah pada bulan ini
            if (!empty($skippedHolidays)) {
                $holDates = array_column($skippedHolidays, 'tanggal');
                $inPh     = implode(',', array_fill(0, count($holDates), '?'));
                $pdo->prepare("DELETE FROM absensi_harian WHERE tanggal IN ({$inPh})")->execute($holDates);
            }

            if (empty($siswaList) || empty($dateList)) {
                $emptyMsg = empty($siswaList)
                    ? 'Belum ada siswa aktif yang terdaftar pada kelas ini.'
                    : 'Seluruh tanggal pada bulan ini merupakan Hari Libur / Tanggal Merah pada Kalender Pendidikan.';
                echo json_encode([
                    'success' => true,
                    'data' => [
                        'grid_html'        => '<div class="abs-empty"><iconify-icon icon="solar:calendar-mark-bold"></iconify-icon><p>' . siakad_e($emptyMsg) . '</p></div>',
                        'nama_kelas'       => $kelasNama,
                        'periode_label'    => $periodeText,
                        'total_siswa'      => count($siswaList),
                        'total_hari'       => count($dateList),
                        'total_libur'      => count($skippedHolidays),
                        'holidays_skipped' => $skippedHolidays,
                        'date_list'        => $dateList,
                        'izin_pending'     => $izinSyncInfo['pending_count'] ?? 0,
                        'izin_total'       => $izinSyncInfo['total_count'] ?? 0,
                        'today_in_month'   => $dateList[0]['tanggal'] ?? $today,
                    ]
                ]);
                exit;
            }

            $daysInMonth = (int)date('t', strtotime(sprintf('%04d-%02d-01', $tahun, $bulan)));
            $tglAwal     = sprintf('%04d-%02d-01', $tahun, $bulan);
            $tglAkhir    = sprintf('%04d-%02d-%02d', $tahun, $bulan, $daysInMonth);

            $sqlAbs = "
                SELECT a.*
                FROM absensi_harian a
                JOIN siakad_siswa s ON s.id = a.id_siswa
                WHERE a.tanggal BETWEEN :d1 AND :d2
            ";
            $pAbs = ['d1' => $tglAwal, 'd2' => $tglAkhir];
            if ($idKelas > 0) {
                $sqlAbs .= " AND s.id_kelas = :ik";
                $pAbs['ik'] = $idKelas;
            }
            $stAbs = $pdo->prepare($sqlAbs);
            $stAbs->execute($pAbs);
            $absMap = [];
            foreach ($stAbs->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $absMap[(int)$row['id_siswa']][$row['tanggal']] = $row;
            }

            $statusLabelMap = [
                'H' => 'Hadir (Tepat Waktu)',
                'T' => 'Terlambat',
                'I' => 'Izin (Sinkron LMS)',
                'S' => 'Sakit (Sinkron LMS)',
                'A' => 'Alpa / Tanpa Keterangan',
            ];

            ob_start();
            ?>
            <div class="abs-table-wrap">
                <table class="abs-table" id="absensiGridTable">
                    <thead>
                        <tr>
                            <th class="col-sticky col-no">No</th>
                            <th class="col-sticky col-nis">NIS</th>
                            <th class="col-sticky col-nisn">NISN</th>
                            <th class="col-sticky col-nama">Nama Siswa</th>
                            <?php foreach ($dateList as $dt):
                                $isLive = $dt['is_today'];
                            ?>
                                <th class="abs-col-pertemuan <?= $isLive ? 'pertemuan-aktif' : '' ?>"
                                    style="cursor:pointer;"
                                    onclick="selectFocusTanggal('<?= siakad_e($dt['tanggal']) ?>')"
                                    title="<?= siakad_e($dt['hari_lengkap'] . ', ' . siakad_tanggal_indo($dt['tanggal']) . ' (Hari Efektif KBM)') ?>">
                                    <div class="abs-th-pertemuan">
                                        <span class="abs-th-p"><?= siakad_e($dt['day_pad']) ?></span>
                                        <span class="abs-th-tgl"><?= siakad_e($dt['hari_singkat']) ?></span>
                                        <span class="abs-th-sub">M / K</span>
                                        <?php if ($isLive): ?>
                                            <span class="abs-th-live">HARI INI</span>
                                        <?php endif; ?>
                                    </div>
                                </th>
                            <?php endforeach; ?>
                            <th class="abs-col-rekap rekap-h" title="Total Hadir Tepat Waktu (H)">H</th>
                            <th class="abs-col-rekap rekap-t" title="Total Terlambat (T)">T</th>
                            <th class="abs-col-rekap rekap-i" title="Total Izin (I)">I</th>
                            <th class="abs-col-rekap rekap-s" title="Total Sakit (S)">S</th>
                            <th class="abs-col-rekap rekap-a" title="Total Alpa (A)">A</th>
                            <th class="abs-col-rekap rekap-pct" title="Persentase Kehadiran">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $no = 1;
                        foreach ($siswaList as $s):
                            $sId = (int)$s['id'];
                            $cntH = 0; $cntT = 0; $cntI = 0; $cntS = 0; $cntA = 0; $cntRecorded = 0;
                        ?>
                            <tr class="abs-mhs-row"
                                data-siswa-id="<?= $sId ?>"
                                data-nama="<?= siakad_e(strtolower($s['nama_lengkap'])) ?>"
                                data-nis="<?= siakad_e($s['nis']) ?>">
                                <td class="col-sticky col-no"><?= $no++ ?></td>
                                <td class="col-sticky col-nis"><?= siakad_e($s['nis']) ?></td>
                                <td class="col-sticky col-nisn"><?= siakad_e($s['nisn']) ?></td>
                                <td class="col-sticky col-nama">
                                    <div class="abs-siswa-cell">
                                        <span class="abs-siswa-name"><?= siakad_e($s['nama_lengkap']) ?></span>
                                        <?php if ($idKelas === 0 && !empty($s['nama_kelas'])): ?>
                                            <span class="abs-siswa-kelas"><?= siakad_e($s['nama_kelas']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <?php foreach ($dateList as $dt):
                                    $tgl    = $dt['tanggal'];
                                    $rec    = $absMap[$sId][$tgl] ?? null;
                                    $st     = strtoupper(trim((string)($rec['status'] ?? '')));
                                    $jamIn  = !empty($rec['jam_masuk']) ? substr((string)$rec['jam_masuk'], 0, 5) : '';
                                    $jamOut = !empty($rec['jam_pulang']) ? substr((string)$rec['jam_pulang'], 0, 5) : '';
                                    $telat  = (int)($rec['durasi_terlambat_menit'] ?? 0);
                                    $metode = (string)($rec['metode'] ?? '');
                                    $ket    = (string)($rec['keterangan'] ?? '');

                                    if ($st !== '') {
                                        $cntRecorded++;
                                        if ($st === 'H') $cntH++;
                                        elseif ($st === 'T') $cntT++;
                                        elseif ($st === 'I') $cntI++;
                                        elseif ($st === 'S') $cntS++;
                                        elseif ($st === 'A') $cntA++;
                                    }

                                    $stLbl = $statusLabelMap[$st] ?? 'Belum Presensi';
                                    $tip   = $s['nama_lengkap'] . ' • ' . $dt['hari_lengkap'] . ', ' . siakad_tanggal_indo($tgl) . ' • Status: ' . $stLbl;
                                    $tip  .= ' • Masuk: ' . ($jamIn !== '' ? ($jamIn . ' WIB') : '--:--');
                                    $tip  .= ' • Keluar: ' . ($jamOut !== '' ? ($jamOut . ' WIB') : '--:--');
                                    if ($telat > 0) $tip .= ' (Terlambat ' . $telat . ' menit)';
                                    if ($metode !== '') $tip .= ' [' . $metode . ']';
                                    if ($ket !== '') $tip .= ' — ' . $ket;

                                    $badgeTop = $st !== '' ? ($st === 'T' && $telat > 0 ? ("T +{$telat}m") : $st) : '-';
                                    $lineM    = 'M: ' . ($jamIn !== '' ? $jamIn : '--:--');
                                    $lineK    = 'K: ' . ($jamOut !== '' ? $jamOut : '--:--');
                                    if ($st === 'I' && $jamIn === '' && $jamOut === '') {
                                        $lineM = 'IZIN';
                                        $lineK = 'LMS/WALI';
                                    } elseif ($st === 'S' && $jamIn === '' && $jamOut === '') {
                                        $lineM = 'SAKIT';
                                        $lineK = 'LMS/WALI';
                                    } elseif ($st === 'A' && $jamIn === '' && $jamOut === '') {
                                        $lineM = 'ALPA';
                                        $lineK = '--:--';
                                    }
                                ?>
                                    <td class="abs-td-cell">
                                        <div class="abs-cell <?= $st !== '' ? strtolower($st) : 'empty' ?> <?= $dt['is_today'] ? 'pertemuan-aktif' : '' ?>"
                                             title="<?= siakad_e($tip) ?>"
                                             data-siswa-id="<?= $sId ?>"
                                             data-nama="<?= siakad_e($s['nama_lengkap']) ?>"
                                             data-nis="<?= siakad_e($s['nis']) ?>"
                                             data-nisn="<?= siakad_e($s['nisn']) ?>"
                                             data-kelas="<?= siakad_e($s['nama_kelas'] ?: '-') ?>"
                                             data-tanggal="<?= siakad_e($tgl) ?>"
                                             data-tanggal-indo="<?= siakad_e($dt['hari_lengkap'] . ', ' . siakad_tanggal_indo($tgl)) ?>"
                                             data-status="<?= siakad_e($st) ?>"
                                             data-jam-masuk="<?= siakad_e($jamIn) ?>"
                                             data-jam-pulang="<?= siakad_e($jamOut) ?>"
                                             data-terlambat="<?= $telat ?>"
                                             data-metode="<?= siakad_e($metode ?: '-') ?>"
                                             data-keterangan="<?= siakad_e($ket) ?>"
                                             onclick="openCellDetailModal(this)">
                                            <span class="abs-cell-inner"><?= siakad_e($badgeTop) ?></span>
                                            <span class="abs-cell-times">
                                                <small class="abs-time-in"><?= siakad_e($lineM) ?></small>
                                                <small class="abs-time-out"><?= siakad_e($lineK) ?></small>
                                            </span>
                                        </div>
                                    </td>
                                <?php endforeach; ?>

                                <?php
                                $hadirTotal = $cntH + $cntT;
                                $pembagi    = max(1, $cntRecorded);
                                $pct        = $cntRecorded > 0 ? round((($hadirTotal + $cntI + $cntS) / $pembagi) * 100, 1) : 0;
                                $pctCls     = $pct < 75 ? 'pct-danger' : ($pct < 85 ? 'pct-warning' : 'pct-good');
                                ?>
                                <td class="abs-col-rekap rekap-h"><?= $cntH ?></td>
                                <td class="abs-col-rekap rekap-t"><?= $cntT ?></td>
                                <td class="abs-col-rekap rekap-i"><?= $cntI ?></td>
                                <td class="abs-col-rekap rekap-s"><?= $cntS ?></td>
                                <td class="abs-col-rekap rekap-a"><?= $cntA ?></td>
                                <td class="abs-col-rekap rekap-pct">
                                    <span class="abs-pct-badge <?= $pctCls ?>"><?= $pct ?>%</span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $gridHtml = ob_get_clean();

            $todayExistsInActive = false;
            foreach ($dateList as $dItem) {
                if ($dItem['tanggal'] === $today) {
                    $todayExistsInActive = true;
                    break;
                }
            }
            $defaultFocusDate = $todayExistsInActive ? $today : ($dateList[0]['tanggal'] ?? $today);

            echo json_encode([
                'success' => true,
                'data' => [
                    'grid_html'        => $gridHtml,
                    'id_kelas'         => $idKelas,
                    'nama_kelas'       => $kelasNama,
                    'bulan'            => $bulan,
                    'tahun'            => $tahun,
                    'periode_label'    => $periodeText,
                    'total_siswa'      => count($siswaList),
                    'total_hari'       => count($dateList),
                    'total_libur'      => count($skippedHolidays),
                    'holidays_skipped' => $skippedHolidays,
                    'date_list'        => $dateList,
                    'izin_pending'     => $izinSyncInfo['pending_count'] ?? 0,
                    'izin_total'       => $izinSyncInfo['total_count'] ?? 0,
                    'today_in_month'   => $defaultFocusDate,
                ]
            ]);
            exit;
        }

        // 2. QUICK UPDATE 1 CELL (STATUS + JAM MASUK + JAM KELUAR + SINKRON PERIZINAN LMS JIKA I/S)
        if ($action === 'quick_update_cell') {
            if (!siakad_verify_csrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
                exit;
            }
            $idSiswa   = (int)($_POST['id_siswa'] ?? 0);
            $tanggal   = trim((string)($_POST['tanggal'] ?? ''));
            $newStatus = strtoupper(trim((string)($_POST['status'] ?? '')));
            $jamMasuk  = trim((string)($_POST['jam_masuk'] ?? ''));
            $jamPulang = trim((string)($_POST['jam_pulang'] ?? ''));
            $ket       = trim((string)($_POST['keterangan'] ?? ''));

            if ($idSiswa <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
                echo json_encode(['success' => false, 'message' => 'Parameter siswa atau tanggal tidak valid.']);
                exit;
            }

            // Tolak penulisan presensi pada Tanggal Merah / Hari Libur
            $hol = siakad_is_holiday_date($tanggal);
            if ($hol) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Tanggal ' . siakad_tanggal_indo($tanggal) . ' adalah Tanggal Merah / Hari Libur (' . $hol['status_hari'] . ': ' . $hol['keterangan'] . '). Presensi tidak ditulis pada hari libur.',
                ]);
                exit;
            }

            if (!in_array($newStatus, ['H', 'T', 'I', 'S', 'A', 'RESET'], true)) {
                echo json_encode(['success' => false, 'message' => 'Status presensi tidak dikenali.']);
                exit;
            }

            if ($newStatus === 'RESET') {
                $stDel = $pdo->prepare("DELETE FROM absensi_harian WHERE id_siswa = :sid AND tanggal = :tgl");
                $stDel->execute(['sid' => $idSiswa, 'tgl' => $tanggal]);
                echo json_encode([
                    'success'    => true,
                    'message'    => 'Catatan presensi berhasil direset.',
                    'status'     => '',
                    'jam_masuk'  => '',
                    'jam_pulang' => '',
                    'terlambat'  => 0,
                    'metode'     => '-',
                ]);
                exit;
            }

            $stSw = $pdo->prepare("SELECT id_kelas FROM siakad_siswa WHERE id = :sid LIMIT 1");
            $stSw->execute(['sid' => $idSiswa]);
            $idKelasSw = (int)$stSw->fetchColumn() ?: null;

            $jamInDb  = null;
            $jamOutDb = null;
            if (in_array($newStatus, ['H', 'T'], true)) {
                $jamInClean = preg_match('/^\d{2}:\d{2}/', $jamMasuk) ? substr($jamMasuk, 0, 5) : CHECKIN_START_TIME;
                $jamInDb    = $jamInClean . ':00';
                if (preg_match('/^\d{2}:\d{2}/', $jamPulang)) {
                    $jamOutDb = substr($jamPulang, 0, 5) . ':00';
                }
            } else {
                // Untuk I / S / A, tetap simpan jam masuk/pulang hanya jika diisi secara eksplisit (misal pulang awal karena sakit)
                if (preg_match('/^\d{2}:\d{2}/', $jamMasuk)) {
                    $jamInDb = substr($jamMasuk, 0, 5) . ':00';
                }
                if (preg_match('/^\d{2}:\d{2}/', $jamPulang)) {
                    $jamOutDb = substr($jamPulang, 0, 5) . ':00';
                }
            }

            $lateMin = 0;
            if ($newStatus === 'T') {
                $calcLate = $jamInDb ? calculateLateMinutes(substr($jamInDb, 0, 5)) : 0;
                $lateMin  = max(1, $calcLate);
            }

            $stUp = $pdo->prepare("
                INSERT INTO absensi_harian
                (id_siswa, id_kelas, tanggal, jam_masuk, jam_pulang, status, durasi_terlambat_menit, metode, keterangan)
                VALUES (:sid, :kid, :tgl, :jin, :jout, :st, :late, 'Wali Kelas', :ket)
                ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    jam_masuk = VALUES(jam_masuk),
                    jam_pulang = VALUES(jam_pulang),
                    durasi_terlambat_menit = VALUES(durasi_terlambat_menit),
                    metode = 'Wali Kelas',
                    keterangan = VALUES(keterangan)
            ");
            $stUp->execute([
                'sid'  => $idSiswa,
                'kid'  => $idKelasSw,
                'tgl'  => $tanggal,
                'jin'  => $jamInDb,
                'jout' => $jamOutDb,
                'st'   => $newStatus,
                'late' => $lateMin,
                'ket'  => $ket ?: null,
            ]);

            // Jika status adalah I (Izin) atau S (Sakit), otomatis sinkronkan/masukkan ke tabel perizinan & absensi di LMS Ilmuna Learn!
            $lmsSyncedMsg = '';
            if (in_array($newStatus, ['I', 'S'], true)) {
                $pushRes = siakad_push_izin_to_learn($pdo, $idSiswa, $tanggal, $newStatus, $ket);
                if (!empty($pushRes['success'])) {
                    $lmsSyncedMsg = ' & tersinkron ke Perizinan LMS Ilmuna Learn';
                }
            }

            echo json_encode([
                'success'    => true,
                'message'    => 'Presensi siswa berhasil diperbarui' . $lmsSyncedMsg . '.',
                'status'     => $newStatus,
                'jam_masuk'  => $jamInDb ? substr($jamInDb, 0, 5) : '',
                'jam_pulang' => $jamOutDb ? substr($jamOutDb, 0, 5) : '',
                'terlambat'  => $lateMin,
                'metode'     => 'Wali Kelas',
            ]);
            exit;
        }

        // 3. TANDAI SEMUA HADIR (H) BESERTA JAM MASUK & JAM KELUAR PADA 1 TANGGAL EFEKTIF
        if ($action === 'mark_all_hadir') {
            if (!siakad_verify_csrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
                exit;
            }
            $idKelas   = (int)($_POST['id_kelas'] ?? 0);
            $tanggal   = trim((string)($_POST['tanggal'] ?? $today));
            $jamMasuk  = trim((string)($_POST['jam_masuk'] ?? CHECKIN_START_TIME));
            $jamPulang = trim((string)($_POST['jam_pulang'] ?? CHECKOUT_START_TIME));

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
                echo json_encode(['success' => false, 'message' => 'Format tanggal tidak valid.']);
                exit;
            }

            $hol = siakad_is_holiday_date($tanggal);
            if ($hol) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Tanggal ' . siakad_tanggal_indo($tanggal) . ' adalah Tanggal Merah / Hari Libur (' . $hol['status_hari'] . '). Tidak dapat mengisi presensi pada tanggal merah.',
                ]);
                exit;
            }

            $sqlSw = "SELECT id, id_kelas FROM siakad_siswa WHERE status_siswa = 'Aktif'";
            $pSw   = [];
            if ($idKelas > 0) {
                $sqlSw .= " AND id_kelas = :ik";
                $pSw['ik'] = $idKelas;
            }
            $stSw = $pdo->prepare($sqlSw);
            $stSw->execute($pSw);
            $siswas = $stSw->fetchAll(PDO::FETCH_ASSOC);

            $jamInClean  = preg_match('/^\d{2}:\d{2}/', $jamMasuk) ? substr($jamMasuk, 0, 5) : CHECKIN_START_TIME;
            $jamOutClean = preg_match('/^\d{2}:\d{2}/', $jamPulang) ? substr($jamPulang, 0, 5) : CHECKOUT_START_TIME;

            $stUp = $pdo->prepare("
                INSERT INTO absensi_harian
                (id_siswa, id_kelas, tanggal, jam_masuk, jam_pulang, status, durasi_terlambat_menit, metode, keterangan)
                VALUES (:sid, :kid, :tgl, :jin, :jout, 'H', 0, 'Wali Kelas', 'Presensi Massal Hadir')
                ON DUPLICATE KEY UPDATE
                    status = 'H',
                    jam_masuk = COALESCE(jam_masuk, VALUES(jam_masuk)),
                    jam_pulang = COALESCE(jam_pulang, VALUES(jam_pulang)),
                    durasi_terlambat_menit = 0,
                    metode = 'Wali Kelas'
            ");

            $affected = 0;
            foreach ($siswas as $sw) {
                $stUp->execute([
                    'sid'  => (int)$sw['id'],
                    'kid'  => !empty($sw['id_kelas']) ? (int)$sw['id_kelas'] : null,
                    'tgl'  => $tanggal,
                    'jin'  => $jamInClean . ':00',
                    'jout' => $jamOutClean . ':00',
                ]);
                $affected++;
            }

            echo json_encode([
                'success'    => true,
                'message'    => "Berhasil menandai {$affected} siswa Hadir (H) dengan Jam Masuk {$jamInClean} & Jam Keluar {$jamOutClean} pada " . siakad_tanggal_indo($tanggal) . ".",
                'jam_masuk'  => $jamInClean,
                'jam_pulang' => $jamOutClean,
            ]);
            exit;
        }

        // 4. LOAD DAFTAR PERIZINAN SISWA (SINKRON 2 ARAH DENGAN LMS ILMUNA LEARN)
        if ($action === 'load_izin_list') {
            $idKelas = (int)($_POST['id_kelas'] ?? 0);
            $bulan   = max(1, min(12, (int)($_POST['bulan'] ?? date('n'))));
            $tahun   = max(2020, min(2100, (int)($_POST['tahun'] ?? date('Y'))));

            $syncInfo = siakad_fetch_and_sync_learn_perizinan($pdo, $idKelas, $bulan, $tahun);

            echo json_encode([
                'success'        => true,
                'transport'      => $syncInfo['transport'],
                'items'          => $syncInfo['items'],
                'pending_count'  => $syncInfo['pending_count'],
                'approved_count' => $syncInfo['approved_count'],
                'total_count'    => $syncInfo['total_count'],
            ]);
            exit;
        }

        // 5. PROSES APPROVAL / REJECT PERIZINAN LMS DARI SIAKAD
        if ($action === 'proses_approval_izin') {
            if (!siakad_verify_csrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
                exit;
            }
            $idIzin    = (int)($_POST['id_izin'] ?? 0);
            $keputusan = strtolower(trim((string)($_POST['keputusan'] ?? '')));
            $catatan   = trim((string)($_POST['catatan_guru'] ?? ''));

            // 3. Proyeksi Tanggal Merah / Hari Libur dari Tanggal Merah API (upset.dev) + Kaldik LMS + Hijriyah
            $res = siakad_approve_or_reject_learn_izin($pdo, $idIzin, $keputusan, $catatan);
            echo json_encode($res);
            exit;
        }

        // 7. SINKRONKAN LIBUR NASIONAL & CUTI BERSAMA DARI TANGGAL MERAH API (upset.dev) KE KALDIK LMS & SIAKAD
        if ($action === 'sync_tanggal_merah_api') {
            if (!siakad_verify_csrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
                exit;
            }
            $tahun = max(2020, min(2100, (int)($_POST['tahun'] ?? date('Y'))));
            // Paksa refresh cache tahun ini & tahun berikutnya dari https://tanggalmerah.upset.dev/api/holidays?year=YYYY
            $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ilmuna_tanggalmerah_cache';
            @unlink($cacheDir . DIRECTORY_SEPARATOR . 'holidays_' . $tahun . '.json');
            @unlink($cacheDir . DIRECTORY_SEPARATOR . 'holidays_' . ($tahun + 1) . '.json');

            $itemsY1 = siakad_fetch_tanggal_merah_api_year($tahun);
            $itemsY2 = siakad_fetch_tanggal_merah_api_year($tahun + 1);
            $totalImported = count($itemsY1) + count($itemsY2);

            echo json_encode([
                'success'  => true,
                'imported' => $totalImported,
                'message'  => "Berhasil menyinkronkan {$totalImported} tanggal Libur Nasional & Cuti Bersama ({$tahun} - " . ($tahun + 1) . ") dari Tanggal Merah API (upset.dev) & Kalender Pendidikan LMS Ilmuna Learn.",
            ]);
            exit;
        }

        // 6. INPUT PERIZINAN BARU (IZIN / SAKIT) DARI SIAKAD -> SINKRON KE LMS ILMUNA LEARN & MATRIX SIAKAD
        if ($action === 'create_izin_siakad') {
            if (!siakad_verify_csrf()) {
                echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
                exit;
            }
            $idSiswa   = (int)($_POST['id_siswa'] ?? 0);
            $tanggal   = trim((string)($_POST['tanggal_izin'] ?? $today));
            $jenisIzin = in_array($_POST['jenis_izin'] ?? '', ['Izin', 'Sakit'], true) ? $_POST['jenis_izin'] : 'Izin';
            $alasan    = trim((string)($_POST['alasan'] ?? ''));

            if ($idSiswa <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $alasan === '') {
                echo json_encode(['success' => false, 'message' => 'Pilih siswa, tanggal izin, dan isi alasan perizinan dengan lengkap.']);
                exit;
            }

            $hol = siakad_is_holiday_date($tanggal);
            if ($hol) {
                echo json_encode([
                    'success' => false,
                    'message' => 'Tanggal ' . siakad_tanggal_indo($tanggal) . ' adalah Tanggal Merah / Hari Libur (' . $hol['status_hari'] . '). Tidak perlu menginput perizinan pada hari libur.',
                ]);
                exit;
            }

            $stCode = ($jenisIzin === 'Sakit') ? 'S' : 'I';
            $stSw   = $pdo->prepare("SELECT id_kelas FROM siakad_siswa WHERE id = :id LIMIT 1");
            $stSw->execute(['id' => $idSiswa]);
            $idKelasSw = (int)$stSw->fetchColumn() ?: null;

            // 1. Simpan ke absensi_harian SIAKAD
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
                'sid' => $idSiswa,
                'kid' => $idKelasSw,
                'tgl' => $tanggal,
                'st'  => $stCode,
                'ket' => '[Perizinan ' . $jenisIzin . ' SIAKAD-LMS] ' . $alasan,
            ]);

            // 2. Push/Upsert ke tabel perizinan & absensi di LMS Ilmuna Learn
            $pushRes = siakad_push_izin_to_learn($pdo, $idSiswa, $tanggal, $stCode, $alasan);

            echo json_encode([
                'success'         => true,
                'message'         => "Perizinan ({$jenisIzin}) berhasil disimpan di SIAKAD & disinkronkan ke LMS Ilmuna Learn.",
                'siakad_siswa_id' => $idSiswa,
                'tanggal_izin'    => $tanggal,
                'status_code'     => $stCode,
                'alasan'          => $alasan,
                'lms_sync'        => $pushRes,
            ]);
            exit;
        }

        echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali.']);
        exit;
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => 'Kesalahan server: ' . $e->getMessage()]);
        exit;
    }
}

/* ==============================================================================
 * EKSPOR EXCEL (.XLSX) MATRIX PRESENSI BULANAN (TANPA TANGGAL MERAH + JAM MASUK/KELUAR)
 * ============================================================================== */
if (($_GET['export'] ?? '') === 'xlsx') {
    $idKelas  = (int)($_GET['id_kelas'] ?? 0);
    $bulan    = max(1, min(12, (int)($_GET['bulan'] ?? date('n'))));
    $tahun    = max(2020, min(2100, (int)($_GET['tahun'] ?? date('Y'))));
    $skipped  = [];
    $dateList = siakad_abs_build_dates($bulan, $tahun, $skipped);

    $sqlSw = "SELECT s.id, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.status_siswa = 'Aktif'";
    $pSw = [];
    if ($idKelas > 0) { $sqlSw .= " AND s.id_kelas = :ik"; $pSw['ik'] = $idKelas; }
    $sqlSw .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
    $stSw = $pdo->prepare($sqlSw); $stSw->execute($pSw);
    $siswaList = $stSw->fetchAll(PDO::FETCH_ASSOC);

    $daysInMonth = (int)date('t', strtotime(sprintf('%04d-%02d-01', $tahun, $bulan)));
    $tglAwal     = sprintf('%04d-%02d-01', $tahun, $bulan);
    $tglAkhir    = sprintf('%04d-%02d-%02d', $tahun, $bulan, $daysInMonth);
    $stAbs = $pdo->prepare("SELECT * FROM absensi_harian WHERE tanggal BETWEEN :d1 AND :d2");
    $stAbs->execute(['d1' => $tglAwal, 'd2' => $tglAkhir]);
    $absMap = [];
    foreach ($stAbs->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $absMap[(int)$a['id_siswa']][$a['tanggal']] = $a;
    }

    $headers = [
        ['label' => 'No', 'width' => 6, 'align' => 'center'],
        ['label' => 'NIS', 'width' => 14, 'align' => 'center'],
        ['label' => 'NISN', 'width' => 15, 'align' => 'center'],
        ['label' => 'Nama Siswa', 'width' => 28, 'bold' => true],
        ['label' => 'Kelas', 'width' => 18, 'align' => 'center'],
    ];
    foreach ($dateList as $dt) {
        $headers[] = ['label' => $dt['day_pad'] . ' (' . $dt['hari_singkat'] . ')', 'width' => 14, 'align' => 'center'];
    }
    $headers[] = ['label' => 'H', 'width' => 7, 'type' => 'number'];
    $headers[] = ['label' => 'T', 'width' => 7, 'type' => 'number'];
    $headers[] = ['label' => 'I', 'width' => 7, 'type' => 'number'];
    $headers[] = ['label' => 'S', 'width' => 7, 'type' => 'number'];
    $headers[] = ['label' => 'A', 'width' => 7, 'type' => 'number'];

    $xRows = [];
    foreach ($siswaList as $idx => $s) {
        $sId = (int)$s['id'];
        $r = [$idx + 1, $s['nis'], $s['nisn'], $s['nama_lengkap'], $s['nama_kelas'] ?: '-'];
        $cH = 0; $cT = 0; $cI = 0; $cS = 0; $cA = 0;
        foreach ($dateList as $dt) {
            $rec  = $absMap[$sId][$dt['tanggal']] ?? null;
            $st   = strtoupper((string)($rec['status'] ?? ''));
            $jIn  = !empty($rec['jam_masuk']) ? substr((string)$rec['jam_masuk'], 0, 5) : '';
            $jOut = !empty($rec['jam_pulang']) ? substr((string)$rec['jam_pulang'], 0, 5) : '';
            $cellTxt = $st ?: '-';
            if ($st !== '' && ($jIn !== '' || $jOut !== '')) {
                $cellTxt .= ' (' . ($jIn ?: '--:--') . '-' . ($jOut ?: '--:--') . ')';
            }
            $r[] = $cellTxt;
            if ($st === 'H') $cH++;
            elseif ($st === 'T') $cT++;
            elseif ($st === 'I') $cI++;
            elseif ($st === 'S') $cS++;
            elseif ($st === 'A') $cA++;
        }
        $r[] = $cH; $r[] = $cT; $r[] = $cI; $r[] = $cS; $r[] = $cA;
        $xRows[] = $r;
    }

    $periodeText = siakad_bulan_indo($bulan) . ' ' . $tahun;
    siakad_export_xlsx([
        'filename'   => 'Matrix_Absensi_Harian_' . sprintf('%04d_%02d', $tahun, $bulan) . '.xlsx',
        'sheet_name' => 'Absensi ' . siakad_bulan_singkat($bulan) . ' ' . $tahun,
        'title'      => 'MATRIX PRESENSI & ABSENSI HARIAN (JAM MASUK & KELUAR) — ' . strtoupper($sekolah['nama_sekolah']),
        'subtitle'   => 'Periode: ' . $periodeText . ' • Hari Efektif KBM: ' . count($dateList) . ' Hari (Tanggal Merah/Libur Dikecualikan)',
        'headers'    => $headers,
        'rows'       => $xRows,
    ]);
}

$kelasList = $pdo->query("
    SELECT k.*, (SELECT COUNT(*) FROM siakad_siswa s WHERE s.id_kelas = k.id AND s.status_siswa = 'Aktif') AS total_siswa
    FROM siakad_kelas k
    ORDER BY k.nama_kelas ASC
")->fetchAll(PDO::FETCH_ASSOC);
$allActiveSiswa = $pdo->query("
    SELECT s.id, s.id_kelas, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas
    FROM siakad_siswa s
    LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
    WHERE s.status_siswa = 'Aktif'
    ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC
")->fetchAll(PDO::FETCH_ASSOC);
$totalAllSiswa = count($allActiveSiswa);

$initKelas = (int)($_GET['id_kelas'] ?? 0);
$initBulan = max(1, min(12, (int)($_GET['bulan'] ?? date('n'))));
$initTahun = max(2020, min(2100, (int)($_GET['tahun'] ?? date('Y'))));

$pageTitle = 'Matrix Presensi & Perizinan Siswa (Sinkron LMS)';
require_once BASE_PATH . '/includes/header.php';
?>

<style>
/* ==============================================================================
 * STYLING MATRIX ABSENSI HARIAN & PERIZINAN LMS (PALET MURNI NAVY/TEAL/SKY BLUE)
 * ============================================================================== */
:root {
    --lum-navy: #1D3B5E;
    --lum-teal: #0D7A87;
    --lum-sky: #52B2DC;
    --lum-border: #E2E8F0;
    --lum-text-dark: #1D3B5E;
}

.abs-control-card {
    background: #FFFFFF;
    border: 1px solid var(--lum-border);
    border-radius: 16px;
    padding: 20px 24px;
    margin-bottom: 16px;
    box-shadow: 0 4px 18px -4px rgba(29, 59, 94, 0.05);
}

.abs-tab-nav {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 18px;
}

.abs-tab-tray {
    display: flex;
    align-items: center;
    gap: 6px;
    background: #F1F5F9;
    border: 1px solid #E2E8F0;
    border-radius: 14px;
    padding: 5px;
    flex-wrap: wrap;
}

.abs-tab-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 9px 18px;
    border-radius: 10px;
    background: transparent;
    border: 1px solid transparent;
    font-family: inherit;
    font-size: 13px;
    font-weight: 700;
    color: #64748B;
    cursor: pointer;
    transition: all 0.2s ease;
}
.abs-tab-btn:hover {
    color: var(--lum-navy);
}
.abs-tab-btn.active {
    background: #FFFFFF;
    border-color: #CBD5E1;
    color: var(--lum-teal);
    box-shadow: 0 2px 8px rgba(29, 59, 94, 0.08);
}

.abs-tab-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 20px;
    height: 20px;
    padding: 0 6px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    background: var(--lum-navy);
    color: #FFFFFF;
}

.abs-filter-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    align-items: flex-end;
}

.abs-form-group {
    flex: 1;
    min-width: 210px;
}

.abs-form-label {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 11.5px;
    font-weight: 700;
    color: var(--lum-navy);
    text-transform: uppercase;
    letter-spacing: 0.4px;
    margin-bottom: 6px;
}

.abs-select {
    width: 100%;
    height: 42px;
    padding: 0 14px;
    border: 1.5px solid var(--lum-border);
    border-radius: 10px;
    background: #FFFFFF;
    font-family: inherit;
    font-size: 13px;
    font-weight: 600;
    color: var(--lum-text-dark);
    outline: none;
    transition: all 0.2s ease;
}
.abs-select:focus {
    border-color: var(--lum-teal);
    box-shadow: 0 0 0 3px rgba(13, 122, 135, 0.12);
}

/* META CHIPS */
.abs-meta-info {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    margin-top: 14px;
    padding-top: 14px;
    border-top: 1px dashed var(--lum-border);
}

.abs-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 12px;
    border-radius: 8px;
    background: #F1F5F9;
    border: 1px solid var(--lum-border);
    font-size: 12px;
    font-weight: 600;
    color: var(--lum-navy);
}
.abs-chip.live {
    background: #E0F2FE;
    border-color: #52B2DC;
    color: #0D7A87;
}
.abs-chip.holiday {
    background: #F0F9FF;
    border-color: #0D7A87;
    color: #1D3B5E;
}

/* TOOLBAR & BUTTONS */
.abs-toolbar-card {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 14px;
}

.abs-btn-group {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.abs-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 38px;
    padding: 0 14px;
    border-radius: 9px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 700;
    cursor: pointer;
    border: 1.5px solid transparent;
    text-decoration: none;
    transition: all 0.2s ease;
}

.abs-btn-primary {
    background: linear-gradient(135deg, var(--lum-teal) 0%, var(--lum-navy) 100%);
    color: #FFFFFF;
    box-shadow: 0 3px 10px -2px rgba(13, 122, 135, 0.35);
}
.abs-btn-primary:hover {
    color: #FFFFFF;
    transform: translateY(-1px);
}

.abs-btn-success {
    background: var(--lum-teal);
    color: #FFFFFF;
}
.abs-btn-success:hover {
    background: var(--lum-navy);
}

.abs-btn-outline {
    background: #FFFFFF;
    border-color: var(--lum-border);
    color: var(--lum-navy);
}
.abs-btn-outline:hover {
    background: #F8FAFC;
    border-color: var(--lum-sky);
}

.abs-search-box {
    position: relative;
    min-width: 240px;
}
.abs-search-box input {
    width: 100%;
    height: 38px;
    padding: 0 12px 0 34px;
    border: 1.5px solid var(--lum-border);
    border-radius: 9px;
    font-family: inherit;
    font-size: 12.5px;
    outline: none;
}
.abs-search-box input:focus { border-color: var(--lum-teal); }
.abs-search-box iconify-icon {
    position: absolute;
    left: 10px;
    top: 50%;
    transform: translateY(-50%);
    color: #94A3B8;
    font-size: 16px;
}

/* LEGENDA */
.abs-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    align-items: center;
    padding: 10px 16px;
    background: #F8FAFC;
    border: 1px solid var(--lum-border);
    border-radius: 10px;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--lum-navy);
    margin-bottom: 14px;
}
.abs-dot {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    margin-right: 5px;
}

/* TABLE MATRIX PRESENSI DENGAN JAM MASUK (M:) & JAM KELUAR (K:) */
.abs-table-wrap {
    overflow-x: auto;
    max-height: 700px;
    background: #FFFFFF;
    border: 1px solid var(--lum-border);
    border-radius: 14px;
    box-shadow: 0 4px 18px -4px rgba(29, 59, 94, 0.05);
    position: relative;
}
.abs-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 12.5px;
    text-align: center;
}
.abs-table th, .abs-table td {
    border-right: 1px solid var(--lum-border);
    border-bottom: 1px solid var(--lum-border);
    padding: 6px 5px;
    vertical-align: middle;
}
.abs-table thead tr th {
    background: #F8FAFC;
    color: var(--lum-navy);
    font-weight: 800;
    font-size: 11.5px;
    position: sticky;
    top: 0;
    z-index: 10;
    box-shadow: 0 1px 2px rgba(29, 59, 94, 0.05);
}

/* STICKY SISWA COLUMNS */
.abs-table th.col-sticky,
.abs-table td.col-sticky {
    position: sticky;
    background: #FFFFFF;
    z-index: 5;
}
.abs-table thead th.col-sticky {
    background: #F8FAFC !important;
    z-index: 15 !important;
}
.abs-table tr:hover td.col-sticky {
    background: #F0F9FF !important;
}
.col-no   { left: 0; width: 40px; min-width: 40px; }
.col-nis  { left: 40px; width: 88px; min-width: 88px; font-weight: 600; color: #475569; font-family: monospace; }
.col-nisn { left: 128px; width: 96px; min-width: 96px; font-weight: 600; color: #475569; font-family: monospace; }
.col-nama { left: 224px; min-width: 215px; text-align: left !important; font-weight: 700; color: var(--lum-navy); box-shadow: 3px 0 6px rgba(29, 59, 94, 0.04); }

.abs-siswa-cell { display: flex; flex-direction: column; gap: 1px; }
.abs-siswa-name { font-weight: 700; color: var(--lum-navy); }
.abs-siswa-kelas { font-size: 10.5px; color: var(--lum-teal); font-weight: 600; }

.abs-th-pertemuan {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 1px;
    min-width: 68px;
}
.abs-th-p { font-size: 12px; font-weight: 800; color: var(--lum-navy); }
.abs-th-tgl { font-size: 9.5px; color: #64748B; font-weight: 600; }
.abs-th-sub { font-size: 8.5px; color: var(--lum-teal); font-weight: 700; letter-spacing: 0.3px; }
.abs-th-live {
    font-size: 7.5px;
    font-weight: 800;
    background: var(--lum-teal);
    color: #FFFFFF;
    padding: 1px 4px;
    border-radius: 4px;
    letter-spacing: 0.4px;
    margin-top: 1px;
}
.abs-col-pertemuan.pertemuan-aktif {
    background: #F0F9FF !important;
    border-bottom: 2px solid var(--lum-sky) !important;
}

/* CELL BADGE PRESENSI + 2 BARIS JAM MASUK & KELUAR — WARNA STATUS KONTRAS & JELAS AGAR TIDAK BINGUNG */
.abs-td-cell { padding: 4px !important; min-width: 72px; }
.abs-cell {
    width: 66px;
    min-height: 50px;
    padding: 4px 5px;
    border-radius: 9px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2px;
    margin: 0 auto;
    font-size: 11.5px;
    font-weight: 800;
    cursor: pointer;
    transition: all 0.18s cubic-bezier(0.16, 1, 0.3, 1);
    user-select: none;
}
.abs-cell:hover {
    transform: translateY(-1px) scale(1.04);
    box-shadow: 0 5px 12px rgba(29, 59, 94, 0.20);
    z-index: 7;
}
.abs-cell-inner {
    font-size: 11.5px;
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: 0.2px;
}
.abs-cell-times {
    display: flex;
    flex-direction: column;
    align-items: center;
    width: 100%;
    font-family: monospace;
    font-size: 9.2px;
    font-weight: 700;
    line-height: 1.25;
    padding-top: 2px;
    border-top: 1px solid rgba(255, 255, 255, 0.25);
}
.abs-cell.empty .abs-cell-times {
    border-top-color: rgba(29, 59, 94, 0.12);
}
/* H (Hadir) = Hijau Emerald/Teal | T (Terlambat) = Merah Terang | I (Izin) = Biru Muda | S (Sakit) = Ungu/Indigo | A (Alpa) = Merah Tua/Maroon */
.abs-cell.h { background: linear-gradient(135deg, #059669 0%, #0D7A87 100%); color: #FFFFFF; box-shadow: 0 2px 6px rgba(5, 150, 105, 0.32); }
.abs-cell.t { background: linear-gradient(135deg, #EF4444 0%, #DC2626 100%); color: #FFFFFF; box-shadow: 0 2px 6px rgba(220, 38, 38, 0.38); }
.abs-cell.i { background: linear-gradient(135deg, #0284C7 0%, #52B2DC 100%); color: #FFFFFF; box-shadow: 0 2px 6px rgba(2, 132, 199, 0.30); }
.abs-cell.s { background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%); color: #FFFFFF; box-shadow: 0 2px 6px rgba(124, 58, 237, 0.30); }
.abs-cell.a { background: linear-gradient(135deg, #991B1B 0%, #7F1D1D 100%); color: #FFFFFF; box-shadow: 0 2px 6px rgba(153, 27, 27, 0.35); }
.abs-cell.empty { background: #F8FAFC; border: 1.5px dashed #CBD5E1; color: #94A3B8; }

/* REKAP COLUMNS */
.abs-col-rekap { min-width: 36px; font-weight: 800; font-size: 11.5px; }
.abs-col-rekap.rekap-h { color: #059669; background: #ECFDF5; }
.abs-col-rekap.rekap-t { color: #DC2626; background: #FEF2F2; }
.abs-col-rekap.rekap-i { color: #0284C7; background: #E0F2FE; }
.abs-col-rekap.rekap-s { color: #7C3AED; background: #F5F3FF; }
.abs-col-rekap.rekap-a { color: #991B1B; background: #FEE2E2; }
.abs-col-rekap.rekap-pct { min-width: 58px; font-weight: 800; background: #F8FAFC; }

.abs-pct-badge {
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 800;
    font-family: monospace;
}
.abs-pct-badge.pct-good    { background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
.abs-pct-badge.pct-warning { background: #E0F2FE; color: #0284C7; border: 1px solid #7DD3FC; }
.abs-pct-badge.pct-danger  { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }

.abs-empty { text-align: center; padding: 50px 20px; color: #64748B; }
.abs-empty iconify-icon { font-size: 48px; color: #CBD5E1; margin-bottom: 12px; }

/* KARTU PERIZINAN LMS (TAB 2) */
.izin-card {
    border: 1px solid var(--lum-border);
    border-radius: 14px;
    padding: 16px 18px;
    margin-bottom: 12px;
    background: #FFFFFF;
    transition: all 0.2s ease;
}
.izin-card.pending {
    background: #F0F9FF;
    border-left: 4px solid var(--lum-sky);
}
.izin-card.approved {
    background: #FFFFFF;
    border-left: 4px solid var(--lum-teal);
}
.izin-card.rejected {
    background: #F8FAFC;
    border-left: 4px solid var(--lum-navy);
}

/* MODAL DETAIL CELL & PERIZINAN */
.abs-modal-overlay {
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: rgba(29, 59, 94, 0.62);
    backdrop-filter: blur(4px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
}
.abs-modal-overlay.show { display: flex; }
.abs-modal-card {
    background: #FFFFFF;
    border-radius: 16px;
    width: 100%;
    max-width: 540px;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow: 0 20px 40px -10px rgba(29, 59, 94, 0.35);
}
.abs-modal-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 16px 20px;
    background: #F8FAFC;
    border-bottom: 1px solid var(--lum-border);
}
.abs-modal-head h3 { margin: 0; font-size: 15px; font-weight: 800; color: var(--lum-navy); display: flex; align-items: center; gap: 8px; }
.abs-modal-close { background: none; border: none; font-size: 22px; color: #94A3B8; cursor: pointer; line-height: 1; }
.abs-modal-body { padding: 20px; overflow-y: auto; font-size: 13px; color: #1D3B5E; }
.abs-modal-foot {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    padding: 14px 20px;
    background: #F8FAFC;
    border-top: 1px solid var(--lum-border);
    flex-wrap: wrap;
}
.ilm-grid-5 {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    gap: 8px;
}
@media (max-width: 768px) {
    .abs-table th.col-sticky, .abs-table td.col-sticky { position: static !important; box-shadow: none !important; }
    .ilm-grid-5 { grid-template-columns: repeat(2, 1fr); }
}
</style>

<!-- CARD KONTROL & FILTER UTAMA (2 TAB: MATRIX JAM MASUK/KELUAR & PERIZINAN LMS) -->
<div class="abs-control-card">
    <div class="abs-tab-nav">
        <div class="abs-tab-tray" role="tablist">
            <button type="button" class="abs-tab-btn active" data-tab="absensi" onclick="switchAbsensiTab('absensi')">
                <iconify-icon icon="solar:checklist-minimalistic-bold" style="font-size: 18px;"></iconify-icon>
                <span>Presensi &amp; Absensi Harian (Jam Masuk &amp; Keluar)</span>
            </button>
            <button type="button" class="abs-tab-btn" data-tab="izin" onclick="switchAbsensiTab('izin')">
                <iconify-icon icon="solar:document-medicine-bold" style="font-size: 18px;"></iconify-icon>
                <span>Perizinan Siswa (Sinkron LMS Ilmuna Learn)</span>
                <span id="absTabIzinBadge" class="abs-tab-badge" style="display:none;">0</span>
            </button>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-left:auto;">
            <button type="button" class="abs-btn abs-btn-outline" style="height:40px;" onclick="openCreateIzinModal()">
                <iconify-icon icon="solar:add-circle-bold" style="font-size:17px;color:var(--lum-teal);"></iconify-icon>
                <span>Input Izin / Sakit (Sinkron LMS)</span>
            </button>
            <a href="<?= BASE_URL ?>/scan" target="_blank" class="abs-btn abs-btn-primary" style="height:40px;padding:0 18px;">
                <iconify-icon icon="solar:qr-code-bold" style="font-size: 18px;"></iconify-icon>
                <span>Buka Kiosk Scanner</span>
            </a>
        </div>
    </div>

    <div class="abs-filter-grid">
        <!-- 1. PILIH ROMBEL / KELAS -->
        <div class="abs-form-group">
            <label class="abs-form-label">
                <iconify-icon icon="solar:buildings-2-bold" style="color: var(--lum-teal); font-size: 16px;"></iconify-icon>
                1. Rombel / Kelas
            </label>
            <select id="selectKelas" class="abs-select">
                <option value="0" <?= $initKelas === 0 ? 'selected' : '' ?>>Semua Kelas (<?= $totalAllSiswa ?> Siswa)</option>
                <?php foreach ($kelasList as $k): ?>
                    <option value="<?= (int)$k['id'] ?>" <?= $initKelas === (int)$k['id'] ? 'selected' : '' ?>>
                        <?= siakad_e($k['nama_kelas']) ?> (<?= (int)$k['total_siswa'] ?> Siswa)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <!-- 2. PILIH BULAN -->
        <div class="abs-form-group">
            <label class="abs-form-label">
                <iconify-icon icon="solar:calendar-bold" style="color: var(--lum-teal); font-size: 16px;"></iconify-icon>
                2. Bulan Presensi
            </label>
            <select id="selectBulan" class="abs-select">
                <?php for ($b = 1; $b <= 12; $b++): ?>
                    <option value="<?= $b ?>" <?= $b === $initBulan ? 'selected' : '' ?>><?= siakad_bulan_indo($b) ?></option>
                <?php endfor; ?>
            </select>
        </div>

        <!-- 3. PILIH TAHUN -->
        <div class="abs-form-group" style="max-width:160px;">
            <label class="abs-form-label">
                <iconify-icon icon="solar:calendar-mark-bold" style="color: var(--lum-teal); font-size: 16px;"></iconify-icon>
                3. Tahun
            </label>
            <input type="number" id="selectTahun" class="abs-select" value="<?= $initTahun ?>" min="2020" max="2100">
        </div>

        <div style="flex-shrink:0;">
            <button type="button" id="btnResetFilter" class="abs-btn abs-btn-outline" style="height:42px;">
                <iconify-icon icon="solar:restart-bold"></iconify-icon> Bulan Ini
            </button>
        </div>
    </div>

    <!-- META INFO CHIPS (TERMASUK INFO TANGGAL MERAH YANG DIKECUALIKAN) -->
    <div class="abs-meta-info" id="metaInfoWrap" style="display:none;"></div>
</div>

<!-- ============================================================================
     TAB 1: MATRIX PRESENSI & ABSENSI HARIAN (JAM MASUK & JAM KELUAR)
     ============================================================================ -->
<div id="panelTabAbsensi">
    <!-- TOOLBAR AKSI & PENCARIAN -->
    <div class="abs-toolbar-card" id="gridToolbar" style="display:none;">
        <div class="abs-btn-group">
            <a href="<?= BASE_URL ?>/scan" target="_blank" class="abs-btn abs-btn-primary">
                <iconify-icon icon="solar:scanner-bold" style="font-size:16px;"></iconify-icon>
                <span>Scan QR / RFID Kiosk</span>
            </a>
            <button type="button" class="abs-btn abs-btn-outline" id="btnExportExcel">
                <iconify-icon icon="solar:file-download-bold" style="font-size:16px;"></iconify-icon>
                <span>Ekspor Matrix Excel (.xlsx)</span>
            </button>
            <button type="button" class="abs-btn abs-btn-outline" id="btnShowHolidaysModal" style="display:none;" onclick="openSkippedHolidaysModal()">
                <iconify-icon icon="solar:calendar-minimalistic-bold" style="font-size:16px;color:var(--lum-teal);"></iconify-icon>
                <span id="btnShowHolidaysText">Tanggal Merah Dikecualikan</span>
            </button>
            <button type="button" class="abs-btn abs-btn-outline" id="btnSyncTanggalMerahApi" onclick="syncTanggalMerahApiNow()" title="Sinkronkan Libur Nasional & Cuti Bersama dari Tanggal Merah API (upset.dev) & Kaldik LMS">
                <iconify-icon icon="solar:cloud-download-bold" style="font-size:16px;color:var(--lum-teal);"></iconify-icon>
                <span>Sinkron Kaldik &amp; Tanggal Merah API</span>
            </button>
        </div>

        <div class="abs-search-box">
            <iconify-icon icon="solar:magnifer-bold"></iconify-icon>
            <input type="text" id="searchSiswaInput" placeholder="Cari nama atau NIS siswa...">
        </div>
    </div>

    <!-- PANEL FOKUS TANGGAL AKTIF & PRESENSI MASSAL -->
    <div id="tanggalFokusPanel" class="abs-control-card" style="display:none;padding:14px 18px;margin-bottom:14px;border-left:4px solid var(--lum-teal);"></div>

    <!-- LEGENDA KEHADIRAN (WARNA STATUS KONTRAS & JELAS) -->
    <div class="abs-legend" id="gridLegend" style="display:none;">
        <span><span class="abs-dot" style="background:#059669;"></span> <strong>H (Hijau)</strong> : Hadir Tepat Waktu</span>
        <span><span class="abs-dot" style="background:#DC2626;"></span> <strong>T (Merah)</strong> : Terlambat (+Menit)</span>
        <span><span class="abs-dot" style="background:#0284C7;"></span> <strong>I (Biru)</strong> : Izin (Sinkron LMS)</span>
        <span><span class="abs-dot" style="background:#7C3AED;"></span> <strong>S (Ungu)</strong> : Sakit (Sinkron LMS)</span>
        <span><span class="abs-dot" style="background:#991B1B;"></span> <strong>A (Merah Tua)</strong> : Alpa</span>
        <span><strong>M:</strong> Jam Masuk • <strong>K:</strong> Jam Keluar</span>
        <span style="margin-left:auto;color:#0D7A87;font-size:11px;font-weight:700;">
            <iconify-icon icon="solar:shield-check-bold"></iconify-icon>
            Tanggal Merah &amp; Hari Libur Kaldik LMS otomatis tidak ditulis/dimasukkan.
        </span>
    </div>

    <!-- CONTAINER TABEL MATRIX GRID -->
    <div id="gridContainer">
        <div class="abs-control-card" style="text-align:center;padding:56px 20px;">
            <iconify-icon icon="solar:refresh-circle-bold" style="font-size:44px;color:var(--lum-teal);"></iconify-icon>
            <p style="margin-top:10px;font-weight:700;color:var(--lum-navy);">Memuat Matrix Presensi Harian...</p>
        </div>
    </div>
</div>

<!-- ============================================================================
     TAB 2: PERIZINAN SISWA (SINKRON 2 ARAH DENGAN LMS ILMUNA LEARN)
     ============================================================================ -->
<div id="panelTabIzin" class="abs-control-card" style="display:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid var(--lum-border);">
        <div>
            <h3 style="font-size:15.5px;font-weight:800;color:var(--lum-navy);margin:0;display:flex;align-items:center;gap:8px;">
                <iconify-icon icon="solar:document-medicine-bold" style="color:var(--lum-teal);font-size:20px;"></iconify-icon>
                Daftar Pengajuan Perizinan &amp; Sakit Siswa (Sinkron LMS Ilmuna Learn)
            </h3>
            <p style="font-size:12px;color:#64748B;margin:4px 0 0 0;">
                Terhubung langsung dengan tabel <code>perizinan</code> &amp; <code>absensi</code> pada LMS Ilmuna Learn (<code>C:\laragon\www\learn</code>). Menyetujui atau menginput izin di sini otomatis memperbarui LMS dan Matrix SIAKAD.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="abs-btn abs-btn-primary" style="height:36px;" onclick="openCreateIzinModal()">
                <iconify-icon icon="solar:add-circle-bold"></iconify-icon> + Input Izin / Sakit Baru
            </button>
            <button type="button" class="abs-btn abs-btn-outline" style="height:36px;" onclick="loadPerizinanList()">
                <iconify-icon icon="solar:refresh-bold"></iconify-icon> Muat Ulang Perizinan LMS
            </button>
        </div>
    </div>
    <div id="izinListBody">
        <div class="abs-empty">
            <iconify-icon icon="solar:clipboard-list-bold"></iconify-icon>
            <p>Memuat data perizinan siswa dari LMS Ilmuna Learn...</p>
        </div>
    </div>
</div>

<!-- MODAL 1: RINCIAN & QUICK UPDATE CELL PRESENSI (JAM MASUK, JAM KELUAR, STATUS, SINKRON LMS) -->
<div class="abs-modal-overlay" id="modalCellDetail">
    <div class="abs-modal-card">
        <div class="abs-modal-head">
            <h3><iconify-icon icon="solar:user-check-bold" style="color:var(--lum-teal);"></iconify-icon> Rincian &amp; Edit Jam Masuk / Keluar / Status</h3>
            <button type="button" class="abs-modal-close" onclick="closeCellDetailModal()">&times;</button>
        </div>
        <div class="abs-modal-body">
            <div style="background:#F8FAFC;border:1px solid var(--lum-border);border-radius:10px;padding:12px 16px;margin-bottom:14px;">
                <div style="font-size:14.5px;font-weight:800;color:var(--lum-navy);" id="cellModalNama">-</div>
                <div style="font-size:12px;color:#64748B;margin-top:2px;">
                    NIS / NISN: <strong id="cellModalNis" style="color:#1D3B5E;">-</strong> •
                    Kelas: <strong id="cellModalKelas" style="color:#0D7A87;">-</strong>
                </div>
                <div style="font-size:12px;color:#0D7A87;font-weight:700;margin-top:4px;" id="cellModalTanggal">-</div>
                <div style="font-size:11.5px;color:#64748B;margin-top:6px;padding-top:6px;border-top:1px dashed #CBD5E1;display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;">
                    <span>Metode: <strong id="cellModalMetode" style="color:#1D3B5E;">-</strong></span>
                    <span id="cellModalLateInfo" style="font-weight:800;color:#0D7A87;">-</span>
                </div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:700;color:var(--lum-navy);margin-bottom:4px;">Jam Masuk (Berangkat)</label>
                    <input type="text" id="cellModalJamMasuk" class="abs-select" style="height:38px;font-family:monospace;" placeholder="Contoh: 06:50">
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:700;color:var(--lum-navy);margin-bottom:4px;">Jam Keluar (Pulang)</label>
                    <input type="text" id="cellModalJamPulang" class="abs-select" style="height:38px;font-family:monospace;" placeholder="Contoh: 15:15">
                </div>
            </div>

            <div style="margin-bottom:14px;">
                <label style="display:block;font-size:12px;font-weight:700;color:var(--lum-navy);margin-bottom:8px;">
                    PILIH STATUS KEHADIRAN / PERIZINAN:
                </label>
                <div class="ilm-grid-5">
                    <button type="button" class="abs-btn-status-choice" data-status="H" style="padding:10px 4px;border-radius:8px;border:2px solid #059669;background:#059669;color:#FFFFFF;font-weight:800;cursor:pointer;">H (Hadir)</button>
                    <button type="button" class="abs-btn-status-choice" data-status="T" style="padding:10px 4px;border-radius:8px;border:2px solid #DC2626;background:#DC2626;color:#FFFFFF;font-weight:800;cursor:pointer;">T (Telat)</button>
                    <button type="button" class="abs-btn-status-choice" data-status="I" style="padding:10px 4px;border-radius:8px;border:2px solid #0284C7;background:#0284C7;color:#FFFFFF;font-weight:800;cursor:pointer;">I (Izin)</button>
                    <button type="button" class="abs-btn-status-choice" data-status="S" style="padding:10px 4px;border-radius:8px;border:2px solid #7C3AED;background:#7C3AED;color:#FFFFFF;font-weight:800;cursor:pointer;">S (Sakit)</button>
                    <button type="button" class="abs-btn-status-choice" data-status="A" style="padding:10px 4px;border-radius:8px;border:2px solid #991B1B;background:#991B1B;color:#FFFFFF;font-weight:800;cursor:pointer;">A (Alpa)</button>
                </div>
                <div style="font-size:11px;color:#0D7A87;margin-top:6px;font-weight:600;">
                    <iconify-icon icon="solar:link-circle-bold"></iconify-icon>
                    Memilih <strong>I (Izin)</strong> atau <strong>S (Sakit)</strong> akan otomatis memasukkan &amp; menyinkronkan data perizinan ke LMS Ilmuna Learn.
                </div>
            </div>

            <div>
                <label style="display:block;font-size:12px;font-weight:700;color:var(--lum-navy);margin-bottom:6px;">Alasan Izin / Sakit / Catatan Presensi:</label>
                <textarea id="cellModalKeterangan" class="abs-select" style="height:58px;padding:8px 12px;resize:none;" placeholder="Contoh: Sakit demam (ada surat dokter), izin keperluan keluarga, atau terlambat karena hujan..."></textarea>
            </div>
        </div>
        <div class="abs-modal-foot">
            <a href="#" target="_blank" id="btnModalLateSlip" class="abs-btn abs-btn-outline" style="display:none;margin-right:auto;color:#0D7A87;border-color:#52B2DC;">
                <iconify-icon icon="solar:printer-bold"></iconify-icon> Struk Termal Terlambat
            </a>
            <button type="button" class="abs-btn abs-btn-outline" onclick="submitCellStatus('RESET')">
                <iconify-icon icon="solar:trash-bin-trash-bold"></iconify-icon> Reset Kosong
            </button>
            <button type="button" class="abs-btn abs-btn-outline" onclick="closeCellDetailModal()">Batal</button>
            <button type="button" class="abs-btn abs-btn-primary" onclick="submitCurrentCellStatus()">
                <iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan &amp; Sinkron
            </button>
        </div>
    </div>
</div>

<!-- MODAL 2: INPUT IZIN / SAKIT BARU (SINKRON KE LMS ILMUNA LEARN & MATRIX SIAKAD) -->
<div class="abs-modal-overlay" id="modalCreateIzin">
    <div class="abs-modal-card">
        <div class="abs-modal-head">
            <h3><iconify-icon icon="solar:document-medicine-bold" style="color:var(--lum-teal);"></iconify-icon> Input Perizinan Siswa (Sinkron LMS Ilmuna Learn)</h3>
            <button type="button" class="abs-modal-close" onclick="closeCreateIzinModal()">&times;</button>
        </div>
        <div class="abs-modal-body">
            <div style="margin-bottom:12px;">
                <label class="abs-form-label">Pilih Siswa Aktif</label>
                <select id="createIzinSiswa" class="abs-select">
                    <option value="">-- Pilih Siswa --</option>
                    <?php foreach ($allActiveSiswa as $sw): ?>
                        <option value="<?= (int)$sw['id'] ?>" data-kelas-id="<?= (int)$sw['id_kelas'] ?>">
                            <?= siakad_e($sw['nama_lengkap']) ?> (NIS: <?= siakad_e($sw['nis']) ?> — <?= siakad_e($sw['nama_kelas'] ?: '-') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;">
                <div>
                    <label class="abs-form-label">Tanggal Izin / Sakit</label>
                    <input type="date" id="createIzinTanggal" class="abs-select" value="<?= siakad_e($today) ?>">
                </div>
                <div>
                    <label class="abs-form-label">Jenis Perizinan</label>
                    <select id="createIzinJenis" class="abs-select">
                        <option value="Izin">Izin (I)</option>
                        <option value="Sakit">Sakit (S)</option>
                    </select>
                </div>
            </div>
            <div>
                <label class="abs-form-label">Alasan / Keterangan Perizinan</label>
                <textarea id="createIzinAlasan" class="abs-select" style="height:72px;padding:10px 12px;resize:none;" placeholder="Tuliskan alasan izin atau sakit siswa untuk dicatat di SIAKAD & LMS Ilmuna Learn..."></textarea>
            </div>
        </div>
        <div class="abs-modal-foot">
            <button type="button" class="abs-btn abs-btn-outline" onclick="closeCreateIzinModal()">Batal</button>
            <button type="button" class="abs-btn abs-btn-primary" onclick="submitCreateIzin()">
                <iconify-icon icon="solar:check-circle-bold"></iconify-icon> Simpan ke SIAKAD &amp; LMS
            </button>
        </div>
    </div>
</div>

<!-- MODAL 3: PREVIEW BUKTI SURAT / FOTO & LOKASI GPS PERIZINAN LMS -->
<div class="abs-modal-overlay" id="modalBuktiIzin">
    <div class="abs-modal-card" style="max-width:620px;">
        <div class="abs-modal-head">
            <h3><iconify-icon icon="solar:gallery-wide-bold" style="color:var(--lum-teal);"></iconify-icon> Bukti Surat &amp; Lokasi GPS Perizinan LMS</h3>
            <button type="button" class="abs-modal-close" onclick="document.getElementById('modalBuktiIzin').classList.remove('show')">&times;</button>
        </div>
        <div class="abs-modal-body" id="modalBuktiIzinBody"></div>
        <div class="abs-modal-foot">
            <button type="button" class="abs-btn abs-btn-outline" onclick="document.getElementById('modalBuktiIzin').classList.remove('show')">Tutup</button>
        </div>
    </div>
</div>

<!-- MODAL 4: DAFTAR TANGGAL MERAH / HARI LIBUR YANG DIKECUALIKAN BULAN INI -->
<div class="abs-modal-overlay" id="modalSkippedHolidays">
    <div class="abs-modal-card" style="max-width:540px;">
        <div class="abs-modal-head">
            <h3><iconify-icon icon="solar:calendar-mark-bold" style="color:var(--lum-teal);"></iconify-icon> Tanggal Merah &amp; Hari Libur Dikecualikan</h3>
            <button type="button" class="abs-modal-close" onclick="document.getElementById('modalSkippedHolidays').classList.remove('show')">&times;</button>
        </div>
        <div class="abs-modal-body" id="modalSkippedHolidaysBody"></div>
        <div class="abs-modal-foot">
            <button type="button" class="abs-btn abs-btn-outline" onclick="document.getElementById('modalSkippedHolidays').classList.remove('show')">Tutup</button>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    var ajaxUrl       = '<?= BASE_URL ?>/dashboard/admin/absensi-harian';
    var selectKelas   = document.getElementById('selectKelas');
    var selectBulan   = document.getElementById('selectBulan');
    var selectTahun   = document.getElementById('selectTahun');
    var btnReset      = document.getElementById('btnResetFilter');
    var metaWrap      = document.getElementById('metaInfoWrap');
    var gridContainer = document.getElementById('gridContainer');
    var gridToolbar   = document.getElementById('gridToolbar');
    var gridLegend    = document.getElementById('gridLegend');

    var activeTab          = 'absensi';
    var currentDateList    = [];
    var currentHolidayList = [];
    var focusedTanggal     = '<?= siakad_e($today) ?>';
    var targetCellEl       = null;
    var targetCellData     = null;
    var selectedCellStatus = 'H';

    function esc(s) {
        if (window.Ilmuna && typeof window.Ilmuna.escape === 'function') {
            return window.Ilmuna.escape(s);
        }
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    // =========================================================================
    // SWITCH TAB: MATRIX PRESENSI vs PERIZINAN SISWA (SINKRON LMS)
    // =========================================================================
    window.switchAbsensiTab = function (tabName) {
        activeTab = (tabName === 'izin') ? 'izin' : 'absensi';
        document.querySelectorAll('.abs-tab-btn').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-tab') === activeTab);
        });
        document.getElementById('panelTabAbsensi').style.display = (activeTab === 'absensi') ? '' : 'none';
        document.getElementById('panelTabIzin').style.display    = (activeTab === 'izin') ? '' : 'none';
        if (activeTab === 'izin') {
            loadPerizinanList();
        }
    };

    function updateIzinTabBadge(pendingCount) {
        var badge = document.getElementById('absTabIzinBadge');
        if (!badge) return;
        var cnt = parseInt(pendingCount || 0, 10) || 0;
        if (cnt > 0) {
            badge.textContent = cnt;
            badge.style.display = 'inline-flex';
        } else {
            badge.style.display = 'none';
        }
    }

    function recalcRowRekapInPlace(rowEl) {
        if (!rowEl) return;
        var cells = rowEl.querySelectorAll('.abs-cell');
        var cH = 0, cT = 0, cI = 0, cS = 0, cA = 0, cRec = 0;
        cells.forEach(function (c) {
            var st = (c.dataset.status || '').toUpperCase();
            if (!st) return;
            cRec++;
            if (st === 'H') cH++;
            else if (st === 'T') cT++;
            else if (st === 'I') cI++;
            else if (st === 'S') cS++;
            else if (st === 'A') cA++;
        });
        var elH   = rowEl.querySelector('.rekap-h');
        var elT   = rowEl.querySelector('.rekap-t');
        var elI   = rowEl.querySelector('.rekap-i');
        var elS   = rowEl.querySelector('.rekap-s');
        var elA   = rowEl.querySelector('.rekap-a');
        var elPct = rowEl.querySelector('.rekap-pct .abs-pct-badge');
        if (elH) elH.textContent = cH;
        if (elT) elT.textContent = cT;
        if (elI) elI.textContent = cI;
        if (elS) elS.textContent = cS;
        if (elA) elA.textContent = cA;
        if (elPct) {
            var valid = cH + cT + cI + cS;
            var pct   = cRec > 0 ? (Math.round((valid / cRec) * 1000) / 10) : 0;
            elPct.textContent = pct + '%';
            elPct.classList.remove('pct-good', 'pct-warning', 'pct-danger');
            elPct.classList.add(pct < 75 ? 'pct-danger' : (pct < 85 ? 'pct-warning' : 'pct-good'));
        }
    }

    function applyCellStatusInPlace(cellEl, st, jamMasuk, jamPulang, terlambat, metode, ket) {
        if (!cellEl) return;
        var norm   = (st || '').toUpperCase();
        var isLive = cellEl.classList.contains('pertemuan-aktif');
        var lateM  = parseInt(terlambat || 0, 10) || 0;
        var jIn    = jamMasuk || '';
        var jOut   = jamPulang || '';

        cellEl.className = 'abs-cell ' + (norm ? norm.toLowerCase() : 'empty') + (isLive ? ' pertemuan-aktif' : '');
        cellEl.dataset.status     = norm;
        cellEl.dataset.jamMasuk   = jIn;
        cellEl.dataset.jamPulang  = jOut;
        cellEl.dataset.terlambat  = String(lateM);
        cellEl.dataset.metode     = metode || (norm ? 'Wali Kelas' : '-');
        cellEl.dataset.keterangan = ket || '';

        var badgeTop = norm ? (norm === 'T' && lateM > 0 ? ('T +' + lateM + 'm') : norm) : '-';
        var lineM    = 'M: ' + (jIn || '--:--');
        var lineK    = 'K: ' + (jOut || '--:--');
        if (norm === 'I' && !jIn && !jOut) {
            lineM = 'IZIN';
            lineK = 'LMS/WALI';
        } else if (norm === 'S' && !jIn && !jOut) {
            lineM = 'SAKIT';
            lineK = 'LMS/WALI';
        } else if (norm === 'A' && !jIn && !jOut) {
            lineM = 'ALPA';
            lineK = '--:--';
        }

        var inner = cellEl.querySelector('.abs-cell-inner');
        if (inner) inner.textContent = badgeTop;
        var tIn = cellEl.querySelector('.abs-time-in');
        var tOut = cellEl.querySelector('.abs-time-out');
        if (tIn) tIn.textContent = lineM;
        if (tOut) tOut.textContent = lineK;

        recalcRowRekapInPlace(cellEl.closest('tr.abs-mhs-row'));
    }

    async function loadGridAbsensi() {
        gridContainer.innerHTML = '<div class="abs-control-card" style="text-align:center;padding:56px 20px;"><iconify-icon icon="solar:refresh-circle-bold" style="font-size:42px;color:var(--lum-teal);"></iconify-icon><p style="margin-top:10px;font-weight:700;color:var(--lum-navy);">Memuat Matrix Presensi &amp; Sinkronisasi Perizinan LMS...</p></div>';

        var fd = new FormData();
        fd.append('action', 'load_grid');
        fd.append('id_kelas', selectKelas.value);
        fd.append('bulan', selectBulan.value);
        fd.append('tahun', selectTahun.value);
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        try {
            var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
            if (!res.success || !res.data) {
                gridContainer.innerHTML = '<div class="abs-control-card" style="text-align:center;padding:40px;color:#1D3B5E;"><p>' + esc(res.message || 'Gagal memuat matrix presensi.') + '</p></div>';
                return;
            }
            var d = res.data;
            gridContainer.innerHTML = d.grid_html;
            currentDateList    = d.date_list || [];
            currentHolidayList = d.holidays_skipped || [];
            updateIzinTabBadge(d.izin_pending || 0);

            var hasRows = d.total_siswa > 0 && currentDateList.length > 0;
            gridToolbar.style.display = hasRows ? 'flex' : 'none';
            gridLegend.style.display  = hasRows ? 'flex' : 'none';

            var btnHol = document.getElementById('btnShowHolidaysModal');
            var btnHolTxt = document.getElementById('btnShowHolidaysText');
            if (btnHol && btnHolTxt) {
                if (currentHolidayList.length > 0) {
                    btnHol.style.display = 'inline-flex';
                    btnHolTxt.textContent = currentHolidayList.length + ' Tanggal Merah Dikecualikan';
                } else {
                    btnHol.style.display = 'none';
                }
            }

            if (hasRows) {
                var existsFocus = currentDateList.some(function (x) { return x.tanggal === focusedTanggal; });
                if (!existsFocus) {
                    focusedTanggal = d.today_in_month || currentDateList[0].tanggal;
                }
                renderTanggalFocusPanel();
            } else {
                document.getElementById('tanggalFokusPanel').style.display = 'none';
            }

            metaWrap.innerHTML =
                '<span class="abs-chip"><iconify-icon icon="solar:buildings-2-bold"></iconify-icon> ' + esc(d.nama_kelas) + '</span>' +
                '<span class="abs-chip"><iconify-icon icon="solar:calendar-bold"></iconify-icon> ' + esc(d.periode_label) + ' (' + d.total_hari + ' Hari Efektif KBM)</span>' +
                '<span class="abs-chip holiday" style="cursor:pointer;" onclick="openSkippedHolidaysModal()"><iconify-icon icon="solar:calendar-minimalistic-bold"></iconify-icon> ' + (d.total_libur || 0) + ' Tanggal Merah/Libur Dikecualikan</span>' +
                '<span class="abs-chip"><iconify-icon icon="solar:users-group-rounded-bold"></iconify-icon> ' + d.total_siswa + ' Siswa Aktif</span>' +
                '<span class="abs-chip live"><iconify-icon icon="solar:clock-circle-bold"></iconify-icon> Masuk: ' + esc('<?= CHECKIN_START_TIME ?>-<?= CHECKIN_END_TIME ?>') + ' • Keluar: ' + esc('<?= CHECKOUT_START_TIME ?>-<?= CHECKOUT_END_TIME ?>') + '</span>';
            metaWrap.style.display = 'flex';

            if (activeTab === 'izin') {
                loadPerizinanList();
            }
        } catch (err) {
            gridContainer.innerHTML = '<div class="abs-control-card" style="text-align:center;padding:40px;color:#1D3B5E;"><p>' + esc(err.message) + '</p></div>';
        }
    }

    window.openSkippedHolidaysModal = function () {
        var body = document.getElementById('modalSkippedHolidaysBody');
        if (!currentHolidayList.length) {
            body.innerHTML = '<p style="color:#64748B;">Tidak ada tanggal merah pada periode ini.</p>';
        } else {
            var rows = currentHolidayList.map(function (h) {
                return '<div style="display:flex;justify-content:space-between;align-items:center;padding:9px 12px;border-bottom:1px solid #E2E8F0;gap:10px;">' +
                    '<div><strong style="color:#1D3B5E;">' + esc(h.hari + ', ' + h.tanggal) + '</strong><div style="font-size:11.5px;color:#64748B;">' + esc(h.keterangan) + '</div></div>' +
                    '<span style="padding:3px 9px;border-radius:6px;background:#E0F2FE;color:#0D7A87;font-size:11px;font-weight:800;white-space:nowrap;">' + esc(h.status_hari) + '</span>' +
                '</div>';
            }).join('');
            body.innerHTML =
                '<div style="background:#F0F9FF;border:1px solid #52B2DC;border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:12px;color:#1D3B5E;">' +
                    'Sesuai aturan Kalender Pendidikan LMS Ilmuna Learn, <strong>' + currentHolidayList.length + ' tanggal merah/libur</strong> di bawah ini otomatis tidak ditampilkan dan tidak dimasukkan ke dalam presensi harian:' +
                '</div>' +
                '<div style="max-height:340px;overflow-y:auto;border:1px solid #E2E8F0;border-radius:10px;">' + rows + '</div>';
        }
        document.getElementById('modalSkippedHolidays').classList.add('show');
    };

    window.syncTanggalMerahApiNow = async function () {
        var fd = new FormData();
        fd.append('action', 'sync_tanggal_merah_api');
        fd.append('tahun', selectTahun.value);
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Kaldik & Tanggal Merah API Tersinkron', res.message);
            loadGridAbsensi();
        } else {
            Ilmuna.error('Gagal Sinkron', res.message || 'Gagal menyinkronkan Tanggal Merah API.');
        }
    };

    window.selectFocusTanggal = function (tgl) {
        focusedTanggal = tgl;
        renderTanggalFocusPanel();
    };

    function renderTanggalFocusPanel() {
        var panel = document.getElementById('tanggalFokusPanel');
        if (!panel || !currentDateList.length) return;
        var dt = currentDateList.find(function (x) { return x.tanggal === focusedTanggal; }) || currentDateList[0];
        focusedTanggal = dt.tanggal;

        var opts = currentDateList.map(function (x) {
            var lbl = x.day_pad + ' — ' + x.hari_lengkap + ', ' + x.tanggal + (x.is_today ? ' (HARI INI)' : '');
            return '<option value="' + x.tanggal + '"' + (x.tanggal === focusedTanggal ? ' selected' : '') + '>' + esc(lbl) + '</option>';
        }).join('');

        panel.style.display = 'block';
        panel.innerHTML =
            '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">' +
                '<div style="flex:1;min-width:250px;">' +
                    '<div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap;">' +
                        '<span style="font-size:11px;font-weight:800;text-transform:uppercase;color:#0D7A87;letter-spacing:0.4px;"><iconify-icon icon="solar:calendar-mark-bold"></iconify-icon> Tanggal Fokus Hari Efektif KBM</span>' +
                        '<select class="abs-select" style="height:32px;width:auto;max-width:320px;font-size:12px;" onchange="selectFocusTanggal(this.value)">' + opts + '</select>' +
                    '</div>' +
                    '<div style="font-size:12.5px;color:#64748B;">Setiap sel menampilkan <strong>Status + Jam Masuk (M:) &amp; Jam Keluar (K:)</strong> pada <strong>' + esc(dt.hari_lengkap + ', ' + dt.tanggal) + '</strong>.</div>' +
                '</div>' +
                '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">' +
                    '<button type="button" class="abs-btn abs-btn-success" style="height:36px;" onclick="markAllHadirTanggal(\'' + dt.tanggal + '\')">' +
                        '<iconify-icon icon="solar:check-read-bold"></iconify-icon> Tandai Semua Hadir + Jam (' + esc(dt.tgl_short) + ')' +
                    '</button>' +
                '</div>' +
            '</div>';
    }

    window.markAllHadirTanggal = async function (tgl) {
        var ok = await Ilmuna.confirm(
            'warning',
            'Tandai Semua Hadir (' + tgl + ')?',
            'Seluruh siswa pada filter kelas ini akan dicatat Hadir (H) dengan Jam Masuk <?= CHECKIN_START_TIME ?> & Jam Keluar <?= CHECKOUT_START_TIME ?> pada tanggal efektif ' + tgl + '.',
            'Ya, Tandai Semua Hadir',
            'Batal'
        );
        if (!ok) return;

        var fd = new FormData();
        fd.append('action', 'mark_all_hadir');
        fd.append('id_kelas', selectKelas.value);
        fd.append('tanggal', tgl);
        fd.append('jam_masuk', '<?= CHECKIN_START_TIME ?>');
        fd.append('jam_pulang', '<?= CHECKOUT_START_TIME ?>');
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Berhasil', res.message);
            document.querySelectorAll('#absensiGridTable .abs-cell[data-tanggal="' + tgl + '"]').forEach(function (cell) {
                applyCellStatusInPlace(
                    cell,
                    'H',
                    cell.dataset.jamMasuk || res.jam_masuk || '<?= CHECKIN_START_TIME ?>',
                    cell.dataset.jamPulang || res.jam_pulang || '<?= CHECKOUT_START_TIME ?>',
                    0,
                    'Wali Kelas',
                    'Presensi Massal Hadir'
                );
            });
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal menyimpan presensi massal.');
        }
    };

    // =========================================================================
    // MODAL EDIT CELL (JAM MASUK, JAM KELUAR, STATUS H/T/I/S/A)
    // =========================================================================
    window.openCellDetailModal = function (cellEl) {
        targetCellEl = cellEl;
        targetCellData = {
            siswaId:     cellEl.dataset.siswaId,
            nama:        cellEl.dataset.nama,
            nis:         cellEl.dataset.nis,
            nisn:        cellEl.dataset.nisn || '-',
            kelas:       cellEl.dataset.kelas || '-',
            tanggal:     cellEl.dataset.tanggal,
            tanggalIndo: cellEl.dataset.tanggalIndo,
            status:      cellEl.dataset.status || '',
            jamMasuk:    cellEl.dataset.jamMasuk || '',
            jamPulang:   cellEl.dataset.jamPulang || '',
            terlambat:   parseInt(cellEl.dataset.terlambat || '0', 10) || 0,
            metode:      cellEl.dataset.metode || '-',
            keterangan:  cellEl.dataset.keterangan || ''
        };

        document.getElementById('cellModalNama').textContent    = targetCellData.nama;
        document.getElementById('cellModalNis').textContent     = targetCellData.nis + ' / ' + targetCellData.nisn;
        document.getElementById('cellModalKelas').textContent   = targetCellData.kelas;
        document.getElementById('cellModalTanggal').textContent = targetCellData.tanggalIndo;
        document.getElementById('cellModalMetode').textContent  = targetCellData.metode;
        document.getElementById('cellModalJamMasuk').value      = targetCellData.jamMasuk || '<?= CHECKIN_START_TIME ?>';
        document.getElementById('cellModalJamPulang').value     = targetCellData.jamPulang || '<?= CHECKOUT_START_TIME ?>';
        document.getElementById('cellModalKeterangan').value    = targetCellData.keterangan;

        var lateInfoEl = document.getElementById('cellModalLateInfo');
        var btnSlip    = document.getElementById('btnModalLateSlip');
        if (targetCellData.status === 'T' || targetCellData.terlambat > 0) {
            lateInfoEl.textContent = 'Terlambat ' + Math.max(1, targetCellData.terlambat) + ' Menit';
            btnSlip.style.display  = 'inline-flex';
            btnSlip.href           = '<?= BASE_URL ?>/includes/late-slip-pdf.php?id_siswa=' + targetCellData.siswaId + '&late_minutes=' + Math.max(1, targetCellData.terlambat) + '&jam=' + encodeURIComponent(targetCellData.jamMasuk || '07:15') + '&tanggal=' + encodeURIComponent(targetCellData.tanggal);
        } else if (targetCellData.status === 'H') {
            lateInfoEl.textContent = 'Tepat Waktu (Tidak Terlambat)';
            btnSlip.style.display  = 'none';
        } else if (targetCellData.status === 'I' || targetCellData.status === 'S') {
            lateInfoEl.textContent = 'Tersinkron Perizinan LMS Ilmuna Learn';
            btnSlip.style.display  = 'none';
        } else {
            lateInfoEl.textContent = 'Belum / Non-Hadir';
            btnSlip.style.display  = 'none';
        }

        selectedCellStatus = targetCellData.status || 'H';
        highlightStatusChoice(selectedCellStatus);
        document.getElementById('modalCellDetail').classList.add('show');
    };

    function highlightStatusChoice(st) {
        document.querySelectorAll('.abs-btn-status-choice').forEach(function (b) {
            if (b.dataset.status === st) {
                b.style.transform = 'scale(1.06)';
                b.style.boxShadow = '0 0 0 3px rgba(82, 178, 220, 0.55)';
            } else {
                b.style.transform = 'none';
                b.style.boxShadow = 'none';
            }
        });
    }

    document.querySelectorAll('.abs-btn-status-choice').forEach(function (btn) {
        btn.addEventListener('click', function () {
            selectedCellStatus = this.dataset.status;
            highlightStatusChoice(selectedCellStatus);
            if (selectedCellStatus === 'I' || selectedCellStatus === 'S') {
                document.getElementById('cellModalJamMasuk').value  = '';
                document.getElementById('cellModalJamPulang').value = '';
            } else if (selectedCellStatus === 'H' || selectedCellStatus === 'T') {
                if (!document.getElementById('cellModalJamMasuk').value) {
                    document.getElementById('cellModalJamMasuk').value = '<?= CHECKIN_START_TIME ?>';
                }
            }
        });
    });

    window.closeCellDetailModal = function () {
        document.getElementById('modalCellDetail').classList.remove('show');
        targetCellData = null;
        targetCellEl   = null;
    };

    window.submitCurrentCellStatus = function () {
        if (!targetCellData || !selectedCellStatus) return;
        doSaveCellStatus(
            selectedCellStatus,
            document.getElementById('cellModalJamMasuk').value.trim(),
            document.getElementById('cellModalJamPulang').value.trim(),
            document.getElementById('cellModalKeterangan').value.trim()
        );
    };

    window.submitCellStatus = function (overrideSt) {
        if (!targetCellData) return;
        doSaveCellStatus(overrideSt, '', '', '');
    };

    async function doSaveCellStatus(st, jamMasuk, jamPulang, ket) {
        var fd = new FormData();
        fd.append('action', 'quick_update_cell');
        fd.append('id_siswa', targetCellData.siswaId);
        fd.append('tanggal', targetCellData.tanggal);
        fd.append('status', st);
        fd.append('jam_masuk', jamMasuk);
        fd.append('jam_pulang', jamPulang);
        fd.append('keterangan', ket);
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var savedEl = targetCellEl;
        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (res.success) {
            applyCellStatusInPlace(savedEl, res.status, res.jam_masuk, res.jam_pulang, res.terlambat, res.metode, ket);
            Ilmuna.success('Tersimpan', res.message);
            closeCellDetailModal();
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal menyimpan presensi.');
        }
    }

    // =========================================================================
    // TAB 2: DAFTAR & APPROVAL PERIZINAN SISWA (SINKRON 2 ARAH LMS ILMUNA LEARN)
    // =========================================================================
    window.loadPerizinanList = async function () {
        var box = document.getElementById('izinListBody');
        box.innerHTML = '<div class="abs-empty"><iconify-icon icon="solar:refresh-circle-bold"></iconify-icon><p>Menyinkronkan data perizinan dengan LMS Ilmuna Learn...</p></div>';

        var fd = new FormData();
        fd.append('action', 'load_izin_list');
        fd.append('id_kelas', selectKelas.value);
        fd.append('bulan', selectBulan.value);
        fd.append('tahun', selectTahun.value);
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (!res.success) {
            box.innerHTML = '<div class="abs-empty"><p>' + esc(res.message || 'Gagal memuat perizinan LMS.') + '</p></div>';
            return;
        }

        updateIzinTabBadge(res.pending_count || 0);
        var list = res.items || [];
        if (!list.length) {
            box.innerHTML = '<div class="abs-empty"><iconify-icon icon="solar:check-read-bold"></iconify-icon><p>Belum ada pengajuan perizinan (Izin/Sakit) pada filter kelas &amp; periode ini.</p></div>';
            return;
        }

        var html = '';
        list.forEach(function (iz) {
            var isPending  = iz.approval_guru === 'Pending';
            var isApproved = iz.approval_guru === 'Approved' || iz.status_perizinan === 'Disetujui';
            var cardCls    = isPending ? 'pending' : (isApproved ? 'approved' : 'rejected');
            var stLabel    = isPending ? 'MENUNGGU PERSETUJUAN' : (isApproved ? 'DISETUJUI & SINKRON ABSENSI' : 'DITOLAK');
            var stBg       = isPending ? '#52B2DC' : (isApproved ? '#0D7A87' : '#1D3B5E');

            html += '<div class="izin-card ' + cardCls + '">' +
                '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">' +
                    '<div style="flex:1;min-width:250px;">' +
                        '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">' +
                            '<span style="font-size:14.5px;font-weight:800;color:#1D3B5E;">' + esc(iz.nama_siswa) + '</span>' +
                            '<span style="font-size:11.5px;color:#64748B;font-family:monospace;">(NIS: ' + esc(iz.nis) + ' • ' + esc(iz.nama_kelas || '-') + ')</span>' +
                            '<span style="padding:3px 9px;border-radius:6px;font-size:11px;font-weight:800;background:#E0F2FE;color:#0D7A87;border:1px solid #52B2DC;">' + esc(iz.jenis_izin) + '</span>' +
                            '<span style="padding:3px 9px;border-radius:6px;font-size:10.5px;font-weight:800;background:' + stBg + ';color:#FFFFFF;">' + stLabel + '</span>' +
                        '</div>' +
                        '<div style="font-size:12px;color:#0D7A87;font-weight:700;margin-bottom:6px;">' +
                            '<iconify-icon icon="solar:calendar-bold"></iconify-icon> Tanggal Izin: <strong>' + esc(iz.tanggal_izin) + '</strong>' +
                            (iz.nama_mata_pelajaran ? (' • Mapel LMS: <strong>' + esc(iz.nama_mata_pelajaran) + '</strong> (Pertemuan #' + esc(iz.pertemuan_ke) + ')') : '') +
                        '</div>' +
                        '<div style="font-size:12.5px;color:#1D3B5E;background:#F8FAFC;padding:10px 12px;border-radius:8px;border:1px solid #E2E8F0;margin-bottom:8px;">' +
                            '<strong>Alasan:</strong> ' + esc(iz.alasan) +
                        '</div>' +
                        '<div style="font-size:11.5px;color:#64748B;display:flex;gap:14px;flex-wrap:wrap;">' +
                            '<span>Verifikasi Ketua Kelas: <strong style="color:#1D3B5E;">' + esc(iz.approval_ketua_kelas) + '</strong></span>' +
                            (iz.alamat_izin ? ('<span><iconify-icon icon="solar:map-point-bold" style="color:#0D7A87;"></iconify-icon> ' + esc(iz.alamat_izin) + '</span>') : '') +
                            (iz.catatan_guru ? ('<span>Catatan Guru/Admin: <strong>' + esc(iz.catatan_guru) + '</strong></span>') : '') +
                        '</div>' +
                    '</div>' +
                    '<div style="display:flex;flex-direction:column;gap:6px;min-width:175px;">';

            if (iz.bukti_url) {
                html += '<button type="button" class="abs-btn abs-btn-outline" style="height:34px;font-size:11.5px;justify-content:center;" onclick="previewBuktiIzin(\'' + esc(iz.bukti_url) + '\', \'' + esc(iz.nama_siswa) + '\', \'' + esc(iz.latitude || '') + '\', \'' + esc(iz.longitude || '') + '\', \'' + esc(iz.alamat_izin || '') + '\')">' +
                    '<iconify-icon icon="solar:eye-bold"></iconify-icon> Lihat Bukti &amp; GPS' +
                '</button>';
            }

            if (isPending) {
                html += '<button type="button" class="abs-btn abs-btn-success" style="height:34px;font-size:11.5px;justify-content:center;" onclick="prosesApprovalIzin(' + iz.id + ', \'approve\', \'' + esc(iz.nama_siswa) + '\')">' +
                    '<iconify-icon icon="solar:check-circle-bold"></iconify-icon> Setujui &amp; Sinkron' +
                '</button>' +
                '<button type="button" class="abs-btn abs-btn-outline" style="height:34px;font-size:11.5px;justify-content:center;color:#1D3B5E;border-color:#1D3B5E;" onclick="prosesApprovalIzin(' + iz.id + ', \'reject\', \'' + esc(iz.nama_siswa) + '\')">' +
                    '<iconify-icon icon="solar:close-circle-bold"></iconify-icon> Tolak Izin' +
                '</button>';
            }

            html += '</div></div></div>';
        });

        box.innerHTML = html;
    };

    window.previewBuktiIzin = function (url, nama, lat, lng, alamat) {
        var isPdf = /\.pdf(\?|$)/i.test(url);
        var mediaHtml = isPdf
            ? '<iframe src="' + esc(url) + '" style="width:100%;height:360px;border:1px solid #E2E8F0;border-radius:10px;"></iframe>'
            : '<img src="' + esc(url) + '" alt="Bukti Izin" style="max-width:100%;max-height:360px;border-radius:10px;border:1px solid #E2E8F0;display:block;margin:0 auto;">';

        var gpsHtml = '';
        if (lat && lng) {
            gpsHtml = '<div style="margin-top:12px;padding:10px 14px;background:#F0F9FF;border-radius:10px;border:1px solid #52B2DC;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">' +
                '<div style="font-size:12px;color:#1D3B5E;"><iconify-icon icon="solar:map-point-wave-bold" style="color:#0D7A87;"></iconify-icon> <strong>Koordinat GPS:</strong> ' + esc(lat) + ', ' + esc(lng) + (alamat ? ('<br><small>' + esc(alamat) + '</small>') : '') + '</div>' +
                '<a href="https://www.google.com/maps?q=' + encodeURIComponent(lat + ',' + lng) + '" target="_blank" class="abs-btn abs-btn-outline" style="height:32px;font-size:11.5px;">Buka Google Maps</a>' +
            '</div>';
        }

        document.getElementById('modalBuktiIzinBody').innerHTML =
            '<div style="margin-bottom:10px;font-weight:800;color:#1D3B5E;">Lampiran Bukti Perizinan: ' + esc(nama) + '</div>' +
            mediaHtml + gpsHtml;
        document.getElementById('modalBuktiIzin').classList.add('show');
    };

    window.prosesApprovalIzin = async function (idIzin, keputusan, namaSiswa) {
        var labelAksi = (keputusan === 'approve') ? 'SETUJUI' : 'TOLAK';
        var ok = await Ilmuna.confirm(
            keputusan === 'approve' ? 'question' : 'warning',
            labelAksi + ' Perizinan ' + namaSiswa + '?',
            keputusan === 'approve'
                ? 'Perizinan akan disetujui di LMS Ilmuna Learn dan otomatis tercatat sebagai Izin (I) / Sakit (S) pada Matrix Presensi Harian SIAKAD.'
                : 'Pengajuan izin siswa ini akan ditolak di LMS Ilmuna Learn.',
            'Ya, ' + labelAksi,
            'Batal'
        );
        if (!ok) return;

        var fd = new FormData();
        fd.append('action', 'proses_approval_izin');
        fd.append('id_izin', idIzin);
        fd.append('keputusan', keputusan);
        fd.append('catatan_guru', keputusan === 'approve' ? 'Disetujui & disinkronkan dari SIAKAD.' : 'Ditolak dari SIAKAD.');
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Berhasil', res.message);
            // Update cell in-place jika ada di matrix aktif
            if (keputusan === 'approve' && res.siakad_siswa_id && res.tanggal_izin && res.status_code) {
                var cell = document.querySelector('#absensiGridTable .abs-cell[data-siswa-id="' + res.siakad_siswa_id + '"][data-tanggal="' + res.tanggal_izin + '"]');
                if (cell) {
                    applyCellStatusInPlace(cell, res.status_code, '', '', 0, 'Wali Kelas', res.alasan || '');
                }
            }
            loadPerizinanList();
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal memproses perizinan.');
        }
    };

    // =========================================================================
    // MODAL INPUT IZIN / SAKIT BARU DARI SIAKAD -> LMS ILMUNA LEARN
    // =========================================================================
    window.openCreateIzinModal = function () {
        document.getElementById('createIzinTanggal').value = focusedTanggal || '<?= siakad_e($today) ?>';
        document.getElementById('createIzinAlasan').value  = '';
        document.getElementById('modalCreateIzin').classList.add('show');
    };

    window.closeCreateIzinModal = function () {
        document.getElementById('modalCreateIzin').classList.remove('show');
    };

    window.submitCreateIzin = async function () {
        var sid    = document.getElementById('createIzinSiswa').value;
        var tgl    = document.getElementById('createIzinTanggal').value;
        var jenis  = document.getElementById('createIzinJenis').value;
        var alasan = document.getElementById('createIzinAlasan').value.trim();

        if (!sid || !tgl || !alasan) {
            Ilmuna.warning('Data Belum Lengkap', 'Pilih siswa, tanggal izin, dan tuliskan alasan perizinan.');
            return;
        }

        var fd = new FormData();
        fd.append('action', 'create_izin_siakad');
        fd.append('id_siswa', sid);
        fd.append('tanggal_izin', tgl);
        fd.append('jenis_izin', jenis);
        fd.append('alasan', alasan);
        fd.append('csrf_token', window.SIAKAD_CSRF || '');

        var res = await siakadFetch(ajaxUrl, { method: 'POST', body: fd });
        if (res.success) {
            Ilmuna.success('Tersimpan & Tersinkron', res.message);
            closeCreateIzinModal();
            var cell = document.querySelector('#absensiGridTable .abs-cell[data-siswa-id="' + res.siakad_siswa_id + '"][data-tanggal="' + res.tanggal_izin + '"]');
            if (cell) {
                applyCellStatusInPlace(cell, res.status_code, '', '', 0, 'Wali Kelas', res.alasan || '');
            }
            if (activeTab === 'izin') {
                loadPerizinanList();
            }
        } else {
            Ilmuna.error('Gagal', res.message || 'Gagal menyimpan perizinan.');
        }
    };

    selectKelas.addEventListener('change', loadGridAbsensi);
    selectBulan.addEventListener('change', loadGridAbsensi);
    selectTahun.addEventListener('change', loadGridAbsensi);

    btnReset.addEventListener('click', function () {
        selectKelas.value = '0';
        selectBulan.value = '<?= (int)date('n') ?>';
        selectTahun.value = '<?= (int)date('Y') ?>';
        loadGridAbsensi();
    });

    document.getElementById('searchSiswaInput').addEventListener('input', function () {
        var q = this.value.toLowerCase().trim();
        document.querySelectorAll('#absensiGridTable tbody tr.abs-mhs-row').forEach(function (r) {
            var nama = r.dataset.nama || '';
            var nis  = r.dataset.nis || '';
            r.style.display = (q === '' || nama.indexOf(q) !== -1 || nis.indexOf(q) !== -1) ? '' : 'none';
        });
    });

    document.getElementById('btnExportExcel').addEventListener('click', function () {
        var u = ajaxUrl + '?export=xlsx&id_kelas=' + encodeURIComponent(selectKelas.value) + '&bulan=' + encodeURIComponent(selectBulan.value) + '&tahun=' + encodeURIComponent(selectTahun.value);
        window.open(u, '_blank');
    });

    loadGridAbsensi();
})();
</script>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
