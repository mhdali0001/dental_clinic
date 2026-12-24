<?php
// تنزيل ملف Excel حقيقي (xlsx) دون مكتبات خارجية.
// النص يُكتب نصاً (تبقى العربية والصفر في أول رقم الهاتف كما هي)، وقيم int/float تُكتب أرقاماً قابلة للجمع،
// والنص على شكل "66.7%" يُكتب نسبة مئوية رقمية.
// $sheets: ['اسم الورقة' => [صف العناوين، صف، صف...]]
function sendXlsx($filename, array $sheets) {
    $xml = fn($v) => htmlspecialchars(
        preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub((string)$v, 'UTF-8')),
        ENT_XML1 | ENT_QUOTES, 'UTF-8'
    );
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package = 'http://schemas.openxmlformats.org/package/2006';
    $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml';

    $files = [];
    $types = $list = $links = '';
    $n = 0;
    foreach ($sheets as $name => $rows) {
        $n++;
        $widths = [];
        $body = '';
        foreach (array_values($rows) as $r => $row) {
            $body .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $value) {
                $ref = chr(65 + $c) . ($r + 1);
                $widths[$c] = max($widths[$c] ?? 10, min(45, mb_strlen((string)$value) + 4));
                // الأنماط (styles.xml): 1 عنوان، 2 رقم، 3 نص، 4 نسبة مئوية
                $percent = is_string($value) && preg_match('/^\d+(\.\d+)?%$/', $value);
                $body .= $percent || is_int($value) || is_float($value)
                    ? '<c r="' . $ref . '" s="' . ($percent ? 4 : 2) . '"><v>' . ($percent ? round((float)$value / 100, 6) : $value) . '</v></c>'
                    : '<c r="' . $ref . '" s="' . ($r === 0 ? 1 : 3) . '" t="inlineStr"><is><t xml:space="preserve">' . $xml($value) . '</t></is></c>';
            }
            $body .= '</row>';
        }
        $cols = '';
        foreach ($widths as $c => $width) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $files["xl/worksheets/sheet$n.xml"] = $head . '<worksheet xmlns="' . $main . '">'
            . '<sheetViews><sheetView rightToLeft="1"' . ($n === 1 ? ' tabSelected="1"' : '') . ' workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols ? "<cols>$cols</cols>" : '') . "<sheetData>$body</sheetData>"
            . '<ignoredErrors><ignoredError sqref="A1:Z' . max(1, count($rows)) . '" numberStoredAsText="1"/></ignoredErrors></worksheet>';
        $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . $mime . '.worksheet+xml"/>';
        $list .= '<sheet name="' . $xml($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $links .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }

    $files['[Content_Types].xml'] = $head . '<Types xmlns="' . $package . '/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="' . $mime . '.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . $mime . '.styles+xml"/>' . $types . '</Types>';
    $files['_rels/.rels'] = $head . '<Relationships xmlns="' . $package . '/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $files['xl/workbook.xml'] = $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets>' . $list . '</sheets></workbook>';
    $files['xl/_rels/workbook.xml.rels'] = $head . '<Relationships xmlns="' . $package . '/relationships">' . $links . '<Relationship Id="rId' . ($n + 1) . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>';
    $files['xl/styles.xml'] = $head . '<styleSheet xmlns="' . $main . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="0.0%"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF173B67"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>';

    $path = tempnam(sys_get_temp_dir(), 'edsm');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('تعذّر إنشاء ملف Excel');
    }
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    // أي مخرجات سابقة (مسافة أو تحذير) تُفسد الملف
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime . '.sheet');
    header("Content-Disposition: attachment; filename=\"export.xlsx\"; filename*=UTF-8''" . rawurlencode($filename . '.xlsx'));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    unlink($path);
    exit;
}
