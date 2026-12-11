<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

$type = (string) ($_GET['type'] ?? 'daily');
if (!array_key_exists($type, ReportService::REPORT_TYPES)) {
    $type = 'daily';
}

$date = ReportService::safeDate($_GET['date'] ?? null, date('Y-m-d'));
$dateFrom = ReportService::safeDate($_GET['date_from'] ?? null, date('Y-m-d', strtotime('-6 days')));
$dateTo = ReportService::safeDate($_GET['date_to'] ?? null, date('Y-m-d'));
$month = ReportService::safeMonth($_GET['month'] ?? null, date('Y-m'));
$studentNumber = strtoupper(trim((string) ($_GET['student_number'] ?? '')));

// For individual student report, leave date filters optional unless explicitly submitted
$queryParams = [
    'type'           => $type,
    'date'           => $date,
    'date_from'      => $type === 'student' ? (string) ($_GET['date_from'] ?? '') : $dateFrom,
    'date_to'        => $type === 'student' ? (string) ($_GET['date_to'] ?? '') : $dateTo,
    'month'          => $month,
    'student_number' => $studentNumber,
];

$report = $reportService->generate($type, $queryParams);
$exportQuery = http_build_query(array_filter($queryParams, static function ($v): bool {
    return $v !== '';
}));

$pageTitle = 'Reports';
$activeNav = 'reports';
$loadCharts = $report['chart'] !== null;
$topActionHtml = '<div class="d-flex align-items-center gap-2">'
    . '<a href="api/export_excel.php?' . e($exportQuery) . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-file-earmark-excel me-1" aria-hidden="true"></i>Excel</a>'
    . '<a href="api/export_pdf.php?' . e($exportQuery) . '" class="btn btn-sm btn-primary"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Export PDF</a>'
    . '</div>';

require __DIR__ . '/includes/header.php';
?>

<!-- Report Selector & Filters -->
<section class="lams-panel mb-4">
    <form method="get" action="reports.php" class="row g-3 align-items-end">
        <div class="col-md-4 col-lg-3">
            <label for="reportTypeSelect" class="form-label">Report type</label>
            <select id="reportTypeSelect" name="type" class="form-select">
                <?php foreach (ReportService::REPORT_TYPES as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $type === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-4 col-lg-2" data-report-field="daily">
            <label for="reportDate" class="form-label">Date</label>
            <input type="date" id="reportDate" name="date" value="<?= e($date) ?>" class="form-control">
        </div>

        <div class="col-md-4 col-lg-2" data-report-field="monthly">
            <label for="reportMonth" class="form-label">Month</label>
            <input type="month" id="reportMonth" name="month" value="<?= e($month) ?>" class="form-control">
        </div>

        <div class="col-md-4 col-lg-2" data-report-field="weekly,student,denied,visitors">
            <label for="reportFrom" class="form-label">From date</label>
            <input type="date" id="reportFrom" name="date_from" value="<?= e($queryParams['date_from']) ?>" class="form-control">
        </div>

        <div class="col-md-4 col-lg-2" data-report-field="weekly,student,denied,visitors">
            <label for="reportTo" class="form-label">To date</label>
            <input type="date" id="reportTo" name="date_to" value="<?= e($queryParams['date_to']) ?>" class="form-control">
        </div>

        <div class="col-md-4 col-lg-3" data-report-field="daily,weekly,monthly,student,inside,denied,visitors">
            <label for="reportStudentNum" class="form-label">
                <?= $type === 'visitors' ? 'Visitor / ID / org filter' : 'Student number' ?>
            </label>
            <input type="text" id="reportStudentNum" name="student_number" value="<?= e($studentNumber) ?>" class="form-control font-mono" placeholder="<?= $type === 'visitors' ? 'Optional search...' : 'e.g. STU-2026-001' ?>">
        </div>

        <div class="col-auto d-flex gap-2">
            <button type="submit" class="btn btn-primary px-3">Generate</button>
            <a href="api/export_excel.php?<?= e($exportQuery) ?>&amp;format=csv" class="btn btn-outline-secondary">CSV</a>
        </div>
    </form>
</section>

<!-- Summary Strip -->
<?php if (!empty($report['summary'])): ?>
    <?php $sumCols = count($report['summary']); ?>
    <section class="lams-kpi-grid mb-4" style="grid-template-columns: repeat(<?= (int) max(1, min(4, $sumCols)) ?>, minmax(0, 1fr));" aria-label="Report summary metrics">
        <?php $idx = 0; foreach ($report['summary'] as $label => $value): $idx++; ?>
            <div class="lams-kpi-cell border-bottom-0<?= $idx === $sumCols ? ' border-end-0' : '' ?>">
                <div class="lams-kpi-label"><?= e($label) ?></div>
                <div class="lams-kpi-value" style="font-size:1.5rem;"><?= e($value) ?></div>
            </div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<?php if ($report['chart'] !== null): ?>
    <section class="lams-panel mb-4">
        <div class="lams-panel-header">
            <div>
                <h2 class="lams-panel-title"><?= e($report['title']) ?> — chart</h2>
                <p class="lams-panel-sub"><?= e($report['subtitle']) ?></p>
            </div>
        </div>
        <div class="lams-chart-box">
            <canvas id="reportSummaryChart" aria-label="Attendance report chart"></canvas>
        </div>
    </section>
    <script type="application/json" id="reportChartPayload"><?= json_encode($report['chart'], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>

<!-- Report Table -->
<section class="lams-panel lams-panel-flush">
    <div class="lams-panel-header">
        <div>
            <h2 class="lams-panel-title"><?= e($report['title']) ?></h2>
            <p class="lams-panel-sub"><?= e($report['subtitle']) ?> · <span class="tabular-nums"><?= count($report['rows']) ?> row(s)</span></p>
        </div>
    </div>

    <?php if (empty($report['rows'])): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">
                <?= ($type === 'student' && $studentNumber === '') ? 'Enter a student number' : 'No matching records' ?>
            </div>
            <p>
                <?= ($type === 'student' && $studentNumber === '')
                    ? 'Type a registered student number above and select Generate to view their visit history.'
                    : 'No database records matched the selected date range and filter criteria.' ?>
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <?php foreach ($report['columns'] as $col): ?>
                            <th><?= e($col) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($row as $cell): ?>
                                <td class="small tabular-nums"><?= e($cell) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
