<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — KIOSK SCANNER PRESENSI HARIAN MULTI-MODE (/scan)
 * ==============================================================================
 * Split-Panel UI Lumina Gold:
 *   - Panel Kiri : Jam Digital Real-Time, Mode CHECK-IN/CHECK-OUT/TUTUP, 6 Batas Waktu, Partikel
 *   - Panel Kanan: 4 Live Stat Cards, QR Kamera + USB Barcode + RFID + ACS ACR122U,
 *                  Aktivitas Terkini (30s refresh), Modal Wajib Cetak Surat Terlambat,
 *                  dan Logout Kiosk Terproteksi Password/PIN
 * ==============================================================================
 */
require_once __DIR__ . '/config.php';
require_once BASE_PATH . '/utils/time-utils.php';
require_once BASE_PATH . '/includes/learn-sync-engine.php';
$pdo          = getDBConnection();
$sekolah      = siakad_get_sekolah($pdo);
$kioskCfg     = getKioskTimeConfig();
$todayYmd     = date('Y-m-d');
$todayHoliday = siakad_is_holiday_date($todayYmd);
$todayHijri   = siakad_get_tanggal_hijriyah($todayYmd, 'full');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kiosk Presensi Digital — <?= siakad_e($sekolah['nama_sekolah']) ?></title>
    <?= renderFavicon() ?>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@600;700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <?= renderIconifyScript() ?>
    <script>
        window.ILMUNA_BASE_URL = '<?= BASE_URL ?>';
        window.SIAKAD_TIME_CONFIG = <?= json_encode($kioskCfg, JSON_UNESCAPED_UNICODE) ?>;
        window.SIAKAD_HOLIDAY_TODAY = <?= json_encode($todayHoliday, JSON_UNESCAPED_UNICODE) ?>;
        window.SIAKAD_HIJRI_TODAY = <?= json_encode($todayHijri, JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="<?= BASE_URL ?>/assets/js/alert.js" defer></script>
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js" defer></script>
    <script src="<?= BASE_URL ?>/assets/js/utils/time-utils.js?v=<?= @filemtime(BASE_PATH . '/assets/js/utils/time-utils.js') ?: '1' ?>" defer></script>
    <script src="<?= BASE_URL ?>/assets/js/siakad-audio-tts.js?v=<?= @filemtime(BASE_PATH . '/assets/js/siakad-audio-tts.js') ?: '1' ?>" defer></script>
    <script src="<?= BASE_URL ?>/assets/js/siakad-acr122u.js?v=<?= @filemtime(BASE_PATH . '/assets/js/siakad-acr122u.js') ?: '1' ?>" defer></script>
    <script src="<?= BASE_URL ?>/assets/js/siakad-scanners.js?v=<?= @filemtime(BASE_PATH . '/assets/js/siakad-scanners.js') ?: '1' ?>" defer></script>
    <script src="<?= BASE_URL ?>/assets/js/siakad-scan-kiosk.js?v=<?= @filemtime(BASE_PATH . '/assets/js/siakad-scan-kiosk.js') ?: '1' ?>" defer></script>
    <?php loadCentralTemplates(['modal']); ?>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background: #F1F5F9; color: #1E293B; min-height: 100vh; }
        .kiosk-shell { display: grid; grid-template-columns: 44% 56%; min-height: 100vh; }
        @media (max-width: 960px) { .kiosk-shell { grid-template-columns: 1fr; } }

        /* PANEL KIRI — LUMINA GOLD HERO CLOCK */
        .kiosk-left {
            background: linear-gradient(145deg, #0F1D2F 0%, #1D3B5E 45%, #0D7A87 100%);
            color: #FFFFFF; padding: 32px; position: relative; overflow: hidden;
            display: flex; flex-direction: column; justify-content: space-between;
        }
        #kioskParticleCanvas { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }
        .kiosk-left-content { position: relative; z-index: 2; }
        .kiosk-brand { display: flex; align-items: center; gap: 12px; margin-bottom: 24px; }
        .kiosk-brand-logo { background: #FFF; padding: 8px 14px; border-radius: 14px; display: inline-flex; align-items: center; gap: 8px; }
        .kiosk-brand-logo img { height: 32px; pointer-events: none; -webkit-user-drag: none; }
        .kiosk-clock-card {
            background: rgba(255,255,255,0.09); backdrop-filter: blur(14px);
            border: 1px solid rgba(255,255,255,0.18); border-radius: 26px; padding: 28px 24px; text-align: center;
        }
        .kiosk-mode-badge {
            display: inline-block; padding: 7px 20px; border-radius: 99px;
            font-family: 'Outfit', sans-serif; font-size: 13px; font-weight: 900; letter-spacing: 0.1em;
            margin-bottom: 14px;
        }
        .mode-check-in { background: linear-gradient(135deg,#0D7A87,#1D3B5E); color: #FFF; box-shadow: 0 6px 18px rgba(13,122,135,0.4); }
        .mode-check-out { background: linear-gradient(135deg,#52B2DC,#0D7A87); color: #FFF; box-shadow: 0 6px 18px rgba(82,178,220,0.4); }
        .mode-tutup { background: #1D3B5E; color: #FFF; }
        .mode-libur { background: linear-gradient(135deg,#1D3B5E,#52B2DC); color: #FFF; border: 1.5px solid #52B2DC; box-shadow: 0 6px 18px rgba(29,59,94,0.45); }
        .kiosk-holiday-lock-banner {
            display: none; align-items: center; gap: 14px; padding: 16px 18px; border-radius: 16px;
            margin-bottom: 14px; background: linear-gradient(135deg, #1D3B5E 0%, #0D7A87 100%);
            color: #FFFFFF; border: 1.5px solid #52B2DC; box-shadow: 0 8px 20px rgba(29, 59, 94, 0.18);
        }
        .kiosk-holiday-lock-banner.is-show { display: flex; }
        .kiosk-clock { font-family: 'Outfit', sans-serif; font-size: clamp(2.8rem, 6vw, 4.4rem); font-weight: 900; letter-spacing: 0.04em; line-height: 1.05; }
        .kiosk-date { font-size: 15px; color: #BAE6FD; font-weight: 600; margin-top: 8px; }
        .kiosk-win-info { font-size: 12.5px; color: #52B2DC; font-weight: 700; margin-top: 12px; }
        .kiosk-schedule-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 20px; position: relative; z-index: 2; }
        .kiosk-sch-box { background: rgba(255,255,255,0.10); border: 1px solid rgba(255,255,255,0.16); border-radius: 14px; padding: 10px 12px; text-align: center; }
        .kiosk-sch-box small { display: block; font-size: 10px; color: #BAE6FD; text-transform: uppercase; font-weight: 700; }
        .kiosk-sch-box strong { font-family: 'Outfit', sans-serif; font-size: 13px; color: #FFF; }

        /* PANEL KANAN — STATS, SCANNERS & FEED */
        .kiosk-right { padding: 24px 28px; display: flex; flex-direction: column; gap: 16px; overflow-y: auto; }
        .kiosk-top-actions { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
        .kiosk-hw-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .kiosk-hw-pill {
            display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 99px;
            background: #E2E8F0; color: #475569; font-size: 11.5px; font-weight: 700;
        }
        .kiosk-hw-pill.is-ready { background: #D1FAE5; color: #065F46; }
        .kiosk-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        @media (max-width: 600px) { .kiosk-stats { grid-template-columns: repeat(2, 1fr); } }
        .kiosk-stat { background: #FFF; border: 1px solid #E2E8F0; border-radius: 16px; padding: 14px; text-align: center; }
        .kiosk-stat .n { font-family: 'Outfit', sans-serif; font-size: 24px; font-weight: 900; color: #1D3B5E; }
        .kiosk-stat .l { font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; }

        .kiosk-panel { background: #FFF; border: 1px solid #E2E8F0; border-radius: 20px; padding: 18px; flex: 1; display: flex; flex-direction: column; }
        .kiosk-btn-row { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; align-items: center; }
        .k-btn {
            display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; border-radius: 12px;
            font-family: inherit; font-size: 13px; font-weight: 700; border: 1px solid transparent; cursor: pointer; text-decoration: none;
            transition: all 0.2s ease;
        }
        .k-btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .k-btn-primary { background: linear-gradient(135deg,#1D3B5E,#0D7A87); color: #FFF; }
        .k-btn-gold { background: linear-gradient(135deg,#0D7A87,#52B2DC); color: #FFF; }
        .k-btn-outline { background: #FFF; border-color: #CBD5E1; color: #1D3B5E; }
        .k-btn-danger { background: #E0F2FE; color: #1D3B5E; border-color: #52B2DC; }
        .k-input, .k-select { padding: 10px 12px; border-radius: 11px; border: 1.5px solid #CBD5E1; font-family: inherit; font-size: 13.5px; outline: none; }
        .k-input:focus { border-color: #0D7A87; }

        /* SATU AREA KAMERA TUNGGAL (TANPA DOUBLE CARD / DOUBLE FRAME) */
        .kiosk-cam-single {
            display: none; position: relative; width: 100%; max-width: 420px; aspect-ratio: 4 / 3;
            margin: 0 auto 14px; border-radius: 16px; overflow: hidden;
            background: #0F1D2F; box-shadow: 0 10px 26px rgba(15, 29, 47, 0.22);
        }
        .kiosk-cam-single.is-open { display: block; }
        #qrReaderTarget { width: 100% !important; height: 100% !important; border: none !important; padding: 0 !important; }
        #qrReaderTarget video { width: 100% !important; height: 100% !important; object-fit: cover !important; border-radius: 16px !important; display: block !important; }
        #qrReaderTarget video ~ video { display: none !important; }
        #qrReaderTarget img { display: none !important; }
        .kiosk-feed-divider {
            margin-top: 16px; padding-top: 14px; border-top: 1.5px dashed #E2E8F0;
            flex: 1; display: flex; flex-direction: column; min-height: 0;
        }

        .kiosk-result-banner {
            display: none; align-items: center; gap: 12px; padding: 13px 16px; border-radius: 14px;
            margin-bottom: 12px; color: #FFF;
        }
        .kiosk-result-banner.is-ok { background: linear-gradient(135deg,#059669,#0D7A87); }
        .kiosk-result-banner.is-late { background: linear-gradient(135deg,#EF4444,#DC2626); }

        .kiosk-feed-item {
            display: flex; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid #F1F5F9;
        }
        .kiosk-feed-avatar {
            width: 38px; height: 38px; border-radius: 11px; flex-shrink: 0;
            background: linear-gradient(135deg,#1D3B5E,#0D7A87); color: #FFF;
            font-family: 'Outfit', sans-serif; font-weight: 800; font-size: 13px;
            display: flex; align-items: center; justify-content: center;
        }
        .siakad-badge { display: inline-block; padding: 3px 9px; border-radius: 99px; font-size: 10px; font-weight: 800; }
        .siakad-badge.success { background: #ECFDF5; color: #059669; border: 1px solid #A7F3D0; }
        .siakad-badge.warning { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
        .siakad-badge.danger  { background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; }
    </style>
</head>
<body>
<div class="kiosk-shell">
    <!-- PANEL KIRI -->
    <section class="kiosk-left">
        <canvas id="kioskParticleCanvas"></canvas>
        <img src="<?= BASE_URL ?>/assets/img/gunungan.png" alt="" style="position:absolute;right:-30px;bottom:-20px;width:230px;opacity:0.12;pointer-events:none;z-index:1;">

        <div class="kiosk-left-content">
            <div class="kiosk-brand">
                <div class="kiosk-brand-logo">
                    <img src="<?= BASE_URL ?>/assets/images/logo-learn.png" alt="Ilmuna">
                    <span style="font-family:Outfit,sans-serif;font-weight:800;font-size:11px;background:#0D7A87;color:#FFF;padding:3px 9px;border-radius:99px;">KIOSK</span>
                </div>
                <div>
                    <div style="font-family:Outfit,sans-serif;font-weight:800;font-size:16px;"><?= siakad_e($sekolah['nama_sekolah']) ?></div>
                    <div style="font-size:11.5px;color:#BAE6FD;">Presensi Harian Digital · QR · USB · RFID · ACS ACR122U</div>
                </div>
            </div>

            <div class="kiosk-clock-card">
                <div id="kioskModeBadge" class="kiosk-mode-badge mode-check-in">MEMUAT...</div>
                <div id="kioskClock" class="kiosk-clock">--:--:--</div>
                <div id="kioskDate" class="kiosk-date">-</div>
                <div id="kioskWindowInfo" class="kiosk-win-info">Menyelaraskan jadwal batas waktu...</div>
            </div>
        </div>

        <div class="kiosk-schedule-grid">
            <div class="kiosk-sch-box"><small>Check-In</small><strong id="winCheckin"><?= CHECKIN_START_TIME ?> - <?= CHECKIN_END_TIME ?></strong></div>
            <div class="kiosk-sch-box"><small>Batas Terlambat</small><strong id="winLate">&gt; <?= LATE_THRESHOLD_TIME ?></strong></div>
            <div class="kiosk-sch-box"><small>Check-Out</small><strong id="winCheckout"><?= CHECKOUT_START_TIME ?> - <?= SPECIAL_CHECKOUT_END_TIME ?></strong></div>
        </div>
    </section>

    <!-- PANEL KANAN -->
    <section class="kiosk-right">
        <div class="kiosk-top-actions">
            <div class="kiosk-hw-group">
                <span id="statusRfid" class="kiosk-hw-pill is-ready">
                    <iconify-icon icon="solar:card-2-bold" width="14"></iconify-icon> RFID / USB Siap
                </span>
                <span id="statusAcs" class="kiosk-hw-pill">
                    <iconify-icon icon="solar:usb-bold" width="14"></iconify-icon> ACS ACR122U Belum Terhubung
                </span>
            </div>
            <div class="kiosk-hw-group">
                <button type="button" id="btnKioskFullscreen" class="k-btn k-btn-outline" onclick="kioskToggleFullscreen()" title="Tampilan Layar Penuh (Fullscreen)">
                    <iconify-icon id="iconKioskFullscreen" icon="solar:full-screen-bold" width="16"></iconify-icon>
                    <span id="txtKioskFullscreen">Layar Penuh</span>
                </button>
                <button type="button" class="k-btn k-btn-danger" onclick="openIlmunaModal('modalKioskLogout')">
                    <iconify-icon icon="solar:lock-password-bold" width="16"></iconify-icon> Keluar Kiosk (PIN)
                </button>
            </div>
        </div>

        <!-- 1 CARD TERPADU: SCANNER MULTI-MODE (QR KAMERA + USB + RFID + ACS) & AKTIVITAS TERKINI -->
        <div class="kiosk-panel">
            <!-- Banner Lockout Tanggal Merah / Hari Libur Kalender Pendidikan Learn -->
            <div id="kioskHolidayBanner" class="kiosk-holiday-lock-banner <?= $todayHoliday ? 'is-show' : '' ?>">
                <iconify-icon icon="solar:calendar-mark-bold" width="36" style="color:#52B2DC;flex-shrink:0;"></iconify-icon>
                <div style="flex:1;">
                    <div style="font-family:Outfit,sans-serif;font-weight:900;font-size:15px;letter-spacing:0.3px;" id="kioskHolidayTitle">
                        HARI LIBUR / TANGGAL MERAH — PRESENSI DITUTUP
                    </div>
                    <div style="font-size:12.5px;color:#E0F2FE;margin-top:2px;" id="kioskHolidayDesc">
                        <?php if ($todayHoliday): ?>
                            <?= siakad_e($todayHoliday['status_hari'] . ': ' . $todayHoliday['keterangan']) ?> (Sinkron Kurikulum &amp; Kalender Pendidikan LMS Ilmuna Learn). Siswa tidak diabsenkan pada hari libur.
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div id="kioskLastResult" class="kiosk-result-banner"></div>

            <div class="kiosk-btn-row">
                <button type="button" id="btnToggleQr" class="k-btn k-btn-primary" onclick="kioskToggleQr()" <?= $todayHoliday ? 'disabled' : '' ?>>
                    <iconify-icon icon="solar:qr-code-bold" width="18"></iconify-icon> <span>Scan QR Kamera</span>
                </button>
                <button type="button" id="btnConnectAcs" class="k-btn k-btn-gold" onclick="kioskConnectAcs()" <?= $todayHoliday ? 'disabled' : '' ?>>
                    <iconify-icon icon="solar:card-2-bold" width="18"></iconify-icon> Hubungkan ACS ACR122U (WebUSB)
                </button>
            </div>

            <!-- 1 Viewfinder Kamera QR Tunggal -->
            <div id="qrScannerBox" class="kiosk-cam-single">
                <div id="qrReaderTarget"></div>
            </div>

            <!-- Input External USB Barcode / RFID / Manual NISN/NIS -->
            <form onsubmit="kioskSubmitManual(event)" style="display:flex;gap:8px;flex-wrap:wrap;">
                <select id="manualMetodeSelect" class="k-select" <?= $todayHoliday ? 'disabled' : '' ?>>
                    <option value="USB Barcode">USB Barcode / QR</option>
                    <option value="RFID Card">RFID Card HID</option>
                    <option value="Piket">Input Piket Manual</option>
                </select>
                <input type="text" id="manualCodeInput" class="k-input" style="flex:1;min-width:190px;" placeholder="<?= $todayHoliday ? 'Hari ini Tanggal Merah / Libur — Presensi tidak dibuka...' : 'Scan kartu RFID / barcode atau ketik NISN / NIS lalu Enter...' ?>" <?= $todayHoliday ? 'disabled' : 'autofocus' ?>>
                <button type="submit" id="btnManualSubmit" class="k-btn k-btn-primary" <?= $todayHoliday ? 'disabled' : '' ?>>
                    <iconify-icon icon="solar:check-circle-bold" width="17"></iconify-icon> Proses
                </button>
            </form>

            <!-- Feed Aktivitas Terkini (dalam 1 card yang sama) -->
            <div class="kiosk-feed-divider">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                    <strong style="font-family:Outfit,sans-serif;font-size:14.5px;color:#1D3B5E;">Aktivitas Presensi Terkini</strong>
                    <span style="font-size:11px;color:#64748B;">Hari ini: <?= date('d/m/Y') ?></span>
                </div>
                <div id="kioskRecentFeed" style="overflow-y:auto;">Memuat aktivitas...</div>
            </div>
        </div>
    </section>
</div>

<!-- MODAL WAJIB CETAK SURAT IZIN MASUK TERLAMBAT (1 TOMBOL BERTAHAP: PRINT DULU -> BARU MUNCUL KONFIRMASI) -->
<div class="ilm-modal-backdrop" id="modalLateSlip">
    <div class="ilm-modal-dialog" style="max-width:500px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon" style="background:linear-gradient(135deg,#1D3B5E,#0D7A87);"><iconify-icon icon="solar:alarm-bold"></iconify-icon></div>
                <div>
                    <h3 class="ilm-modal-header__title">Siswa Terlambat — Wajib Surat Izin</h3>
                    <p class="ilm-modal-header__subtitle">Cetak struk termal terlebih dahulu untuk membuka tombol konfirmasi</p>
                </div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalLateSlip')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <div class="ilm-modal-body" id="lateStudentInfo"></div>
        <div class="ilm-modal-footer">
            <button type="button" class="ilm-modal-btn ilm-modal-btn--primary" id="btnPrintLateSlip" onclick="kioskPrintLateSlip()">
                <iconify-icon icon="solar:printer-bold"></iconify-icon> Cetak Surat Izin Masuk (Termal)
            </button>
            <button type="button" class="ilm-modal-btn ilm-modal-btn--primary" id="btnConfirmLateSave" style="display:none;" onclick="kioskConfirmLateSubmit()">
                <iconify-icon icon="solar:check-circle-bold"></iconify-icon> Konfirmasi &amp; Simpan Presensi
            </button>
        </div>
    </div>
</div>

<!-- MODAL LOGOUT KIOSK TERPROTEKSI PIN -->
<div class="ilm-modal-backdrop" id="modalKioskLogout">
    <div class="ilm-modal-dialog" style="max-width:420px;">
        <div class="ilm-modal-header">
            <div class="ilm-modal-header__brand">
                <div class="ilm-modal-header__icon"><iconify-icon icon="solar:lock-password-bold"></iconify-icon></div>
                <div><h3 class="ilm-modal-header__title">Proteksi Keluar Kiosk</h3><p class="ilm-modal-header__subtitle">Masukkan PIN / Password Petugas Kiosk</p></div>
            </div>
            <button type="button" class="ilm-modal-header__close" onclick="closeIlmunaModal('modalKioskLogout')"><iconify-icon icon="solar:close-circle-bold"></iconify-icon></button>
        </div>
        <form onsubmit="kioskVerifyLogout(event)">
            <div class="ilm-modal-body">
                <label style="display:block;font-size:12.5px;font-weight:700;color:#1D3B5E;margin-bottom:6px;">PIN / Password Petugas Kiosk</label>
                <input type="password" id="kioskLogoutPin" class="k-input" style="width:100%;" placeholder="Masukkan PIN Kiosk..." required>
            </div>
            <div class="ilm-modal-footer">
                <button type="button" class="ilm-modal-btn ilm-modal-btn--ghost" onclick="closeIlmunaModal('modalKioskLogout')">Batal</button>
                <button type="submit" class="ilm-modal-btn ilm-modal-btn--primary">Verifikasi &amp; Keluar</button>
            </div>
        </form>
    </div>
</div>
</body>
</html>
