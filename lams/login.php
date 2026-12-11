<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!$auth->hasAnyAdmin()) {
    redirect('setup.php');
}

$existingUser = $auth->user();
if ($existingUser !== null) {
    redirect(Auth::homeForRole((string) $existingUser['role_name']));
}

$error = '';
$identifier = '';
$flash = pullFlash();
$operating = $settingsService->operatingStatus($librarySettings);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!Csrf::verifyPost()) {
        $error = 'Your session expired. Refresh the page and try signing in again.';
    } else {
        $result = $auth->attempt($identifier, $password);
        if ($result['ok'] && isset($result['user'])) {
            redirect(Auth::homeForRole((string) $result['user']['role_name']));
        }
        $error = $result['message'];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in — <?= e($librarySettings['library_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500&family=Plus+Jakarta+Sans:wght@500;600;700&family=Public+Sans:wght@400;500;600&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="assets/css/lams.css">
</head>
<body>
<div class="lams-auth-page">
    <section class="lams-auth-aside">
        <div>
            <div class="font-display fw-semibold text-white mb-4"><?= e($librarySettings['institution_name']) ?></div>
            <h1><?= e($librarySettings['library_name']) ?></h1>
            <p class="mb-0">
                Digital access register for student verification, QR pass scanning, live occupancy monitoring, visitor sign-in, and attendance reporting.
            </p>
        </div>

        <div class="lams-auth-hours">
            <div class="fw-semibold text-white mb-2">Operating hours</div>
            <div class="d-flex justify-content-between py-1">
                <span>Monday – Friday</span>
                <span class="font-mono tabular-nums"><?= e(SettingsService::formatClock($librarySettings['open_time'])) ?> – <?= e(SettingsService::formatClock($librarySettings['close_time'])) ?></span>
            </div>
            <div class="d-flex justify-content-between py-1">
                <span>Saturday – Sunday</span>
                <span class="font-mono tabular-nums">
                    <?php if ((int) $librarySettings['is_open_weekends'] === 1): ?>
                        <?= e(SettingsService::formatClock($librarySettings['weekend_open_time'])) ?> – <?= e(SettingsService::formatClock($librarySettings['weekend_close_time'])) ?>
                    <?php else: ?>
                        Closed
                    <?php endif; ?>
                </span>
            </div>
            <div class="d-flex justify-content-between py-1 mt-1 pt-2 border-top border-secondary border-opacity-25">
                <span>Status today</span>
                <span><?= $operating['is_open'] ? 'Open' : 'Closed' ?></span>
            </div>
        </div>
    </section>

    <main class="lams-auth-main">
        <div class="lams-auth-box">
            <h2 class="h4 fw-bold mb-1">Sign in</h2>
            <p class="text-secondary small mb-4">Use your Administrator, Librarian/Security, or Student account.</p>

            <?php if ($flash !== null): ?>
                <div class="lams-alert lams-alert-<?= e($flash['type']) ?>" role="alert">
                    <span><?= e($flash['message']) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="lams-alert lams-alert-danger" role="alert">
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="post" action="login.php">
                <?= Csrf::field() ?>

                <div class="mb-3">
                    <label for="identifier" class="form-label">Username or email</label>
                    <input type="text" class="form-control" id="identifier" name="identifier" value="<?= e($identifier) ?>" required autofocus autocomplete="username">
                </div>

                <div class="mb-4">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required autocomplete="current-password">
                </div>

                <button type="submit" class="btn btn-primary w-100 py-2">Sign in</button>
            </form>

            <p class="text-muted small mt-4 mb-0">
                Forgot your password or need a student portal account? Contact the library administration desk.
            </p>
        </div>
    </main>
</div>
</body>
</html>
