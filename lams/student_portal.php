<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['student']);
$studentId = $currentUser['student_id'];
$student = is_int($studentId) && $studentId > 0 ? $studentRepo->findById($studentId) : null;
$occupancy = $settingsService->occupancy();
$operating = $occupancy['operating'];

$sessions = [];
$deniedLogs = [];
$visitCount = 0;
$totalMinutes = 0;

if ($student !== null) {
    // Strictly scoped to the authenticated session's linked student_id
    $sessStmt = $pdo->prepare(
        "SELECT ase.entry_time, ase.exit_time, ase.entry_method, ase.exit_method, ase.status,
                CASE WHEN ase.status = 'OPEN'
                     THEN TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW())
                     ELSE ase.duration_minutes
                END AS mins
         FROM access_sessions ase
         WHERE ase.student_id = :sid
         ORDER BY ase.entry_time DESC
         LIMIT 50"
    );
    $sessStmt->execute([':sid' => (int) $student['id']]);
    $sessions = $sessStmt->fetchAll();

    $totStmt = $pdo->prepare(
        "SELECT COUNT(*) AS visits,
                COALESCE(SUM(CASE WHEN status = 'OPEN' THEN TIMESTAMPDIFF(MINUTE, entry_time, NOW()) ELSE duration_minutes END), 0) AS total_mins
         FROM access_sessions
         WHERE student_id = :sid"
    );
    $totStmt->execute([':sid' => (int) $student['id']]);
    $tot = $totStmt->fetch();
    $visitCount = (int) ($tot['visits'] ?? 0);
    $totalMinutes = (int) ($tot['total_mins'] ?? 0);

    $denStmt = $pdo->prepare(
        "SELECT logged_at, action_type, reason
         FROM access_logs
         WHERE student_id = :sid AND decision = 'DENIED'
         ORDER BY logged_at DESC
         LIMIT 10"
    );
    $denStmt->execute([':sid' => (int) $student['id']]);
    $deniedLogs = $denStmt->fetchAll();
}

$pageTitle = 'My Library Pass';
$activeNav = 'portal';
$loadQrGenerator = $student !== null;

require __DIR__ . '/includes/header.php';
?>

<?php if ($student === null): ?>
    <div class="lams-alert lams-alert-warning" role="alert">
        <span>Your sign-in account is not linked to a student profile yet. Visit the library administration desk for assistance.</span>
    </div>
