<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

$studentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$student = $studentId > 0 ? $studentRepo->findById($studentId) : null;
if ($student === null) {
    setFlash('danger', 'Student record not found.');
    redirect('students.php');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Refresh and try again.');
        redirect('student_view.php?id=' . $studentId);
    }

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'update_status') {
            $status = (string) ($_POST['status'] ?? '');
            $studentRepo->updateStatus($studentId, $status);
            $auditLogger->log((int) $currentUser['id'], 'STUDENT_STATUS_CHANGED', 'student', $studentId, $student['student_number'] . ' status changed to ' . $status);
            setFlash('success', 'Access status updated to ' . $status . '.');
        } elseif ($action === 'regenerate_qr') {
            $studentRepo->regenerateQrToken($studentId);
            $auditLogger->log((int) $currentUser['id'], 'QR_TOKEN_REGENERATED', 'student', $studentId, 'Rotated QR token for ' . $student['student_number']);
            setFlash('info', 'New QR code generated. Any previously printed pass is now invalid.');
        } elseif ($action === 'delete') {
            $studentRepo->delete($studentId);
            $auditLogger->log((int) $currentUser['id'], 'STUDENT_DELETED', 'student', $studentId, 'Deleted student ' . $student['student_number']);
            setFlash('success', 'Student record deleted.');
            redirect('students.php');
        }
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }

    redirect('student_view.php?id=' . $studentId);
}

$sessStmt = $pdo->prepare(
    "SELECT ase.*,
            CASE WHEN ase.status = 'OPEN'
                 THEN TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW())
                 ELSE ase.duration_minutes
            END AS mins
     FROM access_sessions ase
     WHERE ase.student_id = :sid
     ORDER BY ase.entry_time DESC
     LIMIT 50"
);
$sessStmt->execute([':sid' => $studentId]);
$sessions = $sessStmt->fetchAll();

$totalsStmt = $pdo->prepare(
    "SELECT COUNT(*) AS visits,
            COALESCE(SUM(CASE WHEN status = 'OPEN' THEN TIMESTAMPDIFF(MINUTE, entry_time, NOW()) ELSE duration_minutes END), 0) AS total_mins
     FROM access_sessions
     WHERE student_id = :sid"
);
$totalsStmt->execute([':sid' => $studentId]);
$totals = $totalsStmt->fetch();

$deniedStmt = $pdo->prepare("SELECT COUNT(*) FROM access_logs WHERE student_id = :sid AND decision = 'DENIED'");
$deniedStmt->execute([':sid' => $studentId]);
$deniedCount = (int) $deniedStmt->fetchColumn();

$pageTitle = $student['full_name'];
$activeNav = 'students';
$loadQrGenerator = true;
$topActionHtml = '<div class="d-flex gap-2">'
    . '<a href="student_form.php?id=' . $studentId . '" class="btn btn-sm btn-outline-secondary">Edit</a>'
    . '<a href="students.php" class="btn btn-sm btn-outline-secondary">All students</a>'
    . '</div>';

require __DIR__ . '/includes/header.php';
?>

