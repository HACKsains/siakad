<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BUKU INDUK SISWA, MUTASI, KENAIKAN KELAS MASSAL & SURAT RESMI
 * ==============================================================================
 */
if (isset($_GET['surat']) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
requireRole('admin');

$pdo     = getDBConnection();
$user    = getCurrentUser();
$sekolah = siakad_get_sekolah($pdo);

// ------------------------------------------------------------------------------
// CETAK SURAT KETERANGAN RESMI (?surat=aktif|pindah|panggilan&id_siswa=X)
// ------------------------------------------------------------------------------
if (!empty($_GET['surat']) && !empty($_GET['id_siswa'])) {
    $jenisS  = trim((string)$_GET['surat']);
    $idSiswa = (int)$_GET['id_siswa'];
    $stSw = $pdo->prepare("SELECT s.*, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.id = :sid LIMIT 1");
    $stSw->execute(['sid' => $idSiswa]);
    $sw = $stSw->fetch(PDO::FETCH_ASSOC);
    if (!$sw) { http_response_code(404); exit('Siswa tidak ditemukan.'); }

    $titles = [
        'aktif'     => 'SURAT KETERANGAN AKTIF SISWA',
        'pindah'    => 'SURAT KETERANGAN PINDAH SEKOLAH (MUTASI)',
        'panggilan' => 'SURAT PANGGILAN ORANG TUA / WALI MURID',
    ];
    $judul  = $titles[$jenisS] ?? $titles['aktif'];
    $noSurat = '421/' . str_pad((string)$idSiswa, 3, '0', STR_PAD_LEFT) . '/SIAKAD/' . date('m') . '/' . date('Y');
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8"><title><?= siakad_e($judul) ?> — <?= siakad_e($sw['nama_lengkap']) ?></title>
        <style>
            @page { size: A4 portrait; margin: 18mm; }
            body { font-family: 'Times New Roman', serif; color: #111; line-height: 1.65; max-width: 720px; margin: 0 auto; padding: 20px; }
            .kop { text-align: center; border-bottom: 3px double #1D3B5E; padding-bottom: 10px; margin-bottom: 18px; }
            .kop h2 { margin: 0; font-size: 16pt; color: #1D3B5E; text-transform: uppercase; }
            .kop p { margin: 2px 0; font-size: 10.5pt; }
            .title { text-align: center; margin-bottom: 18px; }
            .title h3 { margin: 0; text-decoration: underline; font-size: 13pt; }
            table.bio { margin: 12px 0 16px 28px; border-collapse: collapse; }
            table.bio td { padding: 3px 6px; vertical-align: top; }
            .ttd { width: 260px; margin-left: auto; margin-top: 36px; text-align: left; }
            .no-print { margin-bottom: 14px; display: flex; justify-content: space-between; font-family: sans-serif; }
            .no-print button, .no-print a { padding: 8px 14px; border-radius: 8px; border: none; font-weight: 700; cursor: pointer; text-decoration: none; }
            @media print { .no-print { display: none; } body { padding: 0; } }
        </style>
    </head>
    <body>
        <div class="no-print">
            <a href="javascript:history.back()" style="background:#F1F5F9;color:#1D3B5E;">&larr; Kembali</a>
            <button onclick="window.print()" style="background:#1D3B5E;color:#FFF;">Cetak / Simpan PDF</button>
        </div>
        <div class="kop">
            <h2><?= siakad_e($sekolah['nama_sekolah']) ?></h2>
            <p>NPSN: <?= siakad_e($sekolah['npsn'] ?: '-') ?> · <?= siakad_e($sekolah['alamat'] ?: '-') ?></p>
        </div>
        <div class="title">
            <h3><?= siakad_e($judul) ?></h3>
            <div>Nomor: <?= siakad_e($noSurat) ?></div>
        </div>
        <p>Yang bertanda tangan di bawah ini Kepala <?= siakad_e($sekolah['nama_sekolah']) ?> menerangkan dengan sebenarnya bahwa:</p>
        <table class="bio">
            <tr><td width="160">Nama Lengkap</td><td>: <strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td></tr>
            <tr><td>NIS / NISN</td><td>: <?= siakad_e($sw['nis']) ?> / <?= siakad_e($sw['nisn']) ?></td></tr>
            <tr><td>Tempat, Tgl Lahir</td><td>: <?= siakad_e($sw['tempat_lahir'] ?: '-') ?>, <?= siakad_tanggal_indo($sw['tanggal_lahir']) ?></td></tr>
            <tr><td>Kelas / Rombel</td><td>: <?= siakad_e($sw['nama_kelas'] ?: '-') ?></td></tr>
            <tr><td>Alamat</td><td>: <?= siakad_e($sw['alamat'] ?: '-') ?></td></tr>
        </table>
        <?php if ($jenisS === 'pindah'): ?>
            <p>Adalah benar peserta didik pada <?= siakad_e($sekolah['nama_sekolah']) ?> yang mengajukan permohonan pindah sekolah / mutasi keluar pada Tahun Pelajaran <?= siakad_e($sekolah['tahun_pelajaran_aktif']) ?>.</p>
        <?php elseif ($jenisS === 'panggilan'): ?>
            <p>Sehubungan dengan pembinaan akademik &amp; kedisiplinan peserta didik tersebut di atas, kami mengharap kehadiran Bapak/Ibu Orang Tua/Wali di sekolah pada waktu yang telah ditentukan untuk koordinasi bersama Wali Kelas dan Guru BK.</p>
        <?php else: ?>
            <p>Adalah benar peserta didik <strong>AKTIF</strong> terdaftar pada <?= siakad_e($sekolah['nama_sekolah']) ?> Tahun Pelajaran <?= siakad_e($sekolah['tahun_pelajaran_aktif']) ?> Semester <?= siakad_e($sekolah['semester_aktif']) ?>.</p>
        <?php endif; ?>
        <p style="margin-top:12px;">Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya.</p>
        <div class="ttd">
            <div>Dikeluarkan pada <?= siakad_tanggal_indo(date('Y-m-d')) ?></div>
            <div>Kepala Sekolah,</div>
            <div style="height:64px;"></div>
            <div><strong><u><?= siakad_e($sekolah['nama_kepala_sekolah'] ?: '-') ?></u></strong></div>
            <div>NIP. <?= siakad_e($sekolah['nip_kepala_sekolah'] ?: '-') ?></div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// ------------------------------------------------------------------------------
// AJAX HANDLERS (MUTASI SISWA & KENAIKAN KELAS MASSAL)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    $action = (string)$_POST['action'];

    if ($action === 'record_mutasi') {
        $idSiswa = (int)($_POST['id_siswa'] ?? 0);
        $jenis   = in_array($_POST['jenis_mutasi'] ?? '', ['Masuk', 'Naik Kelas', 'Pindah', 'Keluar', 'Lulus'], true) ? $_POST['jenis_mutasi'] : 'Pindah';
        $tujuan  = trim((string)($_POST['kelas_tujuan'] ?? ''));
        $tgl     = trim((string)($_POST['tanggal_mutasi'] ?? date('Y-m-d')));
        $noSurat = trim((string)($_POST['nomor_surat'] ?? ''));
        $ket     = trim((string)($_POST['keterangan'] ?? ''));

        $stSw = $pdo->prepare("SELECT s.id, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.id = :sid LIMIT 1");
        $stSw->execute(['sid' => $idSiswa]);
        $sw = $stSw->fetch(PDO::FETCH_ASSOC);
        if (!$sw) siakad_json(['success' => false, 'message' => 'Siswa tidak ditemukan.']);

        $pdo->beginTransaction();
        try {
            $stM = $pdo->prepare("
                INSERT INTO mutasi_siswa (id_siswa, jenis_mutasi, kelas_asal, kelas_tujuan, tanggal_mutasi, nomor_surat, keterangan, created_by_user_id)
                VALUES (:sid, :jn, :ka, :kt, :tgl, :ns, :ket, :uid)
            ");
            $stM->execute([
                'sid' => $idSiswa, 'jn' => $jenis, 'ka' => $sw['nama_kelas'] ?: '-', 'kt' => $tujuan ?: null,
                'tgl' => $tgl, 'ns' => $noSurat ?: null, 'ket' => $ket ?: null, 'uid' => $user['id'],
            ]);

            $statusMap = ['Masuk' => 'Aktif', 'Naik Kelas' => 'Aktif', 'Pindah' => 'Pindah', 'Keluar' => 'Keluar', 'Lulus' => 'Lulus'];
            $pdo->prepare("UPDATE siakad_siswa SET status_siswa = :st WHERE id = :sid")
                ->execute(['st' => $statusMap[$jenis], 'sid' => $idSiswa]);
            $pdo->commit();
            siakad_json(['success' => true, 'message' => 'Mutasi siswa (' . $jenis . ') berhasil dicatat.']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            siakad_json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    if ($action === 'mass_promote') {
        $siswaIds  = $_POST['siswa_ids'] ?? [];
        $targetVal = trim((string)($_POST['target_kelas_id'] ?? ''));
        if (empty($siswaIds) || !is_array($siswaIds) || $targetVal === '') {
            siakad_json(['success' => false, 'message' => 'Pilih minimal 1 siswa dan kelas tujuan / status Lulus.']);
        }

        $isLulus = ($targetVal === 'LULUS');
        $targetKelasId = $isLulus ? null : (int)$targetVal;
        $targetNama = 'Lulus / Alumni';
        if (!$isLulus) {
            $stK = $pdo->prepare("SELECT nama_kelas FROM siakad_kelas WHERE id = :id LIMIT 1");
            $stK->execute(['id' => $targetKelasId]);
            $targetNama = (string)$stK->fetchColumn() ?: ('Kelas #' . $targetKelasId);
        }

        $pdo->beginTransaction();
        try {
            $cnt = 0;
            foreach ($siswaIds as $sidRaw) {
                $sid = (int)$sidRaw;
                if ($sid <= 0) continue;
                $stCur = $pdo->prepare("SELECT k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.id = :sid");
                $stCur->execute(['sid' => $sid]);
                $asal = (string)$stCur->fetchColumn() ?: '-';

                if ($isLulus) {
                    $pdo->prepare("UPDATE siakad_siswa SET status_siswa = 'Lulus' WHERE id = :sid")->execute(['sid' => $sid]);
                } else {
                    $pdo->prepare("UPDATE siakad_siswa SET id_kelas = :tk, status_siswa = 'Aktif' WHERE id = :sid")->execute(['tk' => $targetKelasId, 'sid' => $sid]);
                }

                $pdo->prepare("
                    INSERT INTO mutasi_siswa (id_siswa, jenis_mutasi, kelas_asal, kelas_tujuan, tanggal_mutasi, keterangan, created_by_user_id)
                    VALUES (:sid, :jn, :ka, :kt, CURDATE(), 'Kenaikan kelas / kelulusan massal SIAKAD', :uid)
                ")->execute(['sid' => $sid, 'jn' => $isLulus ? 'Lulus' : 'Naik Kelas', 'ka' => $asal, 'kt' => $targetNama, 'uid' => $user['id']]);
                $cnt++;
            }
            $pdo->commit();
            siakad_json(['success' => true, 'message' => "Berhasil memproses {$cnt} siswa menuju {$targetNama}."]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            siakad_json(['success' => false, 'message' => $e->getMessage()]);
        }
    }
    siakad_json(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}

$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$siswaList = $pdo->query("
    SELECT s.*, k.nama_kelas
    FROM siakad_siswa s
    LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
    ORDER BY s.status_siswa ASC, k.nama_kelas ASC, s.nama_lengkap ASC
")->fetchAll(PDO::FETCH_ASSOC);
$mutasiLogs = $pdo->query("
    SELECT m.*, s.nama_lengkap, s.nis
    FROM mutasi_siswa m
    JOIN siakad_siswa s ON s.id = m.id_siswa
    ORDER BY m.id DESC LIMIT 40
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Buku Induk, Mutasi & Kenaikan Kelas';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-tabs">
    <button type="button" class="siakad-tab-btn is-active" onclick="switchBiTab('biInduk', this)"><iconify-icon icon="solar:square-academic-cap-2-bold" width="16"></iconify-icon> Buku Induk &amp; Surat</button>
    <button type="button" class="siakad-tab-btn" onclick="switchBiTab('biMutasi', this)"><iconify-icon icon="solar:transfer-horizontal-bold" width="16"></iconify-icon> Mutasi Siswa</button>
    <button type="button" class="siakad-tab-btn" onclick="switchBiTab('biNaik', this)"><iconify-icon icon="solar:double-alt-arrow-up-bold" width="16"></iconify-icon> Kenaikan Kelas Massal</button>
</div>

<!-- TAB 1: BUKU INDUK -->
<div id="biInduk" class="bi-pane">
    <div class="siakad-toolbar">
        <input type="text" id="biSearch" class="siakad-input" placeholder="Cari siswa / NIS / NISN / RFID..." oninput="filterBiRows()">
        <span class="siakad-badge info">Total Terdaftar di Buku Induk: <?= count($siswaList) ?> Siswa</span>
    </div>
    <div class="siakad-card">
        <div class="siakad-table-wrap">
            <table class="siakad-table" id="tblBukuInduk">
                <thead><tr><th>NIS / NISN</th><th>Nama Lengkap &amp; TTL</th><th>Kelas</th><th>RFID UID</th><th>Status</th><th style="text-align:right;">Surat Keterangan Resmi</th></tr></thead>
                <tbody>
                    <?php foreach ($siswaList as $sw):
                        $fotoBi = !empty($sw['foto']) ? ilmuna_resolve_media_url($sw['foto']) : '';
                        $initBi = strtoupper(mb_substr($sw['nama_lengkap'], 0, 2));
                    ?>
                    <tr data-search="<?= siakad_e(strtolower($sw['nama_lengkap'] . ' ' . $sw['nis'] . ' ' . $sw['nisn'] . ' ' . ($sw['rfid_uid'] ?? ''))) ?>">
                        <td style="font-family:monospace;font-size:12px;"><strong><?= siakad_e($sw['nis']) ?></strong><br><small style="color:#64748B;"><?= siakad_e($sw['nisn']) ?></small></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:10px;">
                                <div style="width:34px;height:34px;border-radius:10px;overflow:hidden;border:1.5px solid #E2E8F0;background:#F1F5F9;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:11.5px;color:#1D3B5E;flex-shrink:0;">
                                    <?php if ($fotoBi !== ''): ?>
                                        <img src="<?= siakad_e($fotoBi) ?>" alt="" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';this.parentNode.textContent='<?= siakad_e($initBi) ?>';">
                                    <?php else: ?>
                                        <?= siakad_e($initBi) ?>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <strong><?= siakad_e($sw['nama_lengkap']) ?></strong><br>
                                    <small style="color:#64748B;"><?= siakad_e(($sw['tempat_lahir'] ?: '-') . ', ' . siakad_tanggal_indo($sw['tanggal_lahir'])) ?></small>
                                </div>
                            </div>
                        </td>
                        <td><?= siakad_e($sw['nama_kelas'] ?: '-') ?></td>
                        <td style="font-family:monospace;font-size:11.5px;"><?= !empty($sw['rfid_uid']) ? '<span class="siakad-badge success">' . siakad_e($sw['rfid_uid']) . '</span>' : '<span class="siakad-badge muted">-</span>' ?></td>
                        <td><span class="siakad-badge <?= $sw['status_siswa'] === 'Aktif' ? 'success' : ($sw['status_siswa'] === 'Lulus' ? 'info' : 'warning') ?>"><?= siakad_e($sw['status_siswa']) ?></span></td>
                        <td style="text-align:right;white-space:nowrap;">
                            <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/buku-induk?surat=aktif&id_siswa=<?= (int)$sw['id'] ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">Aktif</a>
                            <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/buku-induk?surat=pindah&id_siswa=<?= (int)$sw['id'] ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">Pindah</a>
                            <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/buku-induk?surat=panggilan&id_siswa=<?= (int)$sw['id'] ?>" class="siakad-btn siakad-btn-gold siakad-btn-sm">Panggilan</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB 2: MUTASI SISWA -->
<div id="biMutasi" class="bi-pane" style="display:none;">
    <div class="siakad-toolbar">
        <span class="siakad-badge warning">Pencatatan mutasi otomatis memperbarui status peserta didik di Buku Induk</span>
        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openIlmunaModal('modalMutasiSiswa')">
            <iconify-icon icon="solar:add-circle-bold" width="15"></iconify-icon> Catat Mutasi Siswa
        </button>
    </div>
    <div class="siakad-card">
        <div class="siakad-table-wrap">
            <table class="siakad-table">
                <thead><tr><th>Tanggal</th><th>Siswa</th><th>Jenis Mutasi</th><th>Kelas Asal &rarr; Tujuan</th><th>No. Surat</th><th>Keterangan</th></tr></thead>
                <tbody>
                    <?php if (empty($mutasiLogs)): ?>
                        <tr><td colspan="6" style="text-align:center;padding:24px;color:#64748B;">Belum ada catatan mutasi siswa.</td></tr>
                    <?php else: foreach ($mutasiLogs as $m): ?>
                    <tr>
                        <td><?= siakad_tanggal_indo($m['tanggal_mutasi']) ?></td>
                        <td><strong><?= siakad_e($m['nama_lengkap']) ?></strong> <small>(<?= siakad_e($m['nis']) ?>)</small></td>
                        <td><span class="siakad-badge info"><?= siakad_e($m['jenis_mutasi']) ?></span></td>
                        <td><?= siakad_e($m['kelas_asal'] ?: '-') ?> &rarr; <strong><?= siakad_e($m['kelas_tujuan'] ?: '-') ?></strong></td>
                        <td style="font-family:monospace;font-size:12px;"><?= siakad_e($m['nomor_surat'] ?: '-') ?></td>
                        <td style="font-size:12px;"><?= siakad_e($m['keterangan'] ?: '-') ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB 3: KENAIKAN KELAS MASSAL -->
<div id="biNaik" class="bi-pane" style="display:none;">
    <div class="siakad-card">
        <form onsubmit="submitMassPromote(event)">
            <div class="siakad-toolbar" style="margin-bottom:14px;">
                <div class="siakad-toolbar-group">
                    <select id="promoFilterKelas" class="siakad-select" onchange="filterPromoRows()">
                        <option value="">Filter Kelas Asal (Semua)</option>
                        <?php foreach ($kelasList as $k): ?>
                            <option value="<?= (int)$k['id'] ?>"><?= siakad_e($k['nama_kelas']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="toggleAllPromo(true)">Centang Semua Tampil</button>
                </div>
                <div class="siakad-toolbar-group">
                    <select name="target_kelas_id" class="siakad-select" required>
                        <option value="">-- Pilih Kelas Tujuan / Kelulusan --</option>
                        <?php foreach ($kelasList as $k): ?>
                            <option value="<?= (int)$k['id'] ?>">Naik ke: <?= siakad_e($k['nama_kelas']) ?></option>
                        <?php endforeach; ?>
                        <option value="LULUS">Luluskan (Alumni)</option>
                    </select>
                    <button type="submit" class="siakad-btn siakad-btn-primary siakad-btn-sm">
                        <iconify-icon icon="solar:double-alt-arrow-up-bold" width="15"></iconify-icon> Proses Kenaikan Massal
                    </button>
                </div>
            </div>
            <div class="siakad-table-wrap">
                <table class="siakad-table" id="tblPromo">
                    <thead><tr><th width="40">Pilih</th><th>NIS</th><th>Nama Siswa</th><th>Kelas Saat Ini</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($siswaList as $sw): if ($sw['status_siswa'] !== 'Aktif') continue; ?>
                        <tr data-kid="<?= (int)$sw['id_kelas'] ?>">
                            <td><input type="checkbox" name="siswa_ids[]" class="promo-chk" value="<?= (int)$sw['id'] ?>"></td>
                            <td style="font-family:monospace;"><?= siakad_e($sw['nis']) ?></td>
                            <td><strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td>
                            <td><?= siakad_e($sw['nama_kelas'] ?: '-') ?></td>
                            <td><span class="siakad-badge success">Aktif</span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>
    </div>
</div>

<!-- MODAL CATAT MUTASI SISWA -->
<div class="ilm-modal-backdrop" id="modalMutasiSiswa">
    <div class="ilm-modal-dialog" style="max-width:520px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:transfer-horizontal-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title">Catat Mutasi Siswa</h3><p class="ilm-modal-header__subtitle">Pindah, Keluar, Lulus, atau Aktif Kembali</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalMutasiSiswa')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitMutasiSiswa(event)">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group full">
                        <label>Pilih Siswa</label>
                        <select name="id_siswa" class="siakad-select" required>
                            <?php foreach ($siswaList as $sw): ?>
                                <option value="<?= (int)$sw['id'] ?>"><?= siakad_e($sw['nama_lengkap'] . ' (' . $sw['nis'] . ' - ' . ($sw['nama_kelas'] ?: '-') . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Jenis Mutasi</label>
                        <select name="jenis_mutasi" class="siakad-select">
                            <option value="Pindah">Pindah Sekolah</option>
                            <option value="Keluar">Keluar / Mengundurkan Diri</option>
                            <option value="Lulus">Lulus</option>
                            <option value="Masuk">Masuk / Aktifkan Kembali</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tanggal Mutasi</label>
                        <input type="text" name="tanggal_mutasi" class="siakad-input" data-ilm-calendar="date" readonly value="<?= date('Y-m-d') ?>" style="cursor:pointer;">
                    </div>
                    <div class="siakad-form-group"><label>Tujuan Sekolah / Kelas</label><input type="text" name="kelas_tujuan" class="siakad-input" placeholder="Opsional"></div>
                    <div class="siakad-form-group"><label>Nomor Surat</label><input type="text" name="nomor_surat" class="siakad-input" placeholder="421/.../SIAKAD"></div>
                    <div class="siakad-form-group full"><label>Keterangan</label><textarea name="keterangan" class="siakad-textarea" rows="2"></textarea></div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalMutasiSiswa')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Mutasi</button>
            </div>
        </form>
    </div>
</div>

<script>
function switchBiTab(id, btn) {
    document.querySelectorAll('.bi-pane').forEach(p => p.style.display = 'none');
    document.querySelectorAll('.siakad-tab-btn').forEach(b => b.classList.remove('is-active'));
    document.getElementById(id).style.display = 'block';
    if (btn) btn.classList.add('is-active');
}
function filterBiRows() {
    const q = (document.getElementById('biSearch').value || '').toLowerCase();
    document.querySelectorAll('#tblBukuInduk tbody tr').forEach(tr => {
        tr.style.display = (tr.dataset.search || '').includes(q) ? '' : 'none';
    });
}
function filterPromoRows() {
    const kid = document.getElementById('promoFilterKelas').value;
    document.querySelectorAll('#tblPromo tbody tr').forEach(tr => {
        tr.style.display = (!kid || tr.dataset.kid === kid) ? '' : 'none';
    });
}
function toggleAllPromo(checked) {
    document.querySelectorAll('#tblPromo tbody tr').forEach(tr => {
        if (tr.style.display !== 'none') {
            const c = tr.querySelector('.promo-chk');
            if (c) c.checked = checked;
        }
    });
}
async function submitMutasiSiswa(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'record_mutasi'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/buku-induk', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Tercatat', res.message); closeIlmunaModal('modalMutasiSiswa'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
async function submitMassPromote(e) {
    e.preventDefault();
    const ok = await Ilmuna.confirm('warning', 'Proses Kenaikan Kelas Massal?', 'Kelas atau status kelulusan seluruh siswa yang dicentang akan diperbarui dan dicatat di mutasi_siswa.');
    if (!ok) return;
    const fd = new FormData(e.target);
    fd.append('action', 'mass_promote'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/buku-induk', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Berhasil', res.message); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
