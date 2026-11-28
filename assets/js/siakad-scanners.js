/**
 * ==============================================================================
 * ILMUNA SIAKAD — UNIFIED 4-MODE SCANNER ADAPTER
 * ==============================================================================
 * 1. QR Kamera (html5-qrcode + fallback jsQR)
 * 2. USB Barcode / QR External (keyboard-wedge fast buffer)
 * 3. RFID Card Reader (HID Keyboard / Web Serial)
 * 4. ACS ACR122U NFC/RFID Reader (WebUSB via ACR122UManager)
 * ==============================================================================
 */
(function (global) {
    'use strict';

    class SiakadMultiScanner {
        constructor(onCodeScanned, onStatusChange) {
            this.onCodeScanned = onCodeScanned;
            this.onStatusChange = onStatusChange || function () {};
            this.qrInstance = null;
            this.qrActive = false;
            this.qrStarting = false;
            this.qrContainerId = null;
            this.acr = new global.ACR122UManager();
            this.wedgeBuf = '';
            this.wedgeLastTs = 0;
            this.initKeyboardWedge();
        }

        initKeyboardWedge() {
            document.addEventListener('keydown', (e) => {
                const tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
                if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;

                const now = Date.now();
                if (now - this.wedgeLastTs > 140) {
                    this.wedgeBuf = '';
                }
                this.wedgeLastTs = now;

                if (e.key === 'Enter') {
                    if (this.wedgeBuf.length >= 4) {
                        const scanned = this.wedgeBuf.trim();
                        this.wedgeBuf = '';
                        const isRfidHex = /^[A-Fa-f0-9]{8,16}$/.test(scanned) && !/^\d{10}$/.test(scanned);
                        this.onCodeScanned(scanned, isRfidHex ? 'RFID Card' : 'USB Barcode');
                    }
                    return;
                }
                if (e.key && e.key.length === 1) {
                    this.wedgeBuf += e.key;
                }
            });
            this.onStatusChange('rfid', 'ready', 'HID / USB Siap');
        }

        async startQrCamera(containerId) {
            if (this.qrActive || this.qrStarting) return;
            if (typeof global.Html5Qrcode !== 'function') {
                throw new Error('Pustaka html5-qrcode belum termuat. Periksa koneksi internet atau gunakan scanner external.');
            }
            this.qrStarting = true;
            this.qrContainerId = containerId;
            try {
                // Pastikan tidak ada instance atau video lama tersisa (anti double camera)
                if (this.qrInstance) {
                    try { await this.qrInstance.stop(); } catch (e) {}
                    try { this.qrInstance.clear(); } catch (e) {}
                    this.qrInstance = null;
                }
                const targetEl = document.getElementById(containerId);
                if (targetEl) targetEl.innerHTML = '';

                this.qrInstance = new global.Html5Qrcode(containerId);
                await this.qrInstance.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 220, height: 220 } },
                    (decodedText) => {
                        if (decodedText && decodedText.trim()) {
                            this.onCodeScanned(decodedText.trim(), 'QR Kamera');
                        }
                    },
                    () => {}
                );
                this.qrActive = true;
                this.onStatusChange('qr', 'active', 'Kamera QR Aktif');
            } catch (err) {
                if (this.qrInstance) {
                    try { this.qrInstance.clear(); } catch (e) {}
                    this.qrInstance = null;
                }
                const targetEl = document.getElementById(containerId);
                if (targetEl) targetEl.innerHTML = '';
                this.qrActive = false;
                throw err;
            } finally {
                this.qrStarting = false;
            }
        }

        async stopQrCamera() {
            if (this.qrInstance) {
                try { await this.qrInstance.stop(); } catch (e) {}
                try { this.qrInstance.clear(); } catch (e) {}
                this.qrInstance = null;
            }
            if (this.qrContainerId) {
                const targetEl = document.getElementById(this.qrContainerId);
                if (targetEl) targetEl.innerHTML = '';
            }
            this.qrActive = false;
            this.qrStarting = false;
            this.onStatusChange('qr', 'idle', 'Kamera QR Nonaktif');
        }

        async connectAcr122u() {
            const info = await this.acr.connect();
            this.onStatusChange('acs', 'connected', info.firmware || 'ACR122U Terhubung');
            this.acr.startPolling((uid) => {
                this.onCodeScanned(uid, 'ACS ACR122U');
            });
            return info;
        }

        async disconnectAcr122u() {
            await this.acr.disconnect();
            this.onStatusChange('acs', 'idle', 'ACS Terputus');
        }
    }

    global.SiakadMultiScanner = SiakadMultiScanner;
})(window);
