<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — CETAK KARTU PELAJAR B5 LANDSCAPE (1 KARTU = 1 HALAMAN B5)
 * ==============================================================================
 * - Kertas dikunci langsung pada ukuran B5 LANDSCAPE (250 × 176 mm), 1 siswa per lembar.
 * - QR Code & Barcode 1D berisi Token Hash + Salt (NISN + NIS + SALT) yang identik
 *   dengan Nomor Unik Kartu RFID pada Manajemen RFID & Kiosk Scanner.
 * - Foto siswa diambil murni dari tabel siswa Ilmuna Learn (siswa.foto).
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/kartu-pelajar-config.php';
require_once BASE_PATH . '/utils/card-token-utils.php';
require_once BASE_PATH . '/includes/qrcode_engine.php';

requireRole(['admin', 'wali_kelas']);

$pdo       = getDBConnection();
$sekolah   = siakad_get_sekolah($pdo);
$cfg       = siakad_get_kartu_config();
$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);

$idKelasF  = (int)($_GET['id_kelas'] ?? 0);
$idSiswaF  = (int)($_GET['id_siswa'] ?? 0);
$printMode = isset($_GET['print']) && $_GET['print'] === '1';

$sql = "SELECT s.*, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.status_siswa = 'Aktif'";
$params = [];
if ($idSiswaF > 0) {
    $sql .= " AND s.id = :sid";
    $params['sid'] = $idSiswaF;
} elseif ($idKelasF > 0) {
    $sql .= " AND s.id_kelas = :ik";
    $params['ik'] = $idKelasF;
}
$sql .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
$st = $pdo->prepare($sql);
$st->execute($params);
$students = $st->fetchAll(PDO::FETCH_ASSOC);

// B5 LANDSCAPE: 250mm (lebar) x 176mm (tinggi)
$pw     = (float)$cfg['paper_width_mm'];
$ph     = (float)$cfg['paper_height_mm'];
$pad    = (float)$cfg['padding_mm'];
$accent = (string)$cfg['accent_color'];
$teal   = (string)$cfg['teal_color'];
$gold   = (string)$cfg['gold_accent_color'];

