<?php
// ============================================================
// 📤 Bulk Upload Properties – 2 Tabs (Convert + Upload)
// Pure PHP XLSX Reader + Smart Date/Time Parser + Debug Mode
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] != 'admin' && $_SESSION['role'] != 'sub_admin')) {
    header("Location: login.php");
    exit;
}

$is_admin = ($_SESSION['role'] == 'admin' || $_SESSION['role'] == 'sub_admin');

// ============================================================
// HELPERS
// ============================================================
function cleanUTF8($str) {
    if ($str === null) return '';
    $str = (string)$str;
    if (!mb_check_encoding($str, 'UTF-8')) {
        $c = @iconv('Windows-1252', 'UTF-8//IGNORE', $str);
        $str = ($c !== false) ? $c : mb_convert_encoding($str, 'UTF-8', 'UTF-8');
    }
    $rep = [
        "\xE2\x80\x9C" => '"', "\xE2\x80\x9D" => '"',
        "\xE2\x80\x98" => "'", "\xE2\x80\x99" => "'",
        "\xE2\x80\x93" => '-', "\xE2\x80\x94" => '-',
        "\xE2\x80\xA6" => '...', "\xC2\xA0" => ' ',
    ];
    $str = str_replace(array_keys($rep), array_values($rep), $str);
    return trim(mb_convert_encoding($str, 'UTF-8', 'UTF-8'));
}

function extractNumber($str) {
    if (empty($str)) return 0;
    $str = str_replace([',', '₹', ' ', 'Rs.', 'INR', '/-'], '', $str);
    if (preg_match('/-?\d+(\.\d+)?/', $str, $m)) return (float)$m[0];
    return 0;
}

function isInvalidValue($str) {
    if (empty($str)) return true;
    $lower = strtolower(trim($str));
    return in_array($lower, ['#value!', 'club', 'club case', 'na', 'n/a', '-', 'null']);
}

function normalizeType($type) {
    $type = trim($type);
    if (empty($type)) return 'Other';
    $map = [
        'flat' => 'Flat', 'plot' => 'Plot', 'shop' => 'Shop', 'land' => 'Land',
        'house' => 'House', 'independent house' => 'House', 'independenthouse' => 'House',
        'row house' => 'Row House', 'rowhouse' => 'Row House', 'bungalow' => 'Bungalow',
        'car' => 'Car/Vehicle', 'car/vehicle' => 'Car/Vehicle', 'vehicle' => 'Car/Vehicle', 'commercial vehicle' => 'Car/Vehicle',
        'commercial' => 'Commercial', 'commercial shop' => 'Commercial',
        'commercial building' => 'Commercial', 'commercial unit' => 'Commercial',
        'office' => 'Office', 'other' => 'Other', 'club case' => 'Other', 'club' => 'Other',
        'godown' => 'Commercial', 'independent slab building' => 'Commercial',
        'villa' => 'House', 'apartment' => 'Flat', 'highrise' => 'Flat',
    ];
    return $map[strtolower($type)] ?? 'Other';
}

// 🔥 ROBUST DATE PARSER (Handles "15 Dec, 11am to 5pm", "15 Dec", "15/12/2026", Excel serial)
function parseDate($dateStr) {
    if (empty($dateStr) || trim($dateStr) === '') return null;
    $dateStr = trim($dateStr);

    // Excel serial date
    if (is_numeric($dateStr) && $dateStr > 25569 && $dateStr < 73000) {
        return date('Y-m-d', ($dateStr - 25569) * 86400);
    }

    // Remove time range e.g. ", 11am to 5pm" or " 11:00 AM - 05:00 PM"
    $dateOnly = preg_replace('/[,;]?\s*\d{1,2}(?::\d{2})?\s*(?:am|pm)?\s*(?:to|-)\s*\d{1,2}(?::\d{2})?\s*(?:am|pm)?.*$/i', '', $dateStr);
    // Remove single time at end e.g. " 5pm"
    $dateOnly = preg_replace('/\s+\d{1,2}(?::\d{2})?\s*(?:am|pm)$/i', '', $dateOnly);
    // Remove date range " to 28 Dec"
    $dateOnly = preg_replace('/\s+(?:to|-)\s+\d{1,2}\s+[A-Za-z]{3,9}.*$/i', '', $dateOnly);
    $dateOnly = trim($dateOnly, " ,;-");

    // Format: 15 Dec [2026] (Year optional -> use current year)
    if (preg_match('/^(\d{1,2})\s+([A-Za-z]{3,9})(?:\s+(\d{4}))?$/i', $dateOnly, $m)) {
        $d = (int)$m[1];
        $mo = (int)date('m', strtotime($m[2] . ' 1 2000'));
        $y = !empty($m[3]) ? (int)$m[3] : (int)date('Y');
        if ($mo < 1 || $mo > 12) return null;
        if (!checkdate($mo, $d, $y)) return null;
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    // Format: DD/MM/YYYY or DD-MM-YYYY
    if (preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{4})$/', $dateOnly, $m)) {
        $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3];
        if ($d > 12 && $mo <= 12) {
            // day first
        } elseif ($mo > 12 && $d <= 12) {
            $tmp = $d; $d = $mo; $mo = $tmp;
        }
        if (!checkdate($mo, $d, $y)) return null;
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    // Format: YYYY-MM-DD
    if (preg_match('/^(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})$/', $dateOnly, $m)) {
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }

    $ts = strtotime($dateOnly);
    if ($ts !== false && $ts > 0) return date('Y-m-d', $ts);
    return null;
}

