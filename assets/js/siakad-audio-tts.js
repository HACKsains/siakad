/**
 * ==============================================================================
 * ILMUNA SIAKAD — ENGINE AUDIO WEB AUDIO API & TTS BAHASA INDONESIA
 * ==============================================================================
 * - Welcome Chime -> TTS 1x/hari
 * - Pengumuman 6 Batas Waktu Otomatis 1x/hari
 * - Suara Scan, Sukses, Terlambat, Duplikat, Mode Switch & Error
 * - Auto-Reset localStorage otomatis tiap pergantian tanggal (24 jam)
 * ==============================================================================
 */
(function (global) {
    'use strict';

    class SiakadAudioTTS {
        constructor() {
            this.ctx = null;
            this.ttsEnabled = true;
            this.welcomeEnabled = true;
            this.ensureDailyReset();
        }

        todayKey() {
            const d = new Date();
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        }

        ensureDailyReset() {
            const today = this.todayKey();
            try {
                const last = localStorage.getItem('siakad_kiosk_last_reset');
                if (last !== today) {
                    const keysToClear = [];
                    for (let i = 0; i < localStorage.length; i++) {
                        const k = localStorage.key(i);
                        if (k && (k.startsWith('playedBoundaries_') || k.startsWith('welcomePlayed_') || k === 'recentSubmissions' || k === 'processedStudents')) {
                            keysToClear.push(k);
                        }
                    }
                    keysToClear.forEach(k => localStorage.removeItem(k));
                    localStorage.setItem('siakad_kiosk_last_reset', today);
                }
            } catch (e) {}
        }

        getAudioContext() {
            if (!this.ctx) {
                const AC = global.AudioContext || global.webkitAudioContext;
                if (AC) this.ctx = new AC();
            }
            if (this.ctx && this.ctx.state === 'suspended') {
                this.ctx.resume().catch(() => {});
            }
            return this.ctx;
        }

        playTone(freq, duration = 0.14, type = 'sine', volume = 0.18, delay = 0) {
            const ctx = this.getAudioContext();
            if (!ctx) return;
            try {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = type;
                osc.frequency.setValueAtTime(freq, ctx.currentTime + delay);
                gain.gain.setValueAtTime(0.001, ctx.currentTime + delay);
                gain.gain.exponentialRampToValueAtTime(volume, ctx.currentTime + delay + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + delay + duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + delay);
                osc.stop(ctx.currentTime + delay + duration + 0.02);
            } catch (e) {}
        }

        speak(text) {
            if (!this.ttsEnabled || !('speechSynthesis' in global)) return;
            try {
                global.speechSynthesis.cancel();
                const utt = new SpeechSynthesisUtterance(String(text));
                utt.lang = 'id-ID';
                utt.rate = 1.02;
                utt.pitch = 1.0;
                const voices = global.speechSynthesis.getVoices();
                const idVoice = voices.find(v => (v.lang || '').toLowerCase().includes('id'));
                if (idVoice) utt.voice = idVoice;
                global.speechSynthesis.speak(utt);
            } catch (e) {}
        }

        playWelcomeOnce() {
            this.ensureDailyReset();
            if (!this.welcomeEnabled) return;
            const key = 'welcomePlayed_' + this.todayKey();
            try { if (localStorage.getItem(key) === '1') return; } catch (e) {}
            // Chime Nusantara 4-nada lembut -> lalu TTS agar tidak bertabrakan
            this.playTone(523.25, 0.22, 'sine', 0.16, 0.0);
            this.playTone(659.25, 0.22, 'sine', 0.16, 0.22);
            this.playTone(783.99, 0.25, 'sine', 0.18, 0.44);
            this.playTone(1046.5, 0.45, 'triangle', 0.16, 0.68);
            setTimeout(() => {
                this.speak('Selamat datang di sistem presensi digital Ilmuna SIAKAD');
            }, 1180);
            try { localStorage.setItem(key, '1'); } catch (e) {}
        }

        playScanBeep() {
            this.playTone(1180, 0.09, 'sine', 0.18, 0);
        }

        playSuccess(nama) {
            this.playTone(660, 0.12, 'sine', 0.18, 0);
            this.playTone(880, 0.18, 'sine', 0.2, 0.12);
            this.speak('Terima kasih ' + (nama || '') + ', presensi berhasil');
        }

        playLate(nama, minutes) {
            this.playTone(440, 0.18, 'triangle', 0.22, 0);
            this.playTone(349.23, 0.25, 'triangle', 0.22, 0.2);
            this.speak('Perhatian ' + (nama || '') + ', Anda terlambat ' + (minutes || '') + ' menit. Silakan cetak surat izin masuk.');
        }

        playDuplicate() {
            this.playTone(520, 0.12, 'square', 0.12, 0);
            this.playTone(520, 0.12, 'square', 0.12, 0.16);
            this.speak('Anda sudah melakukan presensi hari ini');
        }

        playError(msg) {
            this.playTone(260, 0.28, 'sawtooth', 0.16, 0);
            this.speak(msg || 'Waktu presensi ditutup atau kode tidak dikenali');
        }

        announceBoundaryOnce(boundaryId, text) {
            this.ensureDailyReset();
            const key = 'playedBoundaries_' + this.todayKey();
            let played = {};
            try { played = JSON.parse(localStorage.getItem(key) || '{}'); } catch (e) {}
            if (played[boundaryId]) return;
            played[boundaryId] = true;
            try { localStorage.setItem(key, JSON.stringify(played)); } catch (e) {}
            this.playTone(740, 0.18, 'sine', 0.18, 0);
            this.playTone(987.77, 0.28, 'sine', 0.18, 0.2);
            setTimeout(() => this.speak(text), 520);
        }
    }

    global.SiakadAudioTTS = SiakadAudioTTS;
})(window);