function siakad_render_qr_data_uri(string $text): string {
    if (!class_exists('QRCode') || !function_exists('imagepng') || $text === '') return '';
    $qr = new QRCode($text, ['s' => 'qrm', 'sf' => 6, 'p' => 3, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
    $im = $qr->render_image();
    ob_start(); imagepng($im); $png = ob_get_clean(); imagedestroy($im);
    return 'data:image/png;base64,' . base64_encode($png);
}

function siakad_render_barcode_svg(string $code): string {
    $map = [
        '0'=>'nnnwwnwnn','1'=>'wnnwnnnnw','2'=>'nnwwnnnnw','3'=>'wnwwnnnnn','4'=>'nnnwwnnnw',
        '5'=>'wnnwwnnnn','6'=>'nnwwwnnnn','7'=>'nnnwnnwnw','8'=>'wnnwnnwnn','9'=>'nnwwnnwnn',
        'A'=>'wnnnnwnnw','B'=>'nnwnnwnnw','C'=>'wnwnnwnnn','D'=>'nnnnwwnnw','E'=>'wnnnwwnnn',
        'F'=>'nnwnwwnnn','G'=>'nnnnnwwnw','H'=>'wnnnnwwnn','I'=>'nnwnnwwnn','J'=>'nnnnwwwnn',
        'K'=>'wnnnnnnww','L'=>'nnwnnnnww','M'=>'wnwnnnnwn','N'=>'nnnnwnnww','O'=>'wnnnwnnwn',
        'P'=>'nnwnwnnwn','Q'=>'nnnnnnwww','R'=>'wnnnnnwwn','S'=>'nnwnnnwwn','T'=>'nnnnwnwwn',
        'U'=>'wwnnnnnnw','V'=>'nwwnnnnnw','W'=>'wwwnnnnnn','X'=>'nwnnwnnnw','Y'=>'wwnnwnnnn',
        'Z'=>'nwwnwnnnn','-'=>'nwnnnnwnw','*'=>'nwnnwnwnn'
    ];
    $clean = '*' . strtoupper(preg_replace('/[^0-9A-Z\-]/', '', $code)) . '*';
    $x = 0; $bars = '';
    for ($i = 0; $i < strlen($clean); $i++) {
        $pat = $map[$clean[$i]] ?? $map['0'];
        for ($j = 0; $j < 9; $j++) {
            $w = ($pat[$j] === 'w') ? 2.4 : 1;
            if ($j % 2 === 0) $bars .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="28" fill="#0F172A"/>';
            $x += $w;
        }
        $x += 1.2;
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . ceil($x) . ' 28" preserveAspectRatio="none" style="width:100%;height:10mm;display:block;">' . $bars . '</svg>';
}

if ($printMode) {
    $logoUrl     = !empty($sekolah['logo_sekolah']) ? ilmuna_resolve_media_url($sekolah['logo_sekolah']) : (BASE_URL . '/assets/images/logo-learn.png');
    $gununganUrl = BASE_URL . '/assets/img/gunungan.png';
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Cetak Kartu Pelajar B5 Landscape — <?= siakad_e($sekolah['nama_sekolah']) ?></title>
        <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
        <style>
            :root {
                --kp-accent: <?= siakad_e($accent) ?>;
                --kp-teal: <?= siakad_e($teal) ?>;
                --kp-gold: <?= siakad_e($gold) ?>;
            }

            @page {
                size: <?= $pw ?>mm <?= $ph ?>mm;
                margin: 0;
            }

            * {
                box-sizing: border-box;
                margin: 0;
                padding: 0;
            }

            body {
                font-family: 'Plus Jakarta Sans', 'Segoe UI', Arial, sans-serif;
                background: #CBD5E1;
                color: #0F172A;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            /* TOOLBAR PRATINJAU (TIDAK IKUT TERCETAK) */
            .no-print {
                position: sticky;
                top: 0;
                z-index: 50;
                padding: 12px 24px;
                background: #0F172A;
                color: #F8FAFC;
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 12px;
                box-shadow: 0 4px 18px rgba(15, 23, 42, 0.28);
            }
            .no-print-info {
                display: flex;
                flex-direction: column;
                gap: 2px;
                font-size: 13px;
            }
            .no-print-info small {
                font-size: 11.5px;
                color: #94A3B8;
            }
            .no-print-actions {
                display: flex;
                gap: 10px;
                align-items: center;
            }
            .no-print button,
            .no-print a {
                padding: 9px 18px;
                border-radius: 9px;
                border: none;
                font-family: inherit;
                font-weight: 700;
                cursor: pointer;
                text-decoration: none;
                font-size: 13px;
                transition: opacity 0.15s ease;
            }
            .no-print button:hover,
            .no-print a:hover {
                opacity: 0.9;
            }
            .btn-back {
                background: #FFFFFF;
                color: #0F172A;
            }
            .btn-print {
                background: linear-gradient(135deg, #52B2DC 0%, #0D7A87 100%);
                color: #FFFFFF;
                box-shadow: 0 3px 10px rgba(82, 178, 220, 0.35);
            }

            /* HALAMAN B5 LANDSCAPE (1 KARTU = 1 HALAMAN) */
            .b5-page {
                width: <?= $pw ?>mm;
                height: <?= $ph ?>mm;
                margin: 16px auto;
                padding: <?= $pad ?>mm;
                background: #FFFFFF;
                box-shadow: 0 20px 48px rgba(15, 23, 42, 0.24);
                page-break-after: always;
                break-after: page;
                page-break-inside: avoid;
                break-inside: avoid;
                overflow: hidden;
            }
            .b5-page:last-child {
                page-break-after: auto;
                break-after: auto;
            }

            /* BINGKAI UTAMA KARTU PELAJAR */
            .kp-card {
                width: 100%;
                height: 100%;
                border-radius: 6.5mm;
                overflow: hidden;
                border: 0.65mm solid var(--kp-accent);
                background:
                    radial-gradient(circle at 12% 85%, rgba(13, 122, 135, 0.06) 0%, transparent 45%),
                    radial-gradient(circle at 92% 25%, rgba(82, 178, 220, 0.06) 0%, transparent 40%),
                    repeating-linear-gradient(
                        -45deg,
                        rgba(29, 59, 94, 0.015) 0px,
                        rgba(29, 59, 94, 0.015) 1px,
                        transparent 1px,
                        transparent 7px
                    ),
                    #FFFFFF;
                position: relative;
                display: flex;
                flex-direction: column;
            }

            /* GARIS BINGKAI DALAM HALUS */
            .kp-card::after {
                content: '';
                position: absolute;
                inset: 1.5mm;
                border-radius: 5.2mm;
                border: 0.25mm solid rgba(29, 59, 94, 0.12);
                pointer-events: none;
                z-index: 4;
            }

            /* WATERMARK GUNUNGAN DI TENGAH BIODATA */
            .kp-watermark {
                position: absolute;
                left: 50%;
                top: 54%;
                transform: translate(-50%, -50%);
                width: 68mm;
                opacity: 0.048;
                pointer-events: none;
                z-index: 1;
            }

            /* ================= HEADER RESMI ================= */
            .kp-header {
                position: relative;
                z-index: 2;
                background: linear-gradient(125deg, var(--kp-accent) 0%, var(--kp-accent) 52%, var(--kp-teal) 100%);
                color: #FFFFFF;
                padding: 4.8mm 7.5mm 4.6mm;
                display: flex;
                align-items: center;
                gap: 5mm;
                overflow: hidden;
                flex-shrink: 0;
            }
            /* Aksen lengkung dekoratif pada header */
            .kp-header::before {
                content: '';
                position: absolute;
                right: -14mm;
                top: -22mm;
                width: 82mm;
                height: 82mm;
                border-radius: 50%;
                background: radial-gradient(circle, rgba(255, 255, 255, 0.11) 0%, transparent 70%);
                pointer-events: none;
            }
            .kp-header-ribbon {
                height: 2mm;
                background: linear-gradient(90deg, var(--kp-gold) 0%, #BAE6FD 50%, var(--kp-gold) 100%);
                border-bottom: 0.35mm solid rgba(15, 23, 42, 0.14);
                position: relative;
                z-index: 2;
                flex-shrink: 0;
            }

            .kp-logo-box {
                width: 18.5mm;
                height: 18.5mm;
                border-radius: 4mm;
                background: #FFFFFF;
                padding: 1.8mm;
                display: flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
                box-shadow: 0 2mm 6mm rgba(15, 23, 42, 0.25);
                border: 0.5mm solid rgba(253, 230, 138, 0.85);
            }
            .kp-logo-box img {
                max-width: 100%;
                max-height: 100%;
                object-fit: contain;
            }

            .kp-hdr-text {
                flex: 1;
                min-width: 0;
            }
            .kp-hdr-kicker {
                display: inline-block;
                font-family: 'Outfit', sans-serif;
                font-size: 8.5pt;
                font-weight: 800;
                letter-spacing: 1.8px;
                text-transform: uppercase;
                color: #BAE6FD;
                margin-bottom: 0.7mm;
            }
            .kp-hdr-school {
                font-family: 'Outfit', sans-serif;
                font-size: 14.5pt;
                font-weight: 900;
                letter-spacing: 0.3px;
                text-transform: uppercase;
                line-height: 1.12;
                color: #FFFFFF;
            }
            .kp-hdr-sub {
                font-size: 7.4pt;
                color: rgba(255, 255, 255, 0.86);
                margin-top: 1mm;
                line-height: 1.3;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .kp-hdr-right {
                display: flex;
                flex-direction: column;
                align-items: flex-end;
                gap: 1.6mm;
                flex-shrink: 0;
            }
            .kp-tp-badge {
                padding: 1.3mm 3.8mm;
                border-radius: 99mm;
                background: rgba(82, 178, 220, 0.22);
                border: 0.35mm solid #BAE6FD;
                color: #E0F2FE;
                font-family: 'Outfit', sans-serif;
                font-size: 7.8pt;
                font-weight: 800;
                letter-spacing: 0.4px;
            }
            .kp-status-badge {
                display: inline-flex;
                align-items: center;
                gap: 1.4mm;
                padding: 1mm 3.2mm;
                border-radius: 99mm;
                background: rgba(255, 255, 255, 0.14);
                border: 0.3mm solid rgba(255, 255, 255, 0.32);
                color: #FFFFFF;
                font-size: 7pt;
                font-weight: 700;
                letter-spacing: 0.4px;
                text-transform: uppercase;
            }
            .kp-status-dot {
                width: 1.8mm;
                height: 1.8mm;
                border-radius: 50%;
                background: #34D399;
                display: inline-block;
            }

            /* ================= BODY 3 KOLOM PROPORSIONAL ================= */
            .kp-body {
                flex: 1;
                min-height: 0;
                padding: 5.5mm 7.5mm 4.5mm;
                display: grid;
                grid-template-columns: 45mm 1fr 53mm;
                gap: 6mm;
                align-items: center;
                position: relative;
                z-index: 2;
            }

            /* --- KOLOM 1: PAS FOTO 3x4 & STATUS KARTU --- */
            .kp-col-photo {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 2.8mm;
            }
            .kp-photo-frame {
                width: 42mm;
                height: 55mm;
                border-radius: 4mm;
                padding: 1.2mm;
                background: linear-gradient(145deg, var(--kp-gold) 0%, var(--kp-teal) 100%);
                box-shadow: 0 3.5mm 9mm rgba(15, 23, 42, 0.16);
            }
            .kp-photo-mat {
                width: 100%;
                height: 100%;
                border-radius: 3mm;
                padding: 1mm;
                background: #FFFFFF;
            }
            .kp-photo-inner {
                width: 100%;
                height: 100%;
                border-radius: 2.2mm;
                overflow: hidden;
                background: linear-gradient(180deg, #E2E8F0 0%, #F1F5F9 100%);
                display: flex;
                align-items: center;
                justify-content: center;
                font-family: 'Outfit', sans-serif;
                font-size: 28pt;
                font-weight: 900;
                color: var(--kp-accent);
            }
            .kp-photo-inner img {
                width: 100%;
                height: 100%;
                object-fit: cover;
                object-position: center top;
                display: block;
            }

            .kp-photo-meta {
                width: 42mm;
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 1.6mm;
            }
            .kp-kelas-pill {
                width: 100%;
                text-align: center;
                padding: 1.3mm 2.5mm;
                border-radius: 2.2mm;
                background: var(--kp-accent);
                color: #FFFFFF;
                font-family: 'Outfit', sans-serif;
                font-size: 8.2pt;
                font-weight: 800;
                letter-spacing: 0.4px;
                text-transform: uppercase;
            }
            .kp-chip-tag {
                width: 100%;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 1.5mm;
                padding: 1.1mm 2.5mm;
                border-radius: 2.2mm;
                font-size: 6.8pt;
                font-weight: 800;
                letter-spacing: 0.4px;
                text-transform: uppercase;
                background: #ECFDF5;
                color: #065F46;
                border: 0.3mm solid #6EE7B7;
            }
            .kp-chip-tag.qr {
                background: #F0F9FF;
                color: #075985;
                border-color: #7DD3FC;
            }

            /* --- KOLOM 2: IDENTITAS & BIODATA SISWA --- */
            .kp-col-info {
                min-width: 0;
                display: flex;
                flex-direction: column;
                justify-content: center;
                padding: 0 1mm;
            }
            .kp-name-label {
                font-size: 6.8pt;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 1.2px;
                color: var(--kp-teal);
                margin-bottom: 0.8mm;
            }
            .kp-name {
                font-family: 'Outfit', sans-serif;
                font-size: 16.5pt;
                font-weight: 900;
                color: var(--kp-accent);
                line-height: 1.14;
                text-transform: uppercase;
                word-break: break-word;
            }
            .kp-name-accent {
                width: 28mm;
                height: 1.1mm;
                border-radius: 99mm;
                background: linear-gradient(90deg, var(--kp-gold) 0%, var(--kp-teal) 100%);
                margin: 2.4mm 0 3.6mm;
            }

            .kp-bio-table {
                width: 100%;
                border-collapse: collapse;
            }
            .kp-bio-table td {
                padding: 1.9mm 0;
                font-size: 9pt;
                line-height: 1.32;
                vertical-align: top;
                border-bottom: 0.25mm solid rgba(148, 163, 184, 0.28);
            }
            .kp-bio-table tr:last-child td {
                border-bottom: none;
            }
            .kp-bio-table td.lbl {
                width: 34%;
                color: #475569;
                font-weight: 700;
                font-size: 8.4pt;
                padding-right: 1.5mm;
            }
            .kp-bio-table td.sep {
                width: 3.5mm;
                color: #94A3B8;
                font-weight: 700;
                text-align: center;
            }
            .kp-bio-table td.val {
                color: #0F172A;
                font-weight: 700;
            }
            .kp-bio-mono {
                font-family: 'Courier New', Consolas, monospace;
                font-weight: 800;
                letter-spacing: 0.4px;
            }
            .kp-bio-address {
                display: -webkit-box;
                -webkit-line-clamp: 2;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }
            .kp-id-pill {
                display: inline-block;
                padding: 0.6mm 2.2mm;
                border-radius: 1.8mm;
                background: rgba(13, 122, 135, 0.09);
                border: 0.25mm solid rgba(13, 122, 135, 0.25);
                color: var(--kp-teal);
                font-family: 'Courier New', Consolas, monospace;
                font-size: 8.2pt;
                font-weight: 800;
                letter-spacing: 0.5px;
            }

            /* --- KOLOM 3: PANEL VERIFIKASI DIGITAL (QR & BARCODE) --- */
            .kp-col-scan {
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: space-between;
                gap: 2.5mm;
                padding: 3.5mm 3.2mm 3mm;
                border-radius: 4mm;
                background: linear-gradient(180deg, #F8FAFC 0%, #F1F5F9 100%);
                border: 0.35mm solid #CBD5E1;
                box-shadow: inset 0 0.5mm 1.5mm rgba(255, 255, 255, 0.9);
            }
            .kp-scan-head {
                width: 100%;
                text-align: center;
                padding-bottom: 1.8mm;
                border-bottom: 0.25mm solid #E2E8F0;
            }
            .kp-scan-title {
                font-family: 'Outfit', sans-serif;
                font-size: 7.4pt;
                font-weight: 800;
                color: var(--kp-accent);
                text-transform: uppercase;
                letter-spacing: 0.7px;
            }
            .kp-scan-sub {
                font-size: 6.2pt;
                font-weight: 600;
                color: #64748B;
                margin-top: 0.4mm;
            }

            /* QR dengan sudut viewfinder modern */
            .kp-qr-wrap {
                position: relative;
                width: 37mm;
                height: 37mm;
                padding: 2mm;
                background: #FFFFFF;
                border-radius: 3mm;
                border: 0.3mm solid #CBD5E1;
                display: flex;
                align-items: center;
                justify-content: center;
                box-shadow: 0 1.5mm 4mm rgba(15, 23, 42, 0.06);
            }
            .kp-qr-wrap::before,
            .kp-qr-wrap::after {
                content: '';
                position: absolute;
                width: 4.5mm;
                height: 4.5mm;
                border-color: var(--kp-teal);
                border-style: solid;
                pointer-events: none;
            }
            .kp-qr-wrap::before {
                top: -0.5mm;
                left: -0.5mm;
                border-width: 0.7mm 0 0 0.7mm;
                border-top-left-radius: 3mm;
            }
            .kp-qr-wrap::after {
                bottom: -0.5mm;
                right: -0.5mm;
                border-width: 0 0.7mm 0.7mm 0;
                border-bottom-right-radius: 3mm;
            }
            .kp-qr-wrap img {
                width: 100%;
                height: 100%;
                display: block;
            }

            .kp-bar-wrap {
                width: 100%;
                background: #FFFFFF;
                padding: 1.8mm 2.2mm 1.4mm;
                border-radius: 2.5mm;
                border: 0.3mm solid #CBD5E1;
            }
            .kp-token-code {
                font-family: 'Courier New', Consolas, monospace;
                font-size: 7.2pt;
                font-weight: 800;
                color: var(--kp-accent);
                letter-spacing: 0.8px;
                text-align: center;
                margin-top: 1mm;
            }

            /* ================= FOOTER & TANDA TANGAN ================= */
            .kp-footer {
                position: relative;
                z-index: 2;
                padding: 3.2mm 7.5mm 3.4mm;
                border-top: 0.35mm solid #E2E8F0;
                background: linear-gradient(180deg, rgba(248, 250, 252, 0.75) 0%, #F1F5F9 100%);
                display: flex;
                align-items: flex-end;
                justify-content: space-between;
                gap: 8mm;
                flex-shrink: 0;
            }
            .kp-foot-left {
                flex: 1;
                max-width: 64%;
            }
            .kp-foot-heading {
                font-family: 'Outfit', sans-serif;
                font-size: 7.2pt;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 0.6px;
                color: var(--kp-accent);
                margin-bottom: 1mm;
            }
            .kp-foot-rules {
                list-style: none;
                font-size: 7pt;
                color: #475569;
                line-height: 1.42;
            }
            .kp-foot-rules li {
                position: relative;
                padding-left: 3.2mm;
            }
            .kp-foot-rules li::before {
                content: '•';
                position: absolute;
                left: 0.6mm;
                color: var(--kp-teal);
                font-weight: 900;
            }

            .kp-foot-ttd {
                min-width: 58mm;
                text-align: center;
                font-size: 7.6pt;
                color: #1E293B;
                line-height: 1.25;
            }
            .kp-ttd-role {
                font-weight: 600;
                color: #475569;
            }
            .kp-ttd-space {
                height: 11.5mm;
            }
            .kp-ttd-name {
                display: inline-block;
                font-family: 'Outfit', sans-serif;
                font-size: 8.6pt;
                font-weight: 800;
                color: var(--kp-accent);
                border-bottom: 0.35mm solid var(--kp-accent);
                padding-bottom: 0.4mm;
            }
            .kp-ttd-nip {
                font-size: 6.8pt;
                color: #64748B;
                margin-top: 0.6mm;
            }

            .kp-bottom-bar {
                height: 2.6mm;
                background: linear-gradient(90deg, var(--kp-accent) 0%, var(--kp-teal) 62%, var(--kp-gold) 100%);
                flex-shrink: 0;
            }

            @media print {
                body {
                    background: #FFFFFF;
                }
                .no-print {
                    display: none !important;
                }
                .b5-page {
                    margin: 0;
                    box-shadow: none;
                }
            }
        </style>
    </head>
    <body>
        <div class="no-print">
            <div class="no-print-info">
                <strong>Cetak Kartu Pelajar B5 Landscape — <?= siakad_e($sekolah['nama_sekolah']) ?></strong>
                <small>Ukuran Kertas: B5 Landscape (<?= $pw ?> × <?= $ph ?> mm) · Total <?= count($students) ?> Lembar · Pastikan opsi "Background graphics" aktif dan Margin "None" saat mencetak.</small>
            </div>
            <div class="no-print-actions">
                <a href="<?= BASE_URL ?>/dashboard/admin/kartu-pelajar" class="btn-back">Kembali</a>
                <button onclick="window.print()" class="btn-print">Cetak B5 Landscape / Simpan PDF</button>
            </div>
        </div>

        <?php foreach ($students as $sw):
            // Token QR & Barcode = Hash + Salt (NISN + NIS) — identik dengan Nomor Unik RFID!
            $cardToken = siakad_card_token($sw['nisn'] ?? '', $sw['nis'] ?? '');
            $qrUri     = !empty($cfg['show_qr']) ? siakad_render_qr_data_uri($cardToken) : '';
            $foto      = !empty($sw['foto']) ? ilmuna_resolve_media_url($sw['foto']) : '';
            $init      = strtoupper(mb_substr($sw['nama_lengkap'], 0, 2));
            $ttl       = trim(($sw['tempat_lahir'] ?: '-') . (!empty($sw['tanggal_lahir']) ? (', ' . siakad_tanggal_indo($sw['tanggal_lahir'])) : ''));
        ?>
        <section class="b5-page">
            <div class="kp-card">
                <img src="<?= siakad_e($gununganUrl) ?>" alt="" class="kp-watermark">

                <!-- HEADER RESMI -->
                <header class="kp-header">
                    <div class="kp-logo-box">
                        <img src="<?= siakad_e($logoUrl) ?>" alt="Logo Sekolah">
                    </div>
                    <div class="kp-hdr-text">
                        <div class="kp-hdr-kicker"><?= siakad_e($cfg['header_title'] ?: 'KARTU TANDA PELAJAR') ?></div>
                        <div class="kp-hdr-school"><?= siakad_e($sekolah['nama_sekolah']) ?></div>
                        <div class="kp-hdr-sub">
                            <?= !empty($sekolah['npsn']) ? ('NPSN: ' . siakad_e($sekolah['npsn']) . ' · ') : '' ?><?= siakad_e($sekolah['alamat'] ?: $cfg['header_subtitle']) ?>
                        </div>
                    </div>
                    <div class="kp-hdr-right">
                        <span class="kp-tp-badge">TP <?= siakad_e($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027') ?></span>
                        <span class="kp-status-badge"><span class="kp-status-dot"></span> Peserta Didik Aktif</span>
                    </div>
                </header>
                <div class="kp-header-ribbon"></div>

                <!-- BODY UTAMA -->
                <main class="kp-body">
                    <!-- KOLOM KIRI: PAS FOTO 3x4 -->
                    <div class="kp-col-photo">
                        <div class="kp-photo-frame">
                            <div class="kp-photo-mat">
                                <div class="kp-photo-inner">
                                    <?php if ($foto !== ''): ?>
                                        <img src="<?= siakad_e($foto) ?>" alt="Pas Foto" onerror="this.style.display='none';this.parentNode.textContent='<?= siakad_e($init) ?>';">
                                    <?php else: ?>
                                        <?= siakad_e($init) ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="kp-photo-meta">
                            <div class="kp-kelas-pill">Kelas <?= siakad_e($sw['nama_kelas'] ?: '-') ?></div>
                            <?php if (!empty($cfg['show_rfid_badge'])): ?>
                                <?php if (!empty($sw['rfid_uid'])): ?>
                                    <span class="kp-chip-tag">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M8 10h2v4H8z"/><path d="M14 9a3.5 3.5 0 0 1 0 6"/><path d="M17 7a6.5 6.5 0 0 1 0 10"/></svg>
                                        RFID + QR Smart Card
                                    </span>
                                <?php else: ?>
                                    <span class="kp-chip-tag qr">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM20 14v7M14 20h3"/></svg>
                                        QR Presensi Digital
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- KOLOM TENGAH: NAMA & BIODATA -->
                    <div class="kp-col-info">
                        <div class="kp-name-label">Nama Lengkap Peserta Didik</div>
                        <div class="kp-name"><?= siakad_e($sw['nama_lengkap']) ?></div>
                        <div class="kp-name-accent"></div>

                        <table class="kp-bio-table">
                            <?php if (!empty($cfg['show_nis'])): ?>
                                <tr>
                                    <td class="lbl">Nomor Induk Siswa (NIS)</td>
                                    <td class="sep">:</td>
                                    <td class="val kp-bio-mono"><?= siakad_e($sw['nis'] ?: '-') ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php if (!empty($cfg['show_nisn'])): ?>
                                <tr>
                                    <td class="lbl">NISN</td>
                                    <td class="sep">:</td>
                                    <td class="val kp-bio-mono"><?= siakad_e($sw['nisn'] ?: '-') ?></td>
                                </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="lbl">Tempat, Tgl Lahir</td>
                                <td class="sep">:</td>
                                <td class="val"><?= siakad_e($ttl) ?></td>
                            </tr>
                            <tr>
                                <td class="lbl">Alamat</td>
                                <td class="sep">:</td>
                                <td class="val"><div class="kp-bio-address"><?= siakad_e($sw['alamat'] ?: '-') ?></div></td>
                            </tr>
                            <tr>
                                <td class="lbl">ID Kartu Digital</td>
                                <td class="sep">:</td>
                                <td class="val"><span class="kp-id-pill"><?= siakad_e($cardToken) ?></span></td>
                            </tr>
                        </table>
                    </div>

                    <!-- KOLOM KANAN: QR CODE & BARCODE -->
                    <div class="kp-col-scan">
                        <div class="kp-scan-head">
                            <div class="kp-scan-title">Verifikasi Presensi</div>
                            <div class="kp-scan-sub">Scan pada Kiosk / RFID Reader</div>
                        </div>

                        <?php if ($qrUri !== ''): ?>
                            <div class="kp-qr-wrap">
                                <img src="<?= $qrUri ?>" alt="QR Hash Presensi">
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($cfg['show_barcode'])): ?>
                            <div class="kp-bar-wrap">
                                <?= siakad_render_barcode_svg($cardToken) ?>
                                <div class="kp-token-code"><?= siakad_e($cardToken) ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </main>

                <!-- FOOTER & PENGESAHAN KEPALA SEKOLAH -->
                <footer class="kp-footer">
                    <div class="kp-foot-left">
                        <div class="kp-foot-heading">Ketentuan Kartu Pelajar</div>
                        <ul class="kp-foot-rules">
                            <li>Kartu ini adalah identitas resmi peserta didik <?= siakad_e($sekolah['nama_sekolah']) ?> dan berlaku selama berstatus siswa aktif.</li>
                            <li>Token QR, Barcode, dan RFID terenkripsi Hash+Salt untuk presensi dan layanan akademik sekolah.</li>
                            <li>Apabila menemukan kartu ini, mohon mengembalikannya ke sekretariat sekolah.</li>
                        </ul>
                    </div>

                    <div class="kp-foot-ttd">
                        <div class="kp-ttd-role">Kepala Sekolah,</div>
                        <div class="kp-ttd-space"></div>
                        <div class="kp-ttd-name"><?= siakad_e($sekolah['nama_kepala_sekolah'] ?: 'Kepala Sekolah') ?></div>
                        <?php if (!empty($sekolah['nip_kepala_sekolah'])): ?>
                            <div class="kp-ttd-nip">NIP. <?= siakad_e($sekolah['nip_kepala_sekolah']) ?></div>
                        <?php endif; ?>
                    </div>
                </footer>
                <div class="kp-bottom-bar"></div>
            </div>
        </section>
        <?php endforeach; ?>
    </body>
    </html>
    <?php
    exit;
}

$pageTitle = 'Cetak Kartu Pelajar B5 Landscape';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group">
        <select name="id_kelas" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="0">Semua Kelas (<?= count($students) ?> Siswa)</option>
            <?php foreach ($kelasList as $k): ?>
                <option value="<?= (int)$k['id'] ?>" <?= $idKelasF === (int)$k['id'] ? 'selected' : '' ?>><?= siakad_e($k['nama_kelas']) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="siakad-badge info">Kertas B5 Landscape (<?= $pw ?> × <?= $ph ?> mm) · 1 Kartu = 1 Lembar · QR &amp; RFID Hash+Salt</span>
    </form>
    <div class="siakad-toolbar-group">
        <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/kartu-pelajar?print=1&id_kelas=<?= $idKelasF ?>" class="siakad-btn siakad-btn-primary siakad-btn-sm">
            <iconify-icon icon="solar:printer-bold" width="15"></iconify-icon> Cetak Massal B5 Landscape (<?= count($students) ?> Lembar)
        </a>
    </div>
</div>

<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr>
                    <th>Foto &amp; Siswa</th>
                    <th>NIS / NISN</th>
                    <th>Kelas</th>
                    <th>Token Kartu (Hash+Salt)</th>
                    <th>Status RFID</th>
                    <th style="text-align:right;">Cetak B5 Landscape</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($students as $sw):
                    $fotoThumb = !empty($sw['foto']) ? ilmuna_resolve_media_url($sw['foto']) : '';
                    $initThumb = strtoupper(mb_substr($sw['nama_lengkap'], 0, 2));
                    $cardTok   = siakad_card_token($sw['nisn'] ?? '', $sw['nis'] ?? '');
                ?>
                <tr>
                    <td>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <div style="width:36px;height:44px;border-radius:8px;overflow:hidden;border:1.5px solid #52B2DC;background:#F1F5F9;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:12px;color:#1D3B5E;flex-shrink:0;">
                                <?php if ($fotoThumb !== ''): ?>
                                    <img src="<?= siakad_e($fotoThumb) ?>" alt="" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;object-position:center top;" onerror="this.style.display='none';this.parentNode.textContent='<?= siakad_e($initThumb) ?>';">
                                <?php else: ?>
                                    <?= siakad_e($initThumb) ?>
                                <?php endif; ?>
                            </div>
                            <div>
                                <strong><?= siakad_e($sw['nama_lengkap']) ?></strong>
                                <div style="font-size:11px;color:#64748B;"><?= $fotoThumb !== '' ? 'Pas Foto dari Tabel Siswa Learn' : 'Inisial (Belum Upload Pas Foto di Learn)' ?></div>
                            </div>
                        </div>
                    </td>
                    <td style="font-family:monospace;font-size:12px;">
                        <strong><?= siakad_e($sw['nis']) ?></strong><br>
                        <small style="color:#64748B;"><?= siakad_e($sw['nisn']) ?></small>
                    </td>
                    <td><?= siakad_e($sw['nama_kelas'] ?: '-') ?></td>
                    <td>
                        <code style="font-size:11.5px;font-weight:800;color:#0D7A87;background:#F0F9FF;padding:3px 8px;border-radius:6px;"><?= siakad_e($cardTok) ?></code>
                    </td>
                    <td>
                        <?= !empty($sw['rfid_uid']) ? '<span class="siakad-badge success">RFID Aktif</span>' : '<span class="siakad-badge muted">QR / Barcode</span>' ?>
                    </td>
                    <td style="text-align:right;">
                        <a target="_blank" href="<?= BASE_URL ?>/dashboard/admin/kartu-pelajar?print=1&id_siswa=<?= (int)$sw['id'] ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">
                            <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> Cetak B5
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>