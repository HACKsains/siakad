<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — CATATAN WALI KELAS, EKSKUL, PRESTASI & KENAIKAN KELAS (E-RAPOR)
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
requireRole(['guru_bk', 'wali_kelas', 'guru', 'admin']);

$pdo     = getDBConnection();
$sekolah = siakad_get_sekolah($pdo);
$tpPick  = trim((string)($_GET['tp'] ?? $_POST['tp'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027')));
$semPick = trim((string)($_GET['sem'] ?? $_POST['sem'] ?? ($sekolah['semester_aktif'] ?? 'Ganjil')));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_catatan') {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    $idSiswa = (int)($_POST['id_siswa'] ?? 0);
    $idKelas = (int)($_POST['id_kelas'] ?? 0);
    $ekskulN = trim((string)($_POST['ekskul_nama'] ?? ''));
    $ekskulV = trim((string)($_POST['ekskul_nilai'] ?? 'B'));
    $ekskulK = trim((string)($_POST['ekskul_ket'] ?? ''));
    $prestJ  = trim((string)($_POST['prestasi_jenis'] ?? ''));
    $prestK  = trim((string)($_POST['prestasi_ket'] ?? ''));
    $catatan = trim((string)($_POST['catatan_wali'] ?? ''));
    $keput   = trim((string)($_POST['keputusan_kenaikan'] ?? ''));

    $ekskulJson   = $ekskulN !== '' ? json_encode([['nama' => $ekskulN, 'nilai' => $ekskulV, 'ket' => $ekskulK]], JSON_UNESCAPED_UNICODE) : null;
    $prestasiJson = $prestJ !== '' ? json_encode([['jenis' => $prestJ, 'ket' => $prestK]], JSON_UNESCAPED_UNICODE) : null;

    $st = $pdo->prepare("
        INSERT INTO erapor_catatan_wali
        (id_siswa, id_kelas, tahun_pelajaran, semester, ekstrakurikuler_json, prestasi_json, catatan_wali, keputusan_kenaikan)
        VALUES (:sid, :kid, :tp, :sem, :ek, :pr, :cat, :kep)
        ON DUPLICATE KEY UPDATE
            id_kelas = VALUES(id_kelas), ekstrakurikuler_json = VALUES(ekstrakurikuler_json),
            prestasi_json = VALUES(prestasi_json), catatan_wali = VALUES(catatan_wali), keputusan_kenaikan = VALUES(keputusan_kenaikan)
    ");
    $st->execute([
        'sid' => $idSiswa, 'kid' => $idKelas, 'tp' => $tpPick, 'sem' => $semPick,
        'ek' => $ekskulJson, 'pr' => $prestasiJson, 'cat' => $catatan ?: null, 'kep' => $keput ?: null,
    ]);
    siakad_json(['success' => true, 'message' => 'Catatan wali kelas & keputusan E-Rapor berhasil disimpan.']);
}

$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$idKelas   = (int)($_GET['id_kelas'] ?? ($kelasList[0]['id'] ?? 0));

$st = $pdo->prepare("
    SELECT s.id, s.nis, s.nama_lengkap, s.id_kelas, c.ekstrakurikuler_json, c.prestasi_json, c.catatan_wali, c.keputusan_kenaikan
    FROM siakad_siswa s
    LEFT JOIN erapor_catatan_wali c ON c.id_siswa = s.id AND c.tahun_pelajaran = :tp AND c.semester = :sem
    WHERE s.status_siswa = 'Aktif' AND s.id_kelas = :ik
    ORDER BY s.nama_lengkap ASC
");
$st->execute(['tp' => $tpPick, 'sem' => $semPick, 'ik' => $idKelas]);
$siswaList = $st->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Catatan Wali Kelas & E-Rapor';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group">
        <select name="id_kelas" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <?php foreach ($kelasList as $k): ?>
                <option value="<?= (int)$k['id'] ?>" <?= $idKelas === (int)$k['id'] ? 'selected' : '' ?>><?= siakad_e($k['nama_kelas']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="tp" class="siakad-input" value="<?= siakad_e($tpPick) ?>" style="width:115px;">
        <select name="sem" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="Ganjil" <?= $semPick === 'Ganjil' ? 'selected' : '' ?>>Ganjil</option>
            <option value="Genap" <?= $semPick === 'Genap' ? 'selected' : '' ?>>Genap</option>
        </select>
    </form>
    <a href="<?= BASE_URL ?>/dashboard/admin/erapor?id_kelas=<?= $idKelas ?>&tp=<?= urlencode($tpPick) ?>&sem=<?= urlencode($semPick) ?>" class="siakad-btn siakad-btn-primary siakad-btn-sm">
        <iconify-icon icon="solar:diploma-verified-bold" width="15"></iconify-icon> Buka Leger &amp; Cetak Rapor
    </a>
</div>

<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead><tr><th>NIS</th><th>Nama Siswa</th><th>Catatan Wali</th><th>Keputusan Kenaikan</th><th style="text-align:right;">Aksi</th></tr></thead>
            <tbody>
                <?php foreach ($siswaList as $sw): ?>
                <tr>
                    <td style="font-family:monospace;"><?= siakad_e($sw['nis']) ?></td>
                    <td><strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td>
                    <td style="font-size:12px;color:#475569;"><?= siakad_e($sw['catatan_wali'] ?: '-') ?></td>
                    <td><span class="siakad-badge <?= !empty($sw['keputusan_kenaikan']) ? 'success' : 'muted' ?>"><?= siakad_e($sw['keputusan_kenaikan'] ?: 'Belum diisi') ?></span></td>
                    <td style="text-align:right;">
                        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick='openCatModal(<?= json_encode($sw, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                            <iconify-icon icon="solar:pen-new-square-bold" width="14"></iconify-icon> Isi Catatan
                        </button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL CATATAN WALI KELAS -->
<div class="ilm-modal-backdrop" id="modalCatatan">
    <div class="ilm-modal-dialog" style="max-width:580px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:diploma-verified-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title" id="catTitle">Catatan Wali Kelas</h3><p class="ilm-modal-header__subtitle">Ekstrakurikuler, Prestasi &amp; Keputusan E-Rapor</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalCatatan')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitCat(event)">
            <input type="hidden" name="id_siswa" id="c_sid">
            <input type="hidden" name="id_kelas" id="c_kid" value="<?= $idKelas ?>">
            <input type="hidden" name="tp" value="<?= siakad_e($tpPick) ?>">
            <input type="hidden" name="sem" value="<?= siakad_e($semPick) ?>">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group"><label>Ekstrakurikuler</label><input type="text" name="ekskul_nama" id="c_ekn" class="siakad-input" placeholder="Contoh: Tahfidz / Pramuka / Rohis"></div>
                    <div class="siakad-form-group"><label>Predikat Ekskul</label><select name="ekskul_nilai" id="c_ekv" class="siakad-select"><option value="A">A (Sangat Baik)</option><option value="B">B (Baik)</option><option value="C">C (Cukup)</option></select></div>
                    <div class="siakad-form-group full"><label>Keterangan Ekskul</label><input type="text" name="ekskul_ket" id="c_ekk" class="siakad-input" placeholder="Aktif mengikuti kegiatan pembinaan"></div>
                    <div class="siakad-form-group"><label>Prestasi (Opsional)</label><input type="text" name="prestasi_jenis" id="c_prj" class="siakad-input" placeholder="Contoh: Juara 1 MTQ"></div>
                    <div class="siakad-form-group"><label>Keterangan Prestasi</label><input type="text" name="prestasi_ket" id="c_prk" class="siakad-input" placeholder="Tingkat Kabupaten"></div>
                    <div class="siakad-form-group full"><label>Catatan Wali Kelas</label><textarea name="catatan_wali" id="c_cat" class="siakad-textarea" rows="3" placeholder="Tulis motivasi dan evaluasi belajar siswa..."></textarea></div>
                    <div class="siakad-form-group full">
                        <label>Keputusan Kenaikan / Kelulusan</label>
                        <select name="keputusan_kenaikan" id="c_kep" class="siakad-select">
                            <option value="">-- Semester Berjalan --</option>
                            <option value="Naik ke Kelas Berikutnya">Naik ke Kelas Berikutnya</option>
                            <option value="Tinggal di Kelas Saat Ini">Tinggal di Kelas Saat Ini</option>
                            <option value="LULUS">LULUS</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalCatatan')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Catatan</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCatModal(sw) {
    document.getElementById('catTitle').textContent = sw.nama_lengkap + ' (' + sw.nis + ')';
    document.getElementById('c_sid').value = sw.id;
    document.getElementById('c_kid').value = sw.id_kelas || <?= $idKelas ?>;
    let ek = [], pr = [];
    try { ek = JSON.parse(sw.ekstrakurikuler_json || '[]') || []; } catch (e) {}
    try { pr = JSON.parse(sw.prestasi_json || '[]') || []; } catch (e) {}
    document.getElementById('c_ekn').value = (ek[0] && ek[0].nama) || '';
    document.getElementById('c_ekv').value = (ek[0] && ek[0].nilai) || 'B';
    document.getElementById('c_ekk').value = (ek[0] && ek[0].ket) || '';
    document.getElementById('c_prj').value = (pr[0] && pr[0].jenis) || '';
    document.getElementById('c_prk').value = (pr[0] && pr[0].ket) || '';
    document.getElementById('c_cat').value = sw.catatan_wali || '';
    document.getElementById('c_kep').value = sw.keputusan_kenaikan || '';
    openIlmunaModal('modalCatatan');
}
async function submitCat(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'save_catatan'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/wali-kelas/erapor-catatan', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Tersimpan', res.message); closeIlmunaModal('modalCatatan'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
