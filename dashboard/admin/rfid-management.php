<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — MANAJEMEN & PENULISAN KARTU RFID 13.56MHz (ACS ACR122U WebUSB)
 * ==============================================================================
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
requireRole(['admin', 'wali_kelas']);

$pdo       = getDBConnection();
$kelasList = $pdo->query("SELECT * FROM siakad_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);

$extraHead = '<script src="' . BASE_URL . '/assets/js/siakad-acr122u.js?v=' . (@filemtime(BASE_PATH . '/assets/js/siakad-acr122u.js') ?: '1') . '" defer></script>';
$pageTitle = 'Manajemen Kartu RFID (ACR122U)';
require_once BASE_PATH . '/includes/header.php';
?>

<div class="siakad-toolbar">
    <div class="siakad-toolbar-group">
        <select id="rfFilterKelas" class="siakad-select" onchange="loadRfidList()">
            <option value="0">Semua Kelas</option>
            <?php foreach ($kelasList as $k): ?>
                <option value="<?= (int)$k['id'] ?>"><?= siakad_e($k['nama_kelas']) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="rfFilterStatus" class="siakad-select" onchange="renderRfidTable()">
            <option value="">Semua Status RFID</option>
            <option value="mapped">Sudah Terdaftar</option>
            <option value="unmapped">Belum Ada</option>
        </select>
        <input type="text" id="rfSearch" class="siakad-input" placeholder="Cari siswa / NIS / RFID UID..." oninput="renderRfidTable()">
    </div>
    <div class="siakad-toolbar-group">
        <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" id="btnConnectReader" onclick="toggleAcrReader()">
            <iconify-icon icon="solar:usb-bold" width="15"></iconify-icon> Hubungkan ACS ACR122U
        </button>
        <button type="button" class="siakad-btn siakad-btn-outline siakad-btn-sm" onclick="loadRfidList()">
            <iconify-icon icon="solar:restart-bold" width="15"></iconify-icon> Segarkan
        </button>
    </div>
</div>

<div class="siakad-card">
    <div class="siakad-table-wrap">
        <table class="siakad-table">
            <thead>
                <tr><th>NIS / NISN</th><th>Nama Siswa</th><th>Kelas</th><th>UID / Nomor RFID</th><th>Metode / Jenis</th><th>Terakhir Dipakai</th><th style="text-align:right;">Aksi</th></tr>
            </thead>
            <tbody id="rfTableBody">
                <tr><td colspan="7" style="text-align:center;padding:24px;">Memuat data mapping RFID...</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL MAPPING & TULIS RFID 2-KOLOM -->
<div class="ilm-modal-backdrop" id="modalRfidWrite">
    <div class="ilm-modal-dialog" style="max-width:780px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:card-2-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Mapping &amp; Penulisan Kartu RFID (13.56MHz)</h3>
                    <p class="ilm-modal-header__subtitle" id="rfModalSub">ACS ACR122U WebUSB MIFARE Classic 1K/4K</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalRfidWrite')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <div class="ilm-modal-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
                <!-- KOLOM KIRI: INFO SISWA & INPUT RFID -->
                <div>
                    <input type="hidden" id="rf_id_siswa">
                    <div id="rfStudentCard" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:14px;padding:12px;margin-bottom:12px;font-size:12.5px;"></div>
                    <div class="siakad-form-group" style="margin-bottom:10px;">
                        <label>Nomor Unik Kartu RFID (Hash + Salt dari NISN + NIS · 16-Byte Blok 4)</label>
                        <div style="display:flex;gap:6px;">
                            <input type="text" id="rf_number" class="siakad-input" style="flex:1;font-family:monospace;font-weight:800;text-transform:uppercase;background:#F8FAFC;" readonly placeholder="Otomatis dari Hash(NISN + NIS + Salt)">
                        </div>
                        <small style="font-size:11px;color:#0D7A87;font-weight:600;">Identik dengan payload QR Code pada Kartu Pelajar B5. Saat tap di Kiosk, token hash dicocokkan langsung dengan data siswa.</small>
                    </div>
                    <div class="siakad-form-group" style="margin-bottom:10px;">
                        <label>Jenis Kartu</label>
                        <select id="rf_card_type" class="siakad-select">
                            <option value="MIFARE Classic 1K">MIFARE Classic 1K (13.56MHz)</option>
                            <option value="MIFARE Classic 4K">MIFARE Classic 4K</option>
                            <option value="EM4100 / HID 125KHz">EM4100 / HID 125KHz</option>
                        </select>
                    </div>
                    <div class="siakad-form-group">
                        <label>Catatan (Opsional)</label>
                        <input type="text" id="rf_notes" class="siakad-input" placeholder="Misal: Kartu pelajar cetakan gelombang 1">
                    </div>
                </div>

                <!-- KOLOM KANAN: PANEL ACR122U & PROGRESS 7-TAHAP -->
                <div style="background:linear-gradient(145deg,#F8FAFC,#F0F9FF);border:1.5px solid #BAE6FD;border-radius:16px;padding:14px;display:flex;flex-direction:column;gap:10px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <strong style="font-size:13px;color:var(--lumina-navy);">Panel ACS ACR122U WebUSB</strong>
                        <span id="rfModalReaderState" class="siakad-badge muted">Terputus</span>
                    </div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick="toggleAcrReader()">
                            <iconify-icon icon="solar:usb-bold" width="15"></iconify-icon> Koneksi Reader
                        </button>
                        <button type="button" class="siakad-btn siakad-btn-gold siakad-btn-sm" onclick="detectUidFromReader()">
                            <iconify-icon icon="solar:radar-2-bold" width="15"></iconify-icon> Deteksi UID Kartu
                        </button>
                    </div>
                    <div style="border-top:1px dashed #CBD5E1;padding-top:10px;">
                        <div style="display:flex;justify-content:space-between;font-size:11.5px;font-weight:700;color:var(--lumina-navy);margin-bottom:5px;">
                            <span id="rfProgressLabel">Siap menulis kartu (7-Tahap + Verifikasi Blok 4)</span>
                            <span id="rfProgressPct">0%</span>
                        </div>
                        <div style="height:8px;background:#E2E8F0;border-radius:99px;overflow:hidden;">
                            <div id="rfProgressBar" style="height:100%;width:0%;background:linear-gradient(90deg,#0D7A87,#52B2DC,#10B981);transition:width 0.25s;"></div>
                        </div>
                    </div>
                    <button type="button" class="siakad-btn siakad-btn-emerald" id="btnWriteCard" onclick="writeAndSaveCard()">
                        <iconify-icon icon="solar:card-transfer-bold" width="17"></iconify-icon> Tulis Kartu (7-Tahap) &amp; Simpan Mapping
                    </button>
                    <small style="font-size:11px;color:#64748B;">Jika reader USB ACR122U belum terpasang di komputer, sistem otomatis mendukung <strong>Mode Simulasi / Input Manual</strong> agar mapping tetap dapat disimpan ke database SIAKAD.</small>
                </div>
            </div>
        </div>
        <div class="ilm-modal-footer">
            <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalRfidWrite')">Tutup</button>
            <button type="button" class="ilm-modal-btn ilm-modal-btn--primary" onclick="saveMappingOnly('manual')">
                <iconify-icon icon="solar:disk-bold"></iconify-icon> Simpan Manual Tanpa Tulis Hardware
            </button>
        </div>
    </div>
</div>

<script>
var rfidRows = [];
var acrMgr = window.acrMgr || null;

function updateReaderUi() {
    const conn = acrMgr && acrMgr.connected;
    const txt = conn ? ('Terhubung (' + (acrMgr.firmware || 'ACR122U') + ')') : 'Belum Terhubung';
    const b1 = document.getElementById('rfReaderBadge');
    const b2 = document.getElementById('rfReaderFw');
    if (b1) b1.textContent = conn ? 'Terhubung' : 'Belum Terhubung';
    if (b2) b2.textContent = conn ? (acrMgr.firmware || 'ACS ACR122U') : 'WebUSB VID 0x072F / PID 0x2200';
    const ms = document.getElementById('rfModalReaderState');
    if (ms) { ms.textContent = txt; ms.className = 'siakad-badge ' + (conn ? 'success' : 'muted'); }
}

async function toggleAcrReader() {
    if (!acrMgr) acrMgr = new window.ACR122UManager();
    if (acrMgr.connected) {
        await acrMgr.disconnect();
        Ilmuna.info('Terputus', 'Koneksi reader ACS ACR122U diputus.');
    } else {
        try {
            const info = await acrMgr.connect();
            Ilmuna.success('ACR122U Terhubung', info.productName + ' · Firmware: ' + info.firmware);
        } catch (err) {
            Ilmuna.warning('Reader Tidak Terhubung', err.message);
        }
    }
    updateReaderUi();
}

async function detectUidFromReader() {
    if (!acrMgr || !acrMgr.connected) {
        Ilmuna.warning('Reader Belum Terhubung', 'Klik "Koneksi Reader" terlebih dahulu.');
        return;
    }
    try {
        const res = await acrMgr.detectCardUID();
        if (res.detected && res.uid) {
            document.getElementById('rf_card_type').value = res.cardType || 'MIFARE Classic 1K';
            Ilmuna.success('Kartu Fisik Terdeteksi!', 'Hardware UID: ' + res.uid + ' · Siap ditulis Token Hash NISN+NIS+Salt ke Blok 4.');
        } else {
            Ilmuna.warning('Tidak Ada Kartu', 'Tempelkan kartu RFID 13.56MHz di atas reader ACR122U lalu coba lagi.');
        }
    } catch (err) { Ilmuna.error('Deteksi Gagal', err.message); }
}

async function loadRfidList() {
    const ik = document.getElementById('rfFilterKelas').value;
    const res = await siakadFetch('<?= BASE_URL ?>/api/rfid-mapping.php?id_kelas=' + encodeURIComponent(ik));
    if (!res.success) return;
    rfidRows = res.data || [];
    renderRfidTable();
}

function renderRfidTable() {
    const q  = (document.getElementById('rfSearch').value || '').toLowerCase();
    const st = document.getElementById('rfFilterStatus').value;
    const filtered = rfidRows.filter(r => {
        const hasRfid = !!(r.rfid_number || r.rfid_uid);
        if (st === 'mapped' && !hasRfid) return false;
        if (st === 'unmapped' && hasRfid) return false;
        const hay = ((r.nama_lengkap || '') + ' ' + (r.nis || '') + ' ' + (r.nisn || '') + ' ' + (r.rfid_number || r.rfid_uid || '') + ' ' + (r.nama_kelas || '')).toLowerCase();
        return hay.includes(q);
    });
    const tbody = document.getElementById('rfTableBody');
    if (!filtered.length) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:24px;color:#64748B;">Tidak ada siswa cocok dengan filter.</td></tr>';
        return;
    }
    tbody.innerHTML = filtered.map(r => {
        const uid = r.rfid_number || r.rfid_uid || '';
        const has = !!uid;
        return `
            <tr>
                <td style="font-family:monospace;font-size:12px;">${Ilmuna.escape(r.nis)}<br><small style="color:#64748B;">${Ilmuna.escape(r.nisn)}</small></td>
                <td><strong>${Ilmuna.escape(r.nama_lengkap)}</strong></td>
                <td>${Ilmuna.escape(r.nama_kelas || '-')}</td>
                <td>${has ? '<span class="siakad-badge success" style="font-family:monospace;">' + Ilmuna.escape(uid) + '</span>' : '<span class="siakad-badge muted">Belum Ada</span>'}</td>
                <td style="font-size:12px;">${has ? Ilmuna.escape((r.write_method || 'manual').toUpperCase()) + ' · ' + Ilmuna.escape(r.card_type || 'MIFARE') : '-'}</td>
                <td style="font-size:12px;color:#64748B;">${Ilmuna.escape(r.last_used_at || '-')}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="button" class="siakad-btn siakad-btn-primary siakad-btn-sm" onclick='openRfidModal(${JSON.stringify(r)})'>
                        <iconify-icon icon="solar:card-2-bold" width="14"></iconify-icon> ${has ? 'Ubah / Tulis Ulang' : 'Daftar RFID'}
                    </button>
                    ${has ? `<button type="button" class="siakad-btn siakad-btn-danger siakad-btn-sm" onclick="deleteRfidMapping(${r.id_siswa}, '${Ilmuna.escape(r.nama_lengkap)}')"><iconify-icon icon="solar:trash-bin-trash-bold" width="14"></iconify-icon></button>` : ''}
                </td>
            </tr>
        `;
    }).join('');
}

