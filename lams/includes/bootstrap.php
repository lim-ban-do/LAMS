<?php
declare(strict_types=1);

/**
 * Central application bootstrap included by every page and API endpoint.
 */

define('LAMS_ROOT', dirname(__DIR__));
$isApiRequest = defined('LAMS_IS_API') && LAMS_IS_API === true;

// Baseline security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
if (!$isApiRequest) {
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' https://cdn.jsdelivr.net; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; "
        . "font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com; "
        . "img-src 'self' data: blob:; "
        . "media-src 'self' blob:; "
        . "connect-src 'self';"
    );
}

$config = require LAMS_ROOT . '/config/config.php';

if (!empty($config['app']['debug'])) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

date_default_timezone_set((string) $config['app']['timezone']);

spl_autoload_register(static function (string $className): void {
    if (preg_match('/^[A-Za-z0-9_]+$/', $className) !== 1) {
        return;
    }
    $path = LAMS_ROOT . '/classes/' . $className . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

require_once LAMS_ROOT . '/includes/helpers.php';

Auth::startSession();

try {
    $pdo = Database::connect($config['db']);
} catch (PDOException $e) {
    if ($isApiRequest) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'      => false,
            'message' => 'Database connection unavailable. Start MySQL/MariaDB in WampServer and verify .env settings.',
        ]);
        exit;
    }

    http_response_code(503);
    $debugText = !empty($config['app']['debug']) ? e($e->getMessage()) : 'Verify that MariaDB or MySQL is running and that database "' . e($config['db']['name']) . '" has been imported.';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Database Connection Required — LAMS</title>'
        . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">'
        . '</head><body class="bg-light d-flex align-items-center justify-content-center min-vh-100 p-4">'
        . '<div class="bg-white border rounded-3 p-4 p-md-5" style="max-width:560px;width:100%">'
        . '<h1 class="h4 fw-semibold mb-2 text-dark">Database connection required</h1>'
        . '<p class="text-secondary mb-3">' . $debugText . '</p>'
        . '<ol class="text-secondary small ps-3 mb-4">'
        . '<li class="mb-2">Confirm WampServer services (Apache and MariaDB/MySQL) are green.</li>'
        . '<li class="mb-2">Open <strong>phpMyAdmin</strong> and import <code>database/schema.sql</code> to create <code>' . e($config['db']['name']) . '</code> and its 8 tables.</li>'
        . '<li>If your MySQL user or password differs from WampServer defaults, copy <code>.env.example</code> to <code>.env</code> and update <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code>, and <code>DB_PASS</code>.</li>'
        . '</ol>'
        . '<a href="index.php" class="btn btn-primary btn-sm px-3">Retry connection</a>'
        . '</div></body></html>';
    exit;
}

// Instantiate core services
$auditLogger     = new AuditLogger($pdo);
$auth            = new Auth($pdo, $auditLogger, (int) $config['app']['session_idle_minutes']);
$settingsService = new SettingsService($pdo);
$studentRepo     = new StudentRepository(
    $pdo,
    (string) $config['app']['upload_dir'],
    (string) $config['app']['upload_web_path'],
    (int) $config['app']['max_photo_bytes']
);
$accessService   = new AccessService($pdo, $settingsService);
$visitorRepo     = new VisitorRepository($pdo);
$userRepo        = new UserRepository($pdo);
$reportService   = new ReportService($pdo, $settingsService);

// Apply library-configured timezone to both PHP and the MySQL/MariaDB session
$librarySettings = $settingsService->get();
$configuredTz = (string) ($librarySettings['timezone'] ?? 'UTC');
if (in_array($configuredTz, DateTimeZone::listIdentifiers(), true)) {
    date_default_timezone_set($configuredTz);
    Database::syncTimezone($pdo, $configuredTz);
}