<?php else: ?>
    <div class="row g-4 mb-4">
        <!-- Personal Opaque QR Code Pass -->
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
                    <div class="small text-secondary mt-1"><?= e($student['programme']) ?> · <?= e($student['academic_year']) ?></div>

                    <div class="lams-qr-frame">
                        <div
                            id="studentQrContainer"
                            data-qr-token="<?= e($student['qr_token']) ?>"
                            data-student-number="<?= e($student['student_number']) ?>"
                            data-student-name="<?= e($student['full_name']) ?>"
                        ></div>
                    </div>

                    <div class="small text-muted">Present this code when entering and leaving the library.</div>
                    <div class="small mt-2 <?= studentStatusClass((string) $student['status']) ?>">
                        Access status: <?= e($student['status']) ?>
                    </div>
                </div>
            </div>

            <div class="d-flex gap-2 mt-3 no-print" style="max-width: 390px;">
                <button type="button" id="downloadQrBtn" class="btn btn-primary btn-sm flex-fill">
                    <i class="bi bi-download me-1" aria-hidden="true"></i>Download QR PNG
                </button>
                <button type="button" id="printPassBtn" class="btn btn-outline-secondary btn-sm flex-fill">
                    <i class="bi bi-printer me-1" aria-hidden="true"></i>Print pass
                </button>
            </div>
        </div>

        <!-- Status & Operating Hours -->
        <div class="col-lg-7 no-print d-flex flex-column gap-4">
            <section class="lams-kpi-grid" style="grid-template-columns: repeat(2, minmax(0, 1fr));" aria-label="Personal library status">
                <div class="lams-kpi-cell">
                    <div class="lams-kpi-label">Access status</div>
                    <div class="lams-kpi-value fs-4 <?= studentStatusClass((string) $student['status']) ?>"><?= e($student['status']) ?></div>
                    <div class="lams-kpi-note">
                        <?= $student['status'] === 'Active' ? 'Eligible for library entry' : 'Contact the library desk' ?>
                    </div>
                </div>
                <div class="lams-kpi-cell border-end-0">
                    <div class="lams-kpi-label">Current location</div>
                    <div class="lams-kpi-value fs-4">
                        <?= !empty($student['open_session_id']) ? 'Inside library' : 'Outside library' ?>
                    </div>
                    <div class="lams-kpi-note tabular-nums">
                        <?= !empty($student['open_session_id']) ? 'Entered ' . e(formatDateTime((string) $student['current_entry_time'])) : 'No active entry session' ?>
                    </div>
                </div>
                <div class="lams-kpi-cell border-bottom-0">
                    <div class="lams-kpi-label">Total library visits</div>
                    <div class="lams-kpi-value fs-4"><?= $visitCount ?></div>
                </div>
                <div class="lams-kpi-cell border-bottom-0 border-end-0">
                    <div class="lams-kpi-label">Recorded study time</div>
                    <div class="lams-kpi-value fs-4"><?= e(formatDuration($totalMinutes)) ?></div>
                </div>
            </section>

            <section class="lams-panel">
                <h2 class="lams-panel-title mb-3">Library operating hours</h2>
                <dl class="row small mb-3">
                    <dt class="col-sm-5 text-secondary fw-medium py-2 border-bottom border-subtle">Monday – Friday</dt>
                    <dd class="col-sm-7 py-2 mb-0 border-bottom border-subtle font-mono tabular-nums">
                        <?= e(SettingsService::formatClock($librarySettings['open_time'])) ?> – <?= e(SettingsService::formatClock($librarySettings['close_time'])) ?>
                    </dd>

                    <dt class="col-sm-5 text-secondary fw-medium py-2 border-bottom border-subtle">Saturday – Sunday</dt>
                    <dd class="col-sm-7 py-2 mb-0 border-bottom border-subtle font-mono tabular-nums">
                        <?php if ((int) $librarySettings['is_open_weekends'] === 1): ?>
                            <?= e(SettingsService::formatClock($librarySettings['weekend_open_time'])) ?> – <?= e(SettingsService::formatClock($librarySettings['weekend_close_time'])) ?>
                        <?php else: ?>
                            Closed
                        <?php endif; ?>
                    </dd>

                    <dt class="col-sm-5 text-secondary fw-medium py-2 border-bottom border-subtle">Today (<?= e($operating['day_name']) ?>)</dt>
                    <dd class="col-sm-7 py-2 mb-0 border-bottom border-subtle <?= $operating['is_open'] ? 'status-text-success' : 'status-text-danger' ?>">
                        <?= e($operating['summary']) ?>
                    </dd>

                    <dt class="col-sm-5 text-secondary fw-medium py-2">Available seats right now</dt>
                    <dd class="col-sm-7 py-2 mb-0 tabular-nums">
                        <?= (int) $occupancy['available_spaces'] ?> of <?= (int) $occupancy['capacity'] ?> available (<?= e((string) $occupancy['percentage']) ?>% full)
                    </dd>
                </dl>
                <div class="lams-meter-track">
                    <div class="lams-meter-fill <?= $occupancy['level'] === 'danger' ? 'level-danger' : ($occupancy['level'] === 'warning' ? 'level-warning' : '') ?>" style="width: <?= e((string) $occupancy['percentage']) ?>%"></div>
                </div>
            </section>
        </div>
    </div>

    <!-- Personal Access History -->
    <section class="lams-panel lams-panel-flush mb-4 no-print">
        <div class="lams-panel-header">
            <div>
                <h2 class="lams-panel-title">My access history</h2>
                <p class="lams-panel-sub">Your 50 most recent library visits</p>
            </div>
        </div>

        <?php if (empty($sessions)): ?>
            <div class="lams-empty-state">
                <div class="fw-medium text-dark">No library visits recorded yet</div>
                <p>Scan your QR code at the library entrance to begin recording your visits.</p>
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

    <?php if (!empty($deniedLogs)): ?>
        <section class="lams-panel lams-panel-flush no-print">
            <div class="lams-panel-header">
                <div>
                    <h2 class="lams-panel-title">Recent denied attempts</h2>
                    <p class="lams-panel-sub">Gate checks on your card that were not granted</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="lams-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>Action</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($deniedLogs as $dl): ?>
                            <tr>
                                <td class="font-mono small tabular-nums"><?= e(formatDateTime((string) $dl['logged_at'])) ?></td>
                                <td class="small"><?= $dl['action_type'] === 'EXIT' ? 'Exit' : 'Entry' ?></td>
                                <td class="small status-text-danger"><?= e($dl['reason']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
