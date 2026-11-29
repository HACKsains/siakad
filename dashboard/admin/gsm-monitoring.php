<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — MONITORING MATRIKS 12 BULAN GSM, CASH & PAYMENT GATEWAY
 * ==============================================================================
 */
if (isset($_GET['export']) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/payment-gateway.php';
require_once BASE_PATH . '/includes/xlsx-engine.php';

requireRole(['bendahara']);

$pdo     = getDBConnection();
$user    = getCurrentUser();
$cycleInfo = siakad_gsm_ensure_cycle_and_bills($pdo);
$sekolah = siakad_get_sekolah($pdo);
$tpAktif = trim((string)($_GET['tp'] ?? $_POST['tp'] ?? ($cycleInfo['active_tp'] ?? $sekolah['tahun_pelajaran_aktif'] ?? '2026/2027')));
$months  = siakad_tahun_pelajaran_months($tpAktif);

// Daftar pilihan Tahun Pelajaran yang tersedia (termasuk TP berikutnya jika sudah ada rollover)
$tpOptions = $pdo->query("SELECT DISTINCT tahun_pelajaran FROM gsm_tagihan ORDER BY tahun_pelajaran DESC")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($tpAktif, $tpOptions, true)) array_unshift($tpOptions, $tpAktif);
$nextTpCandidate = siakad_next_tahun_pelajaran($cycleInfo['active_tp'] ?? $tpAktif);
if (!in_array($nextTpCandidate, $tpOptions, true)) $tpOptions[] = $nextTpCandidate;
rsort($tpOptions);

// ------------------------------------------------------------------------------
// EXPORT EXCEL (.XLSX) LUMINA GOLD MATRIKS GSM 12 BULAN
// ------------------------------------------------------------------------------
if (($_GET['export'] ?? '') === 'xlsx') {
    $idKelasF = (int)($_GET['id_kelas'] ?? 0);
    $sqlS = "SELECT s.id, s.nis, s.nama_lengkap, k.nama_kelas FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas WHERE s.status_siswa = 'Aktif'";
    $paramsS = [];
    if ($idKelasF > 0) { $sqlS .= " AND s.id_kelas = :ik"; $paramsS['ik'] = $idKelasF; }
    $sqlS .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
    $stS = $pdo->prepare($sqlS); $stS->execute($paramsS);
    $siswas = $stS->fetchAll(PDO::FETCH_ASSOC);

    $stT = $pdo->prepare("SELECT * FROM gsm_tagihan WHERE tahun_pelajaran = :tp");
    $stT->execute(['tp' => $tpAktif]);
    $tMap = [];
    foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tMap[(int)$t['id_siswa']][(int)$t['bulan_angka'] . '-' . (int)$t['tahun_tagihan']] = $t;
    }

    $headers = [
        ['label' => 'No', 'width' => 6, 'align' => 'center'],
        ['label' => 'NIS', 'width' => 14, 'align' => 'center'],
        ['label' => 'Nama Siswa', 'width' => 28, 'align' => 'left', 'bold' => true],
        ['label' => 'Kelas', 'width' => 16, 'align' => 'center'],
    ];
    foreach ($months as $m) {
        $headers[] = ['label' => $m['singkat'] . ' ' . substr((string)$m['tahun'], 2), 'width' => 12, 'align' => 'center'];
    }
    $headers[] = ['label' => 'Total Lunas (Rp)', 'width' => 18, 'type' => 'currency'];
    $headers[] = ['label' => 'Tunggakan (Rp)', 'width' => 18, 'type' => 'currency'];

    $rows = [];
    $sumLunas = 0; $sumTunggak = 0;
    foreach ($siswas as $idx => $sw) {
        $row = [$idx + 1, $sw['nis'], $sw['nama_lengkap'], $sw['nama_kelas'] ?: '-'];
        $lunasRp = 0; $tunggakRp = 0;
        foreach ($months as $m) {
            $k = $m['bulan'] . '-' . $m['tahun'];
            $t = $tMap[(int)$sw['id']][$k] ?? null;
            if (!$t) { $row[] = '-'; }
            elseif ($t['status'] === 'lunas') { $row[] = 'LUNAS'; $lunasRp += (float)$t['nominal_tagihan']; }
            elseif ($t['status'] === 'dibebaskan') { $row[] = 'BEBAS'; }
            elseif ($t['status'] === 'menunggu_verifikasi') { $row[] = 'PENDING'; $tunggakRp += (float)$t['nominal_tagihan']; }
            else { $row[] = (strtotime($t['jatuh_tempo']) < time() ? 'JT' : 'BELUM'); $tunggakRp += (float)$t['nominal_tagihan']; }
        }
        $row[] = $lunasRp;
        $row[] = $tunggakRp;
        $sumLunas += $lunasRp; $sumTunggak += $tunggakRp;
        $rows[] = $row;
    }

    siakad_export_xlsx([
        'filename'   => 'Matriks_GSM_' . str_replace('/', '-', $tpAktif) . '.xlsx',
        'sheet_name' => 'Matriks GSM',
        'title'      => 'MATRIKS MONITORING PEMBAYARAN GSM — ' . strtoupper($sekolah['nama_sekolah']),
        'subtitle'   => 'Tahun Pelajaran ' . $tpAktif . ' · Dicetak ' . date('d/m/Y H:i') . ' WIB',
        'headers'    => $headers,
        'rows'       => $rows,
        'summary_row' => ['label_col' => 2, 'label' => 'TOTAL KESELURUHAN', 'values' => [count($headers) - 2 => $sumLunas, count($headers) - 1 => $sumTunggak]],
    ]);
}

