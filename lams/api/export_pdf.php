<?php
declare(strict_types=1);

define('LAMS_IS_API', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$currentUser = $auth->user();
if ($currentUser === null) {
    redirect('../login.php');
}
if ($currentUser['role_name'] !== 'admin') {
    $auditLogger->log((int) $currentUser['id'], 'UNAUTHORIZED_ACCESS', 'route', null, 'Blocked PDF export for role ' . $currentUser['role_name']);
    setFlash('danger', 'Only administrators can export library reports.');
    redirect('../' . Auth::homeForRole((string) $currentUser['role_name']));
}

$type = (string) ($_GET['type'] ?? 'daily');
$report = $reportService->generate($type, $_GET);
$baseName = sanitizeDownloadName((string) $report['filename']);

$auditLogger->log(
    (int) $currentUser['id'],
    'EXPORT_PDF',
    'report',
    null,
    $report['title'] . ' — ' . $report['subtitle']
);

$landscape = count($report['columns']) >= 7;
$pdf = new SimplePdf(
    (string) $librarySettings['institution_name'],
    (string) $librarySettings['library_name'],
    (string) $report['title'],
    (string) $report['subtitle'],
    $report['summary'],
    $landscape
);

$binary = $pdf->renderTable($report['columns'], $report['rows']);

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $baseName . '.pdf"');
header('Content-Length: ' . strlen($binary));
header('Cache-Control: no-store');

echo $binary;
