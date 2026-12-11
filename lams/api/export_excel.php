<?php
declare(strict_types=1);

define('LAMS_IS_API', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$currentUser = $auth->user();
if ($currentUser === null) {
    redirect('../login.php');
}
if ($currentUser['role_name'] !== 'admin') {
    $auditLogger->log((int) $currentUser['id'], 'UNAUTHORIZED_ACCESS', 'route', null, 'Blocked Excel export for role ' . $currentUser['role_name']);
    setFlash('danger', 'Only administrators can export library reports.');
    redirect('../' . Auth::homeForRole((string) $currentUser['role_name']));
}

$type = (string) ($_GET['type'] ?? 'daily');
$format = strtolower((string) ($_GET['format'] ?? 'xls'));
$report = $reportService->generate($type, $_GET);
$baseName = sanitizeDownloadName((string) $report['filename']);

$auditLogger->log(
    (int) $currentUser['id'],
    'EXPORT_EXCEL',
    'report',
    null,
    $report['title'] . ' (' . strtoupper($format) . ') — ' . $report['subtitle']
);

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $baseName . '.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        exit;
    }
    // UTF-8 BOM for Microsoft Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [neutralizeSpreadsheetCell((string) $librarySettings['institution_name'] . ' - ' . (string) $librarySettings['library_name'])]);
    fputcsv($out, [neutralizeSpreadsheetCell((string) $report['title'])]);
    fputcsv($out, [neutralizeSpreadsheetCell((string) $report['subtitle'])]);
    fputcsv($out, []);
    fputcsv($out, array_map('neutralizeSpreadsheetCell', $report['columns']));
    foreach ($report['rows'] as $row) {
        fputcsv($out, array_map('neutralizeSpreadsheetCell', $row));
    }
    fclose($out);
    exit;
}

// SpreadsheetML (.xls) XML workbook — opens directly in Excel & LibreOffice Calc with styled headers
$xmlEscape = static function (string $value): string {
    return htmlspecialchars(neutralizeSpreadsheetCell($value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
};

$sheetTitle = substr(preg_replace('/[:\\\\\/?*\[\]]+/', ' ', (string) $report['title']) ?? 'Report', 0, 31);
$colCount = max(1, count($report['columns']));

header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $baseName . '.xls"');
header('Cache-Control: no-store');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
          xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
    <Styles>
        <Style ss:ID="Brand">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1" ss:Color="#475569"/>
        </Style>
        <Style ss:ID="Title">
            <Font ss:FontName="Calibri" ss:Size="15" ss:Bold="1" ss:Color="#0F172A"/>
        </Style>
        <Style ss:ID="Sub">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#475569"/>
        </Style>
        <Style ss:ID="Summary">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1" ss:Color="#0F172A"/>
            <Interior ss:Color="#F1F5F9" ss:Pattern="Solid"/>
        </Style>
        <Style ss:ID="Header">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/>
            <Interior ss:Color="#0F172A" ss:Pattern="Solid"/>
            <Alignment ss:Vertical="Center"/>
        </Style>
        <Style ss:ID="Cell">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#1E293B"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
            </Borders>
        </Style>
        <Style ss:ID="CellAlt">
            <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#1E293B"/>
            <Interior ss:Color="#F8FAFC" ss:Pattern="Solid"/>
            <Borders>
                <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#E2E8F0"/>
            </Borders>
        </Style>
    </Styles>
    <Worksheet ss:Name="<?= $xmlEscape($sheetTitle) ?>">
        <Table>
<?php for ($c = 0; $c < $colCount; $c++): ?>
            <Column ss:AutoFitWidth="1" ss:Width="130"/>
<?php endfor; ?>
            <Row>
                <Cell ss:MergeAcross="<?= $colCount - 1 ?>" ss:StyleID="Brand"><Data ss:Type="String"><?= $xmlEscape($librarySettings['institution_name'] . ' — ' . $librarySettings['library_name']) ?></Data></Cell>
            </Row>
            <Row ss:Height="24">
                <Cell ss:MergeAcross="<?= $colCount - 1 ?>" ss:StyleID="Title"><Data ss:Type="String"><?= $xmlEscape($report['title']) ?></Data></Cell>
            </Row>
            <Row>
                <Cell ss:MergeAcross="<?= $colCount - 1 ?>" ss:StyleID="Sub"><Data ss:Type="String"><?= $xmlEscape($report['subtitle'] . ' | Exported ' . date('Y-m-d H:i')) ?></Data></Cell>
            </Row>
<?php if (!empty($report['summary'])): ?>
            <Row/>
            <Row>
<?php foreach ($report['summary'] as $label => $val): ?>
                <Cell ss:StyleID="Summary"><Data ss:Type="String"><?= $xmlEscape($label . ': ' . $val) ?></Data></Cell>
<?php endforeach; ?>
            </Row>
<?php endif; ?>
            <Row/>
            <Row ss:Height="22">
<?php foreach ($report['columns'] as $col): ?>
                <Cell ss:StyleID="Header"><Data ss:Type="String"><?= $xmlEscape((string) $col) ?></Data></Cell>
<?php endforeach; ?>
            </Row>
<?php if (empty($report['rows'])): ?>
            <Row>
                <Cell ss:MergeAcross="<?= $colCount - 1 ?>" ss:StyleID="Cell"><Data ss:Type="String">No matching records found for the selected filters.</Data></Cell>
            </Row>
<?php else: ?>
<?php foreach ($report['rows'] as $idx => $row): $style = ($idx % 2 === 1) ? 'CellAlt' : 'Cell'; ?>
            <Row>
<?php foreach ($row as $cell): ?>
                <Cell ss:StyleID="<?= $style ?>"><Data ss:Type="String"><?= $xmlEscape((string) $cell) ?></Data></Cell>
<?php endforeach; ?>
            </Row>
<?php endforeach; ?>
<?php endif; ?>
        </Table>
    </Worksheet>
</Workbook>