// ------------------------------------------------------------------------------
// AJAX HANDLERS (GENERATE TAGIHAN, BAYAR CASH, VERIFIKASI/TOLAK, REMINDER, LOAD)
// ------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!siakad_verify_csrf()) {
        siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    }
    $action = (string)$_POST['action'];

    // 1. Generate Tagihan Bulanan / 12 Bulan Otomatis (Anti-Duplikasi)
    if ($action === 'generate_tagihan') {
        $mode     = (string)($_POST['mode'] ?? 'single'); // single | full_year
        $tpGen    = trim((string)($_POST['tahun_pelajaran'] ?? $tpAktif));
        $blnPick  = (int)($_POST['bulan_angka'] ?? date('n'));
        $thnPick  = (int)($_POST['tahun_tagihan'] ?? date('Y'));
        $idKelasG = (int)($_POST['id_kelas'] ?? 0);

        $targetMonths = ($mode === 'full_year')
            ? siakad_tahun_pelajaran_months($tpGen)
            : [['bulan' => $blnPick, 'tahun' => $thnPick]];

        // Ambil aturan tarif aktif (umum + per kelas)
        $stTf = $pdo->prepare("SELECT * FROM gsm_tarif WHERE tahun_pelajaran = :tp AND is_active = 1");
        $stTf->execute(['tp' => $tpGen]);
        $tarifDefault = ['nominal_bulanan' => (float)siakad_get_setting($pdo, 'gsm_default_nominal', 50000), 'tanggal_jatuh_tempo' => (int)siakad_get_setting($pdo, 'gsm_due_day', 10)];
        $tarifByKelas = [];
        foreach ($stTf->fetchAll(PDO::FETCH_ASSOC) as $tf) {
            if (empty($tf['id_kelas'])) $tarifDefault = $tf;
            else $tarifByKelas[(int)$tf['id_kelas']] = $tf;
        }

        $sqlSw = "SELECT id, id_kelas, potongan_gsm_nominal FROM siakad_siswa WHERE status_siswa = 'Aktif'";
        $pSw = [];
        if ($idKelasG > 0) { $sqlSw .= " AND id_kelas = :ik"; $pSw['ik'] = $idKelasG; }
        $stSw = $pdo->prepare($sqlSw); $stSw->execute($pSw);
        $siswas = $stSw->fetchAll(PDO::FETCH_ASSOC);

        if (empty($siswas)) {
            siakad_json(['success' => false, 'message' => 'Belum ada siswa aktif. Silakan sinkronkan Master Data dari Ilmuna Learn terlebih dahulu.']);
        }

        $stIns = $pdo->prepare("
            INSERT IGNORE INTO gsm_tagihan
            (kode_tagihan, id_siswa, id_kelas, tahun_pelajaran, bulan_angka, tahun_tagihan, nominal_dasar, potongan, nominal_tagihan, jatuh_tempo, status, lunas_at)
            VALUES (:kode, :sid, :kid, :tp, :bln, :thn, :dasar, :pot, :net, :jt, :stt, :lat)
        ");

        $created = 0;
        foreach ($siswas as $sw) {
            $kid = !empty($sw['id_kelas']) ? (int)$sw['id_kelas'] : null;
            $tf  = ($kid && isset($tarifByKelas[$kid])) ? $tarifByKelas[$kid] : $tarifDefault;
            $dasar = (float)$tf['nominal_bulanan'];
            $pot   = min($dasar, max(0, (float)($sw['potongan_gsm_nominal'] ?? 0)));
            $net   = max(0, $dasar - $pot);
            $dueD  = max(1, min(28, (int)$tf['tanggal_jatuh_tempo']));

            foreach ($targetMonths as $m) {
                $b = (int)$m['bulan'];
                $y = (int)$m['tahun'];
                $jt = sprintf('%04d-%02d-%02d', $y, $b, $dueD);
                $kode = sprintf('TAG-%04d%02d-%d', $y, $b, (int)$sw['id']);
                $status = ($net <= 0) ? 'dibebaskan' : 'belum_bayar';
                $lunasAt = ($net <= 0) ? date('Y-m-d H:i:s') : null;
                $stIns->execute([
                    'kode' => $kode, 'sid' => (int)$sw['id'], 'kid' => $kid, 'tp' => $tpGen,
                    'bln' => $b, 'thn' => $y, 'dasar' => $dasar, 'pot' => $pot, 'net' => $net,
                    'jt' => $jt, 'stt' => $status, 'lat' => $lunasAt,
                ]);
                if ($stIns->rowCount() > 0) $created++;
            }
        }
        siakad_json(['success' => true, 'created' => $created, 'message' => "Berhasil menerbitkan {$created} tagihan GSM baru (anti-duplikasi aktif)."]);
    }

    // 2. Catat Pembayaran Cash / Tunai di Sekolah (Langsung Lunas + Mutasi + Gmail)
    if ($action === 'pay_cash') {
        $idTag = (int)($_POST['id_tagihan'] ?? 0);
        $cat   = trim((string)($_POST['catatan'] ?? 'Pembayaran tunai di sekolah'));
        $met   = trim((string)($_POST['metode_bayar'] ?? 'Tunai'));
        $res   = siakad_gsm_settle_payment($pdo, $idTag, [
            'metode_bayar'        => $met,
            'gateway_provider'    => $met === 'Tunai' ? 'cash' : 'manual',
            'verified_by_user_id' => $user['id'],
            'verified_by_name'    => $user['full_name'],
            'catatan'             => $cat,
            'send_email'          => true,
        ]);
        siakad_json($res);
    }

    // 3. Verifikasi / Setujui Pembayaran Pending (Manual Transfer / Gateway Check)
    if ($action === 'verify_payment') {
        $idPay = (int)($_POST['id_pembayaran'] ?? 0);
        $stP = $pdo->prepare("SELECT * FROM gsm_pembayaran WHERE id = :pid LIMIT 1");
        $stP->execute(['pid' => $idPay]);
        $pay = $stP->fetch(PDO::FETCH_ASSOC);
        if (!$pay) siakad_json(['success' => false, 'message' => 'Transaksi tidak ditemukan.']);
        $res = siakad_gsm_settle_payment($pdo, (int)$pay['id_tagihan'], [
            'id_pembayaran'       => $idPay,
            'metode_bayar'        => $pay['metode_bayar'],
            'gateway_provider'    => $pay['gateway_provider'] ?: 'manual',
            'verified_by_user_id' => $user['id'],
            'verified_by_name'    => $user['full_name'],
            'catatan'             => trim((string)($_POST['catatan'] ?? 'Diverifikasi oleh ' . $user['full_name'])),
            'send_email'          => true,
        ]);
        if (!empty($res['success'])) {
            $res['id_pembayaran'] = $idPay;
            $res['struk_url']     = BASE_URL . '/includes/gsm-kuitansi-pdf.php?id_pembayaran=' . $idPay . '&format=struk';
        }
        siakad_json($res);
    }

    // 4. Tolak Bukti Pembayaran Pending + Kirim Gmail Penolakan
    if ($action === 'reject_payment') {
        $idPay  = (int)($_POST['id_pembayaran'] ?? 0);
        $alasan = trim((string)($_POST['alasan'] ?? 'Bukti pembayaran tidak sesuai.'));
        $stP = $pdo->prepare("
            SELECT p.*, t.bulan_angka, t.tahun_tagihan, s.nama_lengkap, s.gmail AS siswa_gmail
            FROM gsm_pembayaran p
            JOIN gsm_tagihan t ON t.id = p.id_tagihan
            JOIN siakad_siswa s ON s.id = p.id_siswa
            WHERE p.id = :pid LIMIT 1
        ");
        $stP->execute(['pid' => $idPay]);
        $pay = $stP->fetch(PDO::FETCH_ASSOC);
        if (!$pay) siakad_json(['success' => false, 'message' => 'Transaksi tidak ditemukan.']);

        $pdo->prepare("UPDATE gsm_pembayaran SET status_verifikasi = 'rejected', catatan_verifikasi = :cat, verified_by_user_id = :vuid, verified_at = NOW() WHERE id = :pid")
            ->execute(['cat' => $alasan, 'vuid' => $user['id'], 'pid' => $idPay]);
        $pdo->prepare("UPDATE gsm_tagihan SET status = 'ditolak' WHERE id = :tid")
            ->execute(['tid' => (int)$pay['id_tagihan']]);

        $ortu = siakad_get_primary_ortu($pdo, (int)$pay['id_siswa']);
        $email = trim((string)($ortu['email_gmail'] ?? $pay['siswa_gmail'] ?? ''));
        if ($email !== '') {
            siakad_send_gsm_rejected_email($pdo, [
                'id_tagihan'    => (int)$pay['id_tagihan'],
                'id_pembayaran' => $idPay,
                'email_tujuan'  => $email,
                'nama_ortu'     => $ortu['nama_ayah'] ?? $ortu['nama_ibu'] ?? 'Orang Tua',
                'nama_siswa'    => $pay['nama_lengkap'],
                'bulan_label'   => siakad_bulan_indo((int)$pay['bulan_angka']) . ' ' . (int)$pay['tahun_tagihan'],
                'alasan'        => $alasan,
            ]);
        }
        siakad_json(['success' => true, 'message' => 'Pembayaran ditolak & pemberitahuan dikirim ke orang tua.']);
    }

    // 5. Kirim Ulang Pengingat Gmail untuk 1 Tagihan
    if ($action === 'send_reminder_one') {
        $idTag = (int)($_POST['id_tagihan'] ?? 0);
        $st = $pdo->prepare("
            SELECT t.*, s.nama_lengkap, s.gmail AS siswa_gmail, k.nama_kelas
            FROM gsm_tagihan t
            JOIN siakad_siswa s ON s.id = t.id_siswa
            LEFT JOIN siakad_kelas k ON k.id = t.id_kelas
            WHERE t.id = :tid LIMIT 1
        ");
        $st->execute(['tid' => $idTag]);
        $tag = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tag) siakad_json(['success' => false, 'message' => 'Tagihan tidak ditemukan.']);
        $ortu = siakad_get_primary_ortu($pdo, (int)$tag['id_siswa']);
        $email = trim((string)($ortu['email_gmail'] ?? $tag['siswa_gmail'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            siakad_json(['success' => false, 'message' => 'Orang tua / siswa ini belum memiliki alamat Gmail yang valid.']);
        }
        $nType = (strtotime($tag['jatuh_tempo']) < time()) ? 'reminder_overdue' : 'reminder_due';
        $res = siakad_send_gsm_reminder_email($pdo, $email, $ortu['nama_ayah'] ?? $ortu['nama_ibu'] ?? 'Orang Tua / Wali', [$tag], $nType);
        siakad_json($res);
    }

    // 6. Detail Transaksi Tagihan (untuk Modal)
    if ($action === 'get_tagihan_detail') {
        $idTag = (int)($_POST['id_tagihan'] ?? 0);
        $st = $pdo->prepare("
            SELECT t.*, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas
            FROM gsm_tagihan t
            JOIN siakad_siswa s ON s.id = t.id_siswa
            LEFT JOIN siakad_kelas k ON k.id = t.id_kelas
            WHERE t.id = :tid LIMIT 1
        ");
        $st->execute(['tid' => $idTag]);
        $tag = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tag) siakad_json(['success' => false, 'message' => 'Tagihan tidak ditemukan.']);
        $stP = $pdo->prepare("SELECT * FROM gsm_pembayaran WHERE id_tagihan = :tid ORDER BY id DESC");
        $stP->execute(['tid' => $idTag]);
        $tag['payments'] = $stP->fetchAll(PDO::FETCH_ASSOC);
        $tag['bulan_label'] = siakad_bulan_indo((int)$tag['bulan_angka']) . ' ' . (int)$tag['tahun_tagihan'];
        siakad_json(['success' => true, 'data' => $tag]);
    }

    siakad_json(['success' => false, 'message' => 'Aksi tidak valid.'], 400);
}

// Data Matriks 12 Bulan x Siswa
$idKelasF = (int)($_GET['id_kelas'] ?? 0);
$statusF  = trim((string)($_GET['status'] ?? ''));
$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);

$sqlS = "SELECT s.id, s.nis, s.nisn, s.nama_lengkap, s.potongan_gsm_nominal, k.nama_kelas
         FROM siakad_siswa s LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
         WHERE s.status_siswa = 'Aktif'";
$pS = [];
if ($idKelasF > 0) { $sqlS .= " AND s.id_kelas = :ik"; $pS['ik'] = $idKelasF; }
$sqlS .= " ORDER BY k.nama_kelas ASC, s.nama_lengkap ASC";
$stS = $pdo->prepare($sqlS); $stS->execute($pS);
$siswaList = $stS->fetchAll(PDO::FETCH_ASSOC);

$stT = $pdo->prepare("SELECT * FROM gsm_tagihan WHERE tahun_pelajaran = :tp");
$stT->execute(['tp' => $tpAktif]);
$tagMap = [];
$statCnt = ['lunas' => 0, 'pending' => 0, 'belum' => 0, 'jt' => 0, 'lunas_rp' => 0, 'tunggak_rp' => 0];
$todayTs = strtotime(date('Y-m-d'));
foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $t) {
    $tagMap[(int)$t['id_siswa']][(int)$t['bulan_angka'] . '-' . (int)$t['tahun_tagihan']] = $t;
    if ($t['status'] === 'lunas' || $t['status'] === 'dibebaskan') {
        $statCnt['lunas']++;
        $statCnt['lunas_rp'] += (float)$t['nominal_tagihan'];
    } elseif ($t['status'] === 'menunggu_verifikasi') {
        $statCnt['pending']++;
        $statCnt['tunggak_rp'] += (float)$t['nominal_tagihan'];
    } else {
        if (strtotime($t['jatuh_tempo']) < $todayTs) $statCnt['jt']++;
        else $statCnt['belum']++;
        $statCnt['tunggak_rp'] += (float)$t['nominal_tagihan'];
    }
}

// Antrean Pengajuan Cash / Tunai & Transfer Manual (Payment Gateway otomatis tidak ditampilkan)
$pendingPayments = $pdo->query("
    SELECT p.*, t.bulan_angka, t.tahun_tagihan, s.nama_lengkap, s.nis, k.nama_kelas
    FROM gsm_pembayaran p
    JOIN gsm_tagihan t ON t.id = p.id_tagihan
    JOIN siakad_siswa s ON s.id = p.id_siswa
    LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
    WHERE p.status_verifikasi = 'pending'
      AND (p.gateway_provider IS NULL OR p.gateway_provider IN ('', 'cash', 'manual'))
    ORDER BY p.created_at DESC LIMIT 30
")->fetchAll(PDO::FETCH_ASSOC);

$extraCss = "
.gsm-cell-btn {
    display: inline-flex; flex-direction: column; align-items: center; justify-content: center;
    min-width: 62px; padding: 5px 7px; border-radius: 10px; border: 1.5px solid transparent;
    font-size: 10px; font-weight: 800; cursor: pointer; transition: transform 0.15s ease, box-shadow 0.15s ease;
    font-family: inherit;
}
.gsm-cell-btn:hover { transform: scale(1.06); box-shadow: 0 4px 10px rgba(29, 59, 94, 0.16); }
.gsm-cell-btn.lunas { background: #059669; color: #FFFFFF; border-color: #047857; box-shadow: 0 2px 6px rgba(5, 150, 105, 0.28); }
.gsm-cell-btn.dibebaskan { background: #0D7A87; color: #FFFFFF; border-color: #0F766E; }
.gsm-cell-btn.pending { background: #0284C7; color: #FFFFFF; border-color: #0369A1; box-shadow: 0 2px 6px rgba(2, 132, 199, 0.28); }
.gsm-cell-btn.jt { background: #DC2626; color: #FFFFFF; border-color: #B91C1C; box-shadow: 0 2px 6px rgba(220, 38, 38, 0.35); }
.gsm-cell-btn.belum { background: #F1F5F9; color: #1D3B5E; border-color: #CBD5E1; }
.gsm-legend-bar {
    display: flex; flex-wrap: wrap; gap: 14px; align-items: center;
    padding: 10px 16px; background: #F8FAFC; border: 1px solid #E2E8F0;
    border-radius: 12px; font-size: 11.5px; font-weight: 700; color: #1D3B5E; margin-bottom: 14px;
}
.gsm-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 5px; }
";
$pageTitle = 'Monitoring & Tagihan GSM';
require_once BASE_PATH . '/includes/header.php';
?>

<!-- Filter & Action Toolbar -->
<div class="siakad-toolbar">
    <div class="siakad-toolbar-group">
        <select id="filterTp" class="siakad-select" onchange="applyGsmFilter()">
            <?php foreach ($tpOptions as $tpOpt): ?>
                <option value="<?= siakad_e($tpOpt) ?>" <?= $tpOpt === $tpAktif ? 'selected' : '' ?>>TP <?= siakad_e($tpOpt) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="filterKelas" class="siakad-select" onchange="applyGsmFilter()">
            <option value="0">Semua Kelas</option>
            <?php foreach ($kelasList as $k): ?>
                <option value="<?= (int)$k['id'] ?>" <?= $idKelasF === (int)$k['id'] ? 'selected' : '' ?>><?= siakad_e($k['nama_kelas']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" id="searchSiswaGsm" class="siakad-input" placeholder="Cari nama / NIS siswa..." oninput="filterGsmRows()">
    </div>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openIlmunaModal('modalGenerate')">
            <iconify-icon icon="solar:magic-stick-3-bold" width="15"></iconify-icon> Generate Tagihan
        </button>
        <a href="<?= BASE_URL ?>/dashboard/admin/gsm-monitoring?export=xlsx&tp=<?= urlencode($tpAktif) ?>&id_kelas=<?= $idKelasF ?>" class="siakad-btn siakad-btn-emerald siakad-btn-sm">
            <iconify-icon icon="solar:file-download-bold" width="15"></iconify-icon> Ekspor Excel (.xlsx)
        </a>
        <a href="<?= BASE_URL ?>/dashboard/admin/gsm-mutasi" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:bill-list-bold" width="15"></iconify-icon> Buku Mutasi Kas
        </a>
    </div>
</div>

<?php if (!empty($pendingPayments)): ?>
<!-- Antrean Pengajuan Cash / Tunai, Transfer Manual & Pending Gateway -->
<div class="siakad-card" style="margin-bottom:16px;border-left:4px solid var(--lumina-gold);">
    <strong style="font-family:Outfit,sans-serif;font-size:14.5px;color:#92400E;display:flex;align-items:center;gap:8px;margin-bottom:10px;">
        <iconify-icon icon="solar:clock-circle-bold" width="18"></iconify-icon>
        Daftar Pengajuan Cash / Tunai &amp; Verifikasi Pembayaran (<?= count($pendingPayments) ?>)
    </strong>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead><tr><th>Kode</th><th>Siswa</th><th>Bulan</th><th>Metode &amp; Pembayar</th><th>Nominal</th><th style="text-align:right;">Aksi</th></tr></thead>
            <tbody>
                <?php foreach ($pendingPayments as $pp):
                    $isCashReq = (strtolower((string)$pp['gateway_provider']) === 'cash' || stripos((string)$pp['metode_bayar'], 'tunai') !== false);
                ?>
                <tr>
                    <td style="font-family:monospace;font-size:11.5px;font-weight:700;"><?= siakad_e($pp['kode_transaksi']) ?><br><small style="color:#64748B;font-weight:400;"><?= date('d/m/Y H:i', strtotime($pp['tanggal_bayar'])) ?></small></td>
                    <td><strong><?= siakad_e($pp['nama_lengkap']) ?></strong> <small style="color:#64748B;">(<?= siakad_e($pp['nama_kelas'] ?: '-') ?>)</small></td>
                    <td><?= siakad_bulan_singkat((int)$pp['bulan_angka']) . ' ' . (int)$pp['tahun_tagihan'] ?></td>
                    <td>
                        <span class="siakad-badge <?= $isCashReq ? 'info' : 'warning' ?>"><?= $isCashReq ? 'CASH / TUNAI' : siakad_e($pp['metode_bayar']) ?> <?= !$isCashReq && $pp['gateway_provider'] ? '(' . strtoupper(siakad_e($pp['gateway_provider'])) . ')' : '' ?></span>
                        <?php if (!empty($pp['nama_pengirim']) || !empty($pp['bank_asal'])): ?>
                            <div style="font-size:11px;color:#475569;margin-top:3px;"><?= siakad_e($pp['nama_pengirim'] ?: '-') ?><?= !empty($pp['bank_asal']) ? ' · ' . siakad_e($pp['bank_asal']) : '' ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="font-weight:800;"><?= siakad_format_rupiah($pp['nominal_bayar']) ?></td>
                    <td style="text-align:right;white-space:nowrap;">
                        <?php if (!empty($pp['bukti_file'])): ?>
                            <a href="<?= BASE_URL . '/' . ltrim(siakad_e($pp['bukti_file']), '/') ?>" target="_blank" class="siakad-btn siakad-btn-outline siakad-btn-sm">Lihat Bukti</a>
                        <?php endif; ?>
                        <button type="button" class="siakad-btn siakad-btn-emerald siakad-btn-sm" onclick="verifyPending(<?= (int)$pp['id'] ?>, <?= $isCashReq ? 'true' : 'false' ?>)"><?= $isCashReq ? 'Konfirmasi Terima Cash' : 'Setujui &amp; Lunaskan' ?></button>
                        <button type="button" class="siakad-btn siakad-btn-danger siakad-btn-sm" onclick="rejectPending(<?= (int)$pp['id'] ?>)">Tolak</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Legenda Warna Status Tagihan GSM -->
<div class="gsm-legend-bar">
    <span><span class="gsm-dot" style="background:#059669;"></span> <strong>LUNAS (Hijau)</strong> : Sudah Dibayar &amp; Terverifikasi</span>
    <span><span class="gsm-dot" style="background:#DC2626;"></span> <strong>TELAT / JT (Merah)</strong> : Melewati Jatuh Tempo</span>
    <span><span class="gsm-dot" style="background:#0284C7;"></span> <strong>PROSES (Biru)</strong> : Menunggu Verifikasi / Gateway</span>
    <span><span class="gsm-dot" style="background:#0D7A87;"></span> <strong>BEBAS (Teal)</strong> : Beasiswa 100%</span>
    <span><span class="gsm-dot" style="background:#CBD5E1;"></span> <strong>BELUM (Abu)</strong> : Belum Jatuh Tempo</span>
</div>

<!-- Matriks 12 Bulan x Siswa -->
<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table" id="tblMatriksGsm">
            <thead>
                <tr>
                    <th style="position:sticky;left:0;background:#F8FAFC;z-index:2;min-width:190px;">Siswa / Kelas</th>
                    <?php foreach ($months as $m): ?>
                        <th style="text-align:center;"><?= siakad_e($m['singkat']) ?><br><span style="font-size:9.5px;color:#64748B;"><?= $m['tahun'] ?></span></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($siswaList)): ?>
                    <tr><td colspan="13" style="text-align:center;padding:30px;color:var(--lumina-text-muted);">Belum ada data siswa. Silakan klik <strong>Sinkron Master LMS</strong> terlebih dahulu.</td></tr>
                <?php else: foreach ($siswaList as $sw): ?>
                <tr data-search="<?= siakad_e(strtolower($sw['nama_lengkap'] . ' ' . $sw['nis'] . ' ' . ($sw['nama_kelas'] ?? ''))) ?>">
                    <td style="position:sticky;left:0;background:#FFFFFF;z-index:1;border-right:1px solid #F1F5F9;">
                        <div style="font-weight:700;color:var(--lumina-navy);"><?= siakad_e($sw['nama_lengkap']) ?></div>
                        <small style="color:var(--lumina-text-muted);"><?= siakad_e($sw['nama_kelas'] ?: '-') ?> · <?= siakad_e($sw['nis']) ?></small>
                    </td>
                    <?php foreach ($months as $m):
                        $t = $tagMap[(int)$sw['id']][$m['bulan'] . '-' . $m['tahun']] ?? null;
                    ?>
                    <td style="text-align:center;padding:6px 4px;">
                        <?php if (!$t): ?>
                            <span style="color:#CBD5E1;font-size:11px;">—</span>
                        <?php else:
                            $st = $t['status'];
                            $isJt = ($st === 'belum_bayar' || $st === 'ditolak') && (strtotime($t['jatuh_tempo']) < $todayTs);
                            $cls = ($st === 'lunas') ? 'lunas' : (($st === 'dibebaskan') ? 'dibebaskan' : (($st === 'menunggu_verifikasi') ? 'pending' : ($isJt ? 'jt' : 'belum')));
                            $lbl = ($st === 'lunas') ? 'LUNAS' : (($st === 'dibebaskan') ? 'BEBAS' : (($st === 'menunggu_verifikasi') ? 'PROSES' : ($isJt ? 'TELAT' : 'BELUM')));
                        ?>
                            <button type="button" class="gsm-cell-btn <?= $cls ?>" onclick="openTagihanModal(<?= (int)$t['id'] ?>)" title="Klik untuk Catat Bayar / Kuitansi / Pengingat">
                                <span><?= $lbl ?></span>
                                <span style="font-size:9px;font-weight:600;opacity:0.85;"><?= number_format((float)$t['nominal_tagihan'] / 1000, 0) ?>rb</span>
                            </button>
                        <?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL GENERATE TAGIHAN -->
<div class="ilm-modal-backdrop" id="modalGenerate">
    <div class="ilm-modal-dialog" style="max-width:500px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:magic-stick-3-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Generate Tagihan GSM</h3>
                    <p class="ilm-modal-header__subtitle">Anti-duplikasi otomatis &amp; terapkan potongan beasiswa siswa</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalGenerate')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitGenerate(event)">
            <div class="ilm-modal-body">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group full">
                        <label>Mode Generate</label>
                        <select name="mode" id="genMode" class="siakad-select" onchange="document.getElementById('genSingleWrap').style.display = this.value === 'single' ? 'contents' : 'none'">
                            <option value="full_year">Sekaligus 1 Tahun Pelajaran (12 Bulan: Jul–Jun)</option>
                            <option value="single">1 Bulan Tertentu Saja</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Tahun Pelajaran</label>
                        <input type="text" name="tahun_pelajaran" class="siakad-input" value="<?= siakad_e($tpAktif) ?>" required>
                    </div>
                    <div class="siakad-form-group">
                        <label>Target Kelas</label>
                        <select name="id_kelas" class="siakad-select">
                            <option value="0">Semua Kelas Aktif</option>
                            <?php foreach ($kelasList as $k): ?>
                                <option value="<?= (int)$k['id'] ?>"><?= siakad_e($k['nama_kelas']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="genSingleWrap" style="display:none;">
                        <div class="siakad-form-group">
                            <label>Bulan</label>
                            <select name="bulan_angka" class="siakad-select">
                                <?php for ($b = 1; $b <= 12; $b++): ?>
                                    <option value="<?= $b ?>" <?= $b === (int)date('n') ? 'selected' : '' ?>><?= siakad_bulan_indo($b) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="siakad-form-group">
                            <label>Tahun Kalender</label>
                            <input type="number" name="tahun_tagihan" class="siakad-input" value="<?= (int)date('Y') ?>">
                        </div>
                    </div>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalGenerate')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:magic-stick-3-bold"></iconify-icon> Terbitkan Tagihan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL DETAIL & CATAT BAYAR CASH / KUITANSI -->
<div class="ilm-modal-backdrop" id="modalTagihan">
    <div class="ilm-modal-dialog" style="max-width:560px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:wallet-money-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title" id="mtTitle">Detail Tagihan GSM</h3>
                    <p class="ilm-modal-header__subtitle" id="mtSub">-</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalTagihan')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <div class="ilm-modal-body" id="mtBody">Memuat...</div>
        <div class="ilm-modal-footer" id="mtFoot"></div>
    </div>
</div>

<script>
function applyGsmFilter() {
    const ik = document.getElementById('filterKelas').value;
    const tpEl = document.getElementById('filterTp');
    const tp = tpEl ? tpEl.value : '<?= siakad_e($tpAktif) ?>';
    siakadLazyLoad('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring?tp=' + encodeURIComponent(tp) + '&id_kelas=' + encodeURIComponent(ik), { preserveScroll: true });
}
function filterGsmRows() {
    const q = (document.getElementById('searchSiswaGsm').value || '').toLowerCase();
    document.querySelectorAll('#tblMatriksGsm tbody tr').forEach(tr => {
        if (!tr.dataset.search) return;
        tr.style.display = tr.dataset.search.includes(q) ? '' : 'none';
    });
}
async function submitGenerate(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'generate_tagihan'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Berhasil', res.message); closeIlmunaModal('modalGenerate'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
async function openTagihanModal(idTag) {
    openIlmunaModal('modalTagihan');
    document.getElementById('mtBody').innerHTML = '<p style="text-align:center;padding:20px;">Memuat rincian tagihan...</p>';
    document.getElementById('mtFoot').innerHTML = '';
    const fd = new FormData();
    fd.append('action', 'get_tagihan_detail'); fd.append('id_tagihan', idTag); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (!res.success) { document.getElementById('mtBody').innerHTML = '<p style="color:#DC2626;">' + Ilmuna.escape(res.message) + '</p>'; return; }
    const d = res.data;
    document.getElementById('mtTitle').textContent = d.nama_lengkap;
    document.getElementById('mtSub').textContent   = (d.nama_kelas || '-') + ' · ' + d.bulan_label + ' (' + d.kode_tagihan + ')';

    let html = `
        <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:14px;padding:14px;margin-bottom:14px;font-size:13px;">
            <div style="display:flex;justify-content:space-between;padding:4px 0;"><span>Nominal Dasar</span><strong>${siakadRupiah(d.nominal_dasar)}</strong></div>
            <div style="display:flex;justify-content:space-between;padding:4px 0;"><span>Potongan Beasiswa</span><strong style="color:#059669;">-${siakadRupiah(d.potongan)}</strong></div>
            <div style="display:flex;justify-content:space-between;padding:6px 0;border-top:1px dashed #CBD5E1;margin-top:4px;font-size:15px;">
                <strong>Total Tagihan</strong><strong style="color:#1D3B5E;">${siakadRupiah(d.nominal_tagihan)}</strong>
            </div>
            <div style="display:flex;justify-content:space-between;padding:4px 0;"><span>Jatuh Tempo</span><span>${Ilmuna.escape(d.jatuh_tempo)}</span></div>
            <div style="display:flex;justify-content:space-between;padding:4px 0;"><span>Status</span><strong style="text-transform:uppercase;">${Ilmuna.escape(d.status)}</strong></div>
        </div>
    `;

    if (d.status !== 'lunas' && d.status !== 'dibebaskan') {
        html += `
            <form id="formBayarCash" onsubmit="submitBayarCash(event, ${d.id})" style="border-top:1px solid #E2E8F0;padding-top:12px;">
                <div class="siakad-form-grid">
                    <div class="siakad-form-group">
                        <label>Metode Penerimaan</label>
                        <select name="metode_bayar" class="siakad-select">
                            <option value="Tunai">Cash / Tunai di Sekolah</option>
                            <option value="Transfer Bank">Transfer Bank Langsung</option>
                            <option value="QRIS">QRIS Sekolah</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Catatan Bendahara</label>
                        <input type="text" name="catatan" class="siakad-input" value="Diterima tunai di sekolah">
                    </div>
                </div>
                <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" class="siakad-btn siakad-btn-emerald" style="flex:1;">
                        <iconify-icon icon="solar:check-circle-bold" width="16"></iconify-icon> Catat Bayar Lunas (+ Kirim Gmail)
                    </button>
                    <button type="button" class="siakad-btn siakad-btn-gold" onclick="sendReminderOne(${d.id})">
                        <iconify-icon icon="solar:letter-bold" width="16"></iconify-icon> Kirim Pengingat Gmail
                    </button>
                </div>
            </form>
        `;
    } else {
        html += `<div style="text-align:center;padding:10px;background:#D1FAE5;color:#065F46;border-radius:12px;font-weight:700;">Tagihan sudah LUNAS pada ${Ilmuna.escape(d.lunas_at || '-')}</div>`;
    }

    document.getElementById('mtBody').innerHTML = html;
    let foot = `<button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalTagihan')">Tutup</button>`;
    if (d.status === 'lunas') {
        foot += `<a target="_blank" href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_tagihan=${d.id}" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:printer-bold"></iconify-icon> Cetak Kuitansi PDF</a>`;
    }
    document.getElementById('mtFoot').innerHTML = foot;
}
async function submitBayarCash(e, idTag) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'pay_cash'); fd.append('id_tagihan', idTag); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (res.success) {
        Ilmuna.success('Lunas & Tercatat', res.message + (res.mail_sent ? ' · Kuitansi & bukti mutasi PDF terkirim ke Gmail Ortu.' : ''));
        closeIlmunaModal('modalTagihan');
        await siakadRefreshView();
    } else Ilmuna.error('Gagal', res.message);
}
async function sendReminderOne(idTag) {
    Ilmuna.toast('info', 'Mengirim Pengingat', 'Mengirim email pengingat GSM ke Gmail orang tua...');
    const fd = new FormData();
    fd.append('action', 'send_reminder_one'); fd.append('id_tagihan', idTag); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (res.success) Ilmuna.success('Pengingat Terkirim', res.message);
    else Ilmuna.error('Gagal Kirim', res.message);
}
async function verifyPending(idPay, isCash = false) {
    const title = isCash ? 'Konfirmasi Terima Pembayaran Cash?' : 'Setujui Pembayaran Ini?';
    const ok = await Ilmuna.confirm('success', title, 'Status tagihan akan berubah menjadi LUNAS, saldo mutasi kas bertambah, struk siap dicetak, serta mutasi & kwitansi PDF dikirim ke Gmail orang tua.');
    if (!ok) return;
    const fd = new FormData();
    fd.append('action', 'verify_payment'); fd.append('id_pembayaran', idPay); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (res.success) {
        if (res.struk_url) {
            const cetak = await Ilmuna.confirm('success', 'Pembayaran Lunas & Terkirim ke Gmail!', (res.message || '') + ' Cetak struk pembayaran sekarang?');
            if (cetak) window.open(res.struk_url, '_blank');
        } else {
            Ilmuna.success('Terverifikasi', res.message);
        }
        await siakadRefreshView();
    } else {
        Ilmuna.error('Gagal', res.message);
    }
}
async function rejectPending(idPay) {
    const ok = await Ilmuna.confirm('error', 'Tolak Pembayaran Pending?', 'Tagihan akan dikembalikan ke status Ditolak dan orang tua akan menerima notifikasi email.');
    if (!ok) return;
    const fd = new FormData();
    fd.append('action', 'reject_payment'); fd.append('id_pembayaran', idPay); fd.append('alasan', 'Bukti transfer / transaksi belum terbaca di rekening sekolah.'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-monitoring', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.warning('Ditolak', res.message); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