function openRfidModal(r) {
    document.getElementById('rf_id_siswa').value = r.id_siswa;
    document.getElementById('rf_number').value   = r.hashed_card_token || r.rfid_number || r.rfid_uid || '';
    document.getElementById('rf_notes').value    = r.notes || '';
    document.getElementById('rfStudentCard').innerHTML = `
        <strong style="font-size:15px;color:#1D3B5E;">${Ilmuna.escape(r.nama_lengkap)}</strong><br>
        Kelas: <strong>${Ilmuna.escape(r.nama_kelas || '-')}</strong> · NIS: <strong>${Ilmuna.escape(r.nis)}</strong> · NISN: <strong>${Ilmuna.escape(r.nisn)}</strong>
    `;
    document.getElementById('rfProgressBar').style.width = '0%';
    document.getElementById('rfProgressPct').textContent = '0%';
    document.getElementById('rfProgressLabel').textContent = 'Siap menulis Token Hash NISN+NIS+Salt ke Blok 4 (7-Tahap)';
    updateReaderUi();
    openIlmunaModal('modalRfidWrite');
}

async function writeAndSaveCard() {
    if (!acrMgr) acrMgr = new window.ACR122UManager();
    const rfidNum = document.getElementById('rf_number').value.trim();
    if (!rfidNum) {
        Ilmuna.error('Token Kosong', 'NISN / NIS siswa belum lengkap untuk membentuk hash kartu.');
        return;
    }
    const btn = document.getElementById('btnWriteCard');
    btn.disabled = true;
    try {
        const wRes = await acrMgr.writeStudentCard(rfidNum, (p) => {
            document.getElementById('rfProgressBar').style.width = p.pct + '%';
            document.getElementById('rfProgressPct').textContent = p.pct + '%';
            document.getElementById('rfProgressLabel').textContent = p.label;
        }, true);
        await saveMappingOnly(wRes.method || 'simulation');
    } catch (err) {
        Ilmuna.error('Penulisan Kartu Gagal', err.message);
    } finally {
        btn.disabled = false;
    }
}

