<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Refresh and try again.');
        redirect('settings.php');
    }

    try {
        $updated = $settingsService->update($_POST, (int) $currentUser['id']);
        $auditLogger->log(
            (int) $currentUser['id'],
            'SETTINGS_UPDATED',
            'library_settings',
            1,
            'Capacity: ' . $updated['max_capacity']
            . ', Weekday hours: ' . SettingsService::formatClock($updated['open_time']) . '-' . SettingsService::formatClock($updated['close_time'])
            . ', Timezone: ' . $updated['timezone']
        );
        setFlash('success', 'Library settings saved.');
        redirect('settings.php');
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }
}

$s = $settingsService->get(true);
$occ = $settingsService->occupancy($s);
$timezones = DateTimeZone::listIdentifiers();

$pageTitle = 'Library Settings';
$activeNav = 'settings';

require __DIR__ . '/includes/header.php';
?>

<div class="row g-4">
    <div class="col-lg-8">
        <section class="lams-panel">
            <div class="lams-panel-header">
                <div>
                    <h2 class="lams-panel-title">Operating hours and capacity</h2>
                    <p class="lams-panel-sub">Single-library configuration enforced automatically by the scanning terminal.</p>
                </div>
            </div>

            <form method="post" action="settings.php">
                <?= Csrf::field() ?>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label for="institutionName" class="form-label">Institution name</label>
                        <input type="text" class="form-control" id="institutionName" name="institution_name" value="<?= e($s['institution_name']) ?>" required maxlength="150">
                    </div>
                    <div class="col-md-6">
                        <label for="libraryName" class="form-label">Library name</label>
                        <input type="text" class="form-control" id="libraryName" name="library_name" value="<?= e($s['library_name']) ?>" required maxlength="150">
                    </div>
                    <div class="col-md-4">
                        <label for="maxCapacity" class="form-label">Maximum student capacity</label>
                        <input type="number" class="form-control tabular-nums" id="maxCapacity" name="max_capacity" value="<?= (int) $s['max_capacity'] ?>" min="1" max="50000" required>
                    </div>
                    <div class="col-md-4">
                        <label for="scanCooldown" class="form-label">Double-scan cooldown (sec)</label>
                        <input type="number" class="form-control tabular-nums" id="scanCooldown" name="scan_cooldown_seconds" value="<?= (int) $s['scan_cooldown_seconds'] ?>" min="0" max="300" required>
                        <div class="form-text">Prevents instant accidental checkout.</div>
                    </div>
                    <div class="col-md-4">
                        <label for="timezoneSelect" class="form-label">Timezone</label>
                        <select class="form-select" id="timezoneSelect" name="timezone" required>
                            <?php foreach ($timezones as $tz): ?>
                                <option value="<?= e($tz) ?>"<?= $s['timezone'] === $tz ? ' selected' : '' ?>><?= e($tz) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="pt-3 border-top border-subtle mb-4">
                    <h3 class="h6 fw-semibold mb-3">Weekday hours (Monday – Friday)</h3>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label for="openTime" class="form-label">Opening time</label>
                            <input type="time" class="form-control font-mono" id="openTime" name="open_time" value="<?= e(SettingsService::formatClock($s['open_time'])) ?>" required>
                        </div>
                        <div class="col-sm-6">
                            <label for="closeTime" class="form-label">Closing time</label>
                            <input type="time" class="form-control font-mono" id="closeTime" name="close_time" value="<?= e(SettingsService::formatClock($s['close_time'])) ?>" required>
                        </div>
                    </div>
                </div>

                <div class="pt-3 border-top border-subtle mb-4">
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" id="isOpenWeekends" name="is_open_weekends"<?= (int) $s['is_open_weekends'] === 1 ? ' checked' : '' ?>>
                        <label class="form-check-label fw-medium" for="isOpenWeekends">Open on weekends (Saturday – Sunday)</label>
                    </div>
                    <div id="weekendHoursWrap" class="row g-3">
                        <div class="col-sm-6">
                            <label for="weekendOpen" class="form-label">Weekend opening time</label>
                            <input type="time" class="form-control font-mono" id="weekendOpen" name="weekend_open_time" value="<?= e(SettingsService::formatClock($s['weekend_open_time'])) ?>">
                        </div>
                        <div class="col-sm-6">
                            <label for="weekendClose" class="form-label">Weekend closing time</label>
                            <input type="time" class="form-control font-mono" id="weekendClose" name="weekend_close_time" value="<?= e(SettingsService::formatClock($s['weekend_close_time'])) ?>">
                        </div>
                    </div>
                </div>

                <div class="pt-3 border-top border-subtle mb-4">
                    <h3 class="h6 fw-semibold mb-3">Gate enforcement rules</h3>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" value="1" id="enforceCapacity" name="enforce_capacity"<?= (int) $s['enforce_capacity'] === 1 ? ' checked' : '' ?>>
                        <label class="form-check-label" for="enforceCapacity">Block new student entries when maximum capacity is reached</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="allowOutsideHours" name="allow_entry_outside_hours"<?= (int) $s['allow_entry_outside_hours'] === 1 ? ' checked' : '' ?>>
                        <label class="form-check-label" for="allowOutsideHours">Allow entries outside scheduled operating hours (e.g. 24-hour exam week)</label>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary px-4">Save settings</button>
            </form>
        </section>
    </div>

    <div class="col-lg-4">
        <section class="lams-panel">
            <h2 class="lams-panel-title mb-3">Current library status</h2>
            <dl class="row small mb-0">
                <dt class="col-6 text-secondary fw-medium py-2 border-bottom border-subtle">Server clock</dt>
                <dd class="col-6 py-2 mb-0 border-bottom border-subtle font-mono text-end tabular-nums"><?= e(date('H:i')) ?></dd>

                <dt class="col-6 text-secondary fw-medium py-2 border-bottom border-subtle">Day</dt>
                <dd class="col-6 py-2 mb-0 border-bottom border-subtle text-end"><?= e($occ['operating']['day_name']) ?></dd>

                <dt class="col-6 text-secondary fw-medium py-2 border-bottom border-subtle">Gate status</dt>
                <dd class="col-6 py-2 mb-0 border-bottom border-subtle text-end <?= $occ['operating']['is_open'] ? 'status-text-success' : 'status-text-danger' ?>">
                    <?= $occ['operating']['is_open'] ? 'Open' : 'Closed' ?>
                </dd>

                <dt class="col-6 text-secondary fw-medium py-2 border-bottom border-subtle">Students inside</dt>
                <dd class="col-6 py-2 mb-0 border-bottom border-subtle font-mono text-end tabular-nums"><?= (int) $occ['students_inside'] ?></dd>

                <dt class="col-6 text-secondary fw-medium py-2 border-bottom border-subtle">Available spaces</dt>
                <dd class="col-6 py-2 mb-0 border-bottom border-subtle font-mono text-end tabular-nums"><?= (int) $occ['available_spaces'] ?></dd>

                <dt class="col-6 text-secondary fw-medium py-2">Last updated</dt>
                <dd class="col-6 py-2 mb-0 text-end text-secondary"><?= e(formatDateTime((string) $s['updated_at'], 'd M Y, H:i')) ?></dd>
            </dl>
        </section>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
