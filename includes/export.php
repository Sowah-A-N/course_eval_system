<?php
/**
 * Report downloads as CSV or Excel (feature 3.4b).
 *
 * A report is described once as "sheets": each sheet is a list of rows, the
 * first being the column headings, and each cell is either a plain value or
 * ['v' => value, 't' => type] where type is one of:
 *   int  — whole number          dec — number shown with 2 decimals
 *   pct  — percentage given as 0–100 (stored as a real % in Excel)
 *   s    — text (default for strings)
 * Empty values (null / '') stay blank, e.g. averages hidden for anonymity.
 *
 * CSV downloads contain the first sheet only; Excel gets every sheet.
 */

/** True when this server can build .xlsx files (needs PHP's zip extension). */
function ces_export_xlsx_available()
{
    return class_exists('ZipArchive');
}

/** A safe, descriptive download name: letters, digits, dashes and underscores only. */
function ces_export_filename($parts, $ext)
{
    $name = implode('_', array_filter(array_map(function ($p) {
        $p = preg_replace('/[^A-Za-z0-9]+/', '-', (string)$p);
        return trim($p, '-');
    }, $parts)));
    return ($name !== '' ? $name : 'report') . '_' . date('Y-m-d') . '.' . $ext;
}

/** The format asked for in the URL (?export=csv|xlsx), or null. */
function ces_export_requested()
{
    $f = $_GET['export'] ?? '';
    return ($f === 'csv' || $f === 'xlsx') ? $f : null;
}

/** "Download: Excel | CSV" links that keep the page's current filters. */
function ces_export_buttons($style = '')
{
    $p = $_GET;
    unset($p['export']);
    echo '<div class="ces-dl" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px;color:#666;margin:0 0 16px;' . $style . '">Download this report:';
    $btn = 'background:#fff;color:#4c5bd4;border:1px solid #c7cffb;padding:6px 14px;border-radius:5px;text-decoration:none;font-weight:600;font-size:13px';
    if (ces_export_xlsx_available()) {
        echo ' <a style="' . $btn . '" href="?' . htmlspecialchars(http_build_query($p + ['export' => 'xlsx'])) . '">Excel (.xlsx)</a>';
    }
    echo ' <a style="' . $btn . '" href="?' . htmlspecialchars(http_build_query($p + ['export' => 'csv'])) . '">CSV</a></div>';
}

/**
 * Finish a report download: add the "About this report" sheet, record it in
 * the audit log, and send. $filters is a list of [label, value] pairs
 * describing what the reader selected; $notes are extra [term, meaning] rows.
 * CSV gets the first sheet only.
 */
function ces_export_report($conn, $key, $title, array $filters, array $sheets, array $notes = [])
{
    $format = ces_export_requested();
    $about = [['Item', 'Value'], ['Report', $title]];
    foreach ($filters as $fl) {
        $about[] = [$fl[0], $fl[1]];
    }
    $about[] = ['Downloaded', date('j M Y, H:i')];
    $about[] = ['Downloaded by', ($_SESSION['full_name'] ?? '') . ' (' . (ROLE_NAMES[$_SESSION['role_id'] ?? 0] ?? '') . ')'];
    foreach ($notes as $n) {
        $about[] = [$n[0], $n[1]];
    }
    $about[] = ['Anonymity', 'Ratings are shown only where at least ' . MIN_RESPONSE_COUNT . ' students responded; blank cells are hidden for that reason.'];
    $sheets['About this report'] = $about;

    if (function_exists('log_audit')) {
        log_audit($conn, (int)($_SESSION['user_id'] ?? 0), 'REPORT_EXPORT', 'reports', 0, null, ['report' => $key, 'format' => $format]);
    }
    $parts = [$key];
    foreach ($filters as $fl) {
        if (!in_array($fl[1], ['All', 'All years', 'All semesters', 'All departments', ''], true)) {
            $parts[] = $fl[1];
        }
    }
    ces_export_send($format, array_slice($parts, 0, 4), $sheets);
}

/** Name of the selected item in a filter list (e.g. the chosen level), or $all when none is chosen. */
function ces_export_pick(array $list, $id_key, $id, $label_key, $all)
{
    foreach ($list as $x) {
        if ((int)$id > 0 && (int)$x[$id_key] === (int)$id) {
            return $x[$label_key];
        }
    }
    return $all;
}

