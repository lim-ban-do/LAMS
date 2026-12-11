<?php
declare(strict_types=1);

define('LAMS_IS_API', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$auth->requireRole(['admin', 'librarian'], true);

$includeLists = isset($_GET['lists']) && $_GET['lists'] === '1';
$search = isset($_GET['q']) ? (string) $_GET['q'] : '';

$response = [
    'ok'          => true,
    'server_time' => date('Y-m-d H:i:s'),
    'clock'       => date('H:i:s'),
    'occupancy'   => $settingsService->occupancy(true),
];

if ($includeLists) {
    $response['recent_logs'] = $accessService->getRecentLogs(10);
    $response['inside_list'] = $accessService->getCurrentlyInside($search, 60);
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
