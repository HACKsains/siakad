<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PORTAL ORANG TUA & SISWA: PRATINJAU NILAI LMS & E-RAPOR ANAK
 * ==============================================================================
 * Menampilkan seluruh komponen penilaian asli dari LMS Ilmuna Learn:
 *   - Tugas, Proyek, Formatif, Sumatif LM, STS/SAS, Rata Kognitif (50%)
 *   - Observasi Sikap / Afektif (40%)
 *   - Unjuk Kerja Praktik / Psikomotorik (10%)
 *   - Nilai Akhir, Predikat, Ketuntasan KKTP, serta Deskripsi Capaian
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/parent-context.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';

requireRole(['orang_tua', 'siswa', 'admin']);

$pdo     = getDBConnection();
siakad_ensure_erapor_nilai_schema($pdo);
$user    = getCurrentUser();
$sekolah = siakad_get_sekolah($pdo);
$tpPick  = trim((string)($_GET['tp'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027')));
$semPick = trim((string)($_GET['sem'] ?? ($sekolah['semester_aktif'] ?? 'Ganjil')));

$ctx         = siakad_resolve_parent_children($pdo, $user);
$children    = $ctx['children'];
$activeChild = $ctx['active'];

$nilaiList = [];
$catatan   = null;
$absRekap  = ['S' => 0, 'I' => 0, 'A' => 0, 'T' => 0];
$rataAkhir = 0;

if ($activeChild) {
    $stN = $pdo->prepare("
        SELECT * FROM erapor_nilai_sync
        WHERE id_siswa = :sid AND tahun_pelajaran = :tp AND semester = :sem
        ORDER BY nama_mapel ASC
    ");
    $stN->execute(['sid' => (int)$activeChild['id'], 'tp' => $tpPick, 'sem' => $semPick]);
    $nilaiList = $stN->fetchAll(PDO::FETCH_ASSOC);

    if (empty($nilaiList)) {
        siakad_run_learn_sync($pdo, 'nilai', $tpPick, $semPick);
        $stN->execute(['sid' => (int)$activeChild['id'], 'tp' => $tpPick, 'sem' => $semPick]);
        $nilaiList = $stN->fetchAll(PDO::FETCH_ASSOC);
    }

    $sumN = 0; $cntN = 0;
    foreach ($nilaiList as $n) {
        if ($n['nilai_akhir'] !== null) { $sumN += (float)$n['nilai_akhir']; $cntN++; }
    }
    $rataAkhir = $cntN > 0 ? round($sumN / $cntN, 2) : 0;

    $stC = $pdo->prepare("SELECT * FROM erapor_catatan_wali WHERE id_siswa = :sid AND tahun_pelajaran = :tp AND semester = :sem LIMIT 1");
    $stC->execute(['sid' => (int)$activeChild['id'], 'tp' => $tpPick, 'sem' => $semPick]);
    $catatan = $stC->fetch(PDO::FETCH_ASSOC);

    $stA = $pdo->prepare("SELECT status, COUNT(*) AS jml FROM absensi_harian WHERE id_siswa = :sid GROUP BY status");
    $stA->execute(['sid' => (int)$activeChild['id']]);
    foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if (isset($absRekap[$a['status']])) $absRekap[$a['status']] = (int)$a['jml'];
    }
}

$pageTitle = 'Nilai LMS & E-Rapor Anak';
require_once BASE_PATH . '/includes/header.php';
siakad_render_child_switcher($children, $activeChild, BASE_URL . '/dashboard/orang-tua/erapor');
?>

<?php if ($activeChild): ?>
<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group" onsubmit="event.preventDefault(); siakadLazySubmitForm(this);">
        <input type="hidden" name="anak" value="<?= (int)$activeChild['id'] ?>">
        <input type="text" name="tp" class="siakad-input" value="<?= siakad_e($tpPick) ?>" style="width:120px;">
        <select name="sem" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="Ganjil" <?= $semPick === 'Ganjil' ? 'selected' : '' ?>>Semester Ganjil</option>
            <option value="Genap" <?= $semPick === 'Genap' ? 'selected' : '' ?>>Semester Genap</option>
        </select>
        <button type="submit" class="siakad-btn siakad-btn-primary siakad-btn-sm">Tampilkan</button>
    </form>
    <a target="_blank" href="<?= BASE_URL ?>/includes/erapor-pdf.php?mode=rapor&id_siswa=<?= (int)$activeChild['id'] ?>&tp=<?= urlencode($tpPick) ?>&sem=<?= urlencode($semPick) ?>" class="siakad-btn siakad-btn-primary siakad-btn-sm">
        <iconify-icon icon="solar:printer-bold" width="15"></iconify-icon> Cetak E-Rapor Resmi (PDF)
    </a>
</div>

<div class="siakad-card" style="margin-bottom:16px;">
    <strong style="font-family:Outfit,sans-serif;font-size:15px;color:var(--lumina-navy);display:block;margin-bottom:12px;">
        Capaian Nilai Mata Pelajaran — Murni dari LMS Ilmuna Learn (Tugas, Proyek, Formatif, Sumatif, Afektif &amp; Psikomotorik)
    </strong>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr>
                    <th>No</th>
                    <th>Mata Pelajaran &amp; Capaian</th>
                    <th style="text-align:center;">KKTP</th>
                    <th style="text-align:center;">Tugas</th>
                    <th style="text-align:center;">Proyek</th>
                    <th style="text-align:center;">Formatif</th>
                    <th style="text-align:center;">Sumatif</th>
                    <th style="text-align:center;">Kognitif (50%)</th>
                    <th style="text-align:center;">Afektif (40%)</th>
                    <th style="text-align:center;">Psikomotorik (10%)</th>
                    <th style="text-align:center;">Nilai Akhir</th>
                    <th style="text-align:center;">Predikat</th>
                    <th>Status KKTP</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($nilaiList)): ?>
                    <tr><td colspan="13" style="text-align:center;padding:24px;color:var(--lumina-text-muted);">Belum ada nilai tersinkron dari LMS Ilmuna Learn untuk semester ini.</td></tr>
                <?php else: foreach ($nilaiList as $idx => $n):
                    $tgs = $n['rata_tugas'] ?? ($n['rata_lkpd'] ?? null);
                    $tuntas = ($n['status_kktp'] === 'Tercapai');
                ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td>
                        <strong><?= siakad_e($n['nama_mapel']) ?></strong>
                        <?php if (!empty($n['deskripsi_capaian_tertinggi'])): ?>
                            <div style="font-size:11.5px;color:#475569;margin-top:3px;"><?= siakad_e($n['deskripsi_capaian_tertinggi']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;font-weight:700;"><?= isset($n['kktp']) && $n['kktp'] !== null ? number_format((float)$n['kktp'], 0) : '75' ?></td>
                    <td style="text-align:center;"><?= $tgs !== null ? number_format((float)$tgs, 1) : '-' ?></td>
                    <td style="text-align:center;"><?= isset($n['nilai_proyek']) && $n['nilai_proyek'] !== null ? number_format((float)$n['nilai_proyek'], 1) : '-' ?></td>
                    <td style="text-align:center;"><?= isset($n['rata_formatif']) && $n['rata_formatif'] !== null ? number_format((float)$n['rata_formatif'], 1) : '-' ?></td>
                    <td style="text-align:center;"><?= isset($n['rata_sumatif_materi']) && $n['rata_sumatif_materi'] !== null ? number_format((float)$n['rata_sumatif_materi'], 1) : '-' ?></td>
                    <td style="text-align:center;font-weight:700;"><?= $n['rata_kognitif'] !== null ? number_format((float)$n['rata_kognitif'], 1) : '-' ?></td>
                    <td style="text-align:center;">
                        <?= $n['rata_afektif'] !== null ? number_format((float)$n['rata_afektif'], 1) : '-' ?>
                        <?php if (!empty($n['predikat_afektif']) && $n['predikat_afektif'] !== '-'): ?>
                            <span class="siakad-badge info" style="padding:1px 6px;font-size:10px;"><?= siakad_e($n['predikat_afektif']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;">
                        <?= $n['rata_psikomotorik'] !== null ? number_format((float)$n['rata_psikomotorik'], 1) : '-' ?>
                        <?php if (!empty($n['predikat_psikomotorik']) && $n['predikat_psikomotorik'] !== '-'): ?>
                            <span class="siakad-badge info" style="padding:1px 6px;font-size:10px;"><?= siakad_e($n['predikat_psikomotorik']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;font-weight:900;color:<?= $tuntas ? '#059669' : '#DC2626' ?>;font-size:14px;"><?= $n['nilai_akhir'] !== null ? number_format((float)$n['nilai_akhir'], 1) : '-' ?></td>
                    <td style="text-align:center;"><span class="siakad-badge <?= $tuntas ? 'success' : 'danger' ?>"><?= siakad_e($n['predikat'] ?: '-') ?></span></td>
                    <td><span class="siakad-badge <?= $tuntas ? 'success' : 'danger' ?>"><?= siakad_e($n['status_kktp'] ?: '-') ?></span></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php require_once BASE_PATH . '/includes/footer.php'; ?>
