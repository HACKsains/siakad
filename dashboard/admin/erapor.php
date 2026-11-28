<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — INTEGRASI NILAI LMS, LEGER KELAS & CETAK E-RAPOR RESMI
 * ==============================================================================
 * 100% Murni menggunakan data penilaian dari LMS Ilmuna Learn (Tanpa Hardcode):
 *   - Tugas Pembelajaran (nilai_tugas)
 *   - Proyek Belajar (nilai_proyek / nilai_tugas jenis proyek)
 *   - LKPD & Asesmen Diagnostik (nilai_lkpd, nilai_asesmen_diagnostik)
 *   - Asesmen Formatif (nilai_asesmen_formatif)
 *   - Asesmen Sumatif Lingkup Materi, STS, dan SAS (nilai_asesmen_sumatif)
 *   - Penilaian Afektif / Sikap Profil Pelajar Pancasila (nilai_asesmen_afektif)
 *   - Penilaian Psikomotorik / Unjuk Kerja Praktik (nilai_asesmen_psikomotorik)
 *   - Rekapitulasi Nilai Akhir & Ketuntasan KKTP (rekap_nilai_siswa_mapel)
 * ==============================================================================
 */
if ((isset($_GET['export']) || isset($_GET['print_rapor']) || isset($_GET['print_leger']) || ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']))) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';
require_once BASE_PATH . '/includes/xlsx-engine.php';
require_once BASE_PATH . '/includes/erapor-pdf.php';

requireRole(['admin']);

$pdo     = getDBConnection();
siakad_ensure_erapor_nilai_schema($pdo);
$sekolah = siakad_get_sekolah($pdo);
$tpPick  = trim((string)($_GET['tp'] ?? $_POST['tp'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027')));
$semPick = trim((string)($_GET['sem'] ?? $_POST['sem'] ?? ($sekolah['semester_aktif'] ?? 'Ganjil')));

// AJAX Handlers: Tarik Nilai Terbaru dari LMS Ilmuna Learn & Ambil Rincian Butir Nilai Siswa dari Learn
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    $act = (string)$_POST['action'];

    if ($act === 'sync_nilai') {
        $res = siakad_run_learn_sync($pdo, 'nilai', $tpPick, $semPick);
        siakad_json($res);
    }

    if ($act === 'student_grade_detail') {
        $idSiswa = (int)($_POST['id_siswa'] ?? 0);
        $detail  = siakad_fetch_student_learn_grade_details($pdo, $idSiswa, $tpPick, $semPick);
        siakad_json($detail);
    }

    siakad_json(['success' => false, 'message' => 'Aksi tidak dikenali.'], 400);
}

// Auto-sync pertama kali jika tabel erapor_nilai_sync untuk TP/Semester ini masih kosong atau belum memiliki rincian kolom baru
$cntSynced = (int)$pdo->query("SELECT COUNT(*) FROM erapor_nilai_sync")->fetchColumn();
if ($cntSynced === 0) {
    siakad_run_learn_sync($pdo, 'nilai', $tpPick, $semPick);
}

// Cetak E-Rapor Resmi & Leger PDF
if (!empty($_GET['print_rapor'])) {
    siakad_render_erapor_pdf($pdo, (int)$_GET['print_rapor'], $tpPick, $semPick);
}
if (!empty($_GET['print_leger'])) {
    siakad_render_leger_pdf($pdo, (int)($_GET['id_kelas'] ?? 0), $tpPick, $semPick);
}

// ------------------------------------------------------------------------------
// LEGER KELAS & EKSPOR EXCEL (.XLSX)
// ------------------------------------------------------------------------------
$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$idKelasF  = (int)($_GET['id_kelas'] ?? ($kelasList[0]['id'] ?? 0));

$stSw = $pdo->prepare("SELECT s.id, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.status_siswa = 'Aktif'" . ($idKelasF > 0 ? " AND s.id_kelas = :ik" : "") . " ORDER BY s.nama_lengkap ASC");
$stSw->execute($idKelasF > 0 ? ['ik' => $idKelasF] : []);
$siswas = $stSw->fetchAll(PDO::FETCH_ASSOC);

$stN = $pdo->prepare("SELECT * FROM erapor_nilai_sync WHERE tahun_pelajaran = :tp AND semester = :sem" . ($idKelasF > 0 ? " AND id_kelas = :ik" : "") . " ORDER BY nama_mapel ASC");
$pN = ['tp' => $tpPick, 'sem' => $semPick];
if ($idKelasF > 0) $pN['ik'] = $idKelasF;
$stN->execute($pN);
$nilaiMap = [];
$mapelCols = [];
foreach ($stN->fetchAll(PDO::FETCH_ASSOC) as $n) {
    $mid = (int)$n['learn_mapel_id'];
    $mapelCols[$mid] = $n['nama_mapel'];
    $nilaiMap[(int)$n['id_siswa']][$mid] = $n;
}

$absMap = [];
foreach ($pdo->query("SELECT id_siswa, status, COUNT(*) AS jml FROM absensi_harian GROUP BY id_siswa, status")->fetchAll(PDO::FETCH_ASSOC) as $a) {
    $absMap[(int)$a['id_siswa']][$a['status']] = (int)$a['jml'];
}

$catMap = [];
$stC = $pdo->prepare("SELECT * FROM erapor_catatan_wali WHERE tahun_pelajaran = :tp AND semester = :sem");
$stC->execute(['tp' => $tpPick, 'sem' => $semPick]);
foreach ($stC->fetchAll(PDO::FETCH_ASSOC) as $c) { $catMap[(int)$c['id_siswa']] = $c; }

if (($_GET['export'] ?? '') === 'xlsx') {
    $headers = [
        ['label' => 'No', 'width' => 6, 'align' => 'center'],
        ['label' => 'NIS', 'width' => 14, 'align' => 'center'],
        ['label' => 'Nama Siswa', 'width' => 28, 'bold' => true],
        ['label' => 'Kelas', 'width' => 16, 'align' => 'center'],
    ];
    foreach ($mapelCols as $mName) {
        $headers[] = ['label' => $mName . ' (Kog)', 'width' => 14, 'type' => 'number'];
        $headers[] = ['label' => $mName . ' (Afk)', 'width' => 14, 'type' => 'number'];
        $headers[] = ['label' => $mName . ' (Psi)', 'width' => 14, 'type' => 'number'];
        $headers[] = ['label' => $mName . ' (Akhir)', 'width' => 15, 'type' => 'number'];
    }
    $headers[] = ['label' => 'Rata-Rata Akhir', 'width' => 14, 'type' => 'number'];
    $headers[] = ['label' => 'S', 'width' => 6, 'type' => 'number'];
    $headers[] = ['label' => 'I', 'width' => 6, 'type' => 'number'];
    $headers[] = ['label' => 'A', 'width' => 6, 'type' => 'number'];
    $headers[] = ['label' => 'Keputusan', 'width' => 22];

    $rows = [];
    foreach ($siswas as $idx => $sw) {
        $sid = (int)$sw['id'];
        $r = [$idx + 1, $sw['nis'], $sw['nama_lengkap'], $sw['nama_kelas'] ?: '-'];
        $sum = 0; $cnt = 0;
        foreach ($mapelCols as $mid => $mn) {
            $nmRow = $nilaiMap[$sid][$mid] ?? null;
            $valKog = isset($nmRow['rata_kognitif']) ? (float)$nmRow['rata_kognitif'] : 0;
            $valAfk = isset($nmRow['rata_afektif']) ? (float)$nmRow['rata_afektif'] : 0;
            $valPsi = isset($nmRow['rata_psikomotorik']) ? (float)$nmRow['rata_psikomotorik'] : 0;
            $valNa  = isset($nmRow['nilai_akhir']) ? (float)$nmRow['nilai_akhir'] : 0;
            $r[] = $valKog;
            $r[] = $valAfk;
            $r[] = $valPsi;
            $r[] = $valNa;
            if ($nmRow && $nmRow['nilai_akhir'] !== null) { $sum += $valNa; $cnt++; }
        }
        $r[] = $cnt > 0 ? round($sum / $cnt, 2) : 0;
        $r[] = $absMap[$sid]['S'] ?? 0;
        $r[] = $absMap[$sid]['I'] ?? 0;
        $r[] = $absMap[$sid]['A'] ?? 0;
        $r[] = $catMap[$sid]['keputusan_kenaikan'] ?? '-';
        $rows[] = $r;
    }

    siakad_export_xlsx([
        'filename'   => 'Leger_ERapor_Learn_' . str_replace('/', '-', $tpPick) . '_' . $semPick . '.xlsx',
        'sheet_name' => 'Leger E-Rapor',
        'title'      => 'LEGER NILAI E-RAPOR (SINKRON LMS ILMUNA LEARN) — ' . strtoupper($sekolah['nama_sekolah']),
        'subtitle'   => "TP {$tpPick} · Semester {$semPick} · Sumber: Tugas, Proyek, Formatif, Sumatif, Afektif & Psikomotorik LMS",
        'headers'    => $headers,
        'rows'       => $rows,
    ]);
}

$pageTitle = 'Leger & E-Rapor Resmi (Sinkron LMS Ilmuna Learn)';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group" onsubmit="event.preventDefault(); siakadLazySubmitForm(this);">
        <select name="id_kelas" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="0">Semua Kelas</option>
            <?php foreach ($kelasList as $k): ?>
                <option value="<?= (int)$k['id'] ?>" <?= $idKelasF === (int)$k['id'] ? 'selected' : '' ?>><?= siakad_e($k['nama_kelas']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="tp" class="siakad-input" value="<?= siakad_e($tpPick) ?>" style="width:115px;">
        <select name="sem" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="Ganjil" <?= $semPick === 'Ganjil' ? 'selected' : '' ?>>Ganjil</option>
            <option value="Genap" <?= $semPick === 'Genap' ? 'selected' : '' ?>>Genap</option>
        </select>
        <button type="submit" class="siakad-btn siakad-btn-outline siakad-btn-sm">Muat Leger</button>
    </form>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" onclick="syncNilaiLms()">
            <iconify-icon icon="solar:refresh-circle-bold" width="15"></iconify-icon> Hitung &amp; Tarik Nilai Terbaru dari LMS Learn
        </button>
        <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/erapor?print_leger=1&id_kelas=<?= $idKelasF ?>&tp=<?= urlencode($tpPick) ?>&sem=<?= urlencode($semPick) ?>" class="siakad-btn siakad-btn-primary siakad-btn-sm">
            <iconify-icon icon="solar:printer-bold" width="15"></iconify-icon> Cetak Leger (PDF)
        </a>
        <a href="<?= BASE_URL ?>/dashboard/admin/erapor?export=xlsx&id_kelas=<?= $idKelasF ?>&tp=<?= urlencode($tpPick) ?>&sem=<?= urlencode($semPick) ?>" class="siakad-btn siakad-btn-emerald siakad-btn-sm">
            <iconify-icon icon="solar:file-download-bold" width="15"></iconify-icon> Ekspor Leger (.xlsx)
        </a>
    </div>
</div>

<div class="siakad-card" style="margin-bottom:14px;padding:12px 18px;background:#F0F9FF;border-left:4px solid #0D7A87;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;font-size:12.5px;color:#1D3B5E;">
        <div>
            <iconify-icon icon="solar:verified-check-bold" width="16" style="color:#0D7A87;"></iconify-icon>
            <strong>Sumber Nilai 100% Murni dari LMS Ilmuna Learn (<code>C:\laragon\www\learn</code>):</strong>
            50% Kognitif (Tugas, Proyek, LKPD, Formatif, Sumatif LM, STS, SAS) + 40% Afektif (Sikap) + 10% Psikomotorik (Praktik).
        </div>
        <span class="siakad-badge info">Klik nilai / tombol Rincian LMS untuk melihat butir penilaian asli</span>
    </div>
</div>

<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr>
                    <th>No</th>
                    <th>Siswa</th>
                    <?php foreach ($mapelCols as $mName): ?>
                        <th style="text-align:center;min-width:170px;">
                            <div><?= siakad_e($mName) ?></div>
                            <small style="font-size:9.5px;color:#0D7A87;font-weight:700;text-transform:none;">Kog · Afk · Psi &rarr; Akhir (Pred)</small>
                        </th>
                    <?php endforeach; ?>
                    <th style="text-align:center;">Rata-Rata</th>
                    <th style="text-align:center;">S / I / A</th>
                    <th style="text-align:right;">Rincian LMS &amp; Cetak</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($siswas)): ?>
                    <tr><td colspan="<?= count($mapelCols) + 5 ?>" style="text-align:center;padding:24px;">Belum ada siswa di kelas terpilih.</td></tr>
                <?php else: foreach ($siswas as $idx => $sw):
                    $sid = (int)$sw['id'];
                    $sum = 0; $cnt = 0;
                ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td>
                        <strong><?= siakad_e($sw['nama_lengkap']) ?></strong><br>
                        <small style="color:#64748B;"><?= siakad_e($sw['nis']) ?> · <?= siakad_e($sw['nama_kelas'] ?: '-') ?></small>
                    </td>
                    <?php foreach ($mapelCols as $mid => $mn):
                        $nmRow = $nilaiMap[$sid][$mid] ?? null;
                        $val   = $nmRow['nilai_akhir'] ?? null;
                        if ($val !== null) { $sum += (float)$val; $cnt++; }
                        $kog   = $nmRow['rata_kognitif'] ?? null;
                        $afk   = $nmRow['rata_afektif'] ?? null;
                        $psi   = $nmRow['rata_psikomotorik'] ?? null;
                        $pred  = $nmRow['predikat'] ?? '-';
                        $tuntas= ($nmRow['status_kktp'] ?? '') === 'Tercapai';
                    ?>
                        <td style="text-align:center;">
                            <?php if ($nmRow): ?>
                                <div style="font-weight:900;font-size:14px;color:<?= $tuntas ? '#059669' : '#DC2626' ?>;">
                                    <?= $val !== null ? number_format((float)$val, 1) : '-' ?>
                                    <span class="siakad-badge <?= $tuntas ? 'success' : 'danger' ?>" style="padding:1px 6px;font-size:10px;margin-left:3px;"><?= siakad_e($pred ?: '-') ?></span>
                                </div>
                                <div style="font-size:10.5px;color:#475569;margin-top:3px;font-family:monospace;">
                                    K:<strong><?= $kog !== null ? number_format((float)$kog, 0) : '-' ?></strong> ·
                                    A:<strong><?= $afk !== null ? number_format((float)$afk, 0) : '-' ?></strong> ·
                                    P:<strong><?= $psi !== null ? number_format((float)$psi, 0) : '-' ?></strong>
                                </div>
                            <?php else: ?>
                                <span style="color:#CBD5E1;">-</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td style="text-align:center;font-weight:900;color:var(--lumina-navy);font-size:14px;"><?= $cnt > 0 ? number_format($sum / $cnt, 1) : '-' ?></td>
                    <td style="text-align:center;font-size:12px;">
                        <span style="color:#0284C7;font-weight:700;"><?= ($absMap[$sid]['S'] ?? 0) ?>S</span> /
                        <span style="color:#0D7A87;font-weight:700;"><?= ($absMap[$sid]['I'] ?? 0) ?>I</span> /
                        <span style="color:#DC2626;font-weight:700;"><?= ($absMap[$sid]['A'] ?? 0) ?>A</span>
                    </td>
                    <td style="text-align:right;white-space:nowrap;">
                        <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="openLearnGradeDetailModal(<?= $sid ?>, '<?= siakad_e($sw['nama_lengkap']) ?>')">
                            <iconify-icon icon="solar:eye-bold" width="14"></iconify-icon> Rincian LMS
                        </button>
                        <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/erapor?print_rapor=<?= $sid ?>&tp=<?= urlencode($tpPick) ?>&sem=<?= urlencode($semPick) ?>" class="siakad-btn siakad-btn-primary siakad-btn-sm">
                            <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> Cetak PDF
                        </a>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL RINCIAN KOMPONEN PENILAIAN ASLI DARI LMS ILMUNA LEARN -->
<div class="ilm-modal-backdrop" id="modalLearnGradeDetail">
    <div class="ilm-modal-dialog" style="max-width:780px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:diploma-verified-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title" id="lgdTitle">Rincian Penilaian LMS Ilmuna Learn</h3>
                    <p class="ilm-modal-header__subtitle">Data asli dari tabel Tugas, Proyek, Formatif, Sumatif, Afektif &amp; Psikomotorik di LMS Learn</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalLearnGradeDetail')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <div class="ilm-modal-body" id="lgdBody">Memuat rincian penilaian dari LMS Ilmuna Learn...</div>
        <div class="ilm-modal-footer">
            <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalLearnGradeDetail')">Tutup</button>
        </div>
    </div>
</div>

<script>
async function syncNilaiLms() {
    Ilmuna.toast('info', 'Menghitung & Menarik Nilai LMS', 'Menjalankan kalkulator rekap nilai akhir (Tugas, Proyek, Formatif, Sumatif, Afektif, Psikomotorik) dari Ilmuna Learn...');
    const fd = new FormData();
    fd.append('action', 'sync_nilai');
    fd.append('tp', '<?= siakad_e($tpPick) ?>');
    fd.append('sem', '<?= siakad_e($semPick) ?>');
    fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/erapor', { method: 'POST', body: fd });
    if (res.success) {
        Ilmuna.success('Nilai LMS Tersinkron', res.message);
        await siakadRefreshView();
    } else {
        Ilmuna.error('Gagal', res.message);
    }
}

async function openLearnGradeDetailModal(idSiswa, namaSiswa) {
    document.getElementById('lgdTitle').textContent = 'Rincian Penilaian LMS — ' + namaSiswa;
    document.getElementById('lgdBody').innerHTML = '<div style="text-align:center;padding:30px;color:#0D7A87;font-weight:700;">Menarik butir penilaian Tugas, Proyek, Formatif, Sumatif, Afektif &amp; Psikomotorik dari database LMS Ilmuna Learn...</div>';
    openIlmunaModal('modalLearnGradeDetail');

    const fd = new FormData();
    fd.append('action', 'student_grade_detail');
    fd.append('id_siswa', idSiswa);
    fd.append('tp', '<?= siakad_e($tpPick) ?>');
    fd.append('sem', '<?= siakad_e($semPick) ?>');
    fd.append('csrf_token', window.SIAKAD_CSRF);

    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/erapor', { method: 'POST', body: fd });
    if (!res.success || !Array.isArray(res.mapels)) {
        document.getElementById('lgdBody').innerHTML = '<p style="color:#DC2626;">' + Ilmuna.escape(res.message || 'Gagal memuat rincian nilai LMS.') + '</p>';
        return;
    }

    const fmtVal = (v) => (v !== null && v !== undefined && v !== '') ? Number(v).toFixed(1) : '-';
    const renderItemsChip = (arr, labelPrefix) => {
        if (!Array.isArray(arr) || !arr.length) return '<span style="color:#94A3B8;font-size:11.5px;">Belum ada nilai</span>';
        return arr.map((it, idx) => {
            const title = it.judul_tugas || it.judul_asesmen || (labelPrefix + (idx + 1));
            const score = fmtVal(it.nilai_efektif);
            return `<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:7px;background:#F0F9FF;border:1px solid #52B2DC;font-size:11.5px;margin:2px;" title="${Ilmuna.escape(title)}">
                <strong style="color:#1D3B5E;">${labelPrefix}${idx + 1}:</strong> <strong style="color:#0D7A87;">${score}</strong>
            </span>`;
        }).join('');
    };

    let html = '';
    res.mapels.forEach((m) => {
        const rk = m.rekap || {};
        const tuntas = rk.status_kelulusan_kktp === 'Tercapai';
        html += `
            <div style="border:1px solid #E2E8F0;border-radius:14px;padding:14px 16px;margin-bottom:12px;background:#FFFFFF;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;border-bottom:1px solid #F1F5F9;padding-bottom:8px;margin-bottom:10px;">
                    <div>
                        <strong style="font-size:14px;color:#1D3B5E;">${Ilmuna.escape(m.nama_mapel)}</strong>
                        <div style="font-size:11.5px;color:#64748B;">Guru Pengampu LMS: ${Ilmuna.escape(m.nama_guru)} · KKTP: <strong>${fmtVal(m.kktp)}</strong></div>
                    </div>
                    <div style="text-align:right;">
                        <span class="siakad-badge ${tuntas ? 'success' : 'danger'}">Nilai Akhir: ${fmtVal(rk.nilai_akhir_semester)} (${Ilmuna.escape(rk.predikat_akhir || '-')}) · ${Ilmuna.escape(rk.status_kelulusan_kktp || 'Belum Dinilai')}</span>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;font-size:12px;">
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">1. Tugas Pembelajaran (Rata: ${fmtVal(rk.rata_tugas)})</div>
                        ${renderItemsChip(m.items_tugas, 'T')}
                    </div>
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">2. Proyek Belajar (Rata: ${fmtVal(rk.nilai_proyek)})</div>
                        ${renderItemsChip(m.items_proyek, 'P')}
                    </div>
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">3. Asesmen Formatif (Rata: ${fmtVal(rk.rata_formatif)})</div>
                        ${renderItemsChip(m.items_formatif, 'F')}
                    </div>
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">4. Sumatif LM / STS / SAS (Rata: ${fmtVal(rk.rata_sumatif_materi)})</div>
                        ${renderItemsChip(m.items_sumatif, 'S')}
                    </div>
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">5. Afektif / Sikap 40% (${fmtVal(rk.rata_afektif)} / ${Ilmuna.escape(rk.predikat_afektif || '-')})</div>
                        ${renderItemsChip(m.items_afektif, 'Afk')}
                        ${rk.deskripsi_afektif ? `<div style="font-size:11px;color:#475569;margin-top:4px;">${Ilmuna.escape(rk.deskripsi_afektif)}</div>` : ''}
                    </div>
                    <div style="background:#F8FAFC;padding:8px 10px;border-radius:9px;">
                        <div style="font-weight:700;color:#1D3B5E;margin-bottom:4px;">6. Psikomotorik / Praktik 10% (${fmtVal(rk.rata_psikomotorik)} / ${Ilmuna.escape(rk.predikat_psikomotorik || '-')})</div>
                        ${renderItemsChip(m.items_psikomotorik, 'Psi')}
                        ${rk.deskripsi_psikomotorik ? `<div style="font-size:11px;color:#475569;margin-top:4px;">${Ilmuna.escape(rk.deskripsi_psikomotorik)}</div>` : ''}
                    </div>
                </div>
            </div>
        `;
    });

    document.getElementById('lgdBody').innerHTML = html || '<p>Belum ada mata pelajaran terdaftar.</p>';
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
