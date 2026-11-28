<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — UTILITAS TOKEN HASH + SALT KARTU PELAJAR (RFID & QR CODE)
 * ==============================================================================
 * Nomor unik kartu RFID DAN payload QR Code dibentuk secara deterministik dari:
 *   HMAC-SHA256( NISN + '|' + NIS + '|' + SIAKAD_CARD_HASH_SALT, APP_KEY )
 *
 * Output 16 karakter Hex Uppercase (64-bit kriptografis):
 *   - Pas tepat 16 byte di Blok 4 MIFARE Classic 1K (ACS ACR122U WebUSB)
 *   - Identik dipakai pada QR Code & Barcode 1D Kartu Pelajar B5 Landscape
 *   - Saat scan di Kiosk (scan.php -> api/scan-attendance.php), kode hasil scan
 *     dicocokkan secara constant-time (hash_equals) terhadap data siswa di DB
 *     sebelum dicatat ke tabel absensi_harian.
 * ==============================================================================
 */

if (!defined('SIAKAD_CARD_HASH_SALT')) {
    define('SIAKAD_CARD_HASH_SALT', 'ILMUNA_SIAKAD_CARD_SALT_2026_#9F4A2E7C1B8D');
}

if (!function_exists('siakad_card_hash_full')) {
    /**
     * Hasilkan hash SHA-256 penuh (64 hex) dari gabungan NISN + NIS + Salt
     */
    function siakad_card_hash_full(?string $nisn, ?string $nis): string {
        $cleanNisn = trim((string)$nisn);
        $cleanNis  = trim((string)$nis);
        $secretKey = defined('APP_KEY') ? (string)APP_KEY : 'ilmuna_siakad_app_key_2026';
        $material  = $cleanNisn . '|' . $cleanNis . '|' . SIAKAD_CARD_HASH_SALT;
        return strtoupper(hash_hmac('sha256', $material, $secretKey));
    }
}

if (!function_exists('siakad_card_token')) {
    /**
     * Token unik 16 karakter Hex Uppercase (persis 16 byte MIFARE Block 4, QR & Barcode)
     * Berbasis hash + salt dari NISN + NIS siswa.
     */
    function siakad_card_token(?string $nisn, ?string $nis): string {
        $cleanNisn = trim((string)$nisn);
        $cleanNis  = trim((string)$nis);
        if ($cleanNisn === '' && $cleanNis === '') {
            return '';
        }
        return substr(siakad_card_hash_full($cleanNisn, $cleanNis), 0, 16);
    }
}

if (!function_exists('siakad_verify_student_card_token')) {
    /**
     * Verifikasi constant-time apakah kode scan cocok dengan hash+salt NISN+NIS siswa
     */
    function siakad_verify_student_card_token(string $scannedCode, ?string $nisn, ?string $nis): bool {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($scannedCode)));
        if ($clean === '') return false;

        $expected16 = siakad_card_token($nisn, $nis);
        $expected64 = siakad_card_hash_full($nisn, $nis);
        if ($expected16 === '') return false;

        if (strlen($clean) === 16 && hash_equals($expected16, $clean)) {
            return true;
        }
        if (strlen($clean) === 64 && hash_equals($expected64, $clean)) {
            return true;
        }
        return false;
    }
}
