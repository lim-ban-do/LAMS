<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Try that action again.');
        redirect('students.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    $studentId = (int) ($_POST['student_id'] ?? 0);

    try {
        if ($action === 'set_status' && $studentId > 0) {
            $newStatus = (string) ($_POST['status'] ?? '');
            $stu = $studentRepo->findById($studentId);
            if ($stu) {
                $studentRepo->updateStatus($studentId, $newStatus);
                $auditLogger->log((int) $currentUser['id'], 'STUDENT_STATUS_CHANGED', 'student', $studentId, $stu['student_number'] . ' status set to ' . $newStatus);
                setFlash('success', $stu['full_name'] . ' is now marked ' . $newStatus . '.');
            }
        } elseif ($action === 'delete' && $studentId > 0) {
            $stu = $studentRepo->findById($studentId);
            $studentRepo->delete($studentId);
            $auditLogger->log((int) $currentUser['id'], 'STUDENT_DELETED', 'student', $studentId, 'Deleted student ' . ($stu['student_number'] ?? ('#' . $studentId)));
            setFlash('success', 'Student record removed.');
        }
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }

    redirect('students.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''));
}

$filters = [
    'status'     => (string) ($_GET['status'] ?? ''),
    'department' => (string) ($_GET['department'] ?? ''),
    'q'          => trim((string) ($_GET['q'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$total = $studentRepo->count($filters);
$students = $studentRepo->list($filters, $perPage, $offset);
$counts = $studentRepo->statusCounts();
$departments = $studentRepo->distinctDepartments();

$pageTitle = 'Students';
$activeNav = 'students';
$topActionHtml = '<a href="student_form.php" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Register student</a>';

require __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="lams-segmented" role="navigation" aria-label="Filter students by status">
        <a href="students.php" class="lams-segmented-item<?= $filters['status'] === '' ? ' is-active' : '' ?>">All (<?= (int) $counts['all'] ?>)</a>
        <a href="students.php?status=Active" class="lams-segmented-item<?= $filters['status'] === 'Active' ? ' is-active' : '' ?>">Active (<?= (int) $counts['Active'] ?>)</a>
        <a href="students.php?status=Suspended" class="lams-segmented-item<?= $filters['status'] === 'Suspended' ? ' is-active' : '' ?>">Suspended (<?= (int) $counts['Suspended'] ?>)</a>
        <a href="students.php?status=Inactive" class="lams-segmented-item<?= $filters['status'] === 'Inactive' ? ' is-active' : '' ?>">Inactive (<?= (int) $counts['Inactive'] ?>)</a>
    </div>

    <form method="get" action="students.php" class="d-flex flex-wrap align-items-center gap-2">
        <?php if ($filters['status'] !== ''): ?>
            <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
        <?php endif; ?>
        <select name="department" class="form-select form-select-sm" style="width:auto;min-width:180px;" aria-label="Filter by department">
            <option value="">All schools / departments</option>
            <?php foreach ($departments as $dept): ?>
                <option value="<?= e($dept) ?>"<?= $filters['department'] === $dept ? ' selected' : '' ?>><?= e($dept) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="min-width:220px;" placeholder="Search name, ID, programme..." aria-label="Search students">
        <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
        <?php if ($filters['q'] !== '' || $filters['department'] !== ''): ?>
            <a href="students.php<?= $filters['status'] !== '' ? '?status=' . urlencode($filters['status']) : '' ?>" class="btn btn-sm btn-link text-decoration-none">Clear</a>
        <?php endif; ?>
    </form>
</div>

<section class="lams-panel lams-panel-flush">
    <?php if (empty($students)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No students match the current filters</div>
            <p>Register a new student to automatically generate their unique QR library pass.</p>
            <a href="student_form.php" class="btn btn-primary btn-sm mt-3">Register student</a>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student No.</th>
                        <th>Programme / Department</th>
                        <th>Year</th>
                        <th>Status</th>
                        <th>Presence</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($students as $s): ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <?php if (!empty($s['photo_path'])): ?>
                                        <img src="<?= e($s['photo_path']) ?>" alt="<?= e($s['full_name']) ?>" class="lams-avatar">
                                    <?php else: ?>
                                        <span class="lams-avatar"><?= e(nameInitials((string) $s['full_name'])) ?></span>
                                    <?php endif; ?>
                                    <div class="min-w-0">
                                        <a href="student_view.php?id=<?= (int) $s['id'] ?>" class="fw-medium text-dark text-decoration-none"><?= e($s['full_name']) ?></a>
                                        <div class="small text-muted"><?= e($s['gender']) ?><?= !empty($s['portal_username']) ? ' · Portal: ' . e($s['portal_username']) : '' ?></div>
                                    </div>
                                </div>
                            </td>
                            <td class="font-mono small text-nowrap"><?= e($s['student_number']) ?></td>
                            <td>
                                <div class="small fw-medium"><?= e($s['programme']) ?></div>
                                <div class="small text-muted"><?= e($s['department']) ?></div>
                            </td>
                            <td class="small text-nowrap"><?= e($s['academic_year']) ?></td>
                            <td class="small text-nowrap <?= studentStatusClass((string) $s['status']) ?>"><?= e($s['status']) ?></td>
                            <td class="small text-nowrap">
                                <?= (int) $s['is_inside'] === 1 ? '<span class="status-text-info">Inside</span>' : '<span class="text-muted">Outside</span>' ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="student_view.php?id=<?= (int) $s['id'] ?>" class="btn btn-sm btn-outline-secondary">QR pass</a>
                                <a href="student_form.php?id=<?= (int) $s['id'] ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                                <?php if ($s['status'] === 'Active'): ?>
                                    <form method="post" class="d-inline" data-confirm="Suspend library access for <?= e($s['full_name']) ?>?" data-confirm-title="Suspend student" data-confirm-label="Suspend" data-confirm-variant="warning">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="student_id" value="<?= (int) $s['id'] ?>">
                                        <input type="hidden" name="status" value="Suspended">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Suspend</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" class="d-inline">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="student_id" value="<?= (int) $s['id'] ?>">
                                        <input type="hidden" name="status" value="Active">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Activate</button>
                                    </form>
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

<?php require __DIR__ . '/includes/footer.php'; ?>
