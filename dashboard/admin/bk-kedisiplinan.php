<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PORTAL GURU BK: KEDISIPLINAN, KETERLAMBATAN & PEMBINAAN BK
 * ==============================================================================
 * Hak Akses: Role 'guru_bk' & 'admin'
 * Fokus Murni Ke-BK-an:
 *   1. Tab 1 — Catatan Pelanggaran, Skor Poin, Pembinaan & Panggilan Orang Tua
 *      (Sinkron 2 Arah dengan tabel `catatan_pelanggaran_siswa` pada LMS Ilmuna Learn)
 *   2. Tab 2 — Monitoring Keterlambatan (T), Alpa (A) & Cetak Struk Termal Surat Terlambat
 *   3. 100% Lazy-Load & In-Place DOM Update (Tanpa Reload, Tanpa Statistik Card)
 * ==============================================================================
 */
if ((isset($_GET['export']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']))) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/xlsx-engine.php';

requireRole(['guru_bk', 'admin']);

$pdo      = getDBConnection();
$learnPdo = getLearnDBConnection();
$sekolah  = siakad_get_sekolah($pdo);
$user     = getCurrentUser();
$tpAktif  = (string)($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027');
$semAktif = (string)($sekolah['semester_aktif'] ?? 'Ganjil');

/* ==============================================================================
 * BACKEND AJAX HANDLERS (100% LAZY-LOAD & IN-PLACE UPDATE)
 * ============================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    if (!siakad_verify_csrf()) {
        echo json_encode(['success' => false, 'message' => 'Token CSRF tidak valid.']);
        exit;
    }
    $act = (string)$_POST['action'];

    try {
        // 1. TAMBAH CATATAN PELANGGARAN & PEMBINAAN BK BARU (SINKRON KE LMS LEARN)
        if ($act === 'add_pelanggaran') {
            if (!$learnPdo) {
                echo json_encode(['success' => false, 'message' => 'Database LMS Ilmuna Learn tidak terjangkau.']);
                exit;
            }
            $idSiswaSiakad = (int)($_POST['id_siswa'] ?? 0);
            $lokasi        = in_array($_POST['lokasi_kejadian'] ?? '', ['Grup WA', 'Realitas'], true) ? $_POST['lokasi_kejadian'] : 'Realitas';
            $tanggal       = trim((string)($_POST['tanggal_kejadian'] ?? date('Y-m-d')));
            $kategori      = trim((string)($_POST['kategori_pelanggaran'] ?? ''));
            $tingkat       = in_array($_POST['tingkat_pelanggaran'] ?? '', ['Ringan', 'Sedang', 'Berat'], true) ? $_POST['tingkat_pelanggaran'] : 'Ringan';
            $poin          = max(0, min(100, (int)($_POST['poin'] ?? 5)));
            $kronologi     = trim((string)($_POST['kronologi'] ?? ''));
            $tindakLanjut  = trim((string)($_POST['tindak_lanjut'] ?? ''));
            $panggilanOrtu = !empty($_POST['perlu_panggilan_ortu']) ? 1 : 0;

            if ($idSiswaSiakad <= 0 || $kategori === '' || $kronologi === '') {
                echo json_encode(['success' => false, 'message' => 'Pilih siswa, kategori pelanggaran, dan isi kronologi kejadian.']);
                exit;
            }

            $stSw = $pdo->prepare("SELECT id, learn_siswa_id, nis, nisn, nama_lengkap FROM siakad_siswa WHERE id = :id LIMIT 1");
            $stSw->execute(['id' => $idSiswaSiakad]);
            $sw = $stSw->fetch(PDO::FETCH_ASSOC);
            if (!$sw) {
                echo json_encode(['success' => false, 'message' => 'Data siswa tidak ditemukan.']);
                exit;
            }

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
                echo json_encode(['success' => false, 'message' => 'Siswa belum terdaftar di LMS Ilmuna Learn.']);
                exit;
            }

            $stIns = $learnPdo->prepare("
                INSERT INTO catatan_pelanggaran_siswa
                (id_siswa, id_kelas, recorded_by_user_id, recorded_by_role, lokasi_kejadian, tanggal_kejadian,
                 kategori_pelanggaran, tingkat_pelanggaran, poin, kronologi, tindak_lanjut, status_penanganan,
                 perlu_panggilan_ortu, tahun_pelajaran, semester)
                VALUES (:sid, :kid, :uid, 'guru', :lok, :tgl, :kat, :tkt, :pn, :krn, :tdk, 'Pembinaan', :ort, :tp, :sem)
            ");
            $stIns->execute([
                'sid' => (int)$lSw['id'],
                'kid' => (int)$lSw['id_kelas'],
                'uid' => (int)($user['learn_user_id'] ?: $user['id']),
                'lok' => $lokasi,
                'tgl' => $tanggal,
                'kat' => $kategori,
                'tkt' => $tingkat,
                'pn'  => $poin,
                'krn' => $kronologi,
                'tdk' => $tindakLanjut ?: 'Dalam pembinaan Guru BK',
                'ort' => $panggilanOrtu,
                'tp'  => $tpAktif,
                'sem' => $semAktif,
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Catatan pelanggaran & pembinaan BK berhasil disimpan dan disinkronkan ke LMS Ilmuna Learn.',
            ]);
            exit;
        }

        // 2. UPDATE SKOR POIN, STATUS PENANGANAN & PANGGILAN ORANG TUA OLEH GURU BK
        if ($act === 'update_pelanggaran') {
            if (!$learnPdo) {
                echo json_encode(['success' => false, 'message' => 'Database LMS Ilmuna Learn tidak terjangkau.']);
                exit;
            }
            $idPel         = (int)($_POST['id_pelanggaran'] ?? 0);
            $tingkat       = in_array($_POST['tingkat_pelanggaran'] ?? '', ['Ringan', 'Sedang', 'Berat'], true) ? $_POST['tingkat_pelanggaran'] : 'Ringan';
            $poin          = max(0, min(100, (int)($_POST['poin'] ?? 5)));
            $status        = in_array($_POST['status_penanganan'] ?? '', ['Baru', 'Pembinaan', 'Selesai'], true) ? $_POST['status_penanganan'] : 'Pembinaan';
            $tindakLanjut  = trim((string)($_POST['tindak_lanjut'] ?? ''));
            $panggilanOrtu = !empty($_POST['perlu_panggilan_ortu']) ? 1 : 0;
            $catPanggilan  = trim((string)($_POST['catatan_panggilan_ortu'] ?? ''));

            if ($idPel <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID catatan pelanggaran tidak valid.']);
                exit;
            }

            $stUp = $learnPdo->prepare("
                UPDATE catatan_pelanggaran_siswa
                SET tingkat_pelanggaran = :tkt,
                    poin = :pn,
                    status_penanganan = :st,
                    tindak_lanjut = :tdk,
                    perlu_panggilan_ortu = :ort,
                    catatan_panggilan_ortu = :cort
                WHERE id = :id
            ");
            $stUp->execute([
                'tkt'  => $tingkat,
                'pn'   => $poin,
                'st'   => $status,
                'tdk'  => $tindakLanjut ?: null,
                'ort'  => $panggilanOrtu,
                'cort' => $panggilanOrtu ? ($catPanggilan ?: 'Panggilan Orang Tua / Wali oleh Guru BK') : null,
                'id'   => $idPel,
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Tindak lanjut, skor poin BK, dan status pembinaan berhasil diperbarui di LMS Ilmuna Learn.',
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
 * DATA QUERY: CATATAN PELANGGARAN LMS + MONITORING KETERLAMBATAN & ALPA
 * ============================================================================== */
$idKelasF = (int)($_GET['id_kelas'] ?? 0);
$tabAktif = in_array($_GET['tab'] ?? '', ['pelanggaran', 'terlambat'], true) ? $_GET['tab'] : 'pelanggaran';

$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$siswaList = $pdo->query("
    SELECT s.id, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas
    FROM siakad_siswa s
    LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
    WHERE s.status_siswa = 'Aktif'
    ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC
")->fetchAll(PDO::FETCH_ASSOC);

// 1. Ambil daftar catatan_pelanggaran_siswa dari LMS Ilmuna Learn
$pelanggaranList = [];
if ($learnPdo) {
    try {
        $pelanggaranList = $learnPdo->query("
            SELECT p.*,
                   s.nama_lengkap AS nama_siswa, s.nis, s.nisn,
                   k.nama_kelas,
                   COALESCE(mp.nama_mata_pelajaran, 'Umum / Non-Mapel') AS nama_mapel,
                   COALESCE(g.nama_guru, u.full_name, 'Guru / BK') AS nama_pencatat
            FROM catatan_pelanggaran_siswa p
            JOIN siswa s ON s.id = p.id_siswa
            JOIN kelas k ON k.id = p.id_kelas
            LEFT JOIN kelas_mata_pelajaran kmp ON kmp.id = p.id_kelas_mata_pelajaran
            LEFT JOIN mata_pelajaran mp ON mp.id = kmp.id_mata_pelajaran
            LEFT JOIN guru g ON g.id = p.id_guru
            LEFT JOIN users u ON u.id = p.recorded_by_user_id
            ORDER BY FIELD(p.status_penanganan, 'Baru', 'Pembinaan', 'Selesai') ASC, p.tanggal_kejadian DESC, p.id DESC
            LIMIT 300
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

// 2. Ambil daftar keterlambatan (T) dan Alpa (A) dari absensi_harian SIAKAD
$sqlLate = "
    SELECT a.*, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas
    FROM absensi_harian a
    JOIN siakad_siswa s ON s.id = a.id_siswa
    LEFT JOIN siakad_kelas k ON k.id = a.id_kelas
    WHERE a.status IN ('T', 'A')
";
$pLate = [];
if ($idKelasF > 0) {
    $sqlLate .= " AND s.id_kelas = :ik";
    $pLate['ik'] = $idKelasF;
}
$sqlLate .= " ORDER BY a.tanggal DESC, a.durasi_terlambat_menit DESC LIMIT 300";
$stLate = $pdo->prepare($sqlLate);
$stLate->execute($pLate);
$lateAlpaList = $stLate->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Guru BK — Kedisiplinan, Pelanggaran & Keterlambatan Siswa';
require_once BASE_PATH . '/includes/header.php';
?>

<!-- Toolbar & Segmented Tabs Ke-BK-an -->
<div class="siakad-toolbar">
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn <?= $tabAktif === 'pelanggaran' ? 'siakad-btn-primary' : 'siakad-btn-outline' ?> siakad-btn-sm" onclick="switchBkTab('pelanggaran')" id="btnTabPel">
            <iconify-icon icon="solar:shield-warning-bold" width="16"></iconify-icon>
            Catatan Pelanggaran &amp; Pembinaan BK (<?= count($pelanggaranList) ?>)
        </button>
        <button type="button" class="siakad-btn <?= $tabAktif === 'terlambat' ? 'siakad-btn-primary' : 'siakad-btn-outline' ?> siakad-btn-sm" onclick="switchBkTab('terlambat')" id="btnTabLate">
            <iconify-icon icon="solar:alarm-bold" width="16"></iconify-icon>
            Monitoring Siswa Terlambat &amp; Alpa (<?= count($lateAlpaList) ?>)
        </button>
    </div>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" onclick="openIlmunaModal('modalAddPelanggaran')">
            <iconify-icon icon="solar:add-circle-bold" width="15"></iconify-icon> + Catat Pembinaan / Pelanggaran BK
        </button>
        <a href="<?= BASE_URL ?>/dashboard/admin/absensi-harian" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:checklist-minimalistic-bold" width="15"></iconify-icon> Matrix Absensi &amp; Perizinan
        </a>
    </div>
</div>

<!-- TAB 1: CATATAN PELANGGARAN, SKOR POIN & PEMBINAAN BK (SINKRON LMS LEARN) -->
<div class="siakad-card" id="panelBkPelanggaran" style="display:<?= $tabAktif === 'pelanggaran' ? 'block' : 'none' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
        <div>
            <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);">
                Daftar Catatan Pelanggaran, Skor Poin &amp; Pembinaan Siswa (Sinkron LMS Ilmuna Learn)
            </strong>
            <div style="font-size:12px;color:#64748B;">
                Kelola skor poin pelanggaran, status pembinaan (Baru &rarr; Pembinaan &rarr; Selesai), dan jadwal Panggilan Orang Tua.
            </div>
        </div>
        <input type="text" id="searchPelBk" class="siakad-input" placeholder="Cari siswa, kelas, atau kategori..." oninput="filterBkTable('tblPelBk', this.value)" style="min-width:230px;">
    </div>
    <div class="siakad-table-wrap">
        <table class="siakad-table" id="tblPelBk">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Siswa &amp; Kelas</th>
                    <th>Lokasi &amp; Pelapor</th>
                    <th>Kategori &amp; Kronologi</th>
                    <th style="text-align:center;">Tingkat &amp; Poin</th>
                    <th style="text-align:center;">Status BK</th>
                    <th style="text-align:right;">Tindak Lanjut BK</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pelanggaranList)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:28px;color:var(--lumina-text-muted);">Belum ada catatan pelanggaran siswa tercatat.</td></tr>
                <?php else: foreach ($pelanggaranList as $p):
                    $tktCls = $p['tingkat_pelanggaran'] === 'Berat' ? 'danger' : ($p['tingkat_pelanggaran'] === 'Sedang' ? 'warning' : 'info');
                    $stCls  = $p['status_penanganan'] === 'Selesai' ? 'success' : ($p['status_penanganan'] === 'Pembinaan' ? 'warning' : 'danger');
                ?>
                <tr data-search="<?= siakad_e(strtolower($p['nama_siswa'] . ' ' . $p['nis'] . ' ' . $p['nama_kelas'] . ' ' . $p['kategori_pelanggaran'] . ' ' . $p['kronologi'])) ?>">
                    <td style="white-space:nowrap;font-weight:700;"><?= siakad_tanggal_indo($p['tanggal_kejadian']) ?></td>
                    <td>
                        <strong><?= siakad_e($p['nama_siswa']) ?></strong><br>
                        <small style="color:#64748B;"><?= siakad_e($p['nis']) ?> · <?= siakad_e($p['nama_kelas']) ?></small>
                    </td>
                    <td>
                        <span class="siakad-badge <?= $p['lokasi_kejadian'] === 'Grup WA' ? 'success' : 'info' ?>"><?= siakad_e($p['lokasi_kejadian']) ?></span>
                        <div style="font-size:11px;color:#64748B;margin-top:3px;"><?= siakad_e($p['nama_pencatat']) ?></div>
                    </td>
                    <td>
                        <div style="font-weight:700;color:var(--lumina-navy);"><?= siakad_e($p['kategori_pelanggaran']) ?></div>
                        <div style="font-size:12px;color:#475569;"><?= siakad_e($p['kronologi']) ?></div>
                        <?php if (!empty($p['tindak_lanjut'])): ?>
                            <div style="font-size:11px;color:#0D7A87;margin-top:3px;"><strong>Pembinaan:</strong> <?= siakad_e($p['tindak_lanjut']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($p['perlu_panggilan_ortu'])): ?>
                            <span class="siakad-badge danger" style="margin-top:4px;">Panggilan Orang Tua Aktif</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;">
                        <span class="siakad-badge <?= $tktCls ?>"><?= siakad_e($p['tingkat_pelanggaran']) ?> · <?= (int)$p['poin'] ?> Poin</span>
                    </td>
                    <td style="text-align:center;">
                        <span class="siakad-badge <?= $stCls ?>"><?= siakad_e($p['status_penanganan']) ?></span>
                    </td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick='openEditPelModal(<?= json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                            <iconify-icon icon="solar:pen-new-square-bold" width="14"></iconify-icon> Bina &amp; Skor
                        </button>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- TAB 2: MONITORING KETERLAMBATAN (T), ALPA (A) & CETAK STRUK TERMAL SURAT TERLAMBAT -->
<div class="siakad-card" id="panelBkTerlambat" style="display:<?= $tabAktif === 'terlambat' ? 'block' : 'none' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
        <div>
            <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);">
                Monitoring Kedisiplinan Kehadiran: Siswa Terlambat (T) &amp; Alpa (A)
            </strong>
            <div style="font-size:12px;color:#64748B;">
                Daftar siswa yang terlambat masuk atau tanpa keterangan (Alpa) beserta cetak ulang Struk Termal Surat Izin Masuk.
            </div>
        </div>
        <input type="text" id="searchLateBk" class="siakad-input" placeholder="Cari siswa atau tanggal..." oninput="filterBkTable('tblLateBk', this.value)" style="min-width:230px;">
    </div>
    <div class="siakad-table-wrap">
        <table class="siakad-table" id="tblLateBk">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>Siswa &amp; Kelas</th>
                    <th style="text-align:center;">Status</th>
                    <th style="text-align:center;">Jam Masuk / Pulang</th>
                    <th style="text-align:center;">Durasi Terlambat</th>
                    <th>Metode &amp; Keterangan</th>
                    <th style="text-align:right;">Surat Terlambat</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($lateAlpaList)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:28px;color:var(--lumina-text-muted);">Belum ada catatan keterlambatan atau alpa siswa.</td></tr>
                <?php else: foreach ($lateAlpaList as $la):
                    $isTelat = ($la['status'] === 'T');
                    $lateMin = max(1, (int)$la['durasi_terlambat_menit']);
                ?>
                <tr data-search="<?= siakad_e(strtolower($la['nama_lengkap'] . ' ' . $la['nis'] . ' ' . ($la['nama_kelas'] ?? '') . ' ' . $la['tanggal'])) ?>">
                    <td style="font-weight:700;white-space:nowrap;"><?= siakad_tanggal_indo($la['tanggal']) ?></td>
                    <td>
                        <strong><?= siakad_e($la['nama_lengkap']) ?></strong><br>
                        <small style="color:#64748B;"><?= siakad_e($la['nis']) ?> · <?= siakad_e($la['nama_kelas'] ?: '-') ?></small>
                    </td>
                    <td style="text-align:center;">
                        <span class="siakad-badge danger"><?= $isTelat ? 'TERLAMBAT (T)' : 'ALPA (A)' ?></span>
                    </td>
                    <td style="text-align:center;font-family:monospace;font-weight:700;">
                        M: <?= $la['jam_masuk'] ? substr($la['jam_masuk'], 0, 5) : '--:--' ?> ·
                        K: <?= $la['jam_pulang'] ? substr($la['jam_pulang'], 0, 5) : '--:--' ?>
                    </td>
                    <td style="text-align:center;font-weight:800;color:#DC2626;">
                        <?= $isTelat ? ('+' . $lateMin . ' Menit') : '-' ?>
                    </td>
                    <td style="font-size:12px;color:#475569;">
                        <strong><?= siakad_e($la['metode']) ?></strong>
                        <?= !empty($la['keterangan']) ? (' — ' . siakad_e($la['keterangan'])) : '' ?>
                    </td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php if ($isTelat): ?>
                            <a target="_blank" href="<?= BASE_URL ?>/includes/late-slip-pdf.php?id_siswa=<?= (int)$la['id_siswa'] ?>&late_minutes=<?= $lateMin ?>&jam=<?= urlencode($la['jam_masuk'] ? substr($la['jam_masuk'], 0, 5) : '07:15') ?>&tanggal=<?= urlencode($la['tanggal']) ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">
                                <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> Struk Termal 58mm
                            </a>
                        <?php else: ?>
                            <span style="color:#94A3B8;font-size:11.5px;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL 1: TAMBAH CATATAN PELANGGARAN & PEMBINAAN BK BARU -->
<div class="ilm-modal-backdrop" id="modalAddPelanggaran">
    <div class="ilm-modal-dialog" style="max-width:560px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:shield-warning-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Catat Pelanggaran &amp; Pembinaan BK</h3>
                    <p class="ilm-modal-header__subtitle">Otomatis tersinkron ke Portal Guru BK &amp; Penilaian Sikap di LMS Ilmuna Learn</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalAddPelanggaran')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitAddPelanggaran(event)">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group full">
                        <label>Pilih Siswa</label>
                        <select name="id_siswa" class="siakad-select" required>
                            <option value="">-- Pilih Siswa --</option>
                            <?php foreach ($siswaList as $sw): ?>
                                <option value="<?= (int)$sw['id'] ?>"><?= siakad_e($sw['nama_lengkap']) ?> (<?= siakad_e($sw['nis']) ?> — <?= siakad_e($sw['nama_kelas'] ?: '-') ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tanggal Kejadian</label>
                        <input type="date" name="tanggal_kejadian" class="siakad-input" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="siakad-form-group">
                        <label>Lokasi Kejadian</label>
                        <select name="lokasi_kejadian" class="siakad-select">
                            <option value="Realitas">Di Sekolah / Tatap Muka (Realitas)</option>
                            <option value="Grup WA">Di Grup WhatsApp / Daring</option>
                        </select>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Kategori Pelanggaran Kedisiplinan</label>
                        <input type="text" name="kategori_pelanggaran" class="siakad-input" placeholder="Contoh: Terlambat berulang / Atribut tidak lengkap / Tidak sopan" required>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tingkat Pelanggaran</label>
                        <select name="tingkat_pelanggaran" class="siakad-select">
                            <option value="Ringan">Ringan</option>
                            <option value="Sedang">Sedang</option>
                            <option value="Berat">Berat</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Skor Poin BK (1 - 100)</label>
                        <input type="number" name="poin" class="siakad-input" value="5" min="0" max="100" required>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Kronologi Kejadian</label>
                        <textarea name="kronologi" class="siakad-textarea" rows="2" placeholder="Uraikan kronologi kejadian..." required></textarea>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Tindak Lanjut / Pembinaan Guru BK</label>
                        <textarea name="tindak_lanjut" class="siakad-textarea" rows="2" placeholder="Contoh: Konseling individu & pembinaan disiplin"></textarea>
                    </div>
                    <div class="siakad-form-group full">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" name="perlu_panggilan_ortu" value="1">
                            <span>Aktifkan Panggilan Orang Tua / Wali ke Ruang BK</span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalAddPelanggaran')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan &amp; Sinkron ke LMS</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 2: BINA & TETAPKAN SKOR POIN PELANGGARAN -->
<div class="ilm-modal-backdrop" id="modalEditPelanggaran">
    <div class="ilm-modal-dialog" style="max-width:540px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:shield-warning-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title" id="epTitle">Pembinaan &amp; Skor Poin BK</h3>
                    <p class="ilm-modal-header__subtitle" id="epSub">-</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalEditPelanggaran')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitUpdatePelanggaran(event)">
            <input type="hidden" name="id_pelanggaran" id="ep_id">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group">
                        <label>Status Penanganan BK</label>
                        <select name="status_penanganan" id="ep_status" class="siakad-select">
                            <option value="Baru">Baru Dicatat</option>
                            <option value="Pembinaan">Dalam Pembinaan BK</option>
                            <option value="Selesai">Selesai Dibina</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tingkat Pelanggaran</label>
                        <select name="tingkat_pelanggaran" id="ep_tingkat" class="siakad-select">
                            <option value="Ringan">Ringan</option>
                            <option value="Sedang">Sedang</option>
                            <option value="Berat">Berat</option>
                        </select>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Skor Poin Pelanggaran (0 - 100)</label>
                        <input type="number" name="poin" id="ep_poin" class="siakad-input" min="0" max="100" required>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Catatan Pembinaan / Tindak Lanjut Guru BK</label>
                        <textarea name="tindak_lanjut" id="ep_tindak" class="siakad-textarea" rows="3"></textarea>
                    </div>
                    <div class="siakad-form-group full">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" name="perlu_panggilan_ortu" id="ep_ortu" value="1">
                            <span>Perlu Panggilan Orang Tua / Wali</span>
                        </label>
                    </div>
                    <div class="siakad-form-group full">
                        <label>Catatan Panggilan Orang Tua (Opsional)</label>
                        <input type="text" name="catatan_panggilan_ortu" id="ep_cat_ortu" class="siakad-input" placeholder="Contoh: Undangan konsultasi BK hari Jumat pukul 09:00 WIB">
                    </div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalEditPelanggaran')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:check-circle-bold"></iconify-icon> Simpan Pembinaan</button>
            </div>
        </form>
    </div>
</div>

<script>
function switchBkTab(tab) {
    const isPel = (tab === 'pelanggaran');
    document.getElementById('panelBkPelanggaran').style.display = isPel ? 'block' : 'none';
    document.getElementById('panelBkTerlambat').style.display   = isPel ? 'none' : 'block';
    document.getElementById('btnTabPel').className  = 'siakad-btn ' + (isPel ? 'siakad-btn-primary' : 'siakad-btn-outline') + ' siakad-btn-sm';
    document.getElementById('btnTabLate').className = 'siakad-btn ' + (!isPel ? 'siakad-btn-primary' : 'siakad-btn-outline') + ' siakad-btn-sm';
}

function filterBkTable(tblId, query) {
    const q = (query || '').toLowerCase().trim();
    document.querySelectorAll('#' + tblId + ' tbody tr').forEach(tr => {
        if (!tr.dataset.search) return;
        tr.style.display = (q === '' || tr.dataset.search.includes(q)) ? '' : 'none';
    });
}

function openEditPelModal(p) {
    document.getElementById('epTitle').textContent = p.nama_siswa + ' (' + p.nama_kelas + ')';
    document.getElementById('epSub').textContent   = p.kategori_pelanggaran + ' · ' + p.tanggal_kejadian;
    document.getElementById('ep_id').value         = p.id;
    document.getElementById('ep_status').value     = p.status_penanganan || 'Pembinaan';
    document.getElementById('ep_tingkat').value    = p.tingkat_pelanggaran || 'Ringan';
    document.getElementById('ep_poin').value       = p.poin || 5;
    document.getElementById('ep_tindak').value     = p.tindak_lanjut || '';
    document.getElementById('ep_ortu').checked     = Number(p.perlu_panggilan_ortu) === 1;
    document.getElementById('ep_cat_ortu').value   = p.catatan_panggilan_ortu || '';
    openIlmunaModal('modalEditPelanggaran');
}

async function submitAddPelanggaran(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'add_pelanggaran');
    fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/bk-kedisiplinan', { method: 'POST', body: fd });
    if (res.success) {
        Ilmuna.success('Tersimpan', res.message);
        closeIlmunaModal('modalAddPelanggaran');
        e.target.reset();
        await siakadRefreshView();
    } else {
        Ilmuna.error('Gagal', res.message);
    }
}

async function submitUpdatePelanggaran(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'update_pelanggaran');
    fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/bk-kedisiplinan', { method: 'POST', body: fd });
    if (res.success) {
        Ilmuna.success('Diperbarui', res.message);
        closeIlmunaModal('modalEditPelanggaran');
        await siakadRefreshView();
    } else {
        Ilmuna.error('Gagal', res.message);
    }
}
</script>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