// 🔥 ROBUST DATETIME PARSER (Handles "30 Dec 5pm", "15 Dec, 11am to 5pm", etc.)
function parseDateTimeRobust($str) {
    if (empty($str) || trim($str) === '') return null;
    $str = trim($str);
    if (in_array(strtolower($str), ['#value!', 'na', 'n/a', 'null', '-', 'club', 'club case'])) return null;

    // 1. Format: DD Mon [YYYY] [time/range] e.g. "30 Dec 5pm" or "15 Dec, 11am to 5pm"
    if (preg_match('/^(\d{1,2})\s+([A-Za-z]{3,9})(?:[,\s]+(\d{4}))?(?:[,\s]+(.+))?$/i', $str, $m)) {
        $d = (int)$m[1];
        $mo = (int)date('m', strtotime($m[2] . ' 1 2000'));
        $y = !empty($m[3]) ? (int)$m[3] : (int)date('Y');
        if ($mo < 1 || $mo > 12 || !checkdate($mo, $d, $y)) return null;

        $h = 0; $i = 0; $s = 0;
        if (!empty($m[4])) {
            $timePart = trim($m[4]);
            // Extract first time from range or single
            if (preg_match('/(\d{1,2})(?::(\d{1,2}))?\s*(am|pm)/i', $timePart, $t)) {
                $h = (int)$t[1];
                $i = isset($t[2]) && $t[2] !== '' ? (int)$t[2] : 0;
                $ampm = strtoupper($t[3]);
                if ($ampm === 'PM' && $h < 12) $h += 12;
                if ($ampm === 'AM' && $h == 12) $h = 0;
            } elseif (preg_match('/(\d{1,2}):(\d{1,2})/', $timePart, $t)) {
                $h = (int)$t[1]; $i = (int)$t[2];
            } elseif (preg_match('/^(\d{1,2})$/', $timePart, $t)) {
                $h = (int)$t[1];
            }
        }
        if ($h < 0 || $h > 23 || $i < 0 || $i > 59) return null;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $s);
    }

    // 2. Format: DD/MM/YYYY HH:MM [AM/PM] or DD-MM-YYYY
    if (preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})(?:\s+(.+))?$/', $str, $m)) {
        $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3];
        if ($y < 100) $y += 2000;

        if ($d > 12 && $mo <= 12) {
        } elseif ($mo > 12 && $d <= 12) {
            $tmp = $d; $d = $mo; $mo = $tmp;
        }
        if (!checkdate($mo, $d, $y)) return null;

        $h = 0; $i = 0; $s = 0;
        if (!empty($m[4])) {
            $timePart = trim($m[4]);
            // Note: no $ anchor so "AMDec" still matches AM
            if (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?\s*(AM|PM|am|pm)/', $timePart, $t)) {
                $h = (int)$t[1]; $i = (int)$t[2];
                $s = isset($t[3]) && $t[3] !== '' ? (int)$t[3] : 0;
                $ampm = strtoupper($t[4]);
                if ($ampm === 'PM' && $h < 12) $h += 12;
                if ($ampm === 'AM' && $h == 12) $h = 0;
            } elseif (preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?/', $timePart, $t)) {
                $h = (int)$t[1]; $i = (int)$t[2];
                $s = isset($t[3]) && $t[3] !== '' ? (int)$t[3] : 0;
            }
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $s);
    }

    // 3. ISO Format: YYYY-MM-DD[T ]HH:MM:SS
    if (preg_match('/^(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})(?:[\sT](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?/', $str, $m)) {
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
        $h = isset($m[4]) ? (int)$m[4] : 0;
        $i = isset($m[5]) ? (int)$m[5] : 0;
        $s = isset($m[6]) ? (int)$m[6] : 0;
        if (!checkdate($mo, $d, $y)) return null;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $s);
    }

    $ts = strtotime($str);
    if ($ts !== false && $ts > 0) return date('Y-m-d H:i:s', $ts);
    return null;
}

function detectDelimiter($filepath) {
    $handle = fopen($filepath, 'r');
    $firstLine = fgets($handle);
    fclose($handle);
    if ($firstLine === false) return ',';
    return (substr_count($firstLine, "\t") > substr_count($firstLine, ',')) ? "\t" : ',';
}

// ============================================================
// PURE PHP ZIP READER (Case-insensitive entry lookup)
// ============================================================
function readZipEntry($zipFile, $entryName) {
    $data = @file_get_contents($zipFile);
    if ($data === false) return false;
    $len = strlen($data);
    $eocdPos = -1;
    $searchStart = max(0, $len - 65558);
    for ($i = $len - 22; $i >= $searchStart; $i--) {
        if (substr($data, $i, 4) === "PK\x05\x06") { $eocdPos = $i; break; }
    }
    if ($eocdPos === -1) return false;
    $cdCount = unpack('v', substr($data, $eocdPos + 10, 2))[1];
    $cdOffset = unpack('V', substr($data, $eocdPos + 16, 4))[1];
    if ($cdOffset >= $len) return false;
    $pos = $cdOffset;
    for ($i = 0; $i < $cdCount; $i++) {
        if ($pos + 46 > $len) return false;
        if (substr($data, $pos, 4) !== "PK\x01\x02") return false;
        $compressionMethod = unpack('v', substr($data, $pos + 10, 2))[1];
        $compressedSize = unpack('V', substr($data, $pos + 20, 4))[1];
        $fileNameLen = unpack('v', substr($data, $pos + 28, 2))[1];
        $extraLen = unpack('v', substr($data, $pos + 30, 2))[1];
        $commentLen = unpack('v', substr($data, $pos + 32, 2))[1];
        $localHeaderOffset = unpack('V', substr($data, $pos + 42, 4))[1];
        $fileName = substr($data, $pos + 46, $fileNameLen);
        
        if (strtolower($fileName) === strtolower($entryName)) {
            if ($localHeaderOffset + 30 > $len) return false;
            if (substr($data, $localHeaderOffset, 4) !== "PK\x03\x04") return false;
            $localFileNameLen = unpack('v', substr($data, $localHeaderOffset + 26, 2))[1];
            $localExtraLen = unpack('v', substr($data, $localHeaderOffset + 28, 2))[1];
            $dataStart = $localHeaderOffset + 30 + $localFileNameLen + $localExtraLen;
            if ($dataStart + $compressedSize > $len) return false;
            $compressedData = substr($data, $dataStart, $compressedSize);
            if ($compressionMethod === 0) return $compressedData;
            if ($compressionMethod === 8) {
                $out = @gzinflate($compressedData);
                if ($out === false) $out = @gzinflate(substr($compressedData, 2));
                return $out;
            }
            return false;
        }
        $pos += 46 + $fileNameLen + $extraLen + $commentLen;
    }
    return false;
}

