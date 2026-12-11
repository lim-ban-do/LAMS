<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin', 'librarian']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Try again.');
        redirect('activities.php');
    }
    $sessionId = (int) ($_POST['session_id'] ?? 0);
    if (($_POST['action'] ?? '') === 'force_exit' && $sessionId > 0) {
        $res = $accessService->forceExitSession($sessionId, (int) $currentUser['id'], 'Closed from activity log');
        $auditLogger->log((int) $currentUser['id'], 'DESK_QUICK_EXIT', 'access_session', $sessionId, (string) ($res['reason'] ?? ''));
        setFlash(!empty($res['ok']) ? 'success' : 'warning', (string) ($res['reason'] ?? 'Updated session.'));
    }
    redirect('activities.php?' . http_build_query($_GET));
}

$tab = (string) ($_GET['tab'] ?? 'logs');
if (!in_array($tab, ['logs', 'sessions', 'inside', 'denied'], true)) {
    $tab = 'logs';
}

$filters = [
    'date_from' => ReportService::optionalDate($_GET['date_from'] ?? null) ?? '',
    'date_to'   => ReportService::optionalDate($_GET['date_to'] ?? null) ?? '',
    'q'         => trim((string) ($_GET['q'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$offset = ($page - 1) * $perPage;

$isSessionView = in_array($tab, ['sessions', 'inside'], true);
if ($isSessionView) {
    $qFilters = $filters;
    if ($tab === 'inside') {
        $qFilters['status'] = 'OPEN';
    }
    $total = $accessService->countSessions($qFilters);
    $rows = $accessService->searchSessions($qFilters, $perPage, $offset);
} else {
    $qFilters = $filters;
    if ($tab === 'denied') {
        $qFilters['decision'] = 'DENIED';
    }
    $total = $accessService->countLogs($qFilters);
    $rows = $accessService->searchLogs($qFilters, $perPage, $offset);
}

$pageTitle = 'Entry & Exit Activity';
$activeNav = 'activities';
$topActionHtml = '<a href="scanner.php" class="btn btn-primary btn-sm"><i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>Open scanner</a>';

require __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="lams-segmented" role="navigation" aria-label="Activity views">
        <a href="activities.php?tab=logs" class="lams-segmented-item<?= $tab === 'logs' ? ' is-active' : '' ?>">All scan logs</a>
        <a href="activities.php?tab=sessions" class="lams-segmented-item<?= $tab === 'sessions' ? ' is-active' : '' ?>">Visit sessions</a>
        <a href="activities.php?tab=inside" class="lams-segmented-item<?= $tab === 'inside' ? ' is-active' : '' ?>">Currently inside</a>
        <a href="activities.php?tab=denied" class="lams-segmented-item<?= $tab === 'denied' ? ' is-active' : '' ?>">Denied attempts</a>
    </div>

    <form method="get" action="activities.php" class="d-flex flex-wrap align-items-center gap-2">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="From date">
        <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="To date">
        <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="min-width:200px;" placeholder="Student number or name..." aria-label="Search activity">
        <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
        <?php if ($filters['date_from'] !== '' || $filters['date_to'] !== '' || $filters['q'] !== ''): ?>
            <a href="activities.php?tab=<?= urlencode($tab) ?>" class="btn btn-sm btn-link text-decoration-none">Clear</a>
        <?php endif; ?>
    </form>
</div>

<section class="lams-panel lams-panel-flush">
    <?php if (empty($rows)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No records found</div>
            <p>Adjust your filters or scan students in and out via the terminal.</p>
        </div>
    <?php elseif ($isSessionView): ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Student No.</th>
                        <th>Full Name</th>
                        <th>Programme</th>
                        <th>Entry time</th>
                        <th>Exit time</th>
                        <th>Duration</th>
                        <th>Status</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="font-mono small text-nowrap"><?= e($r['student_number']) ?></td>
                            <td class="fw-medium"><?= e($r['full_name']) ?></td>
                            <td class="small text-secondary"><?= e($r['programme']) ?></td>
                            <td class="font-mono small tabular-nums text-nowrap"><?= e(formatDateTime((string) $r['entry_time'])) ?></td>
                            <td class="font-mono small tabular-nums text-nowrap"><?= $r['exit_time'] ? e(formatDateTime((string) $r['exit_time'])) : '—' ?></td>
                            <td class="small tabular-nums text-nowrap"><?= e(formatDuration((int) ($r['computed_minutes'] ?? 0))) ?></td>
                            <td class="small text-nowrap <?= $r['status'] === 'OPEN' ? 'status-text-info' : 'text-secondary' ?>">
                                <?= $r['status'] === 'OPEN' ? 'Inside' : 'Completed' ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($r['status'] === 'OPEN'): ?>
                                    <form method="post" class="d-inline" data-confirm="Record exit for <?= e($r['full_name']) ?> now?" data-confirm-title="Record student exit" data-confirm-label="Record exit" data-confirm-variant="primary">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="force_exit">
                                        <input type="hidden" name="session_id" value="<?= (int) $r['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Record exit</button>
                                    </form>
                                <?php else: ?>
                                    <span class="small text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Identifier</th>
                        <th>Student</th>
                        <th>Action</th>
                        <th>Decision</th>
                        <th>Reason</th>
                        <th>Processed by</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="font-mono small tabular-nums text-nowrap"><?= e(formatDateTime((string) $r['logged_at'], 'd M Y, H:i:s')) ?></td>
                            <td class="font-mono small text-nowrap"><?= e($r['student_number'] ?? $r['identifier_submitted']) ?></td>
                            <td class="fw-medium"><?= e($r['full_name'] ?? 'Unregistered ID') ?></td>
                            <td class="small text-nowrap"><?= $r['action_type'] === 'EXIT' ? 'Exit' : 'Entry' ?> · <?= e($r['method']) ?></td>
                            <td class="small text-nowrap <?= decisionClass((string) $r['decision']) ?>">
                                <?= $r['decision'] === 'GRANTED' ? 'Granted' : 'Denied' ?>
                            </td>
                            <td class="small text-secondary"><?= e($r['reason']) ?></td>
                            <td class="small text-secondary text-nowrap"><?= e($r['staff_name'] ?? 'System') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if (!empty($rows)): ?>
        <div class="px-4 pb-3">
            <?= renderPagination($total, $perPage, $page) ?>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
