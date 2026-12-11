<?php
declare(strict_types=1);

/**
 * Application and Database Configuration
 * Loads optional key/value overrides from /lams/.env via EnvLoader.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/classes/EnvLoader.php';
EnvLoader::load($rootDir . '/.env');

return [
    'app' => [
        'name'                 => EnvLoader::get('APP_NAME', 'Library Access Management System'),
        'debug'                => filter_var(EnvLoader::get('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN),
        'timezone'             => EnvLoader::get('APP_TIMEZONE', 'UTC'),
        'session_idle_minutes' => max(5, (int) EnvLoader::get('SESSION_IDLE_MINUTES', '30')),
        'upload_dir'           => $rootDir . '/uploads/students',
        'upload_web_path'      => 'uploads/students',
        'max_photo_bytes'      => 2 * 1024 * 1024, // 2 MB
    ],
    'db' => [
        'host'    => EnvLoader::get('DB_HOST', '127.0.0.1'),
        'port'    => EnvLoader::get('DB_PORT', '3306'),
        'name'    => EnvLoader::get('DB_NAME', 'lams_db'),
        'user'    => EnvLoader::get('DB_USER', 'root'),
        'pass'    => EnvLoader::get('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
];
