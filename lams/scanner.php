<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin', 'librarian']);
$occupancy = $settingsService->occupancy(true);
$recentLogs = $accessService->getRecentLogs(10);
$insideList = $accessService->getCurrentlyInside('', 60);

$pageTitle = 'Scanning Terminal';
$activeNav = 'scanner';
$loadScanner = true;
$topActionHtml = '<span id="lamsLiveClock" class="font-mono small fw-semibold text-dark tabular-nums">' . e(date('H:i:s')) . '</span>';

$meterClass = $occupancy['level'] === 'danger'
    ? 'level-danger'
    : ($occupancy['level'] === 'warning' ? 'level-warning' : '');
$levelTextClass = $occupancy['level'] === 'danger'
    ? 'status-text-danger'
    : ($occupancy['level'] === 'warning' ? 'status-text-warning' : 'status-text-info');

$initPayload = [
    'occupancy'   => $occupancy,
    'recent_logs' => $recentLogs,
    'inside_list' => $insideList,
];

require __DIR__ . '/includes/header.php';
?>

<div id="scannerTerminalApp" data-csrf="<?= e(Csrf::token()) ?>">
    <!-- Live Occupancy Strip -->
    <section class="lams-kpi-grid mb-3" aria-label="Live library occupancy">
        <div class="lams-kpi-cell border-bottom-0">
            <div class="lams-kpi-label">Students currently inside</div>
            <div class="lams-kpi-value" id="occStudentsInside"><?= (int) $occupancy['students_inside'] ?></div>
        </div>
        <div class="lams-kpi-cell border-bottom-0">
            <div class="lams-kpi-label">Available spaces</div>
            <div class="lams-kpi-value" id="occAvailableSpaces"><?= (int) $occupancy['available_spaces'] ?></div>
        </div>
        <div class="lams-kpi-cell border-bottom-0">
            <div class="lams-kpi-label">Maximum capacity</div>
            <div class="lams-kpi-value" id="occCapacity"><?= (int) $occupancy['capacity'] ?></div>
        </div>
        <div class="lams-kpi-cell border-bottom-0">
            <div class="lams-kpi-label">Occupancy</div>
            <div class="d-flex align-items-baseline justify-content-between gap-2">
                <div class="lams-kpi-value" id="occPercentage"><?= e((string) $occupancy['percentage']) ?>%</div>
                <span id="occLevelLabel" class="<?= e($levelTextClass) ?> small"><?= e($occupancy['level_label']) ?></span>
            </div>
            <div class="lams-meter-track mt-2">
                <div id="occMeterFill" class="lams-meter-fill <?= e($meterClass) ?>" style="width: <?= e((string) $occupancy['percentage']) ?>%"></div>
            </div>
        </div>
    </section>

    <!-- Terminal Controls Toolbar -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div class="lams-segmented" role="group" aria-label="Scan processing mode">
            <button type="button" class="lams-segmented-item is-active" data-scan-mode="AUTO" aria-pressed="true">Auto check-in / out</button>
            <button type="button" class="lams-segmented-item" data-scan-mode="ENTRY" aria-pressed="false">Entry only</button>
            <button type="button" class="lams-segmented-item" data-scan-mode="EXIT" aria-pressed="false">Exit only</button>
        </div>

        <div class="d-flex align-items-center gap-3">
            <span id="occHoursSummary" class="small text-secondary"><?= e($occupancy['operating']['summary']) ?></span>
            <button type="button" id="toggleSoundBtn" class="btn btn-sm btn-outline-secondary" aria-pressed="true">
                <i class="bi bi-volume-up" aria-hidden="true"></i> Sound on
            </button>
        </div>
    </div>

    <!-- Main Desk Verification Grid -->
    <div class="row g-4 mb-4 align-items-stretch">
        <div class="col-lg-5">
            <section class="lams-panel h-100 d-flex flex-column gap-4">
                <div>
                    <h2 class="lams-panel-title mb-1">Student number or USB scanner</h2>
                    <p class="lams-panel-sub mb-3">Keep the field focused for handheld scanners or type a student number and press Enter.</p>
                    <form id="manualScanForm" autocomplete="off">
                        <div class="input-group">
                            <input
                                type="text"
                                id="scanIdentifierInput"
                                name="identifier"
                                class="form-control lams-scan-input"
                                placeholder="STU-2026-001 or QR token"
                                aria-label="Student number or QR pass code"
                                maxlength="120"
                                autofocus
                            >
                            <button type="submit" id="scanSubmitBtn" class="btn btn-primary px-4">Verify</button>
                        </div>
                    </form>
                </div>

                <div class="pt-3 border-top border-subtle">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <h2 class="lams-panel-title">Camera QR scanner</h2>
                        <div class="d-flex gap-2">
                            <button type="button" id="startCameraBtn" class="btn btn-sm btn-outline-secondary">
                                <i class="bi bi-camera-video me-1" aria-hidden="true"></i>Start camera
                            </button>
                            <button type="button" id="stopCameraBtn" class="btn btn-sm btn-outline-danger d-none">
                                <i class="bi bi-stop-circle me-1" aria-hidden="true"></i>Stop camera
                            </button>
                        </div>
                    </div>

                    <select id="cameraSelect" class="form-select form-select-sm mb-2" aria-label="Select webcam device">
                        <option value="">Detecting cameras...</option>
                    </select>

                    <div class="position-relative">
                        <div id="qr-reader-region"></div>
                        <div id="cameraPlaceholder" class="position-absolute top-0 start-0 w-100 h-100 d-flex flex-column align-items-center justify-content-center text-light p-3 text-center" style="pointer-events:none;">
                            <i class="bi bi-qr-code-scan fs-2 mb-2 opacity-75" aria-hidden="true"></i>
                            <div class="small opacity-75">Camera preview is off</div>
                        </div>
                    </div>
                    <div id="cameraStatusText" class="form-text mt-2">Click Start camera to scan QR passes with your webcam.</div>
                </div>
            </section>
        </div>

        <div class="col-lg-7">
            <section class="lams-panel h-100 d-flex flex-column justify-content-between gap-3">
                <div>
                    <h2 class="lams-panel-title mb-3">Access verification result</h2>
                    <div id="decisionStage" class="lams-decision-stage state-info" role="status" aria-live="polite">
                        <div class="lams-decision-label mb-2">
                            <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
                            <span>Ready to scan</span>
                        </div>
                        <p class="small text-secondary mb-0">
                            Present a student QR access pass to the scanner or type a student number on the left. Entry checks verify active registration, operating hours, duplicate sessions, and available capacity.
                        </p>
                    </div>
                </div>

                <div class="row g-3 pt-3 border-top border-subtle small text-secondary">
                    <div class="col-6 col-sm-3">
                        <div class="status-text-success">Green</div>
                        <div>Access granted / exited</div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="status-text-danger">Red</div>
                        <div>Access denied</div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="status-text-warning">Orange</div>
                        <div>Warning / duplicate</div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="status-text-info">Blue</div>
                        <div>Ready / information</div>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <!-- Live Desk Queues -->
    <div class="row g-4">
        <div class="col-xl-6">
            <section class="lams-panel lams-panel-flush h-100">
                <div class="lams-panel-header">
                    <div>
                        <h2 class="lams-panel-title">Recent scans</h2>
                        <p class="lams-panel-sub">Latest 10 verification outcomes</p>
                    </div>
                    <a href="activities.php" class="btn btn-sm btn-outline-secondary">Full history</a>
                </div>
                <div class="table-responsive">
                    <table class="lams-table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Student</th>
                                <th>Action</th>
                                <th>Decision</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody id="recentScansBody"></tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="col-xl-6">
            <section class="lams-panel lams-panel-flush h-100">
                <div class="lams-panel-header">
                    <div>
                        <h2 class="lams-panel-title">Currently inside</h2>
                        <p class="lams-panel-sub tabular-nums" id="insideCountText"><?= count($insideList) ?> active</p>
                    </div>
                    <input type="search" id="insideFilterInput" class="form-control form-control-sm" style="max-width:210px;" placeholder="Filter student..." aria-label="Filter students currently inside">
                </div>
                <div class="table-responsive">
                    <table class="lams-table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Entered</th>
                                <th>Elapsed</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody id="insideStudentsBody"></tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>

<script type="application/json" id="scannerInitPayload"><?= json_encode($initPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>

<?php require __DIR__ . '/includes/footer.php'; ?>
