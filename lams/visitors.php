<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin', 'librarian']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Refresh and try again.');
        redirect('visitors.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'register') {
            $visitorId = $visitorRepo->create($_POST, (int) $currentUser['id']);
            $auditLogger->log(
                (int) $currentUser['id'],
                'VISITOR_CHECKED_IN',
                'visitor',
                $visitorId,
                'Registered visitor ' . trim((string) ($_POST['full_name'] ?? '')) . ' (' . trim((string) ($_POST['organization'] ?? '')) . ')'
            );
            setFlash('success', 'Visitor entry recorded.');
        } elseif ($action === 'checkout') {
            $visitorId = (int) ($_POST['visitor_id'] ?? 0);
            $visitor = $visitorRepo->findById($visitorId);
            if ($visitor && $visitorRepo->recordExit($visitorId, (int) $currentUser['id'])) {
                $auditLogger->log((int) $currentUser['id'], 'VISITOR_CHECKED_OUT', 'visitor', $visitorId, 'Signed out visitor ' . $visitor['full_name']);
                setFlash('success', 'Recorded exit for ' . $visitor['full_name'] . '.');
            } else {
                setFlash('warning', 'Visitor has already been signed out.');
            }
        }
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }

    redirect('visitors.php');
}

$filters = [
    'state'     => (string) ($_GET['state'] ?? ''),
    'date_from' => ReportService::optionalDate($_GET['date_from'] ?? null) ?? '',
    'date_to'   => ReportService::optionalDate($_GET['date_to'] ?? null) ?? '',
    'q'         => trim((string) ($_GET['q'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$summary = $visitorRepo->summaryCounts();
$total = $visitorRepo->count($filters);
$visitors = $visitorRepo->list($filters, $perPage, $offset);

$pageTitle = 'Visitors';
$activeNav = 'visitors';
$topActionHtml = '<button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#registerVisitorModal"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Register visitor</button>';

require __DIR__ . '/includes/header.php';
?>

<section class="lams-kpi-grid mb-4" style="grid-template-columns: repeat(3, minmax(0, 1fr));" aria-label="Visitor summary">
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Visitors currently inside</div>
        <div class="lams-kpi-value"><?= (int) $summary['inside'] ?></div>
    </div>
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Visitors registered today</div>
        <div class="lams-kpi-value"><?= (int) $summary['today_total'] ?></div>
    </div>
    <div class="lams-kpi-cell border-bottom-0 border-end-0">
        <div class="lams-kpi-label">Visitors signed out today</div>
        <div class="lams-kpi-value"><?= (int) $summary['today_exited'] ?></div>
    </div>
</section>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="lams-segmented" role="navigation" aria-label="Filter visitors by status">
        <a href="visitors.php" class="lams-segmented-item<?= $filters['state'] === '' ? ' is-active' : '' ?>">All visitors</a>
        <a href="visitors.php?state=inside" class="lams-segmented-item<?= $filters['state'] === 'inside' ? ' is-active' : '' ?>">Currently inside</a>
        <a href="visitors.php?state=exited" class="lams-segmented-item<?= $filters['state'] === 'exited' ? ' is-active' : '' ?>">Signed out</a>
    </div>

    <form method="get" action="visitors.php" class="d-flex flex-wrap align-items-center gap-2">
        <?php if ($filters['state'] !== ''): ?>
            <input type="hidden" name="state" value="<?= e($filters['state']) ?>">
        <?php endif; ?>
        <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="From date">
        <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="To date">
        <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="min-width:200px;" placeholder="Name, ID, organisation..." aria-label="Search visitors">
        <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
    </form>
</div>

<section class="lams-panel lams-panel-flush">
    <?php if (empty($visitors)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No visitor records found</div>
            <p>Register external researchers, guests, or auditors entering the library.</p>
            <button type="button" class="btn btn-primary btn-sm mt-3" data-bs-toggle="modal" data-bs-target="#registerVisitorModal">Register visitor</button>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Visitor</th>
                        <th>ID number</th>
                        <th>Organisation</th>
                        <th>Purpose</th>
                        <th>Authorised by</th>
                        <th>Entry time</th>
                        <th>Exit time</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($visitors as $v): ?>
                        <tr>
                            <td class="fw-medium"><?= e($v['full_name']) ?></td>
                            <td class="font-mono small text-nowrap"><?= e($v['id_number']) ?></td>
                            <td class="small"><?= e($v['organization']) ?></td>
                            <td class="small text-secondary"><?= e($v['purpose']) ?></td>
                            <td class="small"><?= e($v['authorized_by']) ?></td>
                            <td class="font-mono small tabular-nums text-nowrap"><?= e(formatDateTime((string) $v['entry_time'])) ?></td>
                            <td class="font-mono small tabular-nums text-nowrap">
                                <?= $v['exit_time'] ? e(formatDateTime((string) $v['exit_time'])) : '<span class="status-text-info font-sans">Inside</span>' ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($v['exit_time'] === null): ?>
                                    <form method="post" class="d-inline" data-confirm="Sign out <?= e($v['full_name']) ?> and record exit time now?" data-confirm-title="Record visitor exit" data-confirm-label="Sign out" data-confirm-variant="primary">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="checkout">
                                        <input type="hidden" name="visitor_id" value="<?= (int) $v['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Sign out</button>
                                    </form>
                                <?php else: ?>
                                    <span class="small text-muted tabular-nums"><?= e(formatDuration((int) ($v['duration_minutes'] ?? 0))) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="px-4 pb-3">
            <?= renderPagination($total, $perPage, $page) ?>
        </div>
    <?php endif; ?>
</section>

<!-- Register Visitor Modal -->
<div class="modal fade" id="registerVisitorModal" tabindex="-1" aria-labelledby="registerVisitorTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border">
            <form method="post" action="visitors.php">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="register">
                <div class="modal-header border-bottom">
                    <h2 class="modal-title h6 fw-semibold mb-0" id="registerVisitorTitle">Register library visitor</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="vFullName" class="form-label">Visitor full name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vFullName" name="full_name" required maxlength="150">
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="vIdNumber" class="form-label">Identification number <span class="text-danger">*</span></label>
                            <input type="text" class="form-control font-mono" id="vIdNumber" name="id_number" placeholder="NRC / Passport / ID" required maxlength="60">
                        </div>
                        <div class="col-md-6">
                            <label for="vEntryTime" class="form-label">Entry time</label>
                            <input type="datetime-local" class="form-control" id="vEntryTime" name="entry_time" value="<?= e(date('Y-m-d\TH:i')) ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="vOrg" class="form-label">Institution or organisation <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vOrg" name="organization" required maxlength="150">
                    </div>
                    <div class="mb-3">
                        <label for="vPurpose" class="form-label">Purpose of visit <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vPurpose" name="purpose" required maxlength="255">
                    </div>
                    <div class="mb-3">
                        <label for="vAuthBy" class="form-label">Person authorising the visit <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vAuthBy" name="authorized_by" required maxlength="150">
                    </div>
                    <div>
                        <label for="vNotes" class="form-label">Notes (optional)</label>
                        <input type="text" class="form-control" id="vNotes" name="notes" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">Record entry</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