function colLetterToIndex($letters) {
    $letters = strtoupper($letters);
    $num = 0;
    for ($i = 0; $i < strlen($letters); $i++) $num = $num * 26 + (ord($letters[$i]) - 64);
    return $num - 1;
}

function readXlsxFile($filepath, $preferredSheet = 'MASTER') {
    $ssXml = readZipEntry($filepath, 'xl/sharedStrings.xml');
    if ($ssXml === false) $ssXml = readZipEntry($filepath, 'xl/SharedStrings.xml');
    $ss = [];
    if ($ssXml !== false) {
        $xml = @simplexml_load_string($ssXml);
        if ($xml && isset($xml->si)) {
            foreach ($xml->si as $si) {
                $text = '';
                if (isset($si->t)) $text = (string)$si->t;
                elseif (isset($si->r)) foreach ($si->r as $r) $text .= (string)$r->t;
                $ss[] = $text;
            }
        }
    }
    $sheetTarget = 'xl/worksheets/sheet1.xml';
    $wbXml = readZipEntry($filepath, 'xl/workbook.xml');
    $relsXml = readZipEntry($filepath, 'xl/_rels/workbook.xml.rels');
    if ($wbXml !== false && $relsXml !== false) {
        $wb = @simplexml_load_string($wbXml);
        $rels = @simplexml_load_string($relsXml);
        $rIdToTarget = [];
        if ($rels && isset($rels->Relationship)) {
            foreach ($rels->Relationship as $rel) $rIdToTarget[(string)$rel['Id']] = (string)$rel['Target'];
        }
        $found = false;
        if ($wb && isset($wb->sheets->sheet)) {
            foreach ($wb->sheets->sheet as $sheet) {
                $name = (string)$sheet['name'];
                $rId = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
                if (strtoupper($name) === strtoupper($preferredSheet) && isset($rIdToTarget[$rId])) {
                    $t = $rIdToTarget[$rId];
                    $sheetTarget = (strpos($t, 'xl/') === 0) ? $t : 'xl/' . ltrim($t, '/');
                    $found = true; break;
                }
            }
        }
        if (!$found && $wb && isset($wb->sheets->sheet)) {
            $first = $wb->sheets->sheet[0];
            $rId = (string)$first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
            if (isset($rIdToTarget[$rId])) {
                $t = $rIdToTarget[$rId];
                $sheetTarget = (strpos($t, 'xl/') === 0) ? $t : 'xl/' . ltrim($t, '/');
            }
        }
    }
    $sheetXml = readZipEntry($filepath, $sheetTarget);
    if ($sheetXml === false) $sheetXml = readZipEntry($filepath, 'xl/worksheets/sheet1.xml');
    if ($sheetXml === false) throw new Exception("Cannot read sheet");
    return parseSheetXml($sheetXml, $ss);
}

function parseSheetXml($sheetXml, $ss) {
    $xml = @simplexml_load_string($sheetXml);
    if (!$xml || !isset($xml->sheetData->row)) throw new Exception("Cannot parse sheet");
    $rows = [];
    foreach ($xml->sheetData->row as $row) {
        $rowData = []; $maxCol = -1;
        foreach ($row->c as $cell) {
            $ref = (string)$cell['r']; $type = (string)$cell['t'];
            $value = isset($cell->v) ? (string)$cell->v : '';
            if ($type === 's') $value = $ss[(int)$value] ?? '';
            elseif ($type === 'inlineStr') {
                if (isset($cell->is->t)) $value = (string)$cell->is->t;
                elseif (isset($cell->is->r)) { $value = ''; foreach ($cell->is->r as $r) $value .= (string)$r->t; }
            }
            if (preg_match('/([A-Z]+)/', $ref, $m)) {
                $ci = colLetterToIndex($m[1]);
                $rowData[$ci] = $value;
                if ($ci > $maxCol) $maxCol = $ci;
            }
        }
        $full = [];
        for ($i = 0; $i <= $maxCol; $i++) $full[$i] = $rowData[$i] ?? '';
        $rows[] = $full;
    }
    return $rows;
}

function readCsvRows($filepath) {
    $content = file_get_contents($filepath);
    if ($content === false) throw new Exception("Cannot open file");
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $tmp = tempnam(sys_get_temp_dir(), 'csv_');
    file_put_contents($tmp, $content);
    
    $handle = fopen($tmp, 'r');
    if (!$handle) throw new Exception("Cannot open temp file");
    $delim = detectDelimiter($tmp);
    $rows = [];
    while (($row = fgetcsv($handle, 0, $delim)) !== false) $rows[] = $row;
    fclose($handle);
    unlink($tmp);
    return $rows;
}