<div class="row g-4 mb-4">
    <!-- Printable QR Library Access Pass -->
    <div class="col-lg-5">
        <div class="lams-pass-card mx-auto mx-lg-0">
            <div class="lams-pass-header">
                <div class="small opacity-75"><?= e($librarySettings['institution_name']) ?></div>
                <div class="font-display fw-bold"><?= e($librarySettings['library_name']) ?></div>
            </div>
            <div class="lams-pass-body">
                <div class="mb-2">
                    <?php if (!empty($student['photo_path'])): ?>
                        <img src="<?= e($student['photo_path']) ?>" alt="<?= e($student['full_name']) ?>" class="lams-avatar lams-avatar-lg">
                    <?php else: ?>
                        <span class="lams-avatar lams-avatar-lg"><?= e(nameInitials((string) $student['full_name'])) ?></span>
                    <?php endif; ?>
                </div>
                <div class="font-display fw-bold fs-5 text-dark"><?= e($student['full_name']) ?></div>
                <div class="font-mono small text-secondary"><?= e($student['student_number']) ?></div>
                <div class="small text-secondary mt-1"><?= e($student['programme']) ?></div>

                <div class="lams-qr-frame">
                    <div
                        id="studentQrContainer"
                        data-qr-token="<?= e($student['qr_token']) ?>"
                        data-student-number="<?= e($student['student_number']) ?>"
                        data-student-name="<?= e($student['full_name']) ?>"
                    ></div>
                </div>

                <div class="font-mono text-muted" style="font-size: 0.72rem;"><?= e($student['qr_token']) ?></div>
                <div class="small mt-2 <?= studentStatusClass((string) $student['status']) ?>">
                    Status: <?= e($student['status']) ?>
                </div>
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2 mt-3 no-print" style="max-width: 390px;">
            <button type="button" id="downloadQrBtn" class="btn btn-primary btn-sm flex-fill">
                <i class="bi bi-download me-1" aria-hidden="true"></i>Download PNG
            </button>
            <button type="button" id="printPassBtn" class="btn btn-outline-secondary btn-sm flex-fill">
                <i class="bi bi-printer me-1" aria-hidden="true"></i>Print pass
            </button>
            <form method="post" class="w-100" data-confirm="Generate a replacement QR code? The existing printed pass will stop working immediately." data-confirm-title="Regenerate QR pass" data-confirm-label="Regenerate" data-confirm-variant="warning">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="regenerate_qr">
                <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Regenerate QR identifier
                </button>
            </form>
        </div>
    </div>

    <!-- Profile Details & Access Controls -->
    <div class="col-lg-7 no-print">
        <section class="lams-panel h-100 d-flex flex-column justify-content-between">
            <div>
                <h2 class="lams-panel-title mb-3">Student details</h2>
                <dl class="row mb-4 small">
                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Full name</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle fw-medium"><?= e($student['full_name']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Student number</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle font-mono"><?= e($student['student_number']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Gender</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle"><?= e($student['gender']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Programme</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle"><?= e($student['programme']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">School / department</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle"><?= e($student['department']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Academic year</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle"><?= e($student['academic_year']) ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Phone number</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle"><?= e($student['phone'] ?? 'Not provided') ?></dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Current presence</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle">
                        <?php if (!empty($student['open_session_id'])): ?>
                            <span class="status-text-info">Inside library</span> · since <?= e(formatDateTime((string) $student['current_entry_time'])) ?>
                        <?php else: ?>
                            Outside library
                        <?php endif; ?>
                    </dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2 border-bottom border-subtle">Portal account</dt>
                    <dd class="col-sm-8 py-2 mb-0 border-bottom border-subtle">
                        <?php if (!empty($student['portal_username'])): ?>
                            <span class="font-mono"><?= e($student['portal_username']) ?></span> (<?= e($student['portal_email']) ?>)
                        <?php else: ?>
                            Not linked — <a href="student_form.php?id=<?= $studentId ?>">create portal login</a>
                        <?php endif; ?>
                    </dd>

                    <dt class="col-sm-4 text-secondary fw-medium py-2">Attendance totals</dt>
                    <dd class="col-sm-8 py-2 mb-0 tabular-nums">
                        <?= (int) ($totals['visits'] ?? 0) ?> visits · <?= e(formatDuration((int) ($totals['total_mins'] ?? 0))) ?> total · <?= $deniedCount ?> denied
                    </dd>
                </dl>
            </div>

            <div class="pt-3 border-top border-subtle d-flex flex-wrap align-items-center justify-content-between gap-2">
                <form method="post" class="d-flex align-items-center gap-2">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="update_status">
                    <label for="quickStatus" class="small text-secondary mb-0">Access status</label>
                    <select id="quickStatus" name="status" class="form-select form-select-sm" style="width:auto;">
                        <?php foreach (StudentRepository::VALID_STATUSES as $st): ?>
                            <option value="<?= e($st) ?>"<?= $student['status'] === $st ? ' selected' : '' ?>><?= e($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Update</button>
                </form>

                <div class="d-flex gap-2">
                    <a href="reports.php?type=student&student_number=<?= urlencode((string) $student['student_number']) ?>" class="btn btn-sm btn-outline-secondary">Attendance report</a>
                    <form method="post" data-confirm="Permanently delete this student record? Records with attendance history cannot be deleted." data-confirm-title="Delete student" data-confirm-label="Delete" data-confirm-variant="danger">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="action" value="delete">
                        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                    </form>
                </div>
            </div>
        </section>
    </div>
</div>

<section class="lams-panel lams-panel-flush no-print">
    <div class="lams-panel-header">
        <div>
            <h2 class="lams-panel-title">Access history</h2>
            <p class="lams-panel-sub">Latest 50 recorded library visits for <?= e($student['student_number']) ?></p>
        </div>
    </div>

    <?php if (empty($sessions)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No visits recorded yet</div>
            <p>Scan this student's QR pass at the terminal to record their first entry.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Entry time</th>
                        <th>Exit time</th>
                        <th>Duration</th>
                        <th>Entry method</th>
                        <th>Exit method</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $sess): ?>
                        <tr>
                            <td class="font-mono small tabular-nums"><?= e(formatDateTime((string) $sess['entry_time'])) ?></td>
                            <td class="font-mono small tabular-nums"><?= $sess['exit_time'] ? e(formatDateTime((string) $sess['exit_time'])) : '—' ?></td>
                            <td class="small tabular-nums"><?= e(formatDuration((int) ($sess['mins'] ?? 0))) ?></td>
                            <td class="small"><?= e($sess['entry_method']) ?></td>
                            <td class="small"><?= e($sess['exit_method'] ?? '—') ?></td>
                            <td class="small <?= $sess['status'] === 'OPEN' ? 'status-text-info' : 'text-secondary' ?>">
                                <?= $sess['status'] === 'OPEN' ? 'Inside' : 'Completed' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
