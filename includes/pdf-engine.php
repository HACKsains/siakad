<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — PURE-PHP PDF 1.4 ENGINE (KUITANSI & BUKTI MUTASI GSM)
 * ==============================================================================
 * Menghasilkan berkas PDF 1.4 biner asli (tanpa dependensi eksternal / Composer),
 * lengkap dengan warna tema Lumina Gold, tabel terstruktur, dan gambar QR Code
 * verifikasi tertanam (FlateDecode RGB XObject) yang siap dilampirkan langsung
 * ke Gmail (Google Apps Script Relay maupun SMTP MIME multipart/mixed) serta
 * diunduh langsung dari browser.
 * ==============================================================================
 */

if (!defined('BASE_PATH')) {
    require_once __DIR__ . '/../config.php';
}
require_once BASE_PATH . '/includes/qrcode_engine.php';

if (!class_exists('SiakadSimplePdf')) {
    class SiakadSimplePdf {
        private const PT_PER_MM = 2.8346456693;

        /** @var array<int, array{w: float, h: float, stream: string, images: array<string,int>}> */
        private array $pages = [];
        private int $currentPage = -1;

        /** @var array<int, array{w: int, h: int, data: string}> */
        private array $images = [];

        public function addPage(float $widthMm = 210.0, float $heightMm = 297.0): void {
            $this->pages[] = [
                'w'      => $widthMm * self::PT_PER_MM,
                'h'      => $heightMm * self::PT_PER_MM,
                'stream' => '',
                'images' => [],
            ];
            $this->currentPage = count($this->pages) - 1;
        }

        private function pt(float $mm): float {
            return $mm * self::PT_PER_MM;
        }

        private function yPt(float $yMm): float {
            return $this->pages[$this->currentPage]['h'] - ($yMm * self::PT_PER_MM);
        }

        private function append(string $cmd): void {
            $this->pages[$this->currentPage]['stream'] .= $cmd . "\n";
        }

        private function hexToRgb(string $hex): array {
            $hex = ltrim(trim($hex), '#');
            if (strlen($hex) === 3) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }
            if (strlen($hex) !== 6) {
                return [0.0, 0.0, 0.0];
            }
            return [
                round(hexdec(substr($hex, 0, 2)) / 255, 4),
                round(hexdec(substr($hex, 2, 2)) / 255, 4),
                round(hexdec(substr($hex, 4, 2)) / 255, 4),
            ];
        }

        private function encodeText(string $text): string {
            $text = str_replace(
                ["\r\n", "\r", "\n", "·", "•", "—", "–", "’", "‘", "“", "”", "×", "Rp\xc2\xa0"],
                [' ', ' ', ' ', '-', '-', '-', '-', "'", "'", '"', '"', 'x', 'Rp '],
                $text
            );
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted === false) {
                $converted = preg_replace('/[^\x20-\x7E]/', ' ', $text);
            }
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
        }

        public function estimateTextWidthMm(string $text, float $fontSizePt, string $font = 'F1'): float {
            $raw = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($raw === false) $raw = $text;
            $len = strlen($raw);
            if ($font === 'F3') {
                // Courier monospace = 0.60 em per char
                return ($len * $fontSizePt * 0.60) / self::PT_PER_MM;
            }
            $factor = ($font === 'F2') ? 0.555 : 0.525;
            $units  = 0.0;
            for ($i = 0; $i < $len; $i++) {
                $ch = $raw[$i];
                if (str_contains('ilI1.,:;|! ', $ch)) {
                    $units += 0.28;
                } elseif (str_contains('ftjr()-/', $ch)) {
                    $units += 0.36;
                } elseif (str_contains('MWm@%', $ch)) {
                    $units += 0.82;
                } elseif (ctype_upper($ch)) {
                    $units += 0.68;
                } else {
                    $units += $factor;
                }
            }
            return ($units * $fontSizePt) / self::PT_PER_MM;
        }

        public function rectFill(float $xMm, float $yMm, float $wMm, float $hMm, string $hexColor): void {
            [$r, $g, $b] = $this->hexToRgb($hexColor);
            $x = $this->pt($xMm);
            $y = $this->yPt($yMm + $hMm);
            $w = $this->pt($wMm);
            $h = $this->pt($hMm);
            $this->append(sprintf('q %.4F %.4F %.4F rg %.2F %.2F %.2F %.2F re f Q', $r, $g, $b, $x, $y, $w, $h));
        }

        public function rectStroke(float $xMm, float $yMm, float $wMm, float $hMm, string $hexColor, float $lineWidthPt = 0.7): void {
            [$r, $g, $b] = $this->hexToRgb($hexColor);
            $x = $this->pt($xMm);
            $y = $this->yPt($yMm + $hMm);
            $w = $this->pt($wMm);
            $h = $this->pt($hMm);
            $this->append(sprintf('q %.2F w %.4F %.4F %.4F RG %.2F %.2F %.2F %.2F re S Q', $lineWidthPt, $r, $g, $b, $x, $y, $w, $h));
        }

        public function rectFillStroke(float $xMm, float $yMm, float $wMm, float $hMm, string $fillHex, string $strokeHex, float $lineWidthPt = 0.7): void {
            [$fr, $fg, $fb] = $this->hexToRgb($fillHex);
            [$sr, $sg, $sb] = $this->hexToRgb($strokeHex);
            $x = $this->pt($xMm);
            $y = $this->yPt($yMm + $hMm);
            $w = $this->pt($wMm);
            $h = $this->pt($hMm);
            $this->append(sprintf(
                'q %.2F w %.4F %.4F %.4F rg %.4F %.4F %.4F RG %.2F %.2F %.2F %.2F re B Q',
                $lineWidthPt, $fr, $fg, $fb, $sr, $sg, $sb, $x, $y, $w, $h
            ));
        }

        public function line(float $x1Mm, float $y1Mm, float $x2Mm, float $y2Mm, string $hexColor, float $lineWidthPt = 0.5, bool $dashed = false): void {
            [$r, $g, $b] = $this->hexToRgb($hexColor);
            $dash = $dashed ? '[2.5 2] 0 d ' : '';
            $this->append(sprintf(
                'q %s%.2F w %.4F %.4F %.4F RG %.2F %.2F m %.2F %.2F l S Q',
                $dash, $lineWidthPt, $r, $g, $b,
                $this->pt($x1Mm), $this->yPt($y1Mm),
                $this->pt($x2Mm), $this->yPt($y2Mm)
            ));
        }

        public function text(
            float $xMm,
            float $yMm,
            string $text,
            float $fontSizePt = 9.5,
            string $font = 'F1',
            string $hexColor = '#0F1D2F',
            string $align = 'L',
            float $boxWidthMm = 0.0
        ): void {
            [$r, $g, $b] = $this->hexToRgb($hexColor);
            $drawX = $xMm;
            if ($boxWidthMm > 0.0 && $align !== 'L') {
                $tw = $this->estimateTextWidthMm($text, $fontSizePt, $font);
                if ($align === 'C') {
                    $drawX = $xMm + max(0.0, ($boxWidthMm - $tw) / 2.0);
                } elseif ($align === 'R') {
                    $drawX = $xMm + max(0.0, $boxWidthMm - $tw);
                }
            }
            $esc = $this->encodeText($text);
            $baselineY = $this->yPt($yMm) - ($fontSizePt * 0.78);
            $this->append(sprintf(
                'q BT /%s %.2F Tf %.4F %.4F %.4F rg 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q',
                $font, $fontSizePt, $r, $g, $b, $this->pt($drawX), $baselineY, $esc
            ));
        }

        public function wrapText(string $text, float $maxWidthMm, float $fontSizePt, string $font = 'F1', int $maxLines = 3): array {
            $words = preg_split('/\s+/', trim($text)) ?: [];
            $lines = [];
            $curr  = '';
            foreach ($words as $w) {
                $test = $curr === '' ? $w : ($curr . ' ' . $w);
                if ($this->estimateTextWidthMm($test, $fontSizePt, $font) <= $maxWidthMm || $curr === '') {
                    $curr = $test;
                } else {
                    $lines[] = $curr;
                    $curr = $w;
                    if (count($lines) >= $maxLines) {
                        $curr = '';
                        break;
                    }
                }
            }
            if ($curr !== '' && count($lines) < $maxLines) {
                $lines[] = $curr;
            }
            return $lines ?: [''];
        }

        public function textWrapped(
            float $xMm,
            float $yMm,
            float $maxWidthMm,
            string $text,
            float $fontSizePt = 9.0,
            string $font = 'F1',
            string $hexColor = '#0F1D2F',
            float $lineHeightMm = 4.2,
            int $maxLines = 3,
            string $align = 'L'
        ): float {
            $lines = $this->wrapText($text, $maxWidthMm, $fontSizePt, $font, $maxLines);
            $y = $yMm;
            foreach ($lines as $ln) {
                $this->text($xMm, $y, $ln, $fontSizePt, $font, $hexColor, $align, $maxWidthMm);
                $y += $lineHeightMm;
            }
            return $y;
        }

        /**
         * Tanamkan resource/GdImage (contoh: QR Code) sebagai PDF Image XObject RGB FlateDecode
         */
        public function addGdImage($gdImage, float $xMm, float $yMm, float $wMm, float $hMm): void {
            if (!$gdImage) return;
            $iw = imagesx($gdImage);
            $ih = imagesy($gdImage);
            if ($iw <= 0 || $ih <= 0) return;

            $rgb = '';
            for ($py = 0; $py < $ih; $py++) {
                for ($px = 0; $px < $iw; $px++) {
                    $c = imagecolorat($gdImage, $px, $py);
                    $rgba = imagecolorsforindex($gdImage, $c);
                    $rgb .= chr((int)$rgba['red']) . chr((int)$rgba['green']) . chr((int)$rgba['blue']);
                }
            }
            $compressed = gzcompress($rgb, 6);
            if ($compressed === false) return;

            $imgIdx = count($this->images) + 1;
            $this->images[$imgIdx] = [
                'w'    => $iw,
                'h'    => $ih,
                'data' => $compressed,
            ];
            $imName = 'Im' . $imgIdx;
            $this->pages[$this->currentPage]['images'][$imName] = $imgIdx;

            $x = $this->pt($xMm);
            $y = $this->yPt($yMm + $hMm);
            $w = $this->pt($wMm);
            $h = $this->pt($hMm);
            $this->append(sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q', $w, $h, $x, $y, $imName));
        }

        public function output(): string {
            if (empty($this->pages)) {
                $this->addPage();
            }

            $objects = [];
            // Reserve 1 = Catalog, 2 = Pages, 3 = F1, 4 = F2, 5 = F3
            $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
            $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
            $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>';

            $nextObj = 6;

            // Image XObjects
            $imageObjMap = [];
            foreach ($this->images as $imgIdx => $img) {
                $objId = $nextObj++;
                $imageObjMap[$imgIdx] = $objId;
                $len = strlen($img['data']);
                $objects[$objId] = "<< /Type /XObject /Subtype /Image /Width {$img['w']} /Height {$img['h']} "
                    . "/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length {$len} >>\n"
                    . "stream\n" . $img['data'] . "\nendstream";
            }

            // Page & Content objects
            $pageObjIds = [];
            foreach ($this->pages as $pg) {
                $contentObjId = $nextObj++;
                $compressed   = gzcompress($pg['stream'], 6);
                if ($compressed !== false) {
                    $cLen = strlen($compressed);
                    $objects[$contentObjId] = "<< /Filter /FlateDecode /Length {$cLen} >>\nstream\n{$compressed}\nendstream";
                } else {
                    $cLen = strlen($pg['stream']);
                    $objects[$contentObjId] = "<< /Length {$cLen} >>\nstream\n{$pg['stream']}\nendstream";
                }

                $xObjDict = '';
                if (!empty($pg['images'])) {
                    $parts = [];
                    foreach ($pg['images'] as $imName => $imgIdx) {
                        $parts[] = '/' . $imName . ' ' . $imageObjMap[$imgIdx] . ' 0 R';
                    }
                    $xObjDict = ' /XObject << ' . implode(' ', $parts) . ' >>';
                }

                $pageObjId = $nextObj++;
                $pageObjIds[] = $pageObjId;
                $wPt = sprintf('%.2F', $pg['w']);
                $hPt = sprintf('%.2F', $pg['h']);
                $objects[$pageObjId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$wPt} {$hPt}] "
                    . "/Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >>{$xObjDict} >> "
                    . "/Contents {$contentObjId} 0 R >>";
            }

            $kidsStr = implode(' ', array_map(fn($id) => $id . ' 0 R', $pageObjIds));
            $objects[2] = '<< /Type /Pages /Kids [' . $kidsStr . '] /Count ' . count($pageObjIds) . ' >>';
            $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';

            ksort($objects);

            $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
            $offsets = [0 => 0];
            foreach ($objects as $id => $body) {
                $offsets[$id] = strlen($pdf);
                $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
            }

            $xrefOffset = strlen($pdf);
            $count = count($objects) + 1;
            $pdf .= "xref\n0 {$count}\n";
            $pdf .= "0000000000 65535 f \n";
            for ($i = 1; $i < $count; $i++) {
                $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
            }
            $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

            return $pdf;
        }
    }
}