async function saveMappingOnly(method) {
    const payload = {
        id_siswa: Number(document.getElementById('rf_id_siswa').value),
        rfid_number: document.getElementById('rf_number').value.trim(),
        card_type: document.getElementById('rf_card_type').value,
        write_method: method || 'manual',
        notes: document.getElementById('rf_notes').value.trim()
    };
    const res = await siakadFetch('<?= BASE_URL ?>/api/rfid-mapping.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    if (res.success) {
        Ilmuna.success('Mapping Tersimpan', res.message);
        closeIlmunaModal('modalRfidWrite');
        await loadRfidList();
    } else {
        Ilmuna.error('Gagal', res.message);
    }
}

async function deleteRfidMapping(idSiswa, nama) {
    const ok = await Ilmuna.confirm('error', 'Hapus Mapping RFID?', 'Tautan kartu RFID milik ' + nama + ' akan dicabut dari database & kiosk.');
    if (!ok) return;
    const res = await siakadFetch('<?= BASE_URL ?>/api/rfid-mapping.php', {
        method: 'DELETE',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id_siswa: idSiswa })
    });
    if (res.success) { Ilmuna.success('Dihapus', res.message); await loadRfidList(); }
    else Ilmuna.error('Gagal', res.message);
}

loadRfidList();
</script>
<?php require_once BASE_PATH . '/includes/footer.php'; ?>
