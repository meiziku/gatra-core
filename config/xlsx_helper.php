<?php
/**
 * Pure-PHP Lightweight XLSX Reader & Writer (Zero External Dependencies)
 * Mendukung pembacaan & pembuatan file .xlsx tanpa memerlukan ekstensi ZipArchive.
 */

/**
 * Ekstrak file dari arsip ZIP (mendukung ZipArchive maupun fallback pure-PHP + gzinflate)
 */
function xlsx_extract_zip_entries($filePath) {
    $entries = [];

    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filePath) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                $entries[$name] = $zip->getFromIndex($i);
            }
            $zip->close();
            return $entries;
        }
    }

    $data = @file_get_contents($filePath);
    if ($data === false || strlen($data) < 22) {
        return [];
    }

    // Cari End of Central Directory (EOCD) signature: PK\x05\x06
    $eocdPos = strrpos($data, "\x50\x4b\x05\x06");
    if ($eocdPos === false) {
        return [];
    }

    $eocd = unpack('vtotalEntries/VcdSize/VcdOffset', substr($data, $eocdPos + 10, 10));
    $cdOffset = $eocd['cdOffset'];
    $totalEntries = $eocd['totalEntries'];

    $pos = $cdOffset;
    for ($i = 0; $i < $totalEntries; $i++) {
        if ($pos + 46 > strlen($data) || substr($data, $pos, 4) !== "\x50\x4b\x01\x02") {
            break;
        }

        $hdr = unpack(
            'vmethod/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/VlocalOffset',
            substr($data, $pos + 10, 2) .
            substr($data, $pos + 16, 12) .
            substr($data, $pos + 28, 6) .
            substr($data, $pos + 42, 4)
        );

        $name = substr($data, $pos + 46, $hdr['nameLen']);
        $pos += 46 + $hdr['nameLen'] + $hdr['extraLen'] + $hdr['commentLen'];

        $localOff = $hdr['localOffset'];
        if ($localOff + 30 > strlen($data) || substr($data, $localOff, 4) !== "\x50\x4b\x03\x04") {
            continue;
        }

        $lh = unpack('vnameLen/vextraLen', substr($data, $localOff + 26, 4));
        $dataStart = $localOff + 30 + $lh['nameLen'] + $lh['extraLen'];
        $compData = substr($data, $dataStart, $hdr['compSize']);

        if ($hdr['method'] === 0) {
            $entries[$name] = $compData;
        } elseif ($hdr['method'] === 8 && function_exists('gzinflate')) {
            $uncomp = @gzinflate($compData);
            if ($uncomp !== false) {
                $entries[$name] = $uncomp;
            }
        }
    }

    return $entries;
}

/**
 * Konversi huruf kolom Excel (A, B, ..., Z, AA, ...) ke index berbasis 0
 */
function xlsx_col_to_index($colLetters) {
    $colLetters = strtoupper($colLetters);
    $index = 0;
    $len = strlen($colLetters);
    for ($i = 0; $i < $len; $i++) {
        $index = ($index * 26) + (ord($colLetters[$i]) - ord('A') + 1);
    }
    return $index - 1;
}

/**
 * Konversi index berbasis 0 ke huruf kolom Excel (0 => A, 1 => B, ...)
 */
function xlsx_index_to_col($index) {
    $letters = '';
    $n = $index + 1;
    while ($n > 0) {
        $mod = ($n - 1) % 26;
        $letters = chr(65 + $mod) . $letters;
        $n = intdiv($n - 1, 26);
    }
    return $letters;
}

/**
 * Baca file .xlsx dan kembalikan array baris-baris (masing-masing array kolom terindeks 0..N)
 */
