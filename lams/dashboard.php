<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);
$stats = $reportService->dashboardStats();
$dailyChart = $reportService->dailyHourlyChart();
$weeklyChart = $reportService->weeklyChart();
$recentLogs = $accessService->getRecentLogs(12);

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
$loadCharts = true;
$topActionHtml = '<a href="scanner.php" class="btn btn-primary btn-sm"><i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>Open scanner</a>';

$meterClass = $stats['occupancy_level'] === 'danger'
    ? 'level-danger'
    : ($stats['occupancy_level'] === 'warning' ? 'level-warning' : '');

$levelTextClass = $stats['occupancy_level'] === 'danger'
    ? 'status-text-danger'
    : ($stats['occupancy_level'] === 'warning' ? 'status-text-warning' : 'status-text-info');

require __DIR__ . '/includes/header.php';
?>

<!-- 7 required database statistics + live capacity ratio in one flat 2x4 grid -->
<section aria-label="Library overview statistics" class="lams-kpi-grid mb-4">
    <div class="lams-kpi-cell">
        <div class="lams-kpi-label">Total registered students</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['total_students']) ?></div>
        <div class="lams-kpi-note tabular-nums"><?= number_format((int) $stats['active_students']) ?> active accounts</div>
    </div>
    <div class="lams-kpi-cell">
        <div class="lams-kpi-label">Students currently inside</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['students_inside']) ?></div>
        <div class="lams-kpi-note tabular-nums">of <?= number_format((int) $stats['max_capacity']) ?> capacity</div>
    </div>
    <div class="lams-kpi-cell">
        <div class="lams-kpi-label">Available library spaces</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['available_spaces']) ?></div>
        <div class="lams-kpi-note"><span class="<?= e($levelTextClass) ?>"><?= e($stats['occupancy_label']) ?></span></div>
    </div>
    <div class="lams-kpi-cell">
        <div class="lams-kpi-label">Visitors currently inside</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['visitors_inside']) ?></div>
        <div class="lams-kpi-note"><a href="visitors.php" class="text-decoration-none">Manage visitors</a></div>
    </div>
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Total entries today</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['entries_today']) ?></div>
        <div class="lams-kpi-note"><?= e(date('d M Y')) ?></div>
    </div>
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Total exits today</div>
        <div class="lams-kpi-value"><?= number_format((int) $stats['exits_today']) ?></div>
        <div class="lams-kpi-note">Completed check-outs</div>
    </div>
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Denied access attempts</div>
        <div class="lams-kpi-value<?= (int) $stats['denied_today'] > 0 ? ' status-text-danger' : '' ?>"><?= number_format((int) $stats['denied_today']) ?></div>
        <div class="lams-kpi-note tabular-nums"><?= number_format((int) $stats['denied_week']) ?> in the last 7 days</div>
    </div>
    <div class="lams-kpi-cell border-bottom-0">
        <div class="lams-kpi-label">Occupancy rate</div>
        <div class="lams-kpi-value"><?= e((string) $stats['occupancy_pct']) ?>%</div>
        <div class="lams-kpi-note"><a href="settings.php" class="text-decoration-none">Adjust capacity</a></div>
    </div>
</section>

<!-- Live Occupancy Indicator -->
<section class="lams-panel mb-4" aria-label="Current occupancy level">
    <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-2">
        <div>
            <h2 class="lams-panel-title d-inline">Current occupancy</h2>
            <span class="text-muted small ms-2">
                <?= e((string) $stats['students_inside']) ?> inside · <?= e((string) $stats['available_spaces']) ?> available · <?= e((string) $stats['max_capacity']) ?> total seats
            </span>
        </div>
        <div class="small tabular-nums">
            <span class="<?= e($levelTextClass) ?>"><?= e($stats['occupancy_label']) ?></span>
            <span class="text-muted mx-1">/</span>
            <span class="fw-semibold"><?= e((string) $stats['occupancy_pct']) ?>%</span>
        </div>
    </div>
    <div class="lams-meter-track" role="progressbar" aria-valuenow="<?= e((string) $stats['occupancy_pct']) ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Library occupancy percentage">
        <div class="lams-meter-fill <?= e($meterClass) ?>" style="width: <?= e((string) min(100, max(0, (float) $stats['occupancy_pct']))) ?>%"></div>
    </div>
</section>

<!-- Attendance Charts -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <section class="lams-panel h-100">
            <div class="lams-panel-header">
                <div>
                    <h2 class="lams-panel-title">Daily attendance</h2>
                    <p class="lams-panel-sub">Hourly granted entries and exits for <?= e(date('d M Y')) ?></p>
                </div>
            </div>
            <div class="lams-chart-box">
                <canvas id="dailyAttendanceChart" aria-label="Daily hourly attendance bar chart"></canvas>
            </div>
        </section>
    </div>
    <div class="col-lg-6">
        <section class="lams-panel h-100">
            <div class="lams-panel-header">
                <div>
                    <h2 class="lams-panel-title">Weekly library attendance</h2>
                    <p class="lams-panel-sub">Entries, exits, and denied attempts across the last 7 days</p>
                </div>
            </div>
            <div class="lams-chart-box">
                <canvas id="weeklyAttendanceChart" aria-label="Weekly library attendance chart"></canvas>
            </div>
        </section>
    </div>
</div>

<!-- Recent Entry & Exit Activity -->
<section class="lams-panel lams-panel-flush">
    <div class="lams-panel-header">
        <div>
            <h2 class="lams-panel-title">Recent entry and exit activity</h2>
            <p class="lams-panel-sub">Latest 12 gate events recorded from QR and manual checks</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="student_form.php" class="btn btn-sm btn-outline-secondary">Register student</a>
            <a href="activities.php" class="btn btn-sm btn-outline-secondary">View full log</a>
        </div>
    </div>

    <?php if (empty($recentLogs)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No gate activity recorded yet</div>
            <p>Once students scan in or out at the desk, activity appears here automatically.</p>
            <a href="scanner.php" class="btn btn-primary btn-sm mt-3">Go to scanning terminal</a>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Student No.</th>
                        <th>Student</th>
                        <th>Programme</th>
                        <th>Action</th>
                        <th>Decision</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentLogs as $log): ?>
                        <tr>
                            <td class="font-mono small tabular-nums text-nowrap"><?= e(formatDateTime((string) $log['logged_at'], 'd M, H:i:s')) ?></td>
                            <td class="font-mono small text-nowrap">
                                <?php if (!empty($log['student_id'])): ?>
                                    <a href="student_view.php?id=<?= (int) $log['student_id'] ?>" class="text-decoration-none"><?= e($log['student_number']) ?></a>
                                <?php else: ?>
                                    <?= e($log['identifier_submitted']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="fw-medium"><?= e($log['full_name'] ?? 'Unregistered ID') ?></td>
                            <td class="text-secondary small"><?= e($log['programme'] ?? '—') ?></td>
                            <td class="small text-nowrap"><?= $log['action_type'] === 'EXIT' ? 'Exit' : 'Entry' ?> · <?= e($log['method']) ?></td>
                            <td class="small text-nowrap <?= decisionClass((string) $log['decision']) ?>">
                                <?= $log['decision'] === 'GRANTED' ? 'Granted' : 'Denied' ?>
                            </td>
                            <td class="small text-secondary"><?= e($log['reason']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<script type="application/json" id="dailyChartPayload"><?= json_encode($dailyChart, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="weeklyChartPayload"><?= json_encode($weeklyChart, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<?php require __DIR__ . '/includes/footer.php'; ?>