if (!function_exists('siakad_sanitize_pdf_filename')) {
    function siakad_sanitize_pdf_filename(string $name): string {
        $clean = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $name);
        $clean = preg_replace('/_+/', '_', (string)$clean);
        $clean = trim((string)$clean, '_');
        if ($clean === '') $clean = 'Dokumen_SIAKAD.pdf';
        if (!preg_match('/\.pdf$/i', $clean)) $clean .= '.pdf';
        return $clean;
    }
}

/**
 * Ambil data lengkap pembayaran + tagihan + siswa + mutasi dari database untuk generator PDF
 */
if (!function_exists('siakad_gsm_fetch_receipt_context')) {
    function siakad_gsm_fetch_receipt_context(PDO $pdo, int $idPembayaran = 0, int $idTagihan = 0): ?array {
        if ($idPembayaran > 0) {
            $st = $pdo->prepare("
                SELECT p.*, t.kode_tagihan, t.tahun_pelajaran, t.bulan_angka, t.tahun_tagihan,
                       t.nominal_dasar, t.potongan, t.nominal_tagihan,
                       s.nama_lengkap, s.nis, s.nisn, k.nama_kelas,
                       m.kode_mutasi, m.jenis AS mutasi_jenis, m.saldo_setelah, m.dicatat_oleh, m.tanggal_mutasi, m.keterangan AS mutasi_ket
                FROM gsm_pembayaran p
                JOIN gsm_tagihan t ON t.id = p.id_tagihan
                JOIN siakad_siswa s ON s.id = p.id_siswa
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
                WHERE p.id = :pid AND p.status_verifikasi = 'verified'
                LIMIT 1
            ");
            $st->execute(['pid' => $idPembayaran]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        }

        if ($idTagihan > 0) {
            $st = $pdo->prepare("
                SELECT p.*, t.kode_tagihan, t.tahun_pelajaran, t.bulan_angka, t.tahun_tagihan,
                       t.nominal_dasar, t.potongan, t.nominal_tagihan,
                       s.nama_lengkap, s.nis, s.nisn, k.nama_kelas,
                       m.kode_mutasi, m.jenis AS mutasi_jenis, m.saldo_setelah, m.dicatat_oleh, m.tanggal_mutasi, m.keterangan AS mutasi_ket
                FROM gsm_pembayaran p
                JOIN gsm_tagihan t ON t.id = p.id_tagihan
                JOIN siakad_siswa s ON s.id = p.id_siswa
                LEFT JOIN siakad_kelas k ON k.id = s.id_kelas
                LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
                WHERE p.id_tagihan = :tid AND p.status_verifikasi = 'verified'
                ORDER BY p.id DESC LIMIT 1
            ");
            $st->execute(['tid' => $idTagihan]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        }

        return null;
    }
}

/**
 * 1. GENERATOR PDF KUITANSI RESMI PEMBAYARAN GSM (A5 Landscape 210 x 148 mm + QR Code Verifikasi)
 */
if (!function_exists('siakad_build_gsm_kuitansi_pdf_bytes')) {
    function siakad_build_gsm_kuitansi_pdf_bytes(PDO $pdo, array $ctx): array {
        $sekolah = siakad_get_sekolah($pdo);

        // Lengkapi dari DB jika id_pembayaran / id_tagihan tersedia
        $dbRow = null;
        if (!empty($ctx['id_pembayaran']) || !empty($ctx['id_tagihan'])) {
            $dbRow = siakad_gsm_fetch_receipt_context(
                $pdo,
                (int)($ctx['id_pembayaran'] ?? 0),
                (int)($ctx['id_tagihan'] ?? 0)
            );
        }

        $kodeTrx    = (string)($dbRow['kode_transaksi'] ?? $ctx['kode_mutasi'] ?? $ctx['kode_transaksi'] ?? 'GSM-DEMO');
        $kodeMutasi = (string)($dbRow['kode_mutasi'] ?? $ctx['kode_mutasi'] ?? $kodeTrx);
        $namaSiswa  = (string)($dbRow['nama_lengkap'] ?? $ctx['nama_siswa'] ?? '-');
        $nis        = (string)($dbRow['nis'] ?? $ctx['nis'] ?? '-');
        $nisn       = (string)($dbRow['nisn'] ?? $ctx['nisn'] ?? '-');
        $kelas      = (string)($dbRow['nama_kelas'] ?? $ctx['nama_kelas'] ?? '-');
        $tp         = (string)($dbRow['tahun_pelajaran'] ?? $ctx['tahun_pelajaran'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027'));
        $bulanLabel = $dbRow
            ? (siakad_bulan_indo((int)$dbRow['bulan_angka']) . ' ' . (int)$dbRow['tahun_tagihan'])
            : (string)($ctx['bulan_label'] ?? siakad_bulan_indo((int)date('n')) . ' ' . date('Y'));
        $nominal    = (float)($dbRow['nominal_bayar'] ?? $ctx['nominal_bayar'] ?? 0);
        $metode     = (string)($dbRow['metode_bayar'] ?? $ctx['metode_bayar'] ?? 'Tunai');
        $provider   = (string)($dbRow['gateway_provider'] ?? $ctx['gateway_provider'] ?? '');
        $metodeFull = $metode . ($provider !== '' && strtolower($provider) !== 'cash' ? ' (' . strtoupper($provider) . ')' : '');
        $tglRaw     = (string)($dbRow['verified_at'] ?? $dbRow['tanggal_bayar'] ?? $ctx['verified_at'] ?? date('Y-m-d H:i:s'));
        $tglLabel   = siakad_tanggal_indo($tglRaw, true);
        $petugas    = (string)($dbRow['dicatat_oleh'] ?? $ctx['verified_by'] ?? 'Bendahara GSM');
        $isDemo     = !empty($ctx['is_demo']);

        $namaSekolah = (string)($sekolah['nama_sekolah'] ?? 'Ilmuna Academy');
        $alamatSek   = trim((string)($sekolah['alamat'] ?? ''));
        $npsnSek     = trim((string)($sekolah['npsn'] ?? ''));
        $subSekolah  = $namaSekolah . ($npsnSek !== '' ? ' | NPSN: ' . $npsnSek : '') . ($alamatSek !== '' ? ' | ' . $alamatSek : '');

        $pdf = new SiakadSimplePdf();
        $pdf->addPage(210.0, 148.0); // A5 Landscape

        // Bingkai utama kuitansi
        $m = 8.0;
        $w = 210.0 - ($m * 2); // 194 mm
        $h = 148.0 - ($m * 2); // 132 mm
        $pdf->rectFillStroke($m, $m, $w, $h, '#FFFFFF', '#1D3B5E', 1.4);

        // Header Navy + Gold Bottom Bar
        $hdrH = 23.0;
        $pdf->rectFill($m, $m, $w, $hdrH, '#1D3B5E');
        $pdf->rectFill($m, $m + $hdrH, $w, 1.8, '#52B2DC');

        $titleText = $isDemo ? 'KUITANSI PEMBAYARAN GSM (CONTOH UJI)' : 'KUITANSI PEMBAYARAN GSM';
        $pdf->text($m + 7, $m + 5.0, $titleText, 14.0, 'F2', '#FFFFFF');
        $pdf->textWrapped($m + 7, $m + 12.2, 128.0, $subSekolah, 7.6, 'F1', '#BAE6FD', 3.4, 2);

        // Badge LUNAS di kanan header
        $badgeW = 46.0;
        $badgeX = $m + $w - $badgeW - 6.0;
        $pdf->rectFillStroke($badgeX, $m + 6.5, $badgeW, 10.0, '#0D7A87', '#34D399', 1.0);
        $pdf->text($badgeX, $m + 9.2, $isDemo ? 'UJI COBA SYSTEM' : 'LUNAS - TERVERIFIKASI', 8.2, 'F2', '#FFFFFF', 'C', $badgeW);

        // Konten Kiri (Tabel Rincian) & Kanan (QR Verifikasi)
        $bodyY = $m + $hdrH + 6.0; // ~37 mm
        $leftX = $m + 7.0;
        $lblW  = 43.0;
        $valX  = $leftX + $lblW;
        $valW  = 91.0;

        $rows = [
            ['No. Kuitansi / Mutasi', $kodeMutasi, 'F3', '#1D3B5E'],
            ['Nama Peserta Didik',    $namaSiswa, 'F2', '#0F1D2F'],
            ['NIS / NISN - Kelas',    $nis . ' / ' . $nisn . '  |  ' . $kelas, 'F1', '#0F1D2F'],
            ['Untuk Pembayaran',      'Iuran Gerakan Sekolah Mengaji (GSM) - ' . $bulanLabel . ' (TP ' . $tp . ')', 'F2', '#0F1D2F'],
            ['Metode Pembayaran',     $metodeFull, 'F1', '#0F1D2F'],
            ['Tanggal Pelunasan',     $tglLabel, 'F1', '#0F1D2F'],
        ];

        $y = $bodyY;
        foreach ($rows as $idx => $r) {
            $pdf->text($leftX, $y, $r[0], 8.6, 'F1', '#64748B');
            $pdf->text($valX - 3.0, $y, ':', 8.6, 'F2', '#64748B');
            $endY = $pdf->textWrapped($valX, $y, $valW, $r[1], 8.8, $r[2], $r[3], 3.9, 2);
            $rowBottom = max($y + 5.2, $endY + 1.0);
            if ($idx < count($rows) - 1) {
                $pdf->line($leftX, $rowBottom, $leftX + $lblW + $valW, $rowBottom, '#CBD5E1', 0.4, true);
            }
            $y = $rowBottom + 2.2;
        }

        // Kotak Total Dibayar (Amber / Lumina Gold)
        $amtY = max($y + 1.5, 97.0);
        $amtW = $lblW + $valW;
        $pdf->rectFillStroke($leftX, $amtY, $amtW, 14.5, '#E0F2FE', '#52B2DC', 1.1);
        $pdf->text($leftX + 5.0, $amtY + 4.8, 'TOTAL DIBAYAR (LUNAS)', 8.5, 'F2', '#1D3B5E');
        $pdf->text($leftX + 5.0, $amtY + 4.0, siakad_format_rupiah($nominal), 14.5, 'F2', '#1D3B5E', 'R', $amtW - 10.0);

        // Kolom Kanan: QR Code Verifikasi Asli
        $qrBoxX = $leftX + $amtW + 6.0;
        $qrBoxW = ($m + $w - 6.0) - $qrBoxX; // ~41 mm
        $qrSize = 35.0;
        $qrX    = $qrBoxX + (($qrBoxW - $qrSize) / 2.0);
        $qrY    = $bodyY + 2.0;

        $pdf->rectFillStroke($qrX - 1.5, $qrY - 1.5, $qrSize + 3.0, $qrSize + 3.0, '#FFFFFF', '#CBD5E1', 0.6);
        $qrText = 'SIAKAD-GSM|' . $kodeTrx . '|' . $nis . '|' . (int)round($nominal) . '|LUNAS';
        if (class_exists('QRCode')) {
            $qr = new QRCode($qrText, ['s' => 'qrm', 'sf' => 4, 'p' => 2, 'fc' => '1D3B5E', 'bc' => 'FFFFFF']);
            $im = $qr->render_image();
            if ($im) {
                $pdf->addGdImage($im, $qrX, $qrY, $qrSize, $qrSize);
                imagedestroy($im);
            }
        }
        $pdf->textWrapped($qrBoxX, $qrY + $qrSize + 4.0, $qrBoxW, 'Scan QR untuk verifikasi keaslian kuitansi resmi SIAKAD', 6.8, 'F1', '#64748B', 3.0, 3, 'C');

        // Footer Bar
        $footH = 16.5;
        $footY = $m + $h - $footH;
        $pdf->rectFill($m + 0.5, $footY, $w - 1.0, $footH - 0.5, '#F8FAFC');
        $pdf->line($m, $footY, $m + $w, $footY, '#E2E8F0', 0.6);

        $pdf->text($leftX, $footY + 4.2, 'Petugas / Verifikator:', 7.8, 'F1', '#64748B');
        $pdf->text($leftX, $footY + 8.6, $petugas, 9.0, 'F2', '#1D3B5E');

        $stampW = 56.0;
        $stampX = $m + $w - $stampW - 7.0;
        $pdf->rectFillStroke($stampX, $footY + 3.8, $stampW, 9.0, '#ECFDF5', '#059669', 1.1);
        $pdf->text($stampX, $footY + 6.4, 'SAH & LUNAS - ILMUNA SIAKAD', 7.8, 'F2', '#059669', 'C', $stampW);

        $safeSlug = preg_replace('/[^a-zA-Z0-9\-]/', '_', $kodeMutasi);
        return [
            'filename' => siakad_sanitize_pdf_filename('Kuitansi_GSM_' . $safeSlug . '.pdf'),
            'mimeType' => 'application/pdf',
            'bytes'    => $pdf->output(),
        ];
    }
}

/**
 * 2. GENERATOR PDF BUKTI MUTASI & RIWAYAT PEMBAYARAN GSM SISWA (A4 Portrait 210 x 297 mm)
 */
if (!function_exists('siakad_build_gsm_mutasi_pdf_bytes')) {
    function siakad_build_gsm_mutasi_pdf_bytes(PDO $pdo, array $ctx): array {
        $sekolah = siakad_get_sekolah($pdo);

        $dbRow = null;
        if (!empty($ctx['id_pembayaran']) || !empty($ctx['id_tagihan'])) {
            $dbRow = siakad_gsm_fetch_receipt_context(
                $pdo,
                (int)($ctx['id_pembayaran'] ?? 0),
                (int)($ctx['id_tagihan'] ?? 0)
            );
        }

        $idSiswa    = (int)($dbRow['id_siswa'] ?? $ctx['id_siswa'] ?? 0);
        $kodeMutasi = (string)($dbRow['kode_mutasi'] ?? $ctx['kode_mutasi'] ?? $ctx['kode_transaksi'] ?? 'GSM-DEMO');
        $namaSiswa  = (string)($dbRow['nama_lengkap'] ?? $ctx['nama_siswa'] ?? '-');
        $nis        = (string)($dbRow['nis'] ?? $ctx['nis'] ?? '-');
        $nisn       = (string)($dbRow['nisn'] ?? $ctx['nisn'] ?? '-');
        $kelas      = (string)($dbRow['nama_kelas'] ?? $ctx['nama_kelas'] ?? '-');
        $tp         = (string)($dbRow['tahun_pelajaran'] ?? $ctx['tahun_pelajaran'] ?? ($sekolah['tahun_pelajaran_aktif'] ?? '2026/2027'));
        $bulanLabel = $dbRow
            ? (siakad_bulan_indo((int)$dbRow['bulan_angka']) . ' ' . (int)$dbRow['tahun_tagihan'])
            : (string)($ctx['bulan_label'] ?? siakad_bulan_indo((int)date('n')) . ' ' . date('Y'));
        $nominal    = (float)($dbRow['nominal_bayar'] ?? $ctx['nominal_bayar'] ?? 0);
        $metode     = (string)($dbRow['metode_bayar'] ?? $ctx['metode_bayar'] ?? 'Tunai');
        $tglRaw     = (string)($dbRow['tanggal_mutasi'] ?? $dbRow['verified_at'] ?? $ctx['verified_at'] ?? date('Y-m-d H:i:s'));
        $tglLabel   = siakad_tanggal_indo($tglRaw, true);
        $petugas    = (string)($dbRow['dicatat_oleh'] ?? $ctx['verified_by'] ?? 'Bendahara GSM');
        $ketMutasi  = (string)($dbRow['mutasi_ket'] ?? ('GSM ' . $bulanLabel . ' - ' . $namaSiswa . ' (' . $kelas . ') [' . $metode . ']'));
        $isDemo     = !empty($ctx['is_demo']);

        // Ambil riwayat tagihan & mutasi GSM siswa S.D. BULAN HARI INI (bukan 1 tahun penuh ke depan)
        $curYear  = (int)date('Y');
        $curMonth = (int)date('n');
        $curYm    = ($curYear * 100) + $curMonth;
        $curTid   = (int)($dbRow['id_tagihan'] ?? $ctx['id_tagihan'] ?? 0);
        $periodeSampaiLabel = siakad_bulan_indo($curMonth) . ' ' . $curYear;

        $riwayat = [];
        if ($idSiswa > 0) {
            $stR = $pdo->prepare("
                SELECT t.bulan_angka, t.tahun_tagihan, t.kode_tagihan, t.nominal_tagihan, t.status, t.lunas_at,
                       p.kode_transaksi, p.metode_bayar, p.verified_at, m.kode_mutasi, m.tanggal_mutasi
                FROM gsm_tagihan t
                LEFT JOIN gsm_pembayaran p ON p.id_tagihan = t.id AND p.status_verifikasi = 'verified'
                LEFT JOIN gsm_mutasi_kas m ON m.id_pembayaran = p.id
                WHERE t.id_siswa = :sid
                  AND t.tahun_pelajaran = :tp
                  AND (((t.tahun_tagihan * 100) + t.bulan_angka) <= :cur_ym OR t.id = :cur_tid)
                ORDER BY t.tahun_tagihan ASC, t.bulan_angka ASC
            ");
            $stR->execute([
                'sid'     => $idSiswa,
                'tp'      => $tp,
                'cur_ym'  => $curYm,
                'cur_tid' => $curTid,
            ]);
            $riwayat = $stR->fetchAll(PDO::FETCH_ASSOC);
        }

        if (empty($riwayat)) {
            $riwayat = [[
                'bulan_angka'     => (int)date('n'),
                'tahun_tagihan'   => (int)date('Y'),
                'kode_tagihan'    => $kodeMutasi,
                'nominal_tagihan' => $nominal,
                'status'          => 'lunas',
                'lunas_at'        => $tglRaw,
                'kode_transaksi'  => $kodeMutasi,
                'metode_bayar'    => $metode,
                'verified_at'     => $tglRaw,
                'kode_mutasi'     => $kodeMutasi,
                'tanggal_mutasi'  => $tglRaw,
            ]];
        }

        $totalLunas = 0.0;
        $totalBelum = 0.0;
        $cntLunas   = 0;
        $cntBelum   = 0;
        foreach ($riwayat as $rw) {
            if ($rw['status'] === 'lunas' || $rw['status'] === 'dibebaskan') {
                $totalLunas += (float)$rw['nominal_tagihan'];
                $cntLunas++;
            } else {
                $totalBelum += (float)$rw['nominal_tagihan'];
                $cntBelum++;
            }
        }

        $namaSekolah = (string)($sekolah['nama_sekolah'] ?? 'Ilmuna Academy');
        $alamatSek   = trim((string)($sekolah['alamat'] ?? ''));
        $npsnSek     = trim((string)($sekolah['npsn'] ?? ''));
        $subSekolah  = $namaSekolah . ($npsnSek !== '' ? ' | NPSN: ' . $npsnSek : '') . ($alamatSek !== '' ? ' | ' . $alamatSek : '');

        $pdf = new SiakadSimplePdf();
        $pdf->addPage(210.0, 297.0); // A4 Portrait

        $m = 12.0;
        $w = 210.0 - ($m * 2); // 186 mm

        // Header Navy + Gold
        $pdf->rectFill($m, $m, $w, 25.0, '#1D3B5E');
        $pdf->rectFill($m, $m + 25.0, $w, 2.0, '#52B2DC');

        $judulMutasi = $isDemo ? 'BUKTI MUTASI & REKAP PEMBAYARAN GSM (CONTOH UJI)' : 'BUKTI MUTASI & REKAP PEMBAYARAN GSM';
        $pdf->text($m + 6.0, $m + 5.5, $judulMutasi, 13.0, 'F2', '#FFFFFF');
        $pdf->textWrapped($m + 6.0, $m + 12.8, $w - 12.0, $subSekolah, 8.0, 'F1', '#BAE6FD', 3.5, 2);

        // Kotak Ringkasan Transaksi Mutasi Terbaru
        $boxY = $m + 31.0;
        $pdf->rectFillStroke($m, $boxY, $w, 42.0, '#F8FAFC', '#CBD5E1', 0.8);
        $pdf->rectFill($m, $boxY, $w, 7.5, '#0D7A87');
        $pdf->text($m + 4.5, $boxY + 2.0, 'RINCIAN MUTASI PEMBAYARAN TERBARU (MASUK KAS GSM)', 8.5, 'F2', '#FFFFFF');

        $c1X = $m + 4.5;
        $c2X = $m + 96.0;
        $sy  = $boxY + 11.0;

        $leftInfo = [
            ['Nama Peserta Didik', $namaSiswa, 'F2'],
            ['NIS / NISN',         $nis . ' / ' . $nisn, 'F1'],
            ['Kelas / Rombel',     $kelas, 'F1'],
            ['Tahun Pelajaran',    $tp, 'F2'],
        ];
        $rightInfo = [
            ['Kode Mutasi Kas',    $kodeMutasi, 'F3'],
            ['Tanggal Tercatat',   $tglLabel, 'F1'],
            ['Metode & Petugas',   $metode . ' / ' . $petugas, 'F1'],
            ['Nominal Mutasi',     siakad_format_rupiah($nominal) . ' (MASUK)', 'F2'],
        ];

        for ($i = 0; $i < 4; $i++) {
            $rowY = $sy + ($i * 6.0);
            $pdf->text($c1X, $rowY, $leftInfo[$i][0], 8.0, 'F1', '#64748B');
            $pdf->text($c1X + 31.0, $rowY, ': ' . $leftInfo[$i][1], 8.2, $leftInfo[$i][2], '#0F1D2F');

            $pdf->text($c2X, $rowY, $rightInfo[$i][0], 8.0, 'F1', '#64748B');
            $valColor = ($i === 3) ? '#059669' : '#0F1D2F';
            $pdf->text($c2X + 31.0, $rowY, ': ' . $rightInfo[$i][1], 8.2, $rightInfo[$i][2], $valColor);
        }
        $pdf->line($c1X, $boxY + 35.0, $m + $w - 4.5, $boxY + 35.0, '#E2E8F0', 0.4, true);
        $pdf->textWrapped($c1X, $boxY + 36.6, $w - 9.0, 'Keterangan: ' . $ketMutasi, 7.6, 'F1', '#475569', 3.2, 1);

        // Judul Seksi Riwayat Mutasi s.d. Bulan Hari Ini
        $secY = $boxY + 48.0;
        $pdf->rectFill($m, $secY, 2.2, 5.2, '#52B2DC');
        $pdf->text($m + 4.5, $secY + 0.5, 'RIWAYAT TAGIHAN & MUTASI GSM S.D. ' . strtoupper($periodeSampaiLabel) . ' (TP ' . $tp . ')', 9.2, 'F2', '#1D3B5E');

        // Header Tabel Riwayat
        $tblY = $secY + 8.0;
        $cols = [
            ['label' => 'No',           'w' => 10.0, 'align' => 'C'],
            ['label' => 'Bulan',        'w' => 30.0, 'align' => 'L'],
            ['label' => 'Kode Mutasi',  'w' => 38.0, 'align' => 'C'],
            ['label' => 'Tgl Pelunasan','w' => 32.0, 'align' => 'C'],
            ['label' => 'Metode',       'w' => 24.0, 'align' => 'C'],
            ['label' => 'Nominal',      'w' => 28.0, 'align' => 'R'],
            ['label' => 'Status',       'w' => 24.0, 'align' => 'C'],
        ];

        $pdf->rectFill($m, $tblY, $w, 8.0, '#1D3B5E');
        $cx = $m;
        foreach ($cols as $c) {
            $pdf->text($cx + 1.5, $tblY + 2.2, $c['label'], 8.0, 'F2', '#FFFFFF', $c['align'], $c['w'] - 3.0);
            $cx += $c['w'];
        }

        // Baris Data Riwayat (maks 16 baris agar muat rapi di 1 halaman A4)
        $ry = $tblY + 8.0;
        $rowH = 7.4;
        foreach (array_slice($riwayat, 0, 16) as $idx => $rw) {
            $bg = ($idx % 2 === 1) ? '#F8FAFC' : '#FFFFFF';
            $pdf->rectFill($m, $ry, $w, $rowH, $bg);
            $pdf->line($m, $ry + $rowH, $m + $w, $ry + $rowH, '#E2E8F0', 0.4);

            $isPaid   = ($rw['status'] === 'lunas' || $rw['status'] === 'dibebaskan');
            $isCurr   = !empty($rw['kode_mutasi']) && $rw['kode_mutasi'] === $kodeMutasi;
            if ($isCurr) {
                $pdf->rectFill($m, $ry, $w, $rowH, '#ECFDF5');
            }

            $blnText  = siakad_bulan_indo((int)$rw['bulan_angka']) . ' ' . (int)$rw['tahun_tagihan'];
            $mutText  = $rw['kode_mutasi'] ?: ($rw['kode_transaksi'] ?: '-');
            $tglBayar = !empty($rw['verified_at'])
                ? date('d/m/Y H:i', strtotime((string)$rw['verified_at']))
                : (!empty($rw['lunas_at']) ? date('d/m/Y H:i', strtotime((string)$rw['lunas_at'])) : '-');
            $metText  = $rw['metode_bayar'] ?: '-';
            $nomText  = siakad_format_rupiah($rw['nominal_tagihan']);
            $sttMap   = [
                'lunas'               => ['LUNAS', '#059669'],
                'dibebaskan'          => ['BEBAS', '#0D7A87'],
                'menunggu_verifikasi' => ['PROSES', '#0D7A87'],
                'ditolak'             => ['DITOLAK', '#DC2626'],
                'belum_bayar'         => ['BELUM', '#0D7A87'],
            ];
            [$sttLabel, $sttColor] = $sttMap[$rw['status']] ?? ['BELUM', '#64748B'];

            $vals = [
                [(string)($idx + 1), 'F1', '#334155'],
                [$blnText, $isCurr ? 'F2' : 'F1', '#0F1D2F'],
                [$mutText, 'F3', '#1D3B5E'],
                [$tglBayar, 'F1', '#475569'],
                [$metText, 'F1', '#334155'],
                [$nomText, 'F2', '#0F1D2F'],
                [$sttLabel, 'F2', $sttColor],
            ];

            $cx = $m;
            foreach ($cols as $ci => $c) {
                $pdf->text($cx + 1.5, $ry + 2.0, $vals[$ci][0], 7.6, $vals[$ci][1], $vals[$ci][2], $c['align'], $c['w'] - 3.0);
                $cx += $c['w'];
            }
            $ry += $rowH;
        }
        $pdf->rectStroke($m, $tblY, $w, $ry - $tblY, '#94A3B8', 0.6);

        // Ringkasan Total Lunas vs Sisa Tagihan
        $sumY = $ry + 6.0;
        $halfW = ($w - 6.0) / 2.0;

        $pdf->rectFillStroke($m, $sumY, $halfW, 18.0, '#ECFDF5', '#10B981', 0.9);
        $pdf->text($m + 5.0, $sumY + 3.5, 'TOTAL LUNAS S.D. BULAN INI (' . $cntLunas . ' BULAN)', 7.6, 'F2', '#047857');
        $pdf->text($m + 5.0, $sumY + 9.2, siakad_format_rupiah($totalLunas), 13.0, 'F2', '#065F46');

        $sisaBg  = $cntBelum > 0 ? '#E0F2FE' : '#F0F9FF';
        $sisaBd  = $cntBelum > 0 ? '#52B2DC' : '#0D7A87';
        $sisaTxt = $cntBelum > 0 ? '#1D3B5E' : '#0D7A87';
        $pdf->rectFillStroke($m + $halfW + 6.0, $sumY, $halfW, 18.0, $sisaBg, $sisaBd, 0.9);
        $pdf->text($m + $halfW + 11.0, $sumY + 3.5, 'SISA TAGIHAN S.D. BULAN INI (' . $cntBelum . ' BULAN)', 7.6, 'F2', $sisaTxt);
        $pdf->text($m + $halfW + 11.0, $sumY + 9.2, siakad_format_rupiah($totalBelum), 13.0, 'F2', $sisaTxt);

        // Catatan & Tanda Tangan Digital di Bawah
        $footY = max($sumY + 25.0, 248.0);
        if ($footY > 260.0) $footY = 260.0;

        $pdf->line($m, $footY, $m + $w, $footY, '#CBD5E1', 0.5);
        $pdf->text($m, $footY + 3.5, 'Dokumen bukti mutasi ini diterbitkan secara otomatis oleh Sistem Informasi Akademik (Ilmuna SIAKAD).', 7.5, 'F1', '#64748B');
        $pdf->text($m, $footY + 7.5, 'Dicetak pada: ' . siakad_tanggal_indo(date('Y-m-d H:i:s'), true) . ' WIB  |  Diverifikasi oleh: ' . $petugas, 7.5, 'F1', '#475569');

        $pdf->rectFillStroke($m + $w - 58.0, $footY + 3.0, 58.0, 9.5, '#ECFDF5', '#059669', 1.0);
        $pdf->text($m + $w - 58.0, $footY + 5.7, 'TERCATAT DI BUKU MUTASI KAS', 7.4, 'F2', '#059669', 'C', 58.0);

        $safeSlug = preg_replace('/[^a-zA-Z0-9\-]/', '_', $kodeMutasi);
        return [
            'filename' => siakad_sanitize_pdf_filename('Mutasi_GSM_' . $safeSlug . '.pdf'),
            'mimeType' => 'application/pdf',
            'bytes'    => $pdf->output(),
        ];
    }
}