// ============================================================
// 🔥 CONVERT MASTER → BULK CSV (Robust Mapping & Date/Time Parsing)
// ============================================================
function convertMasterToBulkCsv($rows, $defaultBankName = 'PNB Housing') {
    if (empty($rows)) return [null, 0, 0, ['File is empty']];

    $headerIdx = 0;
    foreach ($rows as $i => $row) {
        if ($i > 10) break;
        $j = strtolower(implode(' ', $row));
        if (strpos($j, 'borrower') !== false && (strpos($j, 'auction') !== false || strpos($j, 'price') !== false)) {
            $headerIdx = $i; break;
        }
    }

    $headerRow = $rows[$headerIdx] ?? [];
    $colMap = [];
    
    foreach ($headerRow as $idx => $col) {
        $c = strtolower(trim($col));
        $c_norm = str_replace(['_', '-', '(', ')', '₹', ':', '/'], ' ', $c);
        $c_norm = preg_replace('/\s+/', ' ', trim($c_norm));
        
        if (strpos($c_norm, 'bank') !== false && !isset($colMap['bank'])) $colMap['bank'] = $idx;
        if (strpos($c_norm, 'borrower') !== false && !isset($colMap['borrower'])) $colMap['borrower'] = $idx;
        if ((strpos($c_norm, 'reserve price') !== false || strpos($c_norm, 'reserved price') !== false || $c_norm === 'price' || $c_norm === 'reserve') && !isset($colMap['price'])) $colMap['price'] = $idx;
        if ((strpos($c_norm, 'auction date') !== false || $c_norm === 'auction date') && !isset($colMap['auction_date'])) $colMap['auction_date'] = $idx;
        if ((strpos($c_norm, 'property address') !== false || strpos($c_norm, 'full address') !== false || $c_norm === 'address' || $c_norm === 'location') && !isset($colMap['address'])) $colMap['address'] = $idx;
        if ($c_norm === 'city' && !isset($colMap['city'])) $colMap['city'] = $idx;
        if ((strpos($c_norm, 'city area locality') !== false || strpos($c_norm, 'locality') !== false) && !isset($colMap['locality'])) $colMap['locality'] = $idx;
        if ($c_norm === 'state' && !isset($colMap['state'])) $colMap['state'] = $idx;
        if (strpos($c_norm, 'possession') !== false && !isset($colMap['possession'])) $colMap['possession'] = $idx;
        if ((strpos($c_norm, 'property type') !== false || $c_norm === 'type') && !isset($colMap['type'])) $colMap['type'] = $idx;
        if (strpos($c_norm, 'area') !== false && strpos($c_norm, 'increment') === false && !isset($colMap['area'])) $colMap['area'] = $idx;
        if ((strpos($c_norm, 'emd last date') !== false || strpos($c_norm, 'emd deadline') !== false) && !isset($colMap['emd_deadline'])) $colMap['emd_deadline'] = $idx;
        if (strpos($c_norm, 'auction time') !== false && !isset($colMap['auction_time'])) $colMap['auction_time'] = $idx;
        if (strpos($c_norm, 'inspection date') !== false && !isset($colMap['inspection_date'])) $colMap['inspection_date'] = $idx;
        if (strpos($c_norm, 'inspection time') !== false && !isset($colMap['inspection_time'])) $colMap['inspection_time'] = $idx;
        if (strpos($c_norm, 'notice date') !== false && !isset($colMap['notice_date'])) $colMap['notice_date'] = $idx;
        if (strpos($c_norm, 'baanknet') !== false && !isset($colMap['baanknet_id'])) $colMap['baanknet_id'] = $idx;
        if (strpos($c_norm, 'notice link') !== false && !isset($colMap['notice_link'])) $colMap['notice_link'] = $idx;
        if ($c_norm === 'source' && !isset($colMap['source'])) $colMap['source'] = $idx;
        if (strpos($c_norm, 'emd') !== false && strpos($c_norm, 'last') === false && strpos($c_norm, 'deadline') === false && !isset($colMap['emd_amount'])) $colMap['emd_amount'] = $idx;
        if (strpos($c_norm, 'bid increment') !== false && !isset($colMap['bid_increment'])) $colMap['bid_increment'] = $idx;
        if ((strpos($c_norm, 'contact') !== false || strpos($c_norm, 'phone') !== false || strpos($c_norm, 'mobile') !== false) && !isset($colMap['contact'])) $colMap['contact'] = $idx;
        if ($c_norm === 'title' && !isset($colMap['title'])) $colMap['title'] = $idx;
        if ($c_norm === 'description' && !isset($colMap['description'])) $colMap['description'] = $idx;
        if ($c_norm === 'location' && !isset($colMap['location'])) $colMap['location'] = $idx;
    }

    if (empty($colMap['price']) && empty($colMap['auction_date'])) {
        return [null, 0, 1, ['No header mapping found. Header row: ' . implode(', ', array_slice($headerRow, 0, 10))]];
    }

    $out = "\xEF\xBB\xBF";
    $out .= implode(',', [
        'title', 'location', 'city', 'state', 'locality', 'type', 'bank_name',
        'borrower_name', 'price', 'reserve_price_per_sqft', 'sqft', 'possession_type',
        'emd_amount', 'bid_increment', 'emd_deadline', 'auction_start_time',
        'auction_end_time', 'auction_date', 'inspection_date', 'contact_number',
        'status', 'description', 'inspection_time', 'notice_date', 'baanknet_id', 'notice_link', 'source'
    ]) . "\n";

    $validCount = 0; $skipCount = 0; $skipRows = [];

    for ($i = $headerIdx + 1; $i < count($rows); $i++) {
        $row = $rows[$i];
        if (empty(array_filter($row))) continue;
        $row = array_map('cleanUTF8', $row);

        $get = function($k) use ($row, $colMap) {
            return isset($colMap[$k]) && isset($row[$colMap[$k]]) ? trim($row[$colMap[$k]]) : '';
        };

        $borrower = $get('borrower');
        $priceRaw = $get('price');
        $dateRaw = $get('auction_date');
        $address = $get('address');
        $city = $get('city');
        $locality = $get('locality');
        $location_col = $get('location');
        $state = $get('state');
        $possession = $get('possession');
        $type = $get('type');
        $areaRaw = $get('area');
        $bank = $get('bank') ?: $defaultBankName;
        $contact = $get('contact');
        $existing_title = $get('title');

        if (empty($city)) $city = $location_col;
        if (empty($city)) $city = 'Unknown';

        $tL = strtolower($type);
        $pL = strtolower($priceRaw);
        $priceClean = preg_replace('/[^0-9.]/', '', $priceRaw);
        
        if ($tL === 'club case' || $tL === 'club' || $pL === 'club' || $pL === 'club case') {
            $skipCount++;
            $skipRows[] = "Row " . ($i + 1) . ": Skipped (Club Case)";
            continue;
        }
        if (empty($priceRaw) || !is_numeric($priceClean)) {
            $skipCount++;
            $skipRows[] = "Row " . ($i + 1) . ": Skipped (Invalid Price: '$priceRaw')";
            continue;
        }

        $price = extractNumber($priceRaw);
        if ($price <= 0) { $skipCount++; $skipRows[] = "Row " . ($i + 1) . ": Skipped (Price <= 0)"; continue; }

        // 🔥 Parse Auction Date (now handles "15 Dec, 11am to 5pm")
        $auctionDate = parseDate($dateRaw);
        if (!$auctionDate) {
            $skipCount++;
            $skipRows[] = "Row " . ($i + 1) . ": Invalid Auction Date ('$dateRaw')";
            continue;
        }

        $normalizedType = normalizeType($type);
        $sqft = extractNumber($areaRaw);
        
        if (!empty($existing_title)) {
            $title = $existing_title;
        } else {
            $titleLocation = trim($locality . ' ' . $city);
            if (empty($locality) || strpos(strtolower($locality), strtolower($city)) !== false) {
                $titleLocation = $city;
            }
            $title = $normalizedType . ' in ' . ($titleLocation ?: 'Unknown');
        }

        if (!in_array($possession, ['Physical', 'Symbolic'])) $possession = 'Physical';
        
        $emdAmt = extractNumber($get('emd_amount')) ?: round($price * 0.1, 2);
        $bidInc = extractNumber($get('bid_increment')) ?: 10000;

        $emdDeadlineRaw = $get('emd_deadline');
        $emdDeadlineParsed = parseDateTimeRobust($emdDeadlineRaw);
        if ($emdDeadlineParsed) {
            $emdDeadline = date('d/m/Y h:i A', strtotime($emdDeadlineParsed));
        } else {
            $emdDeadline = date('d/m/Y 05:00 PM', strtotime($auctionDate . ' -1 day'));
        }

        $inspectionRaw = $get('inspection_date');
        $inspectionParsed = parseDate($inspectionRaw);
        $inspectionDateFormatted = $inspectionParsed ? date('d/m/Y', strtotime($inspectionParsed)) : '';

        $auctionDateFormatted = date('d/m/Y', strtotime($auctionDate));

        // 🔥 Auction Time: Check Auction Time column, else extract from Auction Date string
        $startTime = '11:00 AM';
        $endTime = '02:00 PM';
        $auctionTimeRaw = strtolower($get('auction_time'));
        if (empty($auctionTimeRaw) || $auctionTimeRaw === 'na') {
            // Try extracting time range from dateRaw e.g. "15 Dec, 11am to 5pm"
            if (preg_match('/(\d{1,2}(?::\d{2})?\s*(?:am|pm)?\s*(?:to|-)\s*\d{1,2}(?::\d{2})?\s*(?:am|pm))/i', $dateRaw, $tm_match)) {
                $auctionTimeRaw = strtolower($tm_match[1]);
            }
        }
        if (!empty($auctionTimeRaw) && $auctionTimeRaw !== 'na') {
            if (preg_match('/(\d+)(?::(\d+))?\s*(am|pm)?\s*(?:to|-)\s*(\d+)(?::(\d+))?\s*(am|pm)?/i', $auctionTimeRaw, $tm)) {
                $h1 = $tm[1]; $m1 = !empty($tm[2]) ? $tm[2] : '00'; $a1 = !empty($tm[3]) ? $tm[3] : '';
                $h2 = $tm[4]; $m2 = !empty($tm[5]) ? $tm[5] : '00'; $a2 = !empty($tm[6]) ? $tm[6] : '';
                
                if (empty($a2) && !empty($a1)) $a2 = $a1; 
                if (empty($a1) && !empty($a2)) $a1 = $a2;

                if (!empty($a1)) {
                    $startTime = str_pad($h1, 2, '0', STR_PAD_LEFT) . ':' . str_pad($m1, 2, '0', STR_PAD_LEFT) . ' ' . strtoupper($a1);
                    $endTime = str_pad($h2, 2, '0', STR_PAD_LEFT) . ':' . str_pad($m2, 2, '0', STR_PAD_LEFT) . ' ' . strtoupper($a2);
                }
            }
        }

        $auctionStartFormatted = date('d/m/Y ', strtotime($auctionDate)) . $startTime;
        $auctionEndFormatted = date('d/m/Y ', strtotime($auctionDate)) . $endTime;

        $desc = "Bank: $bank, Borrower: $borrower";

        $inspection_time_val = $get('inspection_time');
        $notice_date_val = $get('notice_date');
        $baanknet_id_val = $get('baanknet_id');
        $notice_link_val = $get('notice_link');
        $source_val = $get('source');

        $csvRow = [
            $title, $address, $city, $state, $locality, $normalizedType, $bank,
            $borrower, $price, '', $sqft, $possession, $emdAmt, $bidInc, $emdDeadline,
            $auctionStartFormatted, $auctionEndFormatted, $auctionDateFormatted, $inspectionDateFormatted, $contact, 'available', $desc,
            $inspection_time_val, $notice_date_val, $baanknet_id_val, $notice_link_val, $source_val
        ];

        $escaped = [];
        foreach ($csvRow as $v) {
            $v = (string)$v;
            $escaped[] = (strpos($v, ',') !== false || strpos($v, '"') !== false || strpos($v, "\n") !== false)
                ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }
        $out .= implode(',', $escaped) . "\n";
        $validCount++;
    }

    return [$out, $validCount, $skipCount, $skipRows];
}

