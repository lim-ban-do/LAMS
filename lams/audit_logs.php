<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

$filters = [
    'action'    => (string) ($_GET['action'] ?? ''),
    'date_from' => ReportService::optionalDate($_GET['date_from'] ?? null) ?? '',
    'date_to'   => ReportService::optionalDate($_GET['date_to'] ?? null) ?? '',
    'q'         => trim((string) ($_GET['q'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 40;
$offset = ($page - 1) * $perPage;

$actions = $auditLogger->distinctActions();
$total = $auditLogger->countFiltered($filters);
$logs = $auditLogger->listRecent($filters, $perPage, $offset);

$pageTitle = 'Audit Logs';
$activeNav = 'audit';

require __DIR__ . '/includes/header.php';
?>

<form method="get" action="audit_logs.php" class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <select name="action" class="form-select form-select-sm" style="width:auto;min-width:190px;" aria-label="Filter by event action">
        <option value="">All events</option>
        <?php foreach ($actions as $act): ?>
            <option value="<?= e($act) ?>"<?= $filters['action'] === $act ? ' selected' : '' ?>><?= e($act) ?></option>
        <?php endforeach; ?>
    </select>
    <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="From date">
    <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" class="form-control form-control-sm" style="width:auto;" aria-label="To date">
    <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="min-width:220px;" placeholder="Search user or details..." aria-label="Search audit trail">
    <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
    <?php if ($filters['action'] !== '' || $filters['date_from'] !== '' || $filters['date_to'] !== '' || $filters['q'] !== ''): ?>
        <a href="audit_logs.php" class="btn btn-sm btn-link text-decoration-none">Clear</a>
    <?php endif; ?>
</form>

<section class="lams-panel lams-panel-flush">
    <?php if (empty($logs)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No audit events recorded</div>
            <p>Sign-ins, record updates, role checks, and report exports are logged here automatically.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>User</th>
                        <th>Event</th>
                        <th>Target</th>
                        <th>Details</th>
                        <th>IP address</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $row): ?>
                        <tr>
                            <td class="font-mono small tabular-nums text-nowrap"><?= e(formatDateTime((string) $row['created_at'], 'd M Y, H:i:s')) ?></td>
                            <td class="small">
                                <div class="fw-medium"><?= e($row['actor_name'] ?? 'Guest / System') ?></div>
                                <?php if (!empty($row['username'])): ?>
                                    <div class="font-mono text-muted" style="font-size:0.78rem;"><?= e($row['username']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="font-mono small text-nowrap"><?= e($row['action']) ?></td>
                            <td class="small text-secondary text-nowrap">
                                <?= e($row['entity_type']) ?><?= $row['entity_id'] !== null ? ' #' . (int) $row['entity_id'] : '' ?>
                            </td>
                            <td class="small text-secondary"><?= e($row['details'] ?? '—') ?></td>
                            <td class="font-mono small text-muted text-nowrap"><?= e($row['ip_address'] ?? '—') ?></td>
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

<?php require __DIR__ . '/includes/footer.php'; ?>
