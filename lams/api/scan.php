<?php
declare(strict_types=1);

define('LAMS_IS_API', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed. Use POST.']);
    exit;
}

$currentUser = $auth->requireRole(['admin', 'librarian'], true);

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    $payload = $_POST;
}

if (!Csrf::verifyHeaderOrBody($payload)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Security token mismatch. Refresh the page and try again.']);
    exit;
}

$staffId = (int) $currentUser['id'];
$action = (string) ($payload['action'] ?? 'scan');

try {
    if ($action === 'force_exit') {
        $sessionId = (int) ($payload['session_id'] ?? 0);
        if ($sessionId <= 0) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Valid session ID is required.']);
            exit;
        }
        $result = $accessService->forceExitSession($sessionId, $staffId, 'Desk quick check-out');
        $auditLogger->log($staffId, 'DESK_QUICK_EXIT', 'access_session', $sessionId, (string) ($result['reason'] ?? ''));
    } else {
        $identifier = (string) ($payload['identifier'] ?? '');
        $mode = (string) ($payload['mode'] ?? 'AUTO');
        $method = (string) ($payload['method'] ?? 'MANUAL');
        $result = $accessService->processScan($identifier, $mode, $method, $staffId);
    }

    $result['recent_logs'] = $accessService->getRecentLogs(10);
    $result['inside_list'] = $accessService->getCurrentlyInside('', 60);

    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'       => false,
        'severity' => 'danger',
        'decision' => 'ERROR',
        'headline' => 'Processing error',
        'reason'   => !empty($config['app']['debug']) ? $e->getMessage() : 'Could not complete the scan. Check database status.',
    ]);
}