// ============================================================
// PROCESS BULK CSV → INSERT INTO DB
// ============================================================
function processBulkCsv($filepath, $pdo) {
    $delim = detectDelimiter($filepath);
    $handle = fopen($filepath, 'r');
    if (!$handle) throw new Exception("Cannot read file");

    $header = fgetcsv($handle, 0, $delim);
    if ($header && isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    $header = array_map('trim', $header);
    $headerLower = array_map('strtolower', $header);

    $required = ['title', 'price', 'auction_date'];
    foreach ($required as $col) {
        if (!in_array($col, $headerLower)) { fclose($handle); throw new Exception("Missing required column: $col"); }
    }

    $colMap = [];
    foreach ($headerLower as $i => $col) $colMap[$col] = $i;

    $success = 0; $skip = 0; $fail = 0;
    $skipRows = []; $failRows = [];
    $rowNum = 1;

    $insertSQL = "INSERT INTO properties (
        title, description, price, location, city, state, type, bank_name,
        sqft, possession_type, borrower_name, emd_amount, bid_increment,
        emd_deadline, auction_start_time, auction_end_time, locality,
        reserve_price_per_sqft, contact_number, status, auction_date,
        inspection_date, inspection_time, notice_date, baanknet_id, notice_link, source, created_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";

    while (($row = fgetcsv($handle, 0, $delim)) !== false) {
        $rowNum++;
        if (count(array_filter($row)) === 0) continue;
        $row = array_map('cleanUTF8', $row);

        $getVal = function($col) use ($row, $colMap) {
            return isset($colMap[$col]) && isset($row[$colMap[$col]]) ? $row[$colMap[$col]] : '';
        };

        $title = $getVal('title');
        $priceRaw = $getVal('price');
        $city = $getVal('city');
        if (empty($city)) $city = $getVal('location');
        $auction_date_raw = $getVal('auction_date');

        $priceClean = preg_replace('/[^0-9.]/', '', $priceRaw);
        if (isInvalidValue($priceRaw) || !is_numeric($priceClean)) {
            $skip++;
            $skipRows[] = "Row $rowNum: Skipped (invalid price)";
            continue;
        }

        $price = extractNumber($priceRaw);
        if (empty($title) || empty($city) || $price <= 0 || empty($auction_date_raw)) {
            $fail++;
            $failRows[] = "Row $rowNum: Missing required fields";
            continue;
        }

        $auction_date = parseDate($auction_date_raw);
        if (!$auction_date) {
            $fail++;
            $failRows[] = "Row $rowNum: Invalid date ($auction_date_raw)";
            continue;
        }

        $emd_deadline_raw = $getVal('emd_deadline');
        $emd_deadline_parsed = parseDateTimeRobust($emd_deadline_raw);
        if (empty($emd_deadline_parsed)) {
            $emd_deadline_parsed = date('Y-m-d 17:00:00', strtotime($auction_date . ' -1 day'));
        }

        $auction_start_parsed = parseDateTimeRobust($getVal('auction_start_time'));
        $auction_end_parsed = parseDateTimeRobust($getVal('auction_end_time'));

        if (empty($auction_start_parsed)) {
            $auction_start_parsed = $auction_date . ' 11:00:00';
        }
        if (empty($auction_end_parsed)) {
            $auction_end_parsed = $auction_date . ' 14:00:00';
        }

        $inspection_date = parseDate($getVal('inspection_date'));
        $notice_date = parseDate($getVal('notice_date'));
        $type = normalizeType($getVal('type'));
        $possession_type = in_array(strtolower($getVal('possession_type')), ['physical', 'symbolic'])
                            ? ucfirst(strtolower($getVal('possession_type'))) : 'Physical';
        $statusRaw = $getVal('status');
        $status = in_array(strtolower($statusRaw), ['available', 'sold', 'pending'])
                    ? strtolower($statusRaw) : 'available';

        $success_flag = false;
        $lastError = '';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $stmt = $pdo->prepare($insertSQL);
                $stmt->execute([
                    $title, $getVal('description'), $price, $getVal('location'), $city, $getVal('state'),
                    $type, $getVal('bank_name'), extractNumber($getVal('sqft')), $possession_type,
                    $getVal('borrower_name'), extractNumber($getVal('emd_amount')), extractNumber($getVal('bid_increment')),
                    $emd_deadline_parsed, $auction_start_parsed, $auction_end_parsed, $getVal('locality'),
                    extractNumber($getVal('reserve_price_per_sqft')), $getVal('contact_number'),
                    $status, $auction_date, $inspection_date,
                    $getVal('inspection_time'), $notice_date, $getVal('baanknet_id'), $getVal('notice_link'), $getVal('source')
                ]);
                $success++;
                $success_flag = true;
                break;
            } catch (PDOException $e) {
                $lastError = $e->getMessage();
                usleep(100000);
            }
        }
        if (!$success_flag) {
            $fail++;
            $failRows[] = "Row $rowNum: " . cleanUTF8($lastError);
        }
    }
    fclose($handle);

    return ['success'=>$success, 'skip'=>$skip, 'fail'=>$fail, 'skip_rows'=>$skipRows, 'fail_rows'=>$failRows];
}

