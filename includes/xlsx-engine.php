<?php
/**
 * ==============================================================================
 * ILMUNA SIAKAD — REUSABLE OPENXML EXCEL (.XLSX) LUMINA GOLD ENGINE
 * ==============================================================================
 * 100% Native PHP OpenXML (Zero Composer Dependency) dengan Hybrid ZipArchive +
 * Pure-PHP ZIP fallback, identik dengan engine Ilmuna Learn (Navy, Teal, Gold).
 * ==============================================================================
 */

if (!class_exists('SiakadZipArchive')) {
    class SiakadZipArchive {
        private $nativeZip = null;
        private string $filePath = '';
        private array $files = [];

        public function __construct() {
            if (class_exists('ZipArchive')) {
                $this->nativeZip = new ZipArchive();
            }
        }

        public function open(string $filename): bool {
            $this->filePath = $filename;
            if ($this->nativeZip) {
                $res = $this->nativeZip->open($filename, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                if ($res === true) return true;
                $this->nativeZip = null;
            }
            $this->files = [];
            return true;
        }

        public function addFromString(string $name, string $contents): bool {
            if ($this->nativeZip) {
                return $this->nativeZip->addFromString($name, $contents);
            }
            $this->files[$name] = $contents;
            return true;
        }

        public function close(): bool {
            if ($this->nativeZip) {
                return $this->nativeZip->close();
            }
            $binary = self::buildPureZip($this->files);
            return @file_put_contents($this->filePath, $binary) !== false;
        }

        private static function buildPureZip(array $files): string {
            $time = time();
            $dostime = ((date('Y', $time) - 1980) << 25)
                     | (date('m', $time) << 21)
                     | (date('d', $time) << 16)
                     | (date('H', $time) << 11)
                     | (date('i', $time) << 5)
                     | (date('s', $time) >> 1);
            $body = '';
            $cd = '';
            $count = 0;

            foreach ($files as $name => $data) {
                $name = str_replace('\\', '/', $name);
                $uncLen = strlen($data);
                $crc = crc32($data);
                if (function_exists('gzdeflate')) {
                    $cData = gzdeflate($data);
                    $cLen = strlen($cData);
                    $method = 8;
                } else {
                    $cData = $data;
                    $cLen = $uncLen;
                    $method = 0;
                }
                $offset = strlen($body);
                $body .= "\x50\x4b\x03\x04"
                    . pack('v', 20) . pack('v', 0) . pack('v', $method) . pack('V', $dostime)
                    . pack('V', $crc) . pack('V', $cLen) . pack('V', $uncLen)
                    . pack('v', strlen($name)) . pack('v', 0) . $name . $cData;

                $cd .= "\x50\x4b\x01\x02"
                    . pack('v', 0x0314) . pack('v', 20) . pack('v', 0) . pack('v', $method)
                    . pack('V', $dostime) . pack('V', $crc) . pack('V', $cLen) . pack('V', $uncLen)
                    . pack('v', strlen($name)) . pack('v', 0) . pack('v', 0) . pack('v', 0)
                    . pack('v', 0) . pack('V', 32) . pack('V', $offset) . $name;
                $count++;
            }
            $cdOffset = strlen($body);
            $cdLen = strlen($cd);
            $eocd = "\x50\x4b\x05\x06"
                . pack('v', 0) . pack('v', 0) . pack('v', $count) . pack('v', $count)
                . pack('V', $cdLen) . pack('V', $cdOffset) . pack('v', 0);
            return $body . $cd . $eocd;
        }
    }
}

function siakad_xlsx_col(int $idx): string {
    $letter = '';
    $n = $idx + 1;
    while ($n > 0) {
        $mod = ($n - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $n = intdiv($n - $mod, 26);
    }
    return $letter;
}

function siakad_xlsx_xml_esc(string $s): string {
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function siakad_xlsx_styles_xml(): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
        . '<fonts count="9">'
        . '<font><sz val="10"/><color rgb="FF1E293B"/><name val="Segoe UI"/></font>'         // 0
        . '<font><b/><sz val="14"/><color rgb="FF1D3B5E"/><name val="Segoe UI"/></font>'     // 1: Title Navy
        . '<font><b/><sz val="10.5"/><color rgb="FF0D7A87"/><name val="Segoe UI"/></font>'   // 2: Subtitle Teal
        . '<font><i/><sz val="9.5"/><color rgb="FF64748B"/><name val="Segoe UI"/></font>'    // 3: Meta
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Segoe UI"/></font>'     // 4: Header White
        . '<font><sz val="10"/><color rgb="FF1E293B"/><name val="Segoe UI"/></font>'         // 5: Body
        . '<font><b/><sz val="10"/><color rgb="FF1D3B5E"/><name val="Segoe UI"/></font>'     // 6: Body Bold
        . '<font><b/><sz val="10"/><color rgb="FF059669"/><name val="Segoe UI"/></font>'     // 7: Emerald Bold
        . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Segoe UI"/></font>'     // 8: Summary
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF1D3B5E"/></patternFill></fill>' // 2: Navy
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>' // 3: Zebra
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE0F2FE"/></patternFill></fill>' // 4: Lumina Gold Soft
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFD1FAE5"/></patternFill></fill>' // 5: Emerald Soft
        . '</fills>'
        . '<borders count="4">'
        . '<border><left/><right/><top/><bottom/></border>'
        . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border>'
        . '<border><left style="thin"><color rgb="FF334155"/></left><right style="thin"><color rgb="FF334155"/></right><top style="thin"><color rgb="FF334155"/></top><bottom style="medium"><color rgb="FF52B2DC"/></bottom></border>'
        . '<border><left style="thin"><color rgb="FF94A3B8"/></left><right style="thin"><color rgb="FF94A3B8"/></right><top style="thin"><color rgb="FF94A3B8"/></top><bottom style="double"><color rgb="FF1D3B5E"/></bottom></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="16">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                                 // 0
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0"><alignment vertical="center"/></xf>'                                                               // 1: Title
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0"><alignment vertical="center"/></xf>'                                                               // 2: Subtitle
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0"><alignment vertical="center"/></xf>'                                                               // 3: Meta
        . '<xf numFmtId="0" fontId="4" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 4: Header Center
        . '<xf numFmtId="0" fontId="4" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'   // 5: Header Left
        . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                 // 6: Body Left
        . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'               // 7: Body Center
        . '<xf numFmtId="0" fontId="6" fillId="0" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                 // 8: Body Bold Left
        . '<xf numFmtId="0" fontId="5" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                 // 9: Zebra Left
        . '<xf numFmtId="0" fontId="5" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'               // 10: Zebra Center
        . '<xf numFmtId="0" fontId="6" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'                 // 11: Zebra Bold Left
        . '<xf numFmtId="0" fontId="8" fillId="4" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'                // 12: Summary Gold Right
        . '<xf numFmtId="164" fontId="8" fillId="4" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 13: Summary Currency
        . '<xf numFmtId="164" fontId="5" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 14: Body Number Right
        . '<xf numFmtId="164" fontId="5" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 15: Zebra Number Right
        . '</cellXfs></styleSheet>';
}

/**
 * Bangun dan kirim file Excel (.xlsx) Lumina Gold ke browser (atau simpan ke path)
 *
 * @param array $spec [
 *   'filename' => 'Laporan.xlsx',
 *   'sheet_name' => 'Data',
 *   'title' => 'JUDUL LAPORAN',
 *   'subtitle' => 'Subjudul / Sekolah',
 *   'headers' => [['label' => 'No', 'width' => 8, 'align' => 'center', 'type' => 'num|text|currency'], ...],
 *   'rows' => [[...], ...],
 *   'summary_row' => ['label_col' => 0, 'label' => 'TOTAL', 'values' => [colIdx => numericVal]] (opsional)
 * ]
 */
function siakad_export_xlsx(array $spec, ?string $savePath = null): ?string {
    $tmp = $savePath ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siakad_xlsx_' . bin2hex(random_bytes(5)) . '.xlsx');
    $zip = new SiakadZipArchive();
    if (!$zip->open($tmp)) {
        throw new RuntimeException('Gagal membuat arsip Excel (.xlsx).');
    }

    $sheetName = substr(preg_replace('/[:\\\\\/?*\[\]]/', '', (string)($spec['sheet_name'] ?? 'Laporan')), 0, 31) ?: 'Laporan';
    $headers   = $spec['headers'] ?? [];
    $rows      = $spec['rows'] ?? [];
    $title     = (string)($spec['title'] ?? 'LAPORAN ILMUNA SIAKAD');
    $subtitle  = (string)($spec['subtitle'] ?? ('Dicetak pada ' . date('d/m/Y H:i') . ' WIB'));

    $strings = [];
    $sMap = [];
    $addStr = function ($val) use (&$strings, &$sMap) {
        $s = (string)$val;
        if (!isset($sMap[$s])) {
            $sMap[$s] = count($strings);
            $strings[] = $s;
        }
        return $sMap[$s];
    };

    $rowsXml = '';
    $rowsXml .= '<row r="1" ht="26" customHeight="1"><c r="A1" s="1" t="s"><v>' . $addStr($title) . '</v></c></row>';
    $rowsXml .= '<row r="2" ht="20" customHeight="1"><c r="A2" s="2" t="s"><v>' . $addStr($subtitle) . '</v></c></row>';
    $rowsXml .= '<row r="3" ht="10" customHeight="1"></row>';

    // Header Row 4
    $hCells = '';
    $colsXml = '<cols>';
    foreach ($headers as $idx => $h) {
        $col = siakad_xlsx_col($idx);
        $align = $h['align'] ?? 'left';
        $style = ($align === 'center') ? 4 : 5;
        $hCells .= '<c r="' . $col . '4" s="' . $style . '" t="s"><v>' . $addStr((string)($h['label'] ?? '')) . '</v></c>';
        $w = (float)($h['width'] ?? 18);
        $colsXml .= '<col min="' . ($idx + 1) . '" max="' . ($idx + 1) . '" width="' . $w . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';
    $rowsXml .= '<row r="4" ht="28" customHeight="1">' . $hCells . '</row>';

    $rNum = 5;
    foreach ($rows as $rowIdx => $row) {
        $isZebra = ($rowIdx % 2 === 1);
        $cells = '';
        foreach ($headers as $cIdx => $h) {
            $col  = siakad_xlsx_col($cIdx);
            $val  = $row[$cIdx] ?? '';
            $type = $h['type'] ?? 'text';
            $align = $h['align'] ?? 'left';

            if ($type === 'currency' || $type === 'number') {
                $sId = $isZebra ? 15 : 14;
                $numVal = is_numeric($val) ? (float)$val : 0;
                $cells .= '<c r="' . $col . $rNum . '" s="' . $sId . '"><v>' . $numVal . '</v></c>';
            } else {
                if ($align === 'center') {
                    $sId = $isZebra ? 10 : 7;
                } elseif (!empty($h['bold'])) {
                    $sId = $isZebra ? 11 : 8;
                } else {
                    $sId = $isZebra ? 9 : 6;
                }
                $cells .= '<c r="' . $col . $rNum . '" s="' . $sId . '" t="s"><v>' . $addStr((string)$val) . '</v></c>';
            }
        }
        $rowsXml .= '<row r="' . $rNum . '" ht="22" customHeight="1">' . $cells . '</row>';
        $rNum++;
    }

    if (!empty($spec['summary_row'])) {
        $sr = $spec['summary_row'];
        $sCells = '';
        $vals = $sr['values'] ?? [];
        $labelCol = (int)($sr['label_col'] ?? 0);
        foreach ($headers as $cIdx => $h) {
            $col = siakad_xlsx_col($cIdx);
            if ($cIdx === $labelCol) {
                $sCells .= '<c r="' . $col . $rNum . '" s="12" t="s"><v>' . $addStr((string)($sr['label'] ?? 'TOTAL')) . '</v></c>';
            } elseif (array_key_exists($cIdx, $vals)) {
                if (is_numeric($vals[$cIdx])) {
                    $sCells .= '<c r="' . $col . $rNum . '" s="13"><v>' . (float)$vals[$cIdx] . '</v></c>';
                } else {
                    $sCells .= '<c r="' . $col . $rNum . '" s="12" t="s"><v>' . $addStr((string)$vals[$cIdx]) . '</v></c>';
                }
            } else {
                $sCells .= '<c r="' . $col . $rNum . '" s="12" t="s"><v>' . $addStr('') . '</v></c>';
            }
        }
        $rowsXml .= '<row r="' . $rNum . '" ht="26" customHeight="1">' . $sCells . '</row>';
    }

    $lastCol = siakad_xlsx_col(max(0, count($headers) - 1));
    $sheetXml = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . $colsXml
        . '<sheetData>' . $rowsXml . '</sheetData>'
        . '<autoFilter ref="A4:' . $lastCol . '4"/>'
        . '</worksheet>';

    $ssXml = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">';
    foreach ($strings as $str) {
        $ssXml .= '<si><t xml:space="preserve">' . siakad_xlsx_xml_esc($str) . '</t></si>';
    }
    $ssXml .= '</sst>';

    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>');

    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');

    $zip->addFromString('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . siakad_xlsx_xml_esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');

    $zip->addFromString('xl/styles.xml', siakad_xlsx_styles_xml());
    $zip->addFromString('xl/sharedStrings.xml', $ssXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    if ($savePath !== null) {
        return $tmp;
    }

    $filename = preg_replace('/[^A-Za-z0-9_\-\.]/', '_', (string)($spec['filename'] ?? 'Laporan_SIAKAD.xlsx'));
    if (!str_ends_with(strtolower($filename), '.xlsx')) {
        $filename .= '.xlsx';
    }
    if (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Access-Control-Expose-Headers: Content-Disposition');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: max-age=0');
    readfile($tmp);
    @unlink($tmp);
    exit;
}
