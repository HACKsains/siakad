<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — RENDERER STRUK TERMAL SURAT IZIN MASUK TERLAMBAT (58MM/80MM)
 * ==============================================================================
 * Membaca pengaturan dari includes/late-slip-config.php.
 * Dapat dipanggil via:
 *   - siakad_render_late_slip_pdf($pdo, $idSiswa, $lateMin, $jamIn, $tanggal)
 *   - /includes/late-slip-pdf.php?id_siswa=X&late_minutes=Y&jam=HH:MM
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    if (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
        define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
    }
    require_once __DIR__ . '/../config.php';
}

require_once BASE_PATH . '/includes/late-slip-config.php';
require_once BASE_PATH . '/includes/qrcode_engine.php';
require_once BASE_PATH . '/utils/time-utils.php';

if (!function_exists('siakad_render_late_slip_pdf')) {
    function siakad_render_late_slip_pdf(PDO $pdo, int $idSiswa, int $lateMin = 1, string $jamIn = '', string $tanggal = ''): void {
        $cfg     = siakad_get_late_slip_config();
        $sekolah = siakad_get_sekolah($pdo);
        $lateMin = max(1, $lateMin);
        $jamIn   = trim($jamIn) !== '' ? trim($jamIn) : date('H:i');
        $tanggal = trim($tanggal) !== '' ? trim($tanggal) : date('Y-m-d');

        $st = $pdo->prepare("
            SELECT s.*, k.nama_kelas
            FROM siakad_siswa s
            LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
            WHERE s.id = :sid
            LIMIT 1
        ");
        $st->execute(['sid' => $idSiswa]);
        $siswa = $st->fetch(PDO::FETCH_ASSOC);
        if (!$siswa) {
            http_response_code(404);
            exit('Data siswa tidak ditemukan.');
        }

        $qrUri = '';
        if (!empty($cfg['show_qr']) && class_exists('QRCode') && function_exists('imagepng')) {
            $payload = 'LATE|' . ($siswa['nisn'] ?: $siswa['nis']) . '|' . $tanggal . '|' . $jamIn . '|' . $lateMin . 'M';
            $qr = new QRCode($payload, ['s' => 'qrm', 'sf' => 3, 'p' => 1, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
            $im = $qr->render_image();
            if ($im) {
                ob_start();
                imagepng($im);
                $png = ob_get_clean();
                imagedestroy($im);
                $qrUri = 'data:image/png;base64,' . base64_encode($png);
            }
        }

        $pw     = (float)$cfg['paper_width_mm'];
        $margin = (float)$cfg['margin_mm'];
        $fs     = (float)$cfg['font_size_pt'];
        $navy   = (string)$cfg['navy_color'];
        $teal   = (string)$cfg['teal_color'];
        $sky    = (string)$cfg['sky_color'];
        $noSlip = 'SLIP-' . date('Ymd', strtotime($tanggal)) . '-' . str_pad((string)$idSiswa, 3, '0', STR_PAD_LEFT);
        ?>
        <!DOCTYPE html>
        <html lang="id">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width,initial-scale=1.0">
            <title>Struk Izin Masuk — <?= siakad_e($siswa['nama_lengkap']) ?></title>
            <style>
                @page { size: <?= $pw ?>mm auto; margin: <?= $margin ?>mm; }
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body {
                    font-family: 'Segoe UI', Arial, sans-serif;
                    font-size: <?= $fs ?>pt;
                    line-height: 1.35;
                    color: #0F1D2F;
                    background: #E2E8F0;
                    padding: 10px;
                    -webkit-print-color-adjust: exact;
                    print-color-adjust: exact;
                }
                .thermal-ticket {
                    width: <?= $pw ?>mm;
                    max-width: 100%;
                    margin: 0 auto;
                    background: #FFFFFF;
                    border: 1.5px solid <?= siakad_e($navy) ?>;
                    border-radius: 6px;
                    padding: 3.5mm 3mm;
                    box-shadow: 0 8px 22px rgba(29, 59, 94, 0.15);
                }
                .t-hdr {
                    text-align: center;
                    border-bottom: 1.5px dashed <?= siakad_e($navy) ?>;
                    padding-bottom: 6px;
                    margin-bottom: 6px;
                }
                .t-school {
                    font-size: 9pt;
                    font-weight: 800;
                    color: <?= siakad_e($navy) ?>;
                    text-transform: uppercase;
                    line-height: 1.2;
                }
                .t-addr {
                    font-size: 6.8pt;
                    color: #475569;
                    margin-top: 2px;
                }
                .t-title {
                    margin-top: 5px;
                    background: <?= siakad_e($navy) ?>;
                    color: #FFFFFF;
                    font-size: 7.8pt;
                    font-weight: 800;
                    padding: 3px 6px;
                    border-radius: 4px;
                    letter-spacing: 0.04em;
                }
                .t-late-box {
                    margin: 6px 0;
                    padding: 4px 6px;
                    background: #F0F9FF;
                    border: 1px solid <?= siakad_e($sky) ?>;
                    border-left: 3px solid <?= siakad_e($teal) ?>;
                    border-radius: 4px;
                    text-align: center;
                }
                .t-late-box .lbl {
                    font-size: 6.5pt;
                    font-weight: 700;
                    color: <?= siakad_e($teal) ?>;
                    text-transform: uppercase;
                }
                .t-late-box .val {
                    font-size: 10pt;
                    font-weight: 900;
                    color: <?= siakad_e($navy) ?>;
                }
                table.t-meta {
                    width: 100%;
                    border-collapse: collapse;
                    font-size: 7.6pt;
                    margin: 5px 0;
                }
                table.t-meta td {
                    padding: 2px 0;
                    vertical-align: top;
                }
                table.t-meta td.k {
                    width: 34%;
                    color: #475569;
                    font-weight: 600;
                }
                table.t-meta td.v {
                    font-weight: 700;
                    color: #0F1D2F;
                    word-break: break-word;
                }
                .t-note {
                    font-size: 7pt;
                    color: #334155;
                    border-top: 1px dashed #94A3B8;
                    border-bottom: 1px dashed #94A3B8;
                    padding: 5px 0;
                    margin: 5px 0;
                    text-align: justify;
                }
                .t-qr {
                    text-align: center;
                    margin: 5px 0;
                }
                .t-qr img {
                    width: 24mm;
                    height: 24mm;
                    border: 1px solid #CBD5E1;
                    padding: 1.5px;
                    border-radius: 4px;
                }
                .t-qr small {
                    display: block;
                    font-size: 6.2pt;
                    color: #64748B;
                    margin-top: 2px;
                    font-family: monospace;
                }
                .t-ttd {
                    display: flex;
                    justify-content: space-between;
                    gap: 6px;
                    margin-top: 6px;
                    font-size: 6.8pt;
                    text-align: center;
                }
                .t-ttd > div {
                    width: 48%;
                }
                .t-ttd .line {
                    margin-top: 18px;
                    border-top: 1px solid #334155;
                    padding-top: 2px;
                    font-weight: 700;
                    white-space: nowrap;
                    overflow: hidden;
                    text-overflow: ellipsis;
                }
                .no-print {
                    width: <?= $pw ?>mm;
                    margin: 8px auto 0;
                    text-align: center;
                }
                .btn-print {
                    width: 100%;
                    padding: 7px 12px;
                    border-radius: 6px;
                    border: none;
                    background: linear-gradient(135deg, <?= siakad_e($navy) ?>, <?= siakad_e($teal) ?>);
                    color: #FFFFFF;
                    font-weight: 800;
                    font-size: 11px;
                    cursor: pointer;
                }
                @media print {
                    body { background: #FFFFFF; padding: 0; }
                    .thermal-ticket { border: none; box-shadow: none; padding: 0; width: 100%; }
                    .no-print { display: none !important; }
                }
            </style>
        </head>
        <body>
            <div class="thermal-ticket">
                <div class="t-hdr">
                    <div class="t-school"><?= siakad_e($sekolah['nama_sekolah']) ?></div>
                    <div class="t-addr"><?= siakad_e($sekolah['alamat'] ?: 'Ilmuna SIAKAD Presensi Digital') ?></div>
                    <div class="t-title"><?= siakad_e($cfg['title']) ?></div>
                </div>

                <div class="t-late-box">
                    <div class="lbl">Batas Masuk <?= siakad_e(LATE_THRESHOLD_TIME) ?> WIB</div>
                    <div class="val">TERLAMBAT <?= $lateMin ?> MENIT</div>
                </div>

                <table class="t-meta">
                    <tr><td class="k">No. Slip</td><td class="v" style="font-family:monospace;">: <?= siakad_e($noSlip) ?></td></tr>
                    <tr><td class="k">Tanggal</td><td class="v">: <?= siakad_tanggal_indo($tanggal) ?></td></tr>
                    <tr><td class="k">Jam Hadir</td><td class="v">: <?= siakad_e($jamIn) ?> WIB</td></tr>
                    <tr><td class="k">Nama</td><td class="v">: <?= siakad_e($siswa['nama_lengkap']) ?></td></tr>
                    <tr><td class="k">NIS / NISN</td><td class="v">: <?= siakad_e($siswa['nis']) ?> / <?= siakad_e($siswa['nisn']) ?></td></tr>
                    <tr><td class="k">Kelas</td><td class="v">: <?= siakad_e($siswa['nama_kelas'] ?: '-') ?></td></tr>
                </table>

                <div class="t-note">
                    Mohon Bapak/Ibu Guru pengajar di kelas mengizinkan siswa tersebut mengikuti KBM setelah tercatat di Kiosk Presensi.
                </div>

                <?php if ($qrUri !== ''): ?>
                <div class="t-qr">
                    <img src="<?= $qrUri ?>" alt="QR">
                    <small><?= siakad_e($noSlip) ?></small>
                </div>
                <?php endif; ?>

                <?php if (!empty($cfg['show_ttd'])): ?>
                <div class="t-ttd">
                    <div>Siswa<div class="line"><?= siakad_e(mb_strimwidth($siswa['nama_lengkap'], 0, 16, '..')) ?></div></div>
                    <div>Petugas Piket<div class="line">( .................... )</div></div>
                </div>
                <?php endif; ?>
            </div>

            <div class="no-print">
                <button type="button" class="btn-print" onclick="triggerThermalPrint()">Cetak Struk Termal (<?= $pw ?>mm)</button>
            </div>

            <script>
            function notifyOpenerPrinted() {
                try {
                    if (window.opener && !window.opener.closed) {
                        window.opener.postMessage({ type: 'SIAKAD_LATE_SLIP_PRINTED', id_siswa: <?= (int)$idSiswa ?> }, '*');
                    }
                } catch (e) {}
            }
            function triggerThermalPrint() {
                window.print();
                notifyOpenerPrinted();
            }
            window.addEventListener('afterprint', notifyOpenerPrinted);
            <?php if (!empty($cfg['auto_print'])): ?>
            window.addEventListener('load', function () {
                setTimeout(triggerThermalPrint, 220);
            });
            <?php endif; ?>
            </script>
        </body>
        </html>
        <?php
        exit;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $pdo     = getDBConnection();
    $idSiswa = (int)($_GET['id_siswa'] ?? 0);
    $lateMin = max(1, (int)($_GET['late_minutes'] ?? 1));
    $jamIn   = trim((string)($_GET['jam'] ?? date('H:i')));
    $tanggal = trim((string)($_GET['tanggal'] ?? date('Y-m-d')));
    siakad_render_late_slip_pdf($pdo, $idSiswa, $lateMin, $jamIn, $tanggal);
}