// ============================================================
// HANDLE: FIX EXISTING NULL START/END DATES
// ============================================================
$fixReport = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fix_existing'])) {
    try {
        $c1 = $pdo->exec("UPDATE properties SET auction_start_time = auction_date WHERE auction_start_time IS NULL AND auction_date IS NOT NULL");
        $c2 = $pdo->exec("UPDATE properties SET auction_end_time = auction_date WHERE auction_end_time IS NULL AND auction_date IS NOT NULL");
        $fixReport = ['start' => $c1, 'end' => $c2];
    } catch (PDOException $e) {
        $fixReport = ['error' => $e->getMessage()];
    }
}

// ============================================================
// HANDLE: TAB 1 (Convert + Download)
// ============================================================
$convertReport = null; $convertError = ''; $csvData = ''; $csvFileName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'convert') {
    try {
        $file = $_FILES['source_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) throw new Exception("File upload error");
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if ($ext === 'xlsx') $rows = readXlsxFile($file['tmp_name'], 'MASTER');
        elseif ($ext === 'xls') throw new Exception("पुराना .xls Support नहीं – Excel → Save As → .xlsx करें");
        elseif (in_array($ext, ['csv', 'txt', 'tsv'])) $rows = readCsvRows($file['tmp_name']);
        else throw new Exception("Unsupported: .$ext");

        if (empty($rows)) throw new Exception("File में Data नहीं मिला");

        list($csvData, $validCount, $skipCount, $skipRows) = convertMasterToBulkCsv($rows, 'PNB Housing');
        
        $convertReport = ['valid' => $validCount, 'skip' => $skipCount, 'skip_rows' => $skipRows];
        if ($validCount > 0) {
            $csvFileName = 'bulk_upload_ready_' . date('Y-m-d_H-i-s') . '.csv';
        } else {
            $convertError = "कोई Valid Property नहीं मिली। नीचे Skipped Rows की लिस्ट देखें:";
        }
    } catch (Exception $e) {
        $convertError = $e->getMessage();
    }
}

// ---- Direct Download ----
if (isset($_POST['download']) && $_POST['download'] === '1' && !empty($_POST['csv_content'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($_POST['filename'] ?? 'bulk_upload.csv') . '"');
    header('Pragma: no-cache');
    echo $_POST['csv_content'];
    exit;
}

// ============================================================
// HANDLE: TAB 2 (Upload to DB)
// ============================================================
$uploadReport = null; $uploadError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload') {
    try {
        $file = $_FILES['csv_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) throw new Exception("CSV upload error");
        $uploadReport = processBulkCsv($file['tmp_name'], $pdo);
    } catch (Exception $e) {
        $uploadError = $e->getMessage();
    }
}

$activeTab = $_GET['tab'] ?? 'convert';
if (isset($_POST['action']) && $_POST['action'] === 'upload') $activeTab = 'upload';

include 'header.php';
?>

<style>
    .nav-pills-custom .nav-link { color: #475569; font-weight: 700; border-radius: 50px; padding: 12px 30px; margin-right: 8px; }
    .nav-pills-custom .nav-link.active { background: linear-gradient(135deg, #1e40af, #2563eb); color: #fff; }
    .card-conv { background: #fff; border-radius: 24px; padding: 30px; box-shadow: 0 10px 40px rgba(0,0,0,0.06); border: 1px solid #e8edf4; margin-bottom: 24px; }
    .upload-area { border: 3px dashed #b8cbe8; border-radius: 20px; padding: 40px 20px; text-align: center; background: #f8faff; cursor: pointer; transition: all 0.3s; }
    .upload-area:hover { border-color: #2563eb; background: #eff6ff; }
    .upload-area i { font-size: 3.5rem; color: #2563eb; margin-bottom: 12px; }
    .btn-primary-custom { background: linear-gradient(135deg, #1e40af, #2563eb); color: #fff; border: none; padding: 14px 40px; border-radius: 50px; font-weight: 700; font-size: 1.1rem; box-shadow: 0 6px 20px rgba(37,99,235,0.25); transition: all 0.3s; }
    .btn-primary-custom:hover { transform: translateY(-2px); color: #fff; }
    .btn-success-custom { background: linear-gradient(135deg, #10b981, #059669); color: #fff; border: none; padding: 14px 40px; border-radius: 50px; font-weight: 700; font-size: 1.1rem; box-shadow: 0 6px 20px rgba(16,185,129,0.25); transition: all 0.3s; }
    .btn-success-custom:hover { transform: translateY(-2px); color: #fff; }
    .btn-warning-custom { background: linear-gradient(135deg, #f59e0b, #d97706); color: #fff; border: none; padding: 12px 30px; border-radius: 50px; font-weight: 700; box-shadow: 0 6px 20px rgba(245,158,11,0.25); }
    .btn-warning-custom:hover { transform: translateY(-2px); color: #fff; }
    .info-box { background: #eff6ff; border-left: 5px solid #2563eb; border-radius: 12px; padding: 18px 22px; margin-bottom: 24px; }
    .report-card { border-radius: 16px; padding: 20px; margin-bottom: 16px; }
    .report-success { background: #ecfdf5; border-left: 5px solid #10b981; }
    .report-warning { background: #fffbeb; border-left: 5px solid #f59e0b; }
    .report-error { background: #fef2f2; border-left: 5px solid #dc2626; }
</style>

<div class="container mt-4">
    <h1 class="mb-4"><i class="fas fa-file-excel text-success me-2"></i> Bulk Upload Properties</h1>

    <?php if ($fixReport): ?>
        <?php if (isset($fixReport['error'])): ?>
            <div class="alert alert-danger">❌ Fix Error: <?= htmlspecialchars($fixReport['error']) ?></div>
        <?php else: ?>
            <div class="alert alert-success">
                ✅ <strong>Fix Applied!</strong>
                Start Times Updated: <strong><?= $fixReport['start'] ?></strong> |
                End Times Updated: <strong><?= $fixReport['end'] ?></strong>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <ul class="nav nav-pills nav-pills-custom mb-4">
        <li class="nav-item">
            <a class="nav-link <?= $activeTab === 'convert' ? 'active' : '' ?>" href="?tab=convert">
                <i class="fas fa-magic me-2"></i> Step 1: Convert + Download
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $activeTab === 'upload' ? 'active' : '' ?>" href="?tab=upload">
                <i class="fas fa-upload me-2"></i> Step 2: Upload to Database
            </a>
        </li>
    </ul>

    <?php if ($activeTab === 'convert'): ?>
        <div class="info-box">
            <h6 class="fw-bold mb-2"><i class="fas fa-info-circle me-2"></i> Step 1: Excel को CSV में Convert करें</h6>
            <ol class="mb-0" style="font-size: 0.9rem;">
                <li>Excel File (.xlsx) या CSV Upload करें</li>
                <li>"Convert" बटन दबाएँ</li>
                <li>CSV Download करें – Excel में खोलकर <strong>Verify करें</strong></li>
                <li>फिर <strong>Step 2 Tab</strong> में जाकर Upload करें</li>
            </ol>
        </div>

        <?php if ($convertError): ?>
            <div class="alert alert-danger"><strong>❌ Error:</strong> <?= htmlspecialchars($convertError) ?></div>
        <?php endif; ?>

        <?php if ($convertReport): ?>
            <?php if ($convertReport['valid'] > 0): ?>
                <div class="report-card report-success">
                    <h5>✅ Conversion Successful!</h5>
                    <p class="mb-1"><strong>Valid Properties:</strong> <span class="text-success fw-bold"><?= $convertReport['valid'] ?></span></p>
                    <p class="mb-0"><strong>Skipped (Club/Invalid):</strong> <span class="text-warning fw-bold"><?= $convertReport['skip'] ?></span></p>
                </div>
            <?php endif; ?>

            <?php if (!empty($convertReport['skip_rows'])): ?>
                <div class="report-card report-warning">
                    <h6>⚠️ Skipped Rows (पहली 20)</h6>
                    <ul class="mb-0" style="max-height: 300px; overflow-y: auto; font-size: 0.85rem;">
                        <?php foreach (array_slice($convertReport['skip_rows'], 0, 20) as $s): ?>
                            <li><?= htmlspecialchars($s) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($convertReport['valid'] > 0): ?>
                <div class="card-conv text-center">
                    <h5 class="fw-bold mb-3"><i class="fas fa-download me-2"></i> CSV Download करें</h5>
                    <form method="POST">
                        <input type="hidden" name="download" value="1">
                        <input type="hidden" name="filename" value="<?= htmlspecialchars($csvFileName) ?>">
                        <input type="hidden" name="csv_content" value="<?= htmlspecialchars($csvData) ?>">
                        <button type="submit" class="btn-success-custom">
                            <i class="fas fa-download me-2"></i> Download Bulk Upload CSV
                        </button>
                    </form>
                    <p class="text-muted mt-3 mb-0" style="font-size: 0.85rem;">
                        CSV Download होने के बाद Excel में खोलें, Verify करें, फिर <strong>Step 2 Tab</strong> में Upload करें।
                    </p>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!$convertReport || $convertReport['valid'] == 0): ?>
            <div class="card-conv">
                <form method="POST" enctype="multipart/form-data" id="convForm">
                    <input type="hidden" name="action" value="convert">
                    <label for="srcFile" class="upload-area d-block">
                        <i class="fas fa-cloud-upload-alt"></i>
                        <h5>Excel / CSV File चुनें</h5>
                        <p class="mb-0 text-muted">.xlsx / .csv / .tsv Supported</p>
                        <input type="file" name="source_file" id="srcFile" style="display:none;" required>
                        <div id="fileName" class="mt-3 fw-bold text-success"></div>
                    </label>
                    <div class="text-center mt-4">
                        <button type="submit" class="btn-primary-custom">
                            <i class="fas fa-magic me-2"></i> Convert to Bulk CSV
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <div class="info-box">
            <h6 class="fw-bold mb-2"><i class="fas fa-info-circle me-2"></i> Step 2: Verified CSV Upload करें</h6>
            <ol class="mb-0" style="font-size: 0.9rem;">
                <li>Step 1 से Download की हुई (Verified) CSV File चुनें</li>
                <li>अगर Excel में Edit किया है तो <strong>Save as CSV UTF-8</strong> करें</li>
                <li>"Upload to Database" बटन दबाएँ</li>
            </ol>
        </div>

        <div class="card-conv">
            <h5 class="fw-bold mb-2"><i class="fas fa-tools text-warning me-2"></i> पहले से Upload हुई Properties Fix करें</h5>
            <p class="text-muted mb-3" style="font-size: 0.9rem;">
                अगर किसी Property में <strong>Auction Start Time</strong> या <strong>Auction End Time</strong> N/A दिख रही है,
                तो यह बटन दबाएँ – उन सबमें <strong>Auction Date</strong> वाली तारीख Auto-Set हो जाएगी।
            </p>
            <form method="POST">
                <button type="submit" name="fix_existing" value="1" class="btn-warning-custom">
                    <i class="fas fa-wrench me-2"></i> Fix NULL Start/End Dates
                </button>
            </form>
        </div>

        <?php if ($uploadError): ?>
            <div class="alert alert-danger"><strong>❌ Error:</strong> <?= htmlspecialchars($uploadError) ?></div>
        <?php endif; ?>

        <?php if ($uploadReport): ?>
            <div class="report-card report-success">
                <h5>✅ Upload Completed!</h5>
                <p class="mb-1"><strong>Successfully Added:</strong> <span class="text-success fw-bold"><?= $uploadReport['success'] ?></span></p>
                <p class="mb-1"><strong>Skipped (Club/Invalid):</strong> <span class="text-warning fw-bold"><?= $uploadReport['skip'] ?></span></p>
                <p class="mb-0"><strong>Failed:</strong> <span class="text-danger fw-bold"><?= $uploadReport['fail'] ?></span></p>
            </div>

            <?php if (!empty($uploadReport['fail_rows'])): ?>
                <div class="report-card report-error">
                    <h6>❌ Failed Rows</h6>
                    <ul class="mb-0" style="max-height: 250px; overflow-y: auto; font-size: 0.85rem;">
                        <?php foreach (array_slice($uploadReport['fail_rows'], 0, 20) as $e): ?>
                            <li><?= htmlspecialchars($e) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <a href="properties.php" class="btn btn-primary mb-3"><i class="fas fa-list me-2"></i> View All Properties</a>
            <a href="?tab=convert" class="btn btn-secondary mb-3"><i class="fas fa-redo me-2"></i> Convert Another File</a>
        <?php else: ?>
            <div class="card-conv">
                <form method="POST" enctype="multipart/form-data" id="uploadForm">
                    <input type="hidden" name="action" value="upload">
                    <label for="csvFile" class="upload-area d-block">
                        <i class="fas fa-cloud-upload-alt"></i>
                        <h5>Verified CSV File चुनें</h5>
                        <p class="mb-0 text-muted">.csv / .tsv Supported</p>
                        <input type="file" name="csv_file" id="csvFile" style="display:none;" required>
                        <div id="fileName2" class="mt-3 fw-bold text-success"></div>
                    </label>
                    <div class="text-center mt-4">
                        <button type="submit" class="btn-primary-custom">
                            <i class="fas fa-upload me-2"></i> Upload to Database
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    function setupUpload(formId, inputId, fileNameId) {
        const form = document.getElementById(formId);
        if (!form) return;
        const area = form.querySelector('.upload-area');
        const input = document.getElementById(inputId);
        const fname = document.getElementById(fileNameId);
        if (!area || !input) return;

        area.addEventListener('click', function() { input.click(); });
        area.addEventListener('dragover', function(e) { e.preventDefault(); area.style.borderColor = '#10b981'; area.style.background = '#ecfdf5'; });
        area.addEventListener('dragleave', function(e) { e.preventDefault(); area.style.borderColor = '#b8cbe8'; area.style.background = '#f8faff'; });
        area.addEventListener('drop', function(e) {
            e.preventDefault();
            area.style.borderColor = '#b8cbe8';
            area.style.background = '#f8faff';
            if (e.dataTransfer.files.length > 0) {
                input.files = e.dataTransfer.files;
                if (fname) fname.innerHTML = '<i class="fas fa-check-circle"></i> ' + e.dataTransfer.files[0].name;
            }
        });
        input.addEventListener('change', function() {
            if (this.files.length > 0 && fname) fname.innerHTML = '<i class="fas fa-check-circle"></i> ' + this.files[0].name;
        });
    }
    setupUpload('convForm', 'srcFile', 'fileName');
    setupUpload('uploadForm', 'csvFile', 'fileName2');
});
</script>

<?php include 'footer.php'; ?>