function xlsx_read_rows($filePath) {
    $entries = xlsx_extract_zip_entries($filePath);
    if (empty($entries)) {
        return [];
    }

    // 1. Parse Shared Strings (xl/sharedStrings.xml) jika ada
    $sharedStrings = [];
    if (isset($entries['xl/sharedStrings.xml'])) {
        $xmlSs = @simplexml_load_string($entries['xl/sharedStrings.xml']);
        if ($xmlSs !== false) {
            $xmlSs->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            foreach ($xmlSs->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } elseif (isset($si->r)) {
                    $text = '';
                    foreach ($si->r as $r) {
                        $text .= (string)$r->t;
                    }
                    $sharedStrings[] = $text;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }
    }

    // 2. Temukan sheet pertama (xl/worksheets/sheet1.xml atau worksheet pertama yang tersedia)
    $sheetXmlStr = $entries['xl/worksheets/sheet1.xml'] ?? null;
    if ($sheetXmlStr === null) {
        foreach ($entries as $name => $content) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                $sheetXmlStr = $content;
                break;
            }
        }
    }
    if ($sheetXmlStr === null) {
        return [];
    }

    $xmlSheet = @simplexml_load_string($sheetXmlStr);
    if ($xmlSheet === false || !isset($xmlSheet->sheetData)) {
        return [];
    }

    $rows = [];
    foreach ($xmlSheet->sheetData->row as $rowEl) {
        $rowData = [];
        $maxCol = -1;
        $autoCol = 0;

        foreach ($rowEl->c as $cell) {
            $ref = (string)$cell['r'];
            if (preg_match('/^([A-Z]+)/i', $ref, $m)) {
                $colIdx = xlsx_col_to_index($m[1]);
            } else {
                $colIdx = $autoCol;
            }
            $autoCol = $colIdx + 1;

            $type = (string)$cell['t'];
            $val = '';
            if ($type === 's') {
                $idx = (int)$cell->v;
                $val = $sharedStrings[$idx] ?? '';
            } elseif ($type === 'inlineStr') {
                if (isset($cell->is->t)) {
                    $val = (string)$cell->is->t;
                } elseif (isset($cell->is->r)) {
                    foreach ($cell->is->r as $r) {
                        $val .= (string)$r->t;
                    }
                }
            } elseif ($type === 'b') {
                $val = ((string)$cell->v === '1') ? 'TRUE' : 'FALSE';
            } else {
                $val = isset($cell->v) ? (string)$cell->v : '';
            }

            $rowData[$colIdx] = $val;
            if ($colIdx > $maxCol) {
                $maxCol = $colIdx;
            }
        }

        if ($maxCol >= 0) {
            $normalized = [];
            for ($c = 0; $c <= $maxCol; $c++) {
                $normalized[$c] = $rowData[$c] ?? '';
            }
            $rows[] = $normalized;
        }
    }

    return $rows;
}

/**
 * Baca file CSV (deteksi otomatis pemisah koma atau titik koma) menjadi array baris
 */
function csv_read_rows($filePath) {
    $handle = @fopen($filePath, 'r');
    if (!$handle) return [];

    $firstLine = fgets($handle);
    if ($firstLine === false) {
        fclose($handle);
        return [];
    }
    // Hapus UTF-8 BOM jika ada
    $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
    $delimiter = (substr_count($firstLine, ';') >= substr_count($firstLine, ',')) ? ';' : ',';

    rewind($handle);
    $rows = [];
    $rowIdx = 0;
    while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
        if ($rowIdx === 0 && isset($data[0])) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]);
        }
        $rows[] = $data;
        $rowIdx++;
    }
    fclose($handle);
    return $rows;
}

/**
 * Buat biner ZIP (pure-PHP) dari associative array ['path/in/zip' => 'content']
 */
function xlsx_build_zip_binary(array $files) {
    $localData = '';
    $centralDir = '';
    $offset = 0;
    $count = 0;

    foreach ($files as $name => $content) {
        $name = str_replace('\\', '/', $name);
        $uncompLen = strlen($content);
        $crc = crc32($content);

        if (function_exists('gzdeflate')) {
            $compContent = gzdeflate($content, 6);
            $method = 8;
        } else {
            $compContent = $content;
            $method = 0;
        }
        $compLen = strlen($compContent);

        // Local file header
        $localHeader = "\x50\x4b\x03\x04"
            . pack('vvvvvVVVvv', 20, 0, $method, 0, 0, $crc, $compLen, $uncompLen, strlen($name), 0)
            . $name;
        $localData .= $localHeader . $compContent;

        // Central directory header
        $centralDir .= "\x50\x4b\x01\x02"
            . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $method, 0, 0, $crc, $compLen, $uncompLen, strlen($name), 0, 0, 0, 0, 0, $offset)
            . $name;

        $offset += strlen($localHeader) + $compLen;
        $count++;
    }

    $eocd = "\x50\x4b\x05\x06"
        . pack('vvvvVVv', 0, 0, $count, $count, strlen($centralDir), $offset, 0);

    return $localData . $centralDir . $eocd;
}

/**
 * Hasilkan konten biner file .xlsx valid dari array baris (baris pertama otomatis bergaya header)
 */
