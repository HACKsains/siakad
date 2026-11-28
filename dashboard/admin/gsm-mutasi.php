<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — BUKU MUTASI & KAS GSM BULANAN (TABEL DEBIT / KREDIT / SALDO)
 * ==============================================================================
 * - Murni tabel akuntansi per bulan (tanpa kartu statistik atas)
 * - Urutan kronologis ke bawah (transaksi masuk/keluar terbaru selalu di paling bawah)
 * - Kalkulasi per bulan: Saldo Awal Bulan, Debit (Masuk), Kredit (Keluar), Saldo Total
 * ==============================================================================
 */
if (isset($_GET['export']) && !defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL')) {
    define('ILMUNA_SKIP_GD_WAF_INTERSTITIAL', true);
}

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once BASE_PATH . '/includes/xlsx-engine.php';

requireRole(['admin', 'bendahara']);

$pdo     = getDBConnection();
$user    = getCurrentUser();
$sekolah = siakad_get_sekolah($pdo);

// AJAX Catat Pengeluaran / Pemasukan / Koreksi Kas GSM
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_mutasi') {
    if (!siakad_verify_csrf()) siakad_json(['success' => false, 'message' => 'Token CSRF tidak valid.'], 403);
    $jenis = in_array($_POST['jenis'] ?? '', ['masuk', 'keluar', 'koreksi'], true) ? $_POST['jenis'] : 'keluar';
    $nom   = max(1, (float)($_POST['nominal'] ?? 0));
    $ket   = trim((string)($_POST['keterangan'] ?? ''));
    if ($ket === '') siakad_json(['success' => false, 'message' => 'Keterangan mutasi wajib diisi.']);

    $pdo->beginTransaction();
    try {
        $lastSaldo = (float)$pdo->query("SELECT COALESCE(saldo_setelah, 0) FROM gsm_mutasi_kas ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetchColumn();
        $saldoBaru = ($jenis === 'keluar') ? ($lastSaldo - $nom) : ($lastSaldo + $nom);
        $kode = 'GSM-KAS-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        $st = $pdo->prepare("
            INSERT INTO gsm_mutasi_kas (kode_mutasi, jenis, nominal, saldo_setelah, keterangan, dicatat_oleh, tanggal_mutasi)
            VALUES (:kd, :jn, :nm, :sl, :kt, :ol, NOW())
        ");
        $st->execute(['kd' => $kode, 'jn' => $jenis, 'nm' => $nom, 'sl' => $saldoBaru, 'kt' => $ket, 'ol' => $user['full_name']]);
        $pdo->commit();
        siakad_json(['success' => true, 'message' => 'Mutasi kas berhasil ditambahkan ke baris paling bawah (' . $kode . ').']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        siakad_json(['success' => false, 'message' => $e->getMessage()]);
    }
}

$bulanPick = max(1, min(12, (int)($_GET['bulan'] ?? date('n'))));
$tahunPick = max(2020, min(2100, (int)($_GET['tahun'] ?? date('Y'))));
$jenisF    = trim((string)($_GET['jenis'] ?? ''));

$awalBulanStr  = sprintf('%04d-%02d-01 00:00:00', $tahunPick, $bulanPick);
$akhirBulanStr = date('Y-m-t 23:59:59', strtotime(sprintf('%04d-%02d-01', $tahunPick, $bulanPick)));
$periodeLabel  = siakad_bulan_indo($bulanPick) . ' ' . $tahunPick;

// Hitung Saldo Awal Bulan (akumulasi seluruh mutasi sebelum tanggal 1 bulan terpilih)
$stAwal = $pdo->prepare("
    SELECT COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN -nominal ELSE nominal END), 0)
    FROM gsm_mutasi_kas
    WHERE tanggal_mutasi < :awal
");
$stAwal->execute(['awal' => $awalBulanStr]);
$saldoAwalBulan = (float)$stAwal->fetchColumn();

// Ambil seluruh mutasi bulan terpilih secara KRONOLOGIS KE BAWAH (terbaru di paling bawah)
$where  = ["m.tanggal_mutasi BETWEEN :d1 AND :d2"];
$params = ['d1' => $awalBulanStr, 'd2' => $akhirBulanStr];
if (in_array($jenisF, ['masuk', 'keluar', 'koreksi'], true)) {
    $where[] = "m.jenis = :jn";
    $params['jn'] = $jenisF;
}
$whereSql = implode(' AND ', $where);

