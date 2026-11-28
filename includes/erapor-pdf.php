<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — RENDERER PDF RESMI E-RAPOR INDIVIDU & LEGER KELAS (MODULAR)
 * ==============================================================================
 * Membaca pengaturan kertas, orientasi, margin, warna & komponen langsung dari
 * includes/erapor-pdf-config.php (murni di kode PHP, tanpa database).
 *
 * Dapat digunakan dengan 2 cara:
 *   1. Di-include oleh dashboard/admin/erapor.php via:
 *        siakad_render_erapor_pdf($pdo, $idSiswa, $tp, $sem);
 *        siakad_render_leger_pdf($pdo, $idKelas, $tp, $sem);
 *   2. Diakses langsung sebagai endpoint cetak PDF:
 *        /includes/erapor-pdf.php?mode=rapor&id_siswa=X&tp=...&sem=...
 *        /includes/erapor-pdf.php?mode=leger&id_kelas=Y&tp=...&sem=...
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
        define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
    }
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../auth.php';
}

require_once BASE_PATH . '/includes/erapor-pdf-config.php';
require_once BASE_PATH . '/includes/qrcode_engine.php';

if (!function_exists('siakad_erapor_qr_uri')) {
    function siakad_erapor_qr_uri(string $payload): string {
        if (!class_exists('QRCode') || !function_exists('imagepng') || $payload === '') return '';
        $qr = new QRCode($payload, ['s' => 'qrm', 'sf' => 3, 'p' => 2, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
        $im = $qr->render_image();
        ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
        return 'data:image/png;base64,' . base64_encode($png);
    }
}

if (!function_exists('siakad_render_erapor_pdf')) {
    /**
     * Render dokumen Print-to-PDF E-Rapor Resmi Peserta Didik
     */
    function siakad_render_erapor_pdf(PDO $pdo, int $idSiswa, string $tpPick, string $semPick): void {
        $cfg     = siakad_get_erapor_pdf_config();
        $sekolah = siakad_get_sekolah($pdo);

        $stSw = $pdo->prepare("
            SELECT s.*, k.nama_kelas, k.tingkat, g.nama_guru AS wali_nama, g.nip AS wali_nip
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            LEFT JOIN siakad_guru g ON g.id = k.wali_kelas_guru_id
            WHERE s.id = :sid
            LIMIT 1
        ");
        $stSw->execute(['sid' => $idSiswa]);
        $sw = $stSw->fetch(PDO::FETCH_ASSOC);
        if (!$sw) { http_response_code(404); exit('Siswa tidak ditemukan.'); }

        $stN = $pdo->prepare("SELECT * FROM erapor_nilai_sync WHERE id_siswa = :sid AND tahun_pelajaran = :tp AND semester = :sem ORDER BY nama_mapel ASC");
        $stN->execute(['sid' => $idSiswa, 'tp' => $tpPick, 'sem' => $semPick]);
        $nilais = $stN->fetchAll(PDO::FETCH_ASSOC);

        // Jika belum ada nilai tersinkron, tarik otomatis dari LMS Ilmuna Learn (100% tanpa hardcode)
        if (empty($nilais)) {
            require_once BASE_PATH . '/includes/learn-sync-engine.php';
            siakad_run_learn_sync($pdo, 'nilai', $tpPick, $semPick);
            $stN->execute(['sid' => $idSiswa, 'tp' => $tpPick, 'sem' => $semPick]);
            $nilais = $stN->fetchAll(PDO::FETCH_ASSOC);
        }

        $stC = $pdo->prepare("SELECT * FROM erapor_catatan_wali WHERE id_siswa = :sid AND tahun_pelajaran = :tp AND semester = :sem LIMIT 1");
        $stC->execute(['sid' => $idSiswa, 'tp' => $tpPick, 'sem' => $semPick]);
        $cat = $stC->fetch(PDO::FETCH_ASSOC) ?: [];

        $abs = ['S' => 0, 'I' => 0, 'A' => 0];
        $stA = $pdo->prepare("SELECT status, COUNT(*) AS jml FROM absensi_harian WHERE id_siswa = :sid GROUP BY status");
        $stA->execute(['sid' => $idSiswa]);
        foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if (isset($abs[$a['status']])) $abs[$a['status']] = (int)$a['jml'];
        }

        $ekskul   = !empty($cat['ekstrakurikuler_json']) ? (json_decode($cat['ekstrakurikuler_json'], true) ?: []) : [];
        $prestasi = !empty($cat['prestasi_json']) ? (json_decode($cat['prestasi_json'], true) ?: []) : [];
        $logoUrl  = !empty($sekolah['logo_sekolah']) ? ilmuna_resolve_media_url($sekolah['logo_sekolah']) : (BASE_URL . '/assets/images/logo-learn.png');
        $qrUri    = !empty($cfg['show_qr_verify'])
            ? siakad_erapor_qr_uri('ERAPOR|' . ($sw['nisn'] ?: $sw['nis']) . '|' . $tpPick . '|' . $semPick)
            : '';

        $pw     = (float)$cfg['paper_width_mm'];
        $ph     = (float)$cfg['paper_height_mm'];
        $margin = (float)$cfg['margin_mm'];
        $fs     = (float)$cfg['font_size_pt'];
        $accent = (string)$cfg['accent_color'];
        $teal   = (string)$cfg['teal_color'];
        $gold   = (string)$cfg['gold_color'];
        $tglTtd = ($cfg['city_ttd'] !== '' ? ($cfg['city_ttd'] . ', ') : '') . siakad_tanggal_indo(date('Y-m-d'));

        $colCount = 4
            + (!empty($cfg['show_kognitif']) ? 1 : 0)
            + (!empty($cfg['show_afektif']) ? 1 : 0)
            + (!empty($cfg['show_praktik']) ? 1 : 0)
            + (!empty($cfg['show_kktp']) ? 1 : 0);
        ?>
        <!DOCTYPE html>
        <html lang="id">
        <head>
            <meta charset="UTF-8">
            <title>E-Rapor — <?= siakad_e($sw['nama_lengkap']) ?></title>
            <style>
                @page { size: <?= $pw ?>mm <?= $ph ?>mm; margin: <?= $margin ?>mm; }
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body {
                    font-family: 'Segoe UI', Arial, sans-serif; color: #0F172A;
                    font-size: <?= $fs ?>pt; line-height: 1.45; background: #E2E8F0; padding: 16px;
                    -webkit-print-color-adjust: exact; print-color-adjust: exact;
                }
                .no-print {
                    max-width: <?= $pw ?>mm; margin: 0 auto 12px; display: flex;
                    justify-content: space-between; align-items: center; gap: 10px;
                }
                .no-print button, .no-print a {
                    padding: 8px 16px; border-radius: 8px; border: none; font-weight: 700;
                    cursor: pointer; text-decoration: none; font-size: 13px;
                }
                .rapor {
                    max-width: <?= $pw ?>mm; min-height: <?= $ph - ($margin * 2) ?>mm;
                    margin: 0 auto; background: #FFF; padding: 14mm 15mm;
                    border: 1px solid #CBD5E1; box-shadow: 0 12px 32px rgba(15, 29, 47, 0.14);
                }
                .kop {
                    display: flex; align-items: center; gap: 14px;
                    border-bottom: 3px double <?= siakad_e($accent) ?>; padding-bottom: 10px; margin-bottom: 14px;
                }
                .kop-logo { width: 58px; height: 58px; object-fit: contain; flex-shrink: 0; }
                .kop-center { flex: 1; text-align: center; }
                .kop-center h1 { font-size: 14.5pt; color: <?= siakad_e($accent) ?>; text-transform: uppercase; }
                .kop-center p { font-size: 9pt; color: #475569; margin-top: 2px; }
                .kop-sub { font-weight: 800; color: <?= siakad_e($teal) ?> !important; margin-top: 5px !important; letter-spacing: 0.4px; }
                .kop-qr { width: 56px; height: 56px; flex-shrink: 0; border: 1px solid #E2E8F0; padding: 2px; border-radius: 6px; }
                .meta { width: 100%; margin-bottom: 14px; font-size: 9.5pt; }
                .meta td { padding: 2.5px 4px; }
                h3.sec {
                    font-size: 10pt; color: <?= siakad_e($accent) ?>; margin: 14px 0 6px;
                    border-left: 4px solid <?= siakad_e($gold) ?>; padding-left: 8px; text-transform: uppercase;
                }
                table.grid { width: 100%; border-collapse: collapse; font-size: 9.2pt; margin-bottom: 10px; }
                table.grid th, table.grid td { border: 1px solid #94A3B8; padding: 6px 8px; }
                table.grid th { background: <?= siakad_e($accent) ?>; color: #FFF; }
                table.grid tbody tr:nth-child(even) td { background: #F8FAFC; }
                .ttd { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin-top: 26px; text-align: center; font-size: 9.2pt; }
                .ttd .space { height: 52px; }
                @media print {
                    body { background: #FFF; padding: 0; }
                    .no-print { display: none !important; }
                    .rapor { border: none; box-shadow: none; padding: 0; max-width: none; }
                }
            </style>
        </head>
        <body>
            <div class="no-print">
                <a href="javascript:history.back()" style="background:#FFF;color:#1D3B5E;border:1px solid #CBD5E1;">&larr; Kembali</a>
                <div style="font-size:12px;color:#334155;font-weight:700;">
                    Kertas <?= siakad_e($cfg['paper_size']) ?> <?= ucfirst(siakad_e($cfg['orientation'])) ?> (<?= $pw ?> × <?= $ph ?> mm) · Pengaturan: <code>includes/erapor-pdf-config.php</code>
                </div>
                <button onclick="window.print()" style="background:<?= siakad_e($accent) ?>;color:#FFF;">Cetak / Simpan PDF</button>
            </div>
            <div class="rapor">
                <div class="kop">
                    <img src="<?= siakad_e($logoUrl) ?>" alt="Logo" class="kop-logo">
                    <div class="kop-center">
                        <h1><?= siakad_e($sekolah['nama_sekolah']) ?></h1>
                        <p>NPSN: <?= siakad_e($sekolah['npsn'] ?: '-') ?> · <?= siakad_e($sekolah['alamat'] ?: '-') ?></p>
                        <p class="kop-sub"><?= siakad_e($cfg['title']) ?></p>
                    </div>
                    <?php if ($qrUri !== ''): ?>
                        <img src="<?= $qrUri ?>" alt="QR Verifikasi" class="kop-qr">
                    <?php endif; ?>
                </div>

                <table class="meta">
                    <tr>
                        <td width="18%">Nama Siswa</td><td width="34%">: <strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td>
                        <td width="20%">Kelas / Rombel</td><td>: <strong><?= siakad_e($sw['nama_kelas'] ?: '-') ?></strong></td>
                    </tr>
                    <tr>
                        <td>NIS / NISN</td><td>: <?= siakad_e($sw['nis']) ?> / <?= siakad_e($sw['nisn']) ?></td>
                        <td>Semester / TP</td><td>: <?= siakad_e($semPick) ?> / <?= siakad_e($tpPick) ?></td>
                    </tr>
                </table>

                <h3 class="sec">A. Capaian Nilai Mata Pelajaran (Sinkron LMS Ilmuna Learn)</h3>
                <table class="grid">
                    <thead>
                        <tr>
                            <th width="4%">No</th>
                            <th>Mata Pelajaran</th>
                            <th width="6%">KKTP</th>
                            <th width="6.5%">Tugas</th>
                            <th width="6.5%">Proyek</th>
                            <th width="6.5%">Formatif</th>
                            <th width="7%">Sumatif</th>
                            <th width="7%">STS/SAS</th>
                            <?php if (!empty($cfg['show_kognitif'])): ?><th width="7.5%">Kognitif</th><?php endif; ?>
                            <?php if (!empty($cfg['show_afektif'])): ?><th width="8.5%">Afektif</th><?php endif; ?>
                            <?php if (!empty($cfg['show_praktik'])): ?><th width="8.5%">Psikomotorik</th><?php endif; ?>
                            <th width="8%">Nilai Akhir</th>
                            <th width="5%">Pred</th>
                            <?php if (!empty($cfg['show_kktp'])): ?><th width="9%">Ketuntasan</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($nilais)): ?>
                            <tr><td colspan="<?= $colCount + 6 ?>" style="text-align:center;">Belum ada nilai tersinkron dari LMS Ilmuna Learn.</td></tr>
                        <?php else: foreach ($nilais as $i => $n):
                            $stsSasParts = [];
                            if (isset($n['nilai_sts']) && $n['nilai_sts'] !== null) $stsSasParts[] = number_format((float)$n['nilai_sts'], 0);
                            if (isset($n['nilai_asas']) && $n['nilai_asas'] !== null) $stsSasParts[] = number_format((float)$n['nilai_asas'], 0);
                            $stsSasTxt = !empty($stsSasParts) ? implode(' / ', $stsSasParts) : '-';
                            $tgsVal = $n['rata_tugas'] ?? ($n['rata_lkpd'] ?? null);
                        ?>
                        <tr>
                            <td style="text-align:center;"><?= $i + 1 ?></td>
                            <td>
                                <strong><?= siakad_e($n['nama_mapel']) ?></strong>
                                <?php if (!empty($n['deskripsi_capaian_tertinggi'])): ?>
                                    <div style="font-size:7.8pt;color:#334155;margin-top:2px;line-height:1.3;">
                                        <?= siakad_e($n['deskripsi_capaian_tertinggi']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;font-weight:700;"><?= isset($n['kktp']) && $n['kktp'] !== null ? number_format((float)$n['kktp'], 0) : '75' ?></td>
                            <td style="text-align:center;"><?= $tgsVal !== null ? number_format((float)$tgsVal, 1) : '-' ?></td>
                            <td style="text-align:center;"><?= isset($n['nilai_proyek']) && $n['nilai_proyek'] !== null ? number_format((float)$n['nilai_proyek'], 1) : '-' ?></td>
                            <td style="text-align:center;"><?= isset($n['rata_formatif']) && $n['rata_formatif'] !== null ? number_format((float)$n['rata_formatif'], 1) : '-' ?></td>
                            <td style="text-align:center;"><?= isset($n['rata_sumatif_materi']) && $n['rata_sumatif_materi'] !== null ? number_format((float)$n['rata_sumatif_materi'], 1) : '-' ?></td>
                            <td style="text-align:center;"><?= siakad_e($stsSasTxt) ?></td>
                            <?php if (!empty($cfg['show_kognitif'])): ?><td style="text-align:center;font-weight:700;"><?= $n['rata_kognitif'] !== null ? number_format((float)$n['rata_kognitif'], 1) : '-' ?></td><?php endif; ?>
                            <?php if (!empty($cfg['show_afektif'])): ?>
                                <td style="text-align:center;">
                                    <?= $n['rata_afektif'] !== null ? number_format((float)$n['rata_afektif'], 1) : '-' ?>
                                    <?php if (!empty($n['predikat_afektif']) && $n['predikat_afektif'] !== '-'): ?>
                                        <small style="font-weight:800;color:<?= siakad_e($teal) ?>;">(<?= siakad_e($n['predikat_afektif']) ?>)</small>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <?php if (!empty($cfg['show_praktik'])): ?>
                                <td style="text-align:center;">
                                    <?= $n['rata_psikomotorik'] !== null ? number_format((float)$n['rata_psikomotorik'], 1) : '-' ?>
                                    <?php if (!empty($n['predikat_psikomotorik']) && $n['predikat_psikomotorik'] !== '-'): ?>
                                        <small style="font-weight:800;color:<?= siakad_e($teal) ?>;">(<?= siakad_e($n['predikat_psikomotorik']) ?>)</small>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td style="text-align:center;font-weight:800;"><?= $n['nilai_akhir'] !== null ? number_format((float)$n['nilai_akhir'], 1) : '-' ?></td>
                            <td style="text-align:center;font-weight:800;"><?= siakad_e($n['predikat'] ?: '-') ?></td>
                            <?php if (!empty($cfg['show_kktp'])): ?><td style="text-align:center;font-weight:700;color:<?= ($n['status_kktp'] === 'Tercapai') ? '#059669' : '#DC2626' ?>;"><?= siakad_e($n['status_kktp'] ?: '-') ?></td><?php endif; ?>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <?php if (!empty($cfg['show_ekskul'])): ?>
                <h3 class="sec">B. Ekstrakurikuler &amp; Prestasi</h3>
                <table class="grid">
                    <thead><tr><th width="35%">Kegiatan / Prestasi</th><th width="15%">Predikat</th><th>Keterangan</th></tr></thead>
                    <tbody>
                        <?php if (empty($ekskul) && empty($prestasi)): ?>
                            <tr><td colspan="3" style="text-align:center;">-</td></tr>
                        <?php else: ?>
                            <?php foreach ($ekskul as $e): ?>
                                <tr><td>Ekskul: <?= siakad_e($e['nama'] ?? '-') ?></td><td style="text-align:center;"><?= siakad_e($e['nilai'] ?? 'B') ?></td><td><?= siakad_e($e['ket'] ?? '-') ?></td></tr>
                            <?php endforeach; ?>
                            <?php foreach ($prestasi as $pr): ?>
                                <tr><td>Prestasi: <?= siakad_e($pr['jenis'] ?? '-') ?></td><td style="text-align:center;">Juara</td><td><?= siakad_e($pr['ket'] ?? '-') ?></td></tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php endif; ?>

                <div style="display:grid;grid-template-columns:<?= !empty($cfg['show_absensi']) ? '1fr 1.6fr' : '1fr' ?>;gap:14px;">
                    <?php if (!empty($cfg['show_absensi'])): ?>
                    <div>
                        <h3 class="sec">C. Ketidakhadiran</h3>
                        <table class="grid">
                            <tr><td>Sakit</td><td width="35%" style="text-align:center;"><strong><?= $abs['S'] ?></strong> hari</td></tr>
                            <tr><td>Izin</td><td style="text-align:center;"><strong><?= $abs['I'] ?></strong> hari</td></tr>
                            <tr><td>Tanpa Keterangan (Alpa)</td><td style="text-align:center;"><strong><?= $abs['A'] ?></strong> hari</td></tr>
                        </table>
                    </div>
                    <?php endif; ?>
                    <div>
                        <h3 class="sec">D. Catatan Wali Kelas &amp; Keputusan</h3>
                        <div style="border:1px solid #94A3B8;padding:8px 10px;min-height:76px;font-size:9.2pt;">
                            <div><?= nl2br(siakad_e($cat['catatan_wali'] ?? 'Terus tingkatkan semangat belajar, ibadah, dan akhlakul karimah.')) ?></div>
                            <?php if (!empty($cat['keputusan_kenaikan'])): ?>
                                <div style="margin-top:8px;padding-top:6px;border-top:1px dashed #CBD5E1;font-weight:800;color:<?= siakad_e($accent) ?>;">
                                    Keputusan: <?= siakad_e($cat['keputusan_kenaikan']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="ttd">
                    <div>Mengetahui,<br>Orang Tua / Wali<div class="space"></div>( ...................................... )</div>
                    <div>Mengetahui,<br>Kepala Sekolah<div class="space"></div><strong><?= siakad_e($sekolah['nama_kepala_sekolah'] ?: '-') ?></strong><br><small>NIP. <?= siakad_e($sekolah['nip_kepala_sekolah'] ?: '-') ?></small></div>
                    <div>
                        <?= siakad_e($tglTtd) ?><br>Wali Kelas<div class="space"></div>
                        <?php if (!empty($sw['wali_nama'])): ?>
                            <strong><?= siakad_e($sw['wali_nama']) ?></strong><br><small>NIP. <?= siakad_e($sw['wali_nip'] ?: '-') ?></small>
                        <?php else: ?>
                            ( ...................................... )
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    }
}

if (!function_exists('siakad_render_leger_pdf')) {
    /**
     * Render dokumen Print-to-PDF Leger Nilai Kelas (Default A4 Landscape dari includes/erapor-pdf-config.php)
     */
    function siakad_render_leger_pdf(PDO $pdo, int $idKelasF, string $tpPick, string $semPick): void {
        $cfg     = siakad_get_leger_pdf_config();
        $sekolah = siakad_get_sekolah($pdo);

        $kelasNama = 'Semua Kelas';
        $waliNama  = '';
        $waliNip   = '';
        if ($idKelasF > 0) {
            $stK = $pdo->prepare("
                SELECT k.nama_kelas, g.nama_guru AS wali_nama, g.nip AS wali_nip
                FROM siakad_kelas k
                LEFT JOIN siakad_guru g ON g.id = k.wali_kelas_guru_id
                WHERE k.id = :ik
                LIMIT 1
            ");
            $stK->execute(['ik' => $idKelasF]);
            $kRow = $stK->fetch(PDO::FETCH_ASSOC);
            if ($kRow) {
                $kelasNama = (string)($kRow['nama_kelas'] ?: 'Kelas');
                $waliNama  = (string)($kRow['wali_nama'] ?? '');
                $waliNip   = (string)($kRow['wali_nip'] ?? '');
            }
        }

        $stSw = $pdo->prepare("SELECT s.id, s.nis, s.nisn, s.nama_lengkap, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.status_siswa = 'Aktif'" . ($idKelasF > 0 ? " AND s.id_kelas = :ik" : "") . " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC");
        $stSw->execute($idKelasF > 0 ? ['ik' => $idKelasF] : []);
        $siswas = $stSw->fetchAll(PDO::FETCH_ASSOC);

        $pN = ['tp' => $tpPick, 'sem' => $semPick];
        $sqlN = "SELECT * FROM erapor_nilai_sync WHERE tahun_pelajaran = :tp AND semester = :sem";
        if ($idKelasF > 0) { $sqlN .= " AND id_kelas = :ik"; $pN['ik'] = $idKelasF; }
        $sqlN .= " ORDER BY nama_mapel ASC";
        $stN = $pdo->prepare($sqlN);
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

        // Hitung rata-rata & peringkat kelas
        $avgs = [];
        foreach ($siswas as $sw) {
            $sid = (int)$sw['id'];
            $sum = 0; $cnt = 0;
            foreach ($mapelCols as $mid => $mn) {
                if (isset($nilaiMap[$sid][$mid]['nilai_akhir'])) {
                    $sum += (float)$nilaiMap[$sid][$mid]['nilai_akhir'];
                    $cnt++;
                }
            }
            $avgs[$sid] = $cnt > 0 ? round($sum / $cnt, 2) : 0.0;
        }
        $sortedAvgs = $avgs;
        arsort($sortedAvgs);
        $ranks = [];
        $rankNum = 1;
        foreach ($sortedAvgs as $sid => $val) {
            $ranks[$sid] = $val > 0 ? $rankNum++ : '-';
        }

        $pw     = (float)$cfg['paper_width_mm'];
        $ph     = (float)$cfg['paper_height_mm'];
        $margin = (float)$cfg['margin_mm'];
        $fs     = (float)$cfg['font_size_pt'];
        $accent = (string)$cfg['accent_color'];
        $teal   = (string)$cfg['teal_color'];
        $gold   = (string)$cfg['gold_color'];
        $tglTtd = ($cfg['city_ttd'] !== '' ? ($cfg['city_ttd'] . ', ') : '') . siakad_tanggal_indo(date('Y-m-d'));
        $logoUrl = !empty($sekolah['logo_sekolah']) ? ilmuna_resolve_media_url($sekolah['logo_sekolah']) : (BASE_URL . '/assets/images/logo-learn.png');
        $legerColCount = 4 + count($mapelCols)
            + (!empty($cfg['show_ranking']) ? 1 : 0)
            + (!empty($cfg['show_absensi']) ? 1 : 0)
            + (!empty($cfg['show_keputusan']) ? 1 : 0);
        ?>
        <!DOCTYPE html>
        <html lang="id">
        <head>
            <meta charset="UTF-8">
            <title>Leger PDF — <?= siakad_e($kelasNama) ?></title>
            <style>
                @page { size: <?= $pw ?>mm <?= $ph ?>mm; margin: <?= $margin ?>mm; }
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body {
                    font-family: 'Segoe UI', Arial, sans-serif; color: #0F172A;
                    font-size: <?= $fs ?>pt; line-height: 1.35; background: #E2E8F0; padding: 14px;
                    -webkit-print-color-adjust: exact; print-color-adjust: exact;
                }
                .no-print {
                    max-width: <?= $pw ?>mm; margin: 0 auto 12px; display: flex;
                    justify-content: space-between; align-items: center; gap: 10px;
                }
                .no-print button, .no-print a {
                    padding: 8px 16px; border-radius: 8px; border: none; font-weight: 700;
                    cursor: pointer; text-decoration: none; font-size: 13px;
                }
                .sheet {
                    max-width: <?= $pw ?>mm; margin: 0 auto; background: #FFF; padding: 10mm 12mm;
                    border: 1px solid #CBD5E1; box-shadow: 0 12px 32px rgba(15, 29, 47, 0.14);
                }
                .kop {
                    display: flex; align-items: center; gap: 14px;
                    border-bottom: 3px double <?= siakad_e($accent) ?>;
                    padding-bottom: 8px; margin-bottom: 12px;
                }
                .kop-logo { width: 48px; height: 48px; object-fit: contain; flex-shrink: 0; }
                .kop-center { flex: 1; text-align: center; padding-right: 48px; }
                .kop h1 { font-size: 13pt; color: <?= siakad_e($accent) ?>; text-transform: uppercase; }
                .kop p { font-size: 9pt; color: #475569; margin-top: 2px; }
                .kop .sub { font-weight: 800; color: <?= siakad_e($teal) ?>; margin-top: 3px; }
                table.leger { width: 100%; border-collapse: collapse; font-size: <?= $fs ?>pt; }
                table.leger th, table.leger td { border: 1px solid #94A3B8; padding: 5px 6px; }
                table.leger th { background: <?= siakad_e($accent) ?>; color: #FFF; border-bottom: 2px solid <?= siakad_e($gold) ?>; }
                table.leger tbody tr:nth-child(even) td { background: #F8FAFC; }
                .ttd { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 22px; text-align: center; font-size: 9pt; }
                .ttd .space { height: 48px; }
                @media print {
                    body { background: #FFF; padding: 0; }
                    .no-print { display: none !important; }
                    .sheet { border: none; box-shadow: none; padding: 0; max-width: none; }
                }
            </style>
        </head>
        <body>
            <div class="no-print">
                <a href="javascript:history.back()" style="background:#FFF;color:#1D3B5E;border:1px solid #CBD5E1;">&larr; Kembali</a>
                <div style="font-size:12px;color:#334155;font-weight:700;">
                    Leger PDF <?= siakad_e($cfg['paper_size']) ?> <?= ucfirst(siakad_e($cfg['orientation'])) ?> (<?= $pw ?> × <?= $ph ?> mm) · Pengaturan: <code>includes/erapor-pdf-config.php</code>
                </div>
                <button onclick="window.print()" style="background:<?= siakad_e($accent) ?>;color:#FFF;">Cetak Leger PDF</button>
            </div>
            <div class="sheet">
                <div class="kop">
                    <img src="<?= siakad_e($logoUrl) ?>" alt="Logo" class="kop-logo">
                    <div class="kop-center">
                        <h1><?= siakad_e($cfg['title']) ?></h1>
                        <p><strong><?= siakad_e($sekolah['nama_sekolah']) ?></strong> · NPSN: <?= siakad_e($sekolah['npsn'] ?: '-') ?></p>
                        <p class="sub">Kelas: <?= siakad_e($kelasNama) ?> · Tahun Pelajaran <?= siakad_e($tpPick) ?> · Semester <?= siakad_e($semPick) ?></p>
                    </div>
                </div>

                <table class="leger">
                    <thead>
                        <tr>
                            <th width="4%">No</th>
                            <th width="10%">NIS</th>
                            <th>Nama Peserta Didik</th>
                            <?php foreach ($mapelCols as $mName): ?>
                                <th><?= siakad_e($mName) ?></th>
                            <?php endforeach; ?>
                            <th width="7%">Rata2</th>
                            <?php if (!empty($cfg['show_ranking'])): ?><th width="5%">Rank</th><?php endif; ?>
                            <?php if (!empty($cfg['show_absensi'])): ?><th width="8%">S / I / A</th><?php endif; ?>
                            <?php if (!empty($cfg['show_keputusan'])): ?><th width="13%">Keputusan</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($siswas)): ?>
                            <tr><td colspan="<?= $legerColCount ?>" style="text-align:center;padding:18px;">Belum ada data siswa.</td></tr>
                        <?php else: foreach ($siswas as $idx => $sw):
                            $sid = (int)$sw['id'];
                        ?>
                        <tr>
                            <td style="text-align:center;"><?= $idx + 1 ?></td>
                            <td style="font-family:monospace;text-align:center;"><?= siakad_e($sw['nis']) ?></td>
                            <td><strong><?= siakad_e($sw['nama_lengkap']) ?></strong></td>
                            <?php foreach ($mapelCols as $mid => $mn):
                                $v = $nilaiMap[$sid][$mid]['nilai_akhir'] ?? null;
                            ?>
                                <td style="text-align:center;"><?= $v !== null ? number_format((float)$v, 1) : '-' ?></td>
                            <?php endforeach; ?>
                            <td style="text-align:center;font-weight:800;"><?= $avgs[$sid] > 0 ? number_format($avgs[$sid], 1) : '-' ?></td>
                            <?php if (!empty($cfg['show_ranking'])): ?><td style="text-align:center;font-weight:800;color:<?= siakad_e($teal) ?>;"><?= siakad_e((string)$ranks[$sid]) ?></td><?php endif; ?>
                            <?php if (!empty($cfg['show_absensi'])): ?><td style="text-align:center;"><?= ($absMap[$sid]['S'] ?? 0) ?> / <?= ($absMap[$sid]['I'] ?? 0) ?> / <?= ($absMap[$sid]['A'] ?? 0) ?></td><?php endif; ?>
                            <?php if (!empty($cfg['show_keputusan'])): ?><td><?= siakad_e($catMap[$sid]['keputusan_kenaikan'] ?? '-') ?></td><?php endif; ?>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <div class="ttd">
                    <div>Mengetahui,<br>Kepala Sekolah<div class="space"></div><strong><?= siakad_e($sekolah['nama_kepala_sekolah'] ?: '-') ?></strong><br><small>NIP. <?= siakad_e($sekolah['nip_kepala_sekolah'] ?: '-') ?></small></div>
                    <div>
                        <?= siakad_e($tglTtd) ?><br>Wali Kelas <?= siakad_e($kelasNama) ?><div class="space"></div>
                        <?php if ($waliNama !== ''): ?>
                            <strong><?= siakad_e($waliNama) ?></strong><br><small>NIP. <?= siakad_e($waliNip ?: '-') ?></small>
                        <?php else: ?>
                            ( ...................................... )
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    }
}

// Mode akses langsung (/includes/erapor-pdf.php?mode=rapor|leger)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    requireAuth();
    $pdo     = getDBConnection();
    $sekolah = siakad_get_sekolah($pdo);
    $mode    = strtolower(trim((string)($_GET['mode'] ?? 'rapor')));
    $tpPick  = trim((string)($_GET['tp'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027')));
    $semPick = trim((string)($_GET['sem'] ?? ($sekolah['semester_aktif'] ?? 'Ganjil')));

    if ($mode === 'leger') {
        requireRole(['admin', 'guru_bk', 'wali_kelas', 'guru']);
        siakad_render_leger_pdf($pdo, (int)($_GET['id_kelas'] ?? 0), $tpPick, $semPick);
    }

    $idSiswa = (int)($_GET['id_siswa'] ?? 0);
    if ($idSiswa <= 0) {
        http_response_code(400);
        exit('Parameter id_siswa wajib diisi.');
    }
    // Jika peran orang_tua/siswa, pastikan hanya mencetak rapor anak/dirinya sendiri
    if (!hasRole('admin') && !hasRole('guru_bk') && !hasRole('wali_kelas') && !hasRole('guru')) {
        require_once BASE_PATH . '/includes/parent-context.php';
        $ctx = siakad_resolve_parent_children($pdo, getCurrentUser());
        $allowedIds = array_map(fn($c) => (int)$c['id'], $ctx['children']);
        if (!in_array($idSiswa, $allowedIds, true)) {
            http_response_code(403);
            exit('Akses cetak E-Rapor siswa ini ditolak.');
        }
    }
    siakad_render_erapor_pdf($pdo, $idSiswa, $tpPick, $semPick);
}