function xlsx_generate_binary(array $rows, array $colWidths = []) {
    $xmlEsc = function($str) {
        return htmlspecialchars((string)$str, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    };

    $colsXml = '';
    if (!empty($colWidths)) {
        $colsXml = '<cols>';
        foreach ($colWidths as $idx => $width) {
            $cNum = $idx + 1;
            $colsXml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . (float)$width . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';
    }

    $sheetRowsXml = '';
    foreach ($rows as $rIdx => $row) {
        $rowNum = $rIdx + 1;
        $isHeader = ($rIdx === 0);
        $sheetRowsXml .= '<row r="' . $rowNum . '"' . ($isHeader ? ' ht="22" customHeight="1"' : '') . '>';
        foreach ($row as $cIdx => $val) {
            $cellRef = xlsx_index_to_col($cIdx) . $rowNum;
            $styleAttr = $isHeader ? ' s="1"' : '';

            if ($val === '' || $val === null) {
                $sheetRowsXml .= '<c r="' . $cellRef . '"' . $styleAttr . '/>';
            } elseif (!$isHeader && (is_int($val) || is_float($val))) {
                $sheetRowsXml .= '<c r="' . $cellRef . '"' . $styleAttr . '><v>' . $val . '</v></c>';
            } else {
                $sheetRowsXml .= '<c r="' . $cellRef . '" t="inlineStr"' . $styleAttr . '><is><t>' . $xmlEsc($val) . '</t></is></c>';
            }
        }
        $sheetRowsXml .= '</row>';
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Template Potongan" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF047857"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '</cellXfs>'
        . '</styleSheet>';

    $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . $colsXml
        . '<sheetData>' . $sheetRowsXml . '</sheetData>'
        . '</worksheet>';

    return xlsx_build_zip_binary([
        '[Content_Types].xml'        => $contentTypes,
        '_rels/.rels'                => $rels,
        'xl/workbook.xml'            => $workbook,
        'xl/_rels/workbook.xml.rels' => $workbookRels,
        'xl/styles.xml'              => $styles,
        'xl/worksheets/sheet1.xml'   => $sheet1,
    ]);
}

/**
 * Hasilkan file .xlsx laporan yang rapi (judul, header berwarna, border, format ribuan #,##0,
 * auto-width kolom, dan pengaturan cetak A4 fit-to-width).
 *
 * Setiap baris data boleh berupa:
 *   - array biasa: ['val1', 100000, ...]
 *   - array bertipe: ['_type' => 'section'|'subtotal'|'total'|'blank', 'cells' => [...]]
 */
function xlsx_generate_report_binary(array $metaLines, array $headers, array $rows, array $options = []) {
    $xmlEsc = function($str) {
        return htmlspecialchars((string)$str, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    };

    $sheetName = preg_replace('/[:\\\\\/\?\*\[\]]/', '', (string)($options['sheetName'] ?? 'Laporan'));
    $sheetName = mb_substr(trim($sheetName) ?: 'Laporan', 0, 31);
    $orientation = ($options['orientation'] ?? 'landscape') === 'portrait' ? 'portrait' : 'landscape';
    $centerCols = $options['centerCols'] ?? [];
    $numCols = max(1, count($headers));
    $lastColLetter = xlsx_index_to_col($numCols - 1);

    // Hitung lebar kolom otomatis dari header & isi
    $colWidths = $options['colWidths'] ?? [];
    if (empty($colWidths)) {
        $colWidths = array_fill(0, $numCols, 10);
        foreach ($headers as $ci => $h) {
            $colWidths[$ci] = max($colWidths[$ci], mb_strlen((string)$h) + 4);
        }
        foreach ($rows as $r) {
            $cells = (is_array($r) && isset($r['cells'])) ? $r['cells'] : (is_array($r) ? $r : []);
            $rtype = (is_array($r) && isset($r['_type'])) ? $r['_type'] : 'data';
            if ($rtype === 'section' || $rtype === 'blank') continue;
            foreach ($cells as $ci => $v) {
                if ($ci >= $numCols) break;
                $len = (is_int($v) || is_float($v))
                    ? strlen(number_format((float)$v, 0, ',', '.')) + 3
                    : mb_strlen((string)$v) + 3;
                if ($len > $colWidths[$ci]) $colWidths[$ci] = $len;
            }
        }
        foreach ($colWidths as $ci => $w) {
            $colWidths[$ci] = min(44, max(8, $w));
        }
    }

    $colsXml = '<cols>';
    foreach ($colWidths as $idx => $width) {
        $cNum = $idx + 1;
        $colsXml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . (float)$width . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';

    $sheetRowsXml = '';
    $merges = [];
    $rowNum = 0;

    // 1. Judul & Metadata (merged across table width)
    foreach ($metaLines as $mIdx => $line) {
        $rowNum++;
        $styleId = ($mIdx === 0) ? 1 : 2;
        $ht = ($mIdx === 0) ? ' ht="22" customHeight="1"' : ' ht="17" customHeight="1"';
        $sheetRowsXml .= '<row r="' . $rowNum . '"' . $ht . '>';
        $sheetRowsXml .= '<c r="A' . $rowNum . '" t="inlineStr" s="' . $styleId . '"><is><t>' . $xmlEsc($line) . '</t></is></c>';
        $sheetRowsXml .= '</row>';
        if ($numCols > 1) {
            $merges[] = 'A' . $rowNum . ':' . $lastColLetter . $rowNum;
        }
    }
    if (!empty($metaLines)) {
        $rowNum++;
        $sheetRowsXml .= '<row r="' . $rowNum . '" ht="8" customHeight="1"/>';
    }

    // 2. Header Tabel
    if (!empty($headers)) {
        $rowNum++;
        $sheetRowsXml .= '<row r="' . $rowNum . '" ht="24" customHeight="1">';
        foreach ($headers as $ci => $h) {
            $ref = xlsx_index_to_col($ci) . $rowNum;
            $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr" s="3"><is><t>' . $xmlEsc($h) . '</t></is></c>';
        }
        $sheetRowsXml .= '</row>';
    }

    // 3. Baris Data / Section / Subtotal / Total
    foreach ($rows as $r) {
        $rtype = 'data';
        $cells = $r;
        if (is_array($r) && isset($r['_type'])) {
            $rtype = $r['_type'];
            $cells = $r['cells'] ?? [];
        }

        $rowNum++;
        if ($rtype === 'blank') {
            $sheetRowsXml .= '<row r="' . $rowNum . '" ht="10" customHeight="1"/>';
            continue;
        }

        $htAttr = ($rtype === 'total' || $rtype === 'subtotal' || $rtype === 'section') ? ' ht="20" customHeight="1"' : ' ht="18" customHeight="1"';
        $sheetRowsXml .= '<row r="' . $rowNum . '"' . $htAttr . '>';

        for ($ci = 0; $ci < $numCols; $ci++) {
            $val = $cells[$ci] ?? '';
            $ref = xlsx_index_to_col($ci) . $rowNum;
            $isNum = (is_int($val) || is_float($val));

            if ($rtype === 'section') {
                $sId = 7;
            } elseif ($rtype === 'total') {
                $sId = $isNum ? 9 : 8;
            } elseif ($rtype === 'subtotal') {
                $sId = $isNum ? 11 : 10;
            } else {
                if ($isNum) {
                    $sId = 5;
                } elseif (in_array($ci, $centerCols, true)) {
                    $sId = 6;
                } else {
                    $sId = 4;
                }
            }

            if ($val === '' || $val === null) {
                $sheetRowsXml .= '<c r="' . $ref . '" s="' . $sId . '"/>';
            } elseif ($isNum) {
                $sheetRowsXml .= '<c r="' . $ref . '" s="' . $sId . '"><v>' . $val . '</v></c>';
            } else {
                $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $sId . '"><is><t>' . $xmlEsc($val) . '</t></is></c>';
            }
        }
        $sheetRowsXml .= '</row>';
    }

    $mergeXml = '';
    if (!empty($merges)) {
        $mergeXml = '<mergeCells count="' . count($merges) . '">';
        foreach ($merges as $m) {
            $mergeXml .= '<mergeCell ref="' . $m . '"/>';
        }
        $mergeXml .= '</mergeCells>';
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $xmlEsc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
        . '<fonts count="5">'
        . '<font><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="13"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
        . '<font><sz val="10"/><color rgb="FF475569"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF047857"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFECFDF5"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="3">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FF94A3B8"/></left><right style="thin"><color rgb="FF94A3B8"/></right><top style="medium"><color rgb="FF047857"/></top><bottom style="medium"><color rgb="FF047857"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="12">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' // 0 default
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 1 title
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 2 subtitle
        . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 3 header
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>' // 4 data text
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 5 data num
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 6 data center
        . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 7 section
        . '<xf numFmtId="0" fontId="4" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 8 total text
        . '<xf numFmtId="164" fontId="4" fillId="4" borderId="2" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 9 total num
        . '<xf numFmtId="0" fontId="4" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 10 subtotal text
        . '<xf numFmtId="164" fontId="4" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 11 subtotal num
        . '</cellXfs>'
        . '</styleSheet>';

    $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . $colsXml
        . '<sheetData>' . $sheetRowsXml . '</sheetData>'
        . $mergeXml
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="' . $orientation . '" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    return xlsx_build_zip_binary([
        '[Content_Types].xml'        => $contentTypes,
        '_rels/.rels'                => $rels,
        'xl/workbook.xml'            => $workbook,
        'xl/_rels/workbook.xml.rels' => $workbookRels,
        'xl/styles.xml'              => $styles,
        'xl/worksheets/sheet1.xml'   => $sheet1,
    ]);
}

/**
 * Kirim response download file .xlsx ke browser
 */
function xlsx_send_download($filename, array $metaLines, array $headers, array $rows, array $options = []) {
    if (ob_get_level()) {
        ob_end_clean();
    }
    ini_set('display_errors', '0');
    if (substr(strtolower($filename), -5) !== '.xlsx') {
        $filename .= '.xlsx';
    }
    $bin = xlsx_generate_report_binary($metaLines, $headers, $rows, $options);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bin));
    header('Cache-Control: max-age=0');
    echo $bin;
    exit;
}