$st = $pdo->prepare("
    SELECT m.*, p.metode_bayar, p.gateway_provider
    FROM gsm_mutasi_kas m
    LEFT JOIN gsm_pembayaran p ON p.id = m.id_pembayaran
    WHERE {$whereSql}
    ORDER BY m.tanggal_mutasi ASC, m.id ASC
");
$st->execute($params);
$rawList = $st->fetchAll(PDO::FETCH_ASSOC);

$runningSaldo = $saldoAwalBulan;
$totalDebit   = 0.0;
$totalKredit  = 0.0;
$mutasiRows   = [];

foreach ($rawList as $m) {
    $nom = (float)$m['nominal'];
    $isKeluar = ($m['jenis'] === 'keluar');
    $debit  = $isKeluar ? 0.0 : $nom;
    $kredit = $isKeluar ? $nom : 0.0;
    $runningSaldo += ($debit - $kredit);
    $totalDebit   += $debit;
    $totalKredit  += $kredit;

    $m['debit_rp']        = $debit;
    $m['kredit_rp']       = $kredit;
    $m['saldo_berjalan']  = $runningSaldo;
    $mutasiRows[]         = $m;
}
$saldoAkhirBulan = $runningSaldo;

// Export Excel (.xlsx) Format Buku Kas Bulanan Debit / Kredit / Saldo
if (($_GET['export'] ?? '') === 'xlsx') {
    $rows = [];
    $rows[] = [
        '-',
        sprintf('01/%02d/%04d 00:00', $bulanPick, $tahunPick),
        'SALDO-AWAL',
        'SALDO AWAL',
        '-',
        'Saldo Awal Bulan ' . $periodeLabel,
        'Sistem',
        0,
        0,
        $saldoAwalBulan,
    ];
    foreach ($mutasiRows as $idx => $m) {
        $rows[] = [
            $idx + 1,
            date('d/m/Y H:i', strtotime($m['tanggal_mutasi'])),
            $m['kode_mutasi'],
            strtoupper($m['jenis']),
            $m['metode_bayar'] ?: 'Kas Manual',
            $m['keterangan'],
            $m['dicatat_oleh'] ?: '-',
            (float)$m['debit_rp'],
            (float)$m['kredit_rp'],
            (float)$m['saldo_berjalan'],
        ];
    }
    siakad_export_xlsx([
        'filename'   => 'Buku_Mutasi_Kas_GSM_' . sprintf('%04d_%02d', $tahunPick, $bulanPick) . '.xlsx',
        'sheet_name' => 'Buku Kas ' . siakad_bulan_singkat($bulanPick) . ' ' . $tahunPick,
        'title'      => 'BUKU MUTASI & KAS GSM — ' . strtoupper($sekolah['nama_sekolah']),
        'subtitle'   => 'Periode Bulan ' . $periodeLabel,
        'headers'    => [
            ['label' => 'No', 'width' => 6, 'align' => 'center'],
            ['label' => 'Tanggal & Jam', 'width' => 18, 'align' => 'center'],
            ['label' => 'Kode Mutasi', 'width' => 22, 'align' => 'center', 'bold' => true],
            ['label' => 'Jenis', 'width' => 10, 'align' => 'center'],
            ['label' => 'Metode', 'width' => 16, 'align' => 'center'],
            ['label' => 'Uraian / Keterangan', 'width' => 42, 'align' => 'left'],
            ['label' => 'Petugas', 'width' => 20, 'align' => 'left'],
            ['label' => 'Debit / Masuk (Rp)', 'width' => 18, 'type' => 'currency'],
            ['label' => 'Kredit / Keluar (Rp)', 'width' => 18, 'type' => 'currency'],
            ['label' => 'Saldo Total (Rp)', 'width' => 20, 'type' => 'currency'],
        ],
        'rows'        => $rows,
        'summary_row' => ['label_col' => 5, 'label' => 'TOTAL BULAN ' . strtoupper($periodeLabel), 'values' => [7 => $totalDebit, 8 => $totalKredit, 9 => $saldoAkhirBulan]],
    ]);
}

$pageTitle = 'Buku Mutasi & Kas GSM Bulanan';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <form method="GET" class="siakad-toolbar-group">
        <select name="bulan" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <?php for ($b = 1; $b <= 12; $b++): ?>
                <option value="<?= $b ?>" <?= $b === $bulanPick ? 'selected' : '' ?>><?= siakad_bulan_indo($b) ?></option>
            <?php endfor; ?>
        </select>
        <input type="number" name="tahun" class="siakad-input" value="<?= $tahunPick ?>" min="2020" max="2100" style="width:95px;" onchange="siakadLazySubmitForm(this.form)">
        <select name="jenis" class="siakad-select" onchange="siakadLazySubmitForm(this.form)">
            <option value="">Semua Transaksi (Debit &amp; Kredit)</option>
            <option value="masuk" <?= $jenisF === 'masuk' ? 'selected' : '' ?>>Debit / Kas Masuk</option>
            <option value="keluar" <?= $jenisF === 'keluar' ? 'selected' : '' ?>>Kredit / Kas Keluar</option>
            <option value="koreksi" <?= $jenisF === 'koreksi' ? 'selected' : '' ?>>Koreksi Kas</option>
        </select>
        <button type="submit" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:filter-bold" width="15"></iconify-icon> Tampilkan Bulan
        </button>
    </form>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="openIlmunaModal('modalMutasi')">
            <iconify-icon icon="solar:add-circle-bold" width="15"></iconify-icon> Tambah Kas Masuk / Keluar
        </button>
        <a href="<?= BASE_URL ?>/dashboard/admin/gsm-mutasi?export=xlsx&bulan=<?= $bulanPick ?>&tahun=<?= $tahunPick ?>&jenis=<?= urlencode($jenisF) ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">
            <iconify-icon icon="solar:file-download-bold" width="15"></iconify-icon> Ekspor Buku Kas (.xlsx)
        </a>
    </div>
</div>

<div class="siakad-card">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
        <strong style="font-family:Outfit,sans-serif;font-size:15.5px;color:var(--lumina-navy);">
            Tabel Buku Mutasi &amp; Kas GSM — Periode <?= siakad_e($periodeLabel) ?>
        </strong>
        <span class="siakad-badge info">Urutan Kronologis: Transaksi Terbaru Berada di Baris Paling Bawah</span>
    </div>
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr>
                    <th style="width:46px;text-align:center;">No</th>
                    <th style="width:135px;">Tanggal &amp; Jam</th>
                    <th style="width:165px;">Kode Mutasi</th>
                    <th>Uraian / Keterangan Transaksi</th>
                    <th style="width:155px;">Metode / Petugas</th>
                    <th style="width:140px;text-align:right;">Debit / Masuk (Rp)</th>
                    <th style="width:140px;text-align:right;">Kredit / Keluar (Rp)</th>
                    <th style="width:155px;text-align:right;">Saldo Total (Rp)</th>
                    <th style="width:85px;text-align:center;">Kuitansi</th>
                </tr>
            </thead>
            <tbody>
                <!-- Baris Saldo Awal Bulan -->
                <tr style="background:#F0F9FF;font-weight:700;">
                    <td style="text-align:center;color:#0D7A87;">—</td>
                    <td style="font-size:12px;color:#0D7A87;"><?= sprintf('01/%02d/%04d 00:00', $bulanPick, $tahunPick) ?></td>
                    <td style="font-family:monospace;color:#1D3B5E;">SALDO-AWAL</td>
                    <td colspan="2" style="color:#1D3B5E;">Saldo Awal Kas Bulan <?= siakad_e($periodeLabel) ?></td>
                    <td style="text-align:right;color:#64748B;">—</td>
                    <td style="text-align:right;color:#64748B;">—</td>
                    <td style="text-align:right;font-weight:800;color:#1D3B5E;"><?= siakad_format_rupiah($saldoAwalBulan) ?></td>
                    <td style="text-align:center;color:#94A3B8;">—</td>
                </tr>

                <?php if (empty($mutasiRows)): ?>
                    <tr>
                        <td colspan="9" style="text-align:center;padding:26px;color:var(--lumina-text-muted);">
                            Belum ada transaksi mutasi masuk/keluar pada bulan <strong><?= siakad_e($periodeLabel) ?></strong>.
                        </td>
                    </tr>
                <?php else: foreach ($mutasiRows as $idx => $m):
                    $isKeluar = ($m['jenis'] === 'keluar');
                ?>
                <tr>
                    <td style="text-align:center;font-weight:700;color:#475569;"><?= $idx + 1 ?></td>
                    <td style="white-space:nowrap;font-size:12px;"><?= date('d/m/Y H:i', strtotime($m['tanggal_mutasi'])) ?></td>
                    <td style="font-family:monospace;font-weight:700;color:var(--lumina-navy);"><?= siakad_e($m['kode_mutasi']) ?></td>
                    <td><?= siakad_e($m['keterangan']) ?></td>
                    <td>
                        <span class="siakad-badge <?= $isKeluar ? 'muted' : 'info' ?>"><?= siakad_e($m['metode_bayar'] ?: strtoupper($m['jenis'])) ?></span>
                        <div style="font-size:11px;color:#64748B;margin-top:2px;"><?= siakad_e($m['dicatat_oleh'] ?: '-') ?></div>
                    </td>
                    <td style="text-align:right;font-weight:800;color:#0D7A87;">
                        <?= $m['debit_rp'] > 0 ? ('+' . siakad_format_rupiah($m['debit_rp'])) : '—' ?>
                    </td>
                    <td style="text-align:right;font-weight:800;color:#1D3B5E;">
                        <?= $m['kredit_rp'] > 0 ? ('-' . siakad_format_rupiah($m['kredit_rp'])) : '—' ?>
                    </td>
                    <td style="text-align:right;font-weight:800;color:#1D3B5E;background:rgba(82,178,220,0.06);">
                        <?= siakad_format_rupiah($m['saldo_berjalan']) ?>
                    </td>
                    <td style="text-align:center;">
                        <?php if (!empty($m['id_pembayaran'])): ?>
                            <a target="_blank" href="<?= BASE_URL ?>/includes/gsm-kuitansi-pdf.php?id_pembayaran=<?= (int)$m['id_pembayaran'] ?>" class="siakad-btn siakad-btn-outline siakad-btn-sm">
                                <iconify-icon icon="solar:printer-bold" width="14"></iconify-icon> PDF
                            </a>
                        <?php else: ?>
                            <span style="color:#CBD5E1;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
            <tfoot>
                <tr style="background:#F8FAFC;border-top:2px solid #1D3B5E;">
                    <td colspan="5" style="text-align:right;font-weight:800;color:#1D3B5E;padding:11px 12px;">
                        TOTAL MUTASI BULAN <?= strtoupper(siakad_e($periodeLabel)) ?> (<?= count($mutasiRows) ?> TRANSAKSI)
                    </td>
                    <td style="text-align:right;font-weight:900;color:#0D7A87;padding:11px 12px;">
                        +<?= siakad_format_rupiah($totalDebit) ?>
                    </td>
                    <td style="text-align:right;font-weight:900;color:#1D3B5E;padding:11px 12px;">
                        -<?= siakad_format_rupiah($totalKredit) ?>
                    </td>
                    <td style="text-align:right;font-weight:900;color:#0D7A87;padding:11px 12px;">
                        <?= ($totalDebit - $totalKredit) >= 0 ? '+' : '-' ?><?= siakad_format_rupiah(abs($totalDebit - $totalKredit)) ?>
                    </td>
                    <td></td>
                </tr>
                <tr style="background:#1D3B5E;color:#FFFFFF;">
                    <td colspan="7" style="text-align:right;font-weight:800;padding:12px;color:#FFFFFF;">
                        SALDO AKHIR KAS BULAN <?= strtoupper(siakad_e($periodeLabel)) ?> (SALDO AWAL + DEBIT - KREDIT)
                    </td>
                    <td style="text-align:right;font-weight:900;font-size:14px;padding:12px;color:#52B2DC;">
                        <?= siakad_format_rupiah($saldoAkhirBulan) ?>
                    </td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- MODAL MUTASI MANUAL -->
<div class="ilm-modal-backdrop" id="modalMutasi">
    <div class="ilm-modal-dialog" style="max-width:480px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:bill-list-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title">Tambah Transaksi Kas GSM</h3><p class="ilm-modal-header__subtitle">Otomatis ditambahkan ke baris paling bawah</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalMutasi')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="submitMutasiManual(event)">
            <div class="ilm-modal-body">
                <div class="siakad-form-group" style="margin-bottom:12px;">
                    <label>Jenis Transaksi Kas</label>
                    <select name="jenis" class="siakad-select">
                        <option value="keluar">Kredit / Kas Keluar (Pengeluaran)</option>
                        <option value="masuk">Debit / Kas Masuk (Pemasukan Tambahan)</option>
                        <option value="koreksi">Koreksi Saldo (+)</option>
                    </select>
                </div>
                <div class="siakad-form-group" style="margin-bottom:12px;">
                    <label>Nominal (Rp)</label>
                    <input type="number" name="nominal" class="siakad-input" min="1" step="500" required>
                </div>
                <div class="siakad-form-group">
                    <label>Uraian / Keterangan Lengkap</label>
                    <textarea name="keterangan" class="siakad-textarea" rows="3" placeholder="Contoh: Pengadaan buku tajwid & Al-Qur'an program GSM" required></textarea>
                </div>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalMutasi')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary"><iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Transaksi</button>
            </div>
        </form>
    </div>
</div>

<script>
async function submitMutasiManual(e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    fd.append('action', 'add_mutasi'); fd.append('csrf_token', window.SIAKAD_CSRF);
    const res = await siakadFetch('<?= BASE_URL ?>/dashboard/admin/gsm-mutasi', { method: 'POST', body: fd });
    if (res.success) { Ilmuna.success('Tercatat', res.message); closeIlmunaModal('modalMutasi'); await siakadRefreshView(); }
    else Ilmuna.error('Gagal', res.message);
}
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
