/**
 * ==============================================================================
 * ILMUNA SIAKAD — KIOSK SCANNER CONTROLLER (6 BATAS WAKTU, 24H RESET, LATE SLIP)
 * ==============================================================================
 */
(function (global) {
    'use strict';

    const BASE = global.ILMUNA_BASE_URL || '';
    const TU = global.SiakadTimeUtils;
    const audio = new global.SiakadAudioTTS();
    let config = {
        cooldown_seconds: 60,
        tts_enabled: 1,
        welcome_music_enabled: 1,
        require_late_slip: 1
    };
    let currentMode = 'TUTUP';
    let lastAnnouncedMode = null;
    let cooldownMap = {};
    let pendingLateData = null;
    let lateSlipPrinted = false;
    let scanner = null;
    let holidayToday = global.SIAKAD_HOLIDAY_TODAY || null;
    let hijriToday = global.SIAKAD_HIJRI_TODAY || '';

    function el(id) { return document.getElementById(id); }

    function applyHolidayLockdownUI(hol) {
        holidayToday = hol || null;
        const banner = el('kioskHolidayBanner');
        const desc = el('kioskHolidayDesc');
        const btnQr = el('btnToggleQr');
        const btnAcs = el('btnConnectAcs');
        const selMet = el('manualMetodeSelect');
        const inpCode = el('manualCodeInput');
        const btnSub = el('btnManualSubmit');

        if (holidayToday) {
            if (banner) banner.classList.add('is-show');
            if (desc) {
                desc.textContent = (holidayToday.status_hari || 'Hari Libur') + ': ' + (holidayToday.keterangan || 'Tanggal Merah') + ' (Sinkron Kurikulum & Kalender Pendidikan LMS Ilmuna Learn). Siswa tidak diabsenkan pada hari libur.';
            }
            if (btnQr) btnQr.disabled = true;
            if (btnAcs) btnAcs.disabled = true;
            if (selMet) selMet.disabled = true;
            if (inpCode) {
                inpCode.disabled = true;
                inpCode.placeholder = 'Hari ini Tanggal Merah / Libur — Presensi tidak dibuka...';
            }
            if (btnSub) btnSub.disabled = true;
            renderModeBadge('LIBUR', 'TANGGAL MERAH / HARI LIBUR — ' + (holidayToday.status_hari || '') + ': ' + (holidayToday.keterangan || ''));
        } else {
            if (banner) banner.classList.remove('is-show');
            if (btnQr) btnQr.disabled = false;
            if (btnAcs) btnAcs.disabled = false;
            if (selMet) selMet.disabled = false;
            if (inpCode) {
                inpCode.disabled = false;
                inpCode.placeholder = 'Scan kartu RFID / barcode atau ketik NISN / NIS lalu Enter...';
            }
            if (btnSub) btnSub.disabled = false;
        }
    }

    // Partikel Latar Lumina Gold di Panel Kiri
    function initParticles() {
        const canvas = el('kioskParticleCanvas');
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        const resize = () => { canvas.width = canvas.offsetWidth; canvas.height = canvas.offsetHeight; };
        resize();
        window.addEventListener('resize', resize);
        const pts = Array.from({ length: 28 }, () => ({
            x: Math.random() * canvas.width,
            y: Math.random() * canvas.height,
            r: 1.5 + Math.random() * 2.5,
            vx: (Math.random() - 0.5) * 0.45,
            vy: (Math.random() - 0.5) * 0.45
        }));
        function draw() {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            pts.forEach(p => {
                p.x += p.vx; p.y += p.vy;
                if (p.x < 0 || p.x > canvas.width) p.vx *= -1;
                if (p.y < 0 || p.y > canvas.height) p.vy *= -1;
                ctx.beginPath();
                ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
                ctx.fillStyle = 'rgba(82, 178, 220, 0.35)';
                ctx.fill();
            });
            requestAnimationFrame(draw);
        }
        draw();
    }

    // Jam Digital & Cek 6 Batas Waktu tiap detik / menit
    function startClock() {
        const days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        function tick() {
            const now = new Date();
            const hh = String(now.getHours()).padStart(2, '0');
            const mm = String(now.getMinutes()).padStart(2, '0');
            const ss = String(now.getSeconds()).padStart(2, '0');
            if (el('kioskClock')) el('kioskClock').textContent = `${hh}:${mm}:${ss}`;
            const masehiStr = `${days[now.getDay()]}, ${now.getDate()} ${months[now.getMonth()]} ${now.getFullYear()}`;
            if (el('kioskDate')) el('kioskDate').textContent = hijriToday ? `${masehiStr} · ${hijriToday} H` : masehiStr;
            evaluateBoundaries(`${hh}:${mm}:${ss}`);
        }
        tick();
        setInterval(tick, 1000);
    }

    function evaluateBoundaries(nowHms) {
        audio.ensureDailyReset();
        if (holidayToday) {
            currentMode = 'LIBUR';
            renderModeBadge('LIBUR', 'TANGGAL MERAH / HARI LIBUR — ' + (holidayToday.status_hari || '') + ': ' + (holidayToday.keterangan || ''));
            return;
        }
        const hm = nowHms.slice(0, 5);
        const nowMin = TU.timeToMinutes(hm);

        if (nowMin === TU.timeToMinutes(TU.CHECKIN_START_TIME)) audio.announceBoundaryOnce('CHECKIN_START', 'Sistem beralih ke mode check in. Silakan melakukan presensi masuk.');
        if (nowMin === TU.timeToMinutes(TU.LATE_THRESHOLD_TIME)) audio.announceBoundaryOnce('LATE_THRESHOLD', 'Perhatian! Batas waktu keterlambatan telah dimulai.');
        if (nowMin === TU.timeToMinutes(TU.CHECKIN_END_TIME)) audio.announceBoundaryOnce('CHECKIN_END', 'Check in ditutup. Menunggu waktu check out.');
        if (nowMin === TU.timeToMinutes(TU.CHECKOUT_START_TIME)) audio.announceBoundaryOnce('CHECKOUT_START', 'Sistem beralih ke mode check out. Silakan melakukan presensi pulang.');
        if (nowMin === TU.timeToMinutes(TU.CHECKOUT_END_TIME)) audio.announceBoundaryOnce('CHECKOUT_END', 'Check out normal ditutup. Check out khusus masih tersedia.');
        if (nowMin === TU.timeToMinutes(TU.SPECIAL_CHECKOUT_END_TIME)) audio.announceBoundaryOnce('SPECIAL_CHECKOUT_END', 'Check out ditutup. Waktu presensi hari ini sudah berakhir.');

        const resolved = TU.resolveKioskTimeMode(hm);
        if (lastAnnouncedMode !== null && lastAnnouncedMode !== resolved.mode && resolved.mode !== 'TUTUP') {
            audio.speak('Sistem beralih ke mode ' + resolved.mode.replace('-', ' '));
        }
        lastAnnouncedMode = resolved.mode;
        currentMode = resolved.mode;
        renderModeBadge(resolved.mode, resolved.label);
    }

    function renderModeBadge(mode, label) {
        const badge = el('kioskModeBadge');
        const info = el('kioskWindowInfo');
        if (badge) {
            badge.textContent = mode;
            badge.className = 'kiosk-mode-badge mode-' + mode.toLowerCase();
        }
        if (info) info.textContent = label;
    }

    function updateStatsAndFeed(stats, recent) {
        if (stats) {
            if (el('statCheckin')) el('statCheckin').textContent = stats.checkin ?? 0;
            if (el('statCheckout')) el('statCheckout').textContent = stats.checkout ?? 0;
            if (el('statTerlambat')) el('statTerlambat').textContent = stats.terlambat ?? 0;
            if (el('statTotalSiswa')) el('statTotalSiswa').textContent = stats.total_siswa ?? 0;
        }
        const feedEl = el('kioskRecentFeed');
        if (!feedEl || !Array.isArray(recent)) return;
        if (!recent.length) {
            feedEl.innerHTML = '<div style="text-align:center;padding:24px;color:#94A3B8;font-size:13px;">Belum ada aktivitas presensi hari ini.</div>';
            return;
        }
        feedEl.innerHTML = recent.map(r => {
            const stCls = r.status === 'T' ? 'warning' : 'success';
            const stLbl = r.jam_pulang ? 'CHECK-OUT' : (r.status === 'T' ? `TERLAMBAT ${r.durasi_terlambat_menit}m` : 'CHECK-IN');
            const jam = r.jam_pulang ? r.jam_pulang.slice(0, 5) : (r.jam_masuk ? r.jam_masuk.slice(0, 5) : '--:--');
            const init = (r.nama_lengkap || 'S').slice(0, 2).toUpperCase();
            const avHtml = r.foto_url
                ? `<img src="${Ilmuna.escape(r.foto_url)}" alt="" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;border-radius:inherit;" onerror="this.style.display='none';this.parentNode.textContent='${init}';">`
                : init;
            return `
                <div class="kiosk-feed-item">
                    <div class="kiosk-feed-avatar" style="overflow:hidden;">${avHtml}</div>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:13px;color:#0F1D2F;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${Ilmuna.escape(r.nama_lengkap)}</div>
                        <div style="font-size:11px;color:#64748B;">${Ilmuna.escape(r.nama_kelas || '-')} · ${Ilmuna.escape(r.metode)}</div>
                    </div>
                    <div style="text-align:right;">
                        <span class="siakad-badge ${stCls}">${stLbl}</span>
                        <div style="font-family:monospace;font-size:11.5px;font-weight:700;color:#1D3B5E;margin-top:2px;">${jam} WIB</div>
                    </div>
                </div>
            `;
        }).join('');
    }

    async function loadState() {
        if (el('winCheckin')) el('winCheckin').textContent = TU.CHECKIN_START_TIME + ' - ' + TU.CHECKIN_END_TIME;
        if (el('winLate')) el('winLate').textContent = '> ' + TU.LATE_THRESHOLD_TIME;
        if (el('winCheckout')) el('winCheckout').textContent = TU.CHECKOUT_START_TIME + ' - ' + TU.SPECIAL_CHECKOUT_END_TIME;
        try {
            const res = await fetch(BASE + '/api/scan-attendance.php?action=state', { cache: 'no-store' });
            const data = await res.json();
            if (!data.success) return;
            config = data.config || config;
            if (data.hijri_date) hijriToday = data.hijri_date;
            if (data.is_holiday && data.holiday_info) {
                applyHolidayLockdownUI(data.holiday_info);
            } else {
                applyHolidayLockdownUI(null);
            }
            audio.ttsEnabled = Number(config.tts_enabled) === 1;
            audio.welcomeEnabled = Number(config.welcome_music_enabled) === 1;
            updateStatsAndFeed(data.stats, data.recent);
        } catch (e) {}
    }

    async function handleScannedCode(code, metode) {
        const cleanCode = String(code || '').trim();
        if (!cleanCode) return;

        // Tolak langsung jika hari ini adalah Tanggal Merah / Hari Libur Kalender Pendidikan LMS
        if (holidayToday) {
            const holMsg = 'Hari ini adalah Tanggal Merah / Hari Libur (' + (holidayToday.status_hari || 'Libur') + ': ' + (holidayToday.keterangan || '') + '). Presensi tidak dibuka.';
            audio.playError('Hari ini libur, presensi ditutup');
            Ilmuna.warning('Tanggal Merah / Hari Libur', holMsg);
            return;
        }

        // Anti double-tap cooldown (default 60 detik per kode)
        const cooldownMs = ((config && Number(config.cooldown_seconds)) || 60) * 1000;
        const now = Date.now();
        if (cooldownMap[cleanCode] && (now - cooldownMap[cleanCode]) < cooldownMs) {
            Ilmuna.warning('Cooldown Aktif', 'Siswa ini baru saja dipindai. Tunggu beberapa detik.');
            return;
        }

        audio.playScanBeep();
        const fd = new FormData();
        fd.append('action', 'submit');
        fd.append('code', cleanCode);
        fd.append('metode', metode || 'QR Kamera');

        try {
            const res = await fetch(BASE + '/api/scan-attendance.php', { method: 'POST', body: fd });
            const data = await res.json();

            if (!data.success) {
                if (data.code === 'DUPLICATE') {
                    audio.playDuplicate();
                    Ilmuna.warning('Sudah Presensi', data.message);
                } else {
                    audio.playError(data.message);
                    Ilmuna.error('Presensi Ditolak', data.message);
                }
                return;
            }

            // Jika terlambat & wajib cetak Surat Izin Masuk -> buka modal wajib cetak
            if (data.needs_late_slip) {
                pendingLateData = { code: cleanCode, metode, info: data };
                lateSlipPrinted = false;
                openLateSlipModal(data);
                audio.playLate(data.student.nama_lengkap, data.late_minutes);
                return;
            }

            cooldownMap[cleanCode] = Date.now();
            updateStatsAndFeed(data.stats, data.recent);
            audio.playSuccess(data.student ? data.student.nama_lengkap : '');
            Ilmuna.success('Presensi Berhasil', data.message);
            showScanBanner(data.student, data.mode, data.time, data.is_late);
        } catch (err) {
            audio.playError('Gagal terhubung ke server');
            Ilmuna.error('Kesalahan Kiosk', err.message);
        }
    }

    function showScanBanner(student, mode, time, isLate) {
        const box = el('kioskLastResult');
        if (!box || !student) return;
        box.style.display = 'flex';
        box.className = 'kiosk-result-banner ' + (isLate ? 'is-late' : 'is-ok');
        const stFoto = student.foto_url
            ? `<img src="${Ilmuna.escape(student.foto_url)}" alt="" loading="lazy" decoding="async" style="width:42px;height:42px;border-radius:12px;object-fit:cover;border:2px solid #52B2DC;flex-shrink:0;" onerror="this.style.display='none'">`
            : `<iconify-icon icon="${isLate ? 'solar:alarm-bold' : 'solar:check-circle-bold'}" width="28"></iconify-icon>`;
        box.innerHTML = `
            ${stFoto}
            <div>
                <div style="font-weight:800;font-size:14.5px;">${Ilmuna.escape(student.nama_lengkap)} (${Ilmuna.escape(student.nama_kelas || '-')})</div>
                <div style="font-size:12px;">${Ilmuna.escape(mode)} pukul <strong>${Ilmuna.escape(time)} WIB</strong> ${isLate ? '· TERLAMBAT' : '· TEPAT WAKTU'}</div>
            </div>
        `;
    }

    function openLateSlipModal(data) {
        const s = data.student;
        el('lateStudentInfo').innerHTML = `
            <div style="background:#F0F9FF;border:1.5px solid #52B2DC;border-radius:14px;padding:14px;margin-bottom:14px;">
                <div style="font-size:12px;font-weight:800;color:#0D7A87;text-transform:uppercase;">Terlambat ${data.late_minutes} Menit (${data.current_time.slice(0,5)} WIB)</div>
                <div style="font-family:Outfit,sans-serif;font-size:18px;font-weight:800;color:#1D3B5E;margin-top:4px;">${Ilmuna.escape(s.nama_lengkap)}</div>
                <div style="font-size:12.5px;color:#475569;">NIS: ${Ilmuna.escape(s.nis)} · Kelas: ${Ilmuna.escape(s.nama_kelas)}</div>
            </div>
            <p style="font-size:13px;color:#334155;">Sesuai tata tertib sekolah, siswa terlambat <strong>WAJIB mencetak Struk Surat Izin Masuk Terlambat</strong> terlebih dahulu. Setelah struk dicetak, tombol konfirmasi akan muncul.</p>
        `;
        const btnPrint = el('btnPrintLateSlip');
        const btnConfirm = el('btnConfirmLateSave');
        if (btnPrint) btnPrint.style.display = 'inline-flex';
        if (btnConfirm) btnConfirm.style.display = 'none';
        openIlmunaModal('modalLateSlip');
    }

    function revealLateSlipConfirmButton() {
        lateSlipPrinted = true;
        const btnPrint = el('btnPrintLateSlip');
        const btnConfirm = el('btnConfirmLateSave');
        if (btnPrint) btnPrint.style.display = 'none';
        if (btnConfirm) {
            btnConfirm.style.display = 'inline-flex';
            btnConfirm.disabled = false;
            btnConfirm.style.opacity = '1';
        }
    }

    window.addEventListener('message', function (ev) {
        if (ev && ev.data && ev.data.type === 'SIAKAD_LATE_SLIP_PRINTED') {
            revealLateSlipConfirmButton();
        }
    });

    global.kioskPrintLateSlip = function () {
        if (!pendingLateData) return;
        window.open(pendingLateData.info.late_slip_url, '_blank', 'width=380,height=580');
        revealLateSlipConfirmButton();
        Ilmuna.info('Struk Termal Dicetak', 'Silakan klik tombol "Konfirmasi & Simpan Presensi" yang telah muncul.');
    };

    global.kioskConfirmLateSubmit = async function () {
        if (!pendingLateData || !lateSlipPrinted) return;
        const fd = new FormData();
        fd.append('action', 'submit');
        fd.append('code', pendingLateData.code);
        fd.append('metode', pendingLateData.metode);
        fd.append('late_slip_printed', '1');
        const res = await fetch(BASE + '/api/scan-attendance.php', { method: 'POST', body: fd });
        const data = await res.json();
        closeIlmunaModal('modalLateSlip');
        if (data.success) {
            cooldownMap[pendingLateData.code] = Date.now();
            updateStatsAndFeed(data.stats, data.recent);
            Ilmuna.success('Tersimpan', data.message);
            showScanBanner(data.student, data.mode, data.time, true);
        } else {
            Ilmuna.error('Gagal', data.message);
        }
        pendingLateData = null;
    };

    global.kioskToggleQr = async function () {
        const wrap = el('qrScannerBox');
        const btn = el('btnToggleQr');
        if (!scanner || scanner.qrStarting) return;
        const setBtn = (active, loading) => {
            if (!btn) return;
            btn.disabled = !!loading;
            const span = btn.querySelector('span');
            if (span) span.textContent = loading ? 'Membuka Kamera...' : (active ? 'Tutup Kamera QR' : 'Scan QR Kamera');
            btn.className = 'k-btn ' + (active ? 'k-btn-danger' : 'k-btn-primary');
        };
        if (scanner.qrActive) {
            setBtn(false, true);
            await scanner.stopQrCamera();
            if (wrap) wrap.classList.remove('is-open');
            setBtn(false, false);
        } else {
            if (wrap) wrap.classList.add('is-open');
            setBtn(false, true);
            try {
                await scanner.startQrCamera('qrReaderTarget');
                setBtn(true, false);
            } catch (err) {
                Ilmuna.error('Kamera QR Gagal', err.message);
                if (wrap) wrap.classList.remove('is-open');
                setBtn(false, false);
            }
        }
    };

    global.kioskConnectAcs = async function () {
        if (!scanner) return;
        try {
            const info = await scanner.connectAcr122u();
            Ilmuna.success('ACS ACR122U Terhubung', 'Reader ' + info.productName + ' (' + info.firmware + ') siap memindai kartu RFID.');
        } catch (err) {
            Ilmuna.error('Koneksi WebUSB Gagal', err.message);
        }
    };

    global.kioskSubmitManual = function (e) {
        e.preventDefault();
        const inp = el('manualCodeInput');
        if (!inp || !inp.value.trim()) return;
        const metode = el('manualMetodeSelect') ? el('manualMetodeSelect').value : 'USB Barcode';
        handleScannedCode(inp.value.trim(), metode);
        inp.value = '';
        inp.focus();
    };

    function syncFullscreenButtonState() {
        const isFs = !!(document.fullscreenElement || document.webkitFullscreenElement);
        const icon = el('iconKioskFullscreen');
        const txt  = el('txtKioskFullscreen');
        const btn  = el('btnKioskFullscreen');
        if (icon) icon.setAttribute('icon', isFs ? 'solar:quit-full-screen-bold' : 'solar:full-screen-bold');
        if (txt)  txt.textContent = isFs ? 'Keluar Layar Penuh' : 'Layar Penuh';
        if (btn)  btn.className = 'k-btn ' + (isFs ? 'k-btn-primary' : 'k-btn-outline');
    }

    global.kioskToggleFullscreen = async function () {
        try {
            const isFs = !!(document.fullscreenElement || document.webkitFullscreenElement);
            if (!isFs) {
                const root = document.documentElement;
                if (root.requestFullscreen) {
                    await root.requestFullscreen();
                } else if (root.webkitRequestFullscreen) {
                    root.webkitRequestFullscreen();
                }
            } else {
                if (document.exitFullscreen) {
                    await document.exitFullscreen();
                } else if (document.webkitExitFullscreen) {
                    document.webkitExitFullscreen();
                }
            }
            syncFullscreenButtonState();
        } catch (err) {
            Ilmuna.warning('Layar Penuh', 'Browser menolak mode layar penuh: ' + (err.message || err));
        }
    };

    document.addEventListener('fullscreenchange', syncFullscreenButtonState);
    document.addEventListener('webkitfullscreenchange', syncFullscreenButtonState);

    global.kioskVerifyLogout = async function (e) {
        e.preventDefault();
        const pin = el('kioskLogoutPin').value;
        const fd = new FormData();
        fd.append('action', 'verify_logout_pin');
        fd.append('pin', pin);
        const res = await fetch(BASE + '/api/scan-attendance.php', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) {
            if (document.fullscreenElement && document.exitFullscreen) {
                try { await document.exitFullscreen(); } catch (_) {}
            }
            Ilmuna.success('Akses Diterima', data.message);
            setTimeout(() => { window.location.href = BASE + '/dashboard/admin'; }, 600);
        } else {
            audio.playError('PIN salah');
            Ilmuna.error('PIN Ditolak', data.message);
        }
    };

    document.addEventListener('DOMContentLoaded', async () => {
        initParticles();
        startClock();
        await loadState();

        scanner = new global.SiakadMultiScanner(handleScannedCode, (dev, status, text) => {
            if (dev === 'rfid' && el('statusRfid')) {
                el('statusRfid').textContent = text;
                el('statusRfid').className = 'kiosk-hw-pill is-ready';
            }
            if (dev === 'acs' && el('statusAcs')) {
                el('statusAcs').textContent = text;
                el('statusAcs').className = 'kiosk-hw-pill ' + (status === 'connected' ? 'is-ready' : '');
            }
        });

        // Trigger welcome sound 1x/hari saat interaksi pertama (kebijakan autoplay browser)
        const triggerWelcome = () => { audio.playWelcomeOnce(); document.removeEventListener('click', triggerWelcome); };
        document.addEventListener('click', triggerWelcome, { once: true });
    });
})(window);