/** Shorthand for a typed cell. */
function ces_x($v, $t)
{
    return ['v' => $v, 't' => $t];
}

/** Send the sheets as a download and stop. $format is 'csv' or 'xlsx'. */
function ces_export_send($format, $filename_parts, array $sheets)
{
    if ($format === 'xlsx' && ces_export_xlsx_available()) {
        ces_export_xlsx(ces_export_filename($filename_parts, 'xlsx'), $sheets);
    } else {
        ces_export_csv(ces_export_filename($filename_parts, 'csv'), reset($sheets));
    }
    exit();
}

function ces_export_cell_value($cell)
{
    return is_array($cell) ? $cell['v'] : $cell;
}

function ces_export_csv($filename, array $rows)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 (dashes, accents) correctly
    foreach ($rows as $row) {
        $line = [];
        foreach ($row as $cell) {
            $v = ces_export_cell_value($cell);
            if (is_float($v)) {
                $v = round($v, 2);
            }
            $v = (string)($v ?? '');
            // Stop spreadsheet apps treating text as a formula (CSV injection).
            if ($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) {
                $v = "'" . $v;
            }
            $line[] = $v;
        }
        fputcsv($out, $line);
    }
    fclose($out);
}

function ces_export_xml($s)
{
    // Drop control characters Excel's XML cannot hold, then escape.
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function ces_export_col($i)
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

function ces_export_xlsx($filename, array $sheets)
{
    // Style ids (see styles.xml): 0 normal, 1 bold heading, 2 whole number, 3 two decimals, 4 percent, 5 wrapped text
    $style = ['int' => 2, 'dec' => 3, 'pct' => 4];
    $sheet_xml = [];
    $names = [];
    foreach ($sheets as $name => $rows) {
        $name = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string)$name), 0, 31);
        $names[] = $name;
        $widths = [];
        $xml_rows = '';
        foreach (array_values($rows) as $r => $row) {
            $xml_rows .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $cell) {
                $ref = ces_export_col($c) . ($r + 1);
                $v = ces_export_cell_value($cell);
                $t = is_array($cell) ? ($cell['t'] ?? null) : null;
                $len = mb_strlen((string)$v);
                $widths[$c] = max($widths[$c] ?? 8, min(60, $len + 2));
                if ($v === null || $v === '') {
                    continue;
                }
                if ($r === 0) {
                    $xml_rows .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>' . ces_export_xml($v) . '</t></is></c>';
                } elseif ($t !== 's' && (is_int($v) || is_float($v) || ($t !== null && is_numeric($v)))) {
                    $num = $t === 'pct' ? $v / 100 : $v;
                    $xml_rows .= '<c r="' . $ref . '" s="' . ($style[$t] ?? (is_int($v) ? 2 : 3)) . '"><v>' . (0 + $num) . '</v></c>';
                } else {
                    $s = $len > 60 ? 5 : 0;
                    $xml_rows .= '<c r="' . $ref . '" t="inlineStr" s="' . $s . '"><is><t xml:space="preserve">' . ces_export_xml($v) . '</t></is></c>';
                }
            }
            $xml_rows .= '</row>';
        }
        $cols = '';
        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $sheet_xml[] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . $xml_rows . '</sheetData></worksheet>';
    }

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb_sheets = '';
    $wb_rels = '';
    foreach ($names as $i => $n) {
        $k = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb_sheets .= '<sheet name="' . ces_export_xml($n) . '" sheetId="' . $k . '" r:id="rId' . $k . '"/>';
        $wb_rels .= '<Relationship Id="rId' . $k . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $k . '.xml"/>';
        $zip->addFromString('xl/worksheets/sheet' . $k . '.xml', $sheet_xml[$i]);
    }
    $ct .= '</Types>';
    $styles_rel = count($names) + 1;
    $wb_rels .= '<Relationship Id="rId' . $styles_rel . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>' . $wb_sheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wb_rels . '</Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EBFB"/></patternFill></fill></fills>'
        . '<borders count="1"><border/></borders>'
        . '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
        . '<cellXfs count="6">'
        . '<xf/>'
        . '<xf fontId="1" fillId="2" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="1" applyNumberFormat="1"/>'
        . '<xf numFmtId="2" applyNumberFormat="1"/>'
        . '<xf numFmtId="9" applyNumberFormat="1"/>'
        . '<xf applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    unlink($tmp);
}
