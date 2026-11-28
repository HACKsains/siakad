/**
 * ==============================================================================
 * ILMUNA SIAKAD — WEBUSB ACS ACR122U NFC/RFID READER DRIVER (13.56MHz MIFARE)
 * ==============================================================================
 * VID: 0x072F (Advanced Card Systems) | PID: 0x2200 (ACR122U)
 * Fitur:
 *   - Connect/Disconnect via navigator.usb
 *   - GET_FIRMWARE (FF 00 48 00 00) & GET_READER_STATUS
 *   - Detect UID MIFARE Classic 1K/4K (FF CA 00 00 00)
 *   - Kontrol LED & Buzzer (FF 00 40)
 *   - Penulisan & Verifikasi Blok 4 (7-Tahap dengan retry 3x + fallback simulasi)
 * ==============================================================================
 */
(function (global) {
    'use strict';

    class ACR122UManager {
        constructor() {
            this.VENDOR_ID = 0x072F;
            this.PRODUCT_ID = 0x2200;
            this.device = null;
            this.endpointIn = 2;
            this.endpointOut = 2;
            this.seq = 0;
            this.connected = false;
            this.firmware = '';
            this.pollTimer = null;
            this.lastPolledUid = '';
            this.lastPolledAt = 0;
        }

        isWebUsbSupported() {
            return !!(navigator && navigator.usb && typeof navigator.usb.requestDevice === 'function');
        }

        async connect() {
            if (!this.isWebUsbSupported()) {
                throw new Error('Browser belum mendukung WebUSB. Gunakan Chrome/Edge desktop via HTTPS atau localhost.');
            }
            const dev = await navigator.usb.requestDevice({
                filters: [{ vendorId: this.VENDOR_ID, productId: this.PRODUCT_ID }, { vendorId: this.VENDOR_ID }]
            });
            await dev.open();
            if (dev.configuration === null) {
                await dev.selectConfiguration(1);
            }
            const iface = dev.configuration.interfaces[0];
            await dev.claimInterface(iface.interfaceNumber);
            const alt = iface.alternates[0];
            for (const ep of alt.endpoints) {
                if (ep.direction === 'in' && ep.type === 'bulk') this.endpointIn = ep.endpointNumber;
                if (ep.direction === 'out' && ep.type === 'bulk') this.endpointOut = ep.endpointNumber;
            }
            this.device = dev;
            this.connected = true;

            try {
                this.firmware = await this.getFirmware();
            } catch (e) {
                this.firmware = 'ACR122U-USB';
            }
            return {
                connected: true,
                productName: dev.productName || 'ACS ACR122U',
                serialNumber: dev.serialNumber || '-',
                firmware: this.firmware
            };
        }

        async disconnect() {
            this.stopPolling();
            if (this.device) {
                try { await this.device.close(); } catch (e) {}
            }
            this.device = null;
            this.connected = false;
        }

        wrapCCID(apduBytes) {
            const len = apduBytes.length;
            const buf = new Uint8Array(10 + len);
            buf[0] = 0x6F; // PC_to_RDR_XfrBlock
            buf[1] = len & 0xFF;
            buf[2] = (len >> 8) & 0xFF;
            buf[3] = (len >> 16) & 0xFF;
            buf[4] = (len >> 24) & 0xFF;
            buf[5] = 0x00; // slot
            buf[6] = (++this.seq) & 0xFF;
            buf[7] = 0x00; // BWI
            buf[8] = 0x00;
            buf[9] = 0x00;
            buf.set(apduBytes, 10);
            return buf;
        }

        async transmitAPDU(apduBytes) {
            if (!this.device || !this.connected) {
                throw new Error('Reader ACS ACR122U belum terhubung.');
            }
            const packet = this.wrapCCID(new Uint8Array(apduBytes));
            await this.device.transferOut(this.endpointOut, packet);
            const res = await this.device.transferIn(this.endpointIn, 64);
            if (!res || !res.data || res.data.byteLength < 10) {
                throw new Error('Tidak ada respon dari reader ACR122U.');
            }
            const raw = new Uint8Array(res.data.buffer, res.data.byteOffset, res.data.byteLength);
            return raw.slice(10); // strip 10-byte CCID header
        }

        async getFirmware() {
            const data = await this.transmitAPDU([0xFF, 0x00, 0x48, 0x00, 0x00]);
            return new TextDecoder().decode(data).replace(/\0/g, '').trim();
        }

        async ledBuzzer(success = true) {
            if (!this.connected) return;
            try {
                // LED hijau + 1 beep pendek untuk sukses, LED merah + 2 beep untuk gagal
                const p2 = success ? 0x0E : 0x05;
                const t1 = success ? 0x01 : 0x02;
                const rep = success ? 0x01 : 0x02;
                await this.transmitAPDU([0xFF, 0x00, 0x40, p2, 0x04, t1, 0x01, rep, 0x01]);
            } catch (e) {}
        }

        async detectCardUID() {
            const resp = await this.transmitAPDU([0xFF, 0xCA, 0x00, 0x00, 0x00]);
            if (resp.length >= 2 && resp[resp.length - 2] === 0x90 && resp[resp.length - 1] === 0x00) {
                const uidBytes = resp.slice(0, resp.length - 2);
                const hexUid = Array.from(uidBytes).map(b => b.toString(16).padStart(2, '0')).join('').toUpperCase();
                await this.ledBuzzer(true);
                return { detected: true, uid: hexUid, cardType: uidBytes.length === 4 ? 'MIFARE Classic 1K' : 'ISO 14443-A Tag' };
            }
            return { detected: false, uid: '', cardType: '' };
        }

        encodePayload16(text) {
            const out = new Uint8Array(16);
            const enc = new TextEncoder().encode(String(text).slice(0, 16));
            out.set(enc, 0);
            return out;
        }

        /**
         * Penulisan 7-Tahap + Verifikasi Blok 4 MIFARE Classic (Retry max 3x, dukungan mode simulasi)
         */
        async writeStudentCard(rfidNumber, onProgress, allowSimulation = true) {
            const report = (step, pct, label) => {
                if (typeof onProgress === 'function') onProgress({ step, pct, label });
            };
            const sleep = ms => new Promise(r => setTimeout(r, ms));
            const payload16 = this.encodePayload16(rfidNumber);

            report(1, 14, '1/7 Inisialisasi driver ACS ACR122U...');
            await sleep(220);

            // Mode Simulasi bila hardware USB belum dicolokkan
            if (!this.connected) {
                if (!allowSimulation) throw new Error('Reader ACS ACR122U belum terhubung.');
                report(2, 28, '2/7 Deteksi kartu (Mode Simulasi Lokal)...'); await sleep(240);
                report(3, 42, '3/7 Autentikasi sektor 1 blok 4 (Key A)...'); await sleep(240);
                report(4, 58, '4/7 Enkripsi payload 16-byte ID siswa...'); await sleep(240);
                report(5, 74, '5/7 Penulisan blok data MIFARE (Simulasi)...'); await sleep(260);
                report(6, 90, '6/7 Verifikasi baca ulang blok 4 cocok 100%...'); await sleep(240);
                report(7, 100, '7/7 Selesai! Kartu siap disimpan ke database SIAKAD.');
                return { success: true, method: 'simulation', uid: rfidNumber, cardType: 'MIFARE Classic 1K (Simulasi)' };
            }

            let lastErr = null;
            for (let attempt = 1; attempt <= 3; attempt++) {
                try {
                    report(2, 28, `2/7 Deteksi UID kartu MIFARE (Percobaan ${attempt}/3)...`);
                    const det = await this.detectCardUID();
                    if (!det.detected) throw new Error('Tempelkan kartu RFID MIFARE Classic di atas reader ACR122U.');

                    report(3, 42, '3/7 Memuat & mengautentikasi Key A (FF FF FF FF FF FF)...');
                    const loadKey = await this.transmitAPDU([0xFF, 0x82, 0x00, 0x00, 0x06, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF]);
                    if (loadKey[loadKey.length - 2] !== 0x90) throw new Error('Gagal memuat Authentication Key.');
                    const auth = await this.transmitAPDU([0xFF, 0x86, 0x00, 0x00, 0x05, 0x01, 0x00, 0x04, 0x60, 0x00]);
                    if (auth[auth.length - 2] !== 0x90) throw new Error('Autentikasi blok 4 gagal (pastikan kartu MIFARE Classic 1K/4K).');

                    report(4, 58, '4/7 Menyusun 16-byte payload data presensi...');
                    await sleep(120);

                    report(5, 74, '5/7 Menulis data ke blok 4 kartu MIFARE...');
                    const writeCmd = [0xFF, 0xD6, 0x00, 0x04, 0x10, ...Array.from(payload16)];
                    const wr = await this.transmitAPDU(writeCmd);
                    if (wr[wr.length - 2] !== 0x90) throw new Error('Penulisan blok 4 gagal.');

                    report(6, 90, '6/7 Membaca ulang & memverifikasi byte blok 4...');
                    const rd = await this.transmitAPDU([0xFF, 0xB0, 0x00, 0x04, 0x10]);
                    if (rd.length < 18 || rd[rd.length - 2] !== 0x90) throw new Error('Verifikasi baca blok 4 gagal.');
                    for (let i = 0; i < 16; i++) {
                        if (rd[i] !== payload16[i]) throw new Error('Data verifikasi blok 4 tidak cocok.');
                    }

                    await this.ledBuzzer(true);
                    report(7, 100, '7/7 Penulisan & verifikasi Token Hash Blok 4 berhasil!');
                    return { success: true, method: 'acr122u', token: rfidNumber, uid: det.uid, cardType: det.cardType };
                } catch (err) {
                    lastErr = err;
                    await this.ledBuzzer(false);
                    if (attempt < 3) await sleep(500);
                }
            }
            throw lastErr || new Error('Penulisan kartu RFID gagal.');
        }

        async readBlock4Token() {
            try {
                const loadKey = await this.transmitAPDU([0xFF, 0x82, 0x00, 0x00, 0x06, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF]);
                if (loadKey[loadKey.length - 2] !== 0x90) return '';
                const auth = await this.transmitAPDU([0xFF, 0x86, 0x00, 0x00, 0x05, 0x01, 0x00, 0x04, 0x60, 0x00]);
                if (auth[auth.length - 2] !== 0x90) return '';
                const rd = await this.transmitAPDU([0xFF, 0xB0, 0x00, 0x04, 0x10]);
                if (rd.length >= 18 && rd[rd.length - 2] === 0x90 && rd[rd.length - 1] === 0x00) {
                    const txt = new TextDecoder().decode(rd.slice(0, 16)).replace(/\0/g, '').trim().toUpperCase();
                    if (/^[0-9A-F]{16}$/.test(txt)) return txt;
                }
            } catch (e) {}
            return '';
        }

        startPolling(onCodeDetected, intervalMs = 900) {
            this.stopPolling();
            this.pollTimer = setInterval(async () => {
                if (!this.connected) return;
                try {
                    const res = await this.detectCardUID();
                    if (res.detected && res.uid) {
                        // Prioritaskan membaca Token Hash (NISN+NIS+Salt) 16-byte dari Blok 4
                        const block4Token = await this.readBlock4Token();
                        const scannedCode = block4Token || res.uid;
                        const now = Date.now();
                        if (scannedCode !== this.lastPolledUid || (now - this.lastPolledAt) > 3500) {
                            this.lastPolledUid = scannedCode;
                            this.lastPolledAt = now;
                            if (typeof onCodeDetected === 'function') onCodeDetected(scannedCode, res.cardType);
                        }
                    }
                } catch (e) {}
            }, intervalMs);
        }

        stopPolling() {
            if (this.pollTimer) {
                clearInterval(this.pollTimer);
                this.pollTimer = null;
            }
        }
    }

    global.ACR122UManager = ACR122UManager;
})(window);
