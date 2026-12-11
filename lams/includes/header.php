<?php
declare(strict_types=1);

/**
 * Shared authenticated application layout header (sidebar + contextual top header).
 * Expected variables before require:
 *   $pageTitle (string)
 *   $activeNav (string)
 *   $currentUser (array)
 * Optional:
 *   $topActionHtml (string) — single primary action link/button rendered in the top bar
 */

$pageTitle = $pageTitle ?? 'Library Access Management System';
$activeNav = $activeNav ?? '';
$roleName = (string) ($currentUser['role_name'] ?? '');
$flash = pullFlash();
$operating = $settingsService->operatingStatus($librarySettings);

$navGroups = [];
if ($roleName === 'admin') {
    $navGroups = [
        'Operations' => [
            ['key' => 'dashboard',  'href' => 'dashboard.php',  'icon' => 'bi-grid',              'label' => 'Dashboard'],
            ['key' => 'scanner',    'href' => 'scanner.php',    'icon' => 'bi-qr-code-scan',      'label' => 'Scanning Terminal'],
            ['key' => 'activities', 'href' => 'activities.php', 'icon' => 'bi-arrow-left-right',  'label' => 'Entry & Exit Log'],
            ['key' => 'visitors',   'href' => 'visitors.php',   'icon' => 'bi-person-vcard',      'label' => 'Visitors'],
        ],
        'Directory & Reports' => [
            ['key' => 'students',   'href' => 'students.php',   'icon' => 'bi-mortarboard',       'label' => 'Students'],
            ['key' => 'reports',    'href' => 'reports.php',    'icon' => 'bi-file-earmark-bar-graph', 'label' => 'Reports'],
        ],
        'Administration' => [
            ['key' => 'users',      'href' => 'users.php',      'icon' => 'bi-people',            'label' => 'System Users'],
            ['key' => 'settings',   'href' => 'settings.php',   'icon' => 'bi-sliders',           'label' => 'Library Settings'],
            ['key' => 'audit',      'href' => 'audit_logs.php', 'icon' => 'bi-shield-check',      'label' => 'Audit Logs'],
        ],
    ];
} elseif ($roleName === 'librarian') {
    $navGroups = [
        'Gate Operations' => [
            ['key' => 'scanner',    'href' => 'scanner.php',    'icon' => 'bi-qr-code-scan',      'label' => 'Scanning Terminal'],
            ['key' => 'visitors',   'href' => 'visitors.php',   'icon' => 'bi-person-vcard',      'label' => 'Visitors'],
            ['key' => 'activities', 'href' => 'activities.php', 'icon' => 'bi-arrow-left-right',  'label' => 'Access History'],
        ],
    ];
} elseif ($roleName === 'student') {
    $navGroups = [
        'Library Pass' => [
            ['key' => 'portal',     'href' => 'student_portal.php', 'icon' => 'bi-qr-code',       'label' => 'My Library Pass'],
        ],
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> — <?= e($librarySettings['library_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700&family=Public+Sans:wght@400;500;600&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/lams.css">
</head>
<body>
<div class="lams-shell">
    <div id="lamsSidebarBackdrop" class="lams-sidebar-backdrop"></div>

    <aside id="lamsSidebar" class="lams-sidebar" aria-label="Primary navigation">
        <div class="lams-sidebar-brand">
            <a class="lams-brand-mark" href="<?= e(Auth::homeForRole($roleName)) ?>">LAMS</a>
            <button type="button" id="lamsSidebarClose" class="btn btn-sm text-light d-lg-none p-1 border-0" aria-label="Close navigation menu">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>

        <div class="lams-brand-meta">
            <div class="lams-brand-library"><?= e($librarySettings['library_name']) ?></div>
            <div class="lams-brand-inst"><?= e($librarySettings['institution_name']) ?></div>
        </div>

        <nav class="lams-nav">
            <?php foreach ($navGroups as $groupLabel => $items): ?>
                <div class="lams-nav-section"><?= e($groupLabel) ?></div>
                <?php foreach ($items as $item): ?>
                    <a href="<?= e($item['href']) ?>" class="lams-nav-link<?= $activeNav === $item['key'] ? ' is-active' : '' ?>">
                        <i class="bi <?= e($item['icon']) ?>" aria-hidden="true"></i>
                        <span><?= e($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>

        <div class="lams-sidebar-footer">
            <div class="lams-user-name text-truncate"><?= e($currentUser['full_name']) ?></div>
            <div class="lams-user-role text-truncate"><?= e($currentUser['role_display']) ?></div>
            <form method="post" action="logout.php">
                <?= Csrf::field() ?>
                <button type="submit" class="lams-signout-btn">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                    <span>Sign out</span>
                </button>
            </form>
        </div>
    </aside>

    <div class="lams-main">
        <header class="lams-topbar">
            <div class="d-flex align-items-center gap-3 min-w-0">
                <button type="button" id="lamsSidebarToggle" class="btn btn-sm btn-outline-secondary d-lg-none" aria-label="Open navigation menu" aria-expanded="false">
                    <i class="bi bi-list"></i>
                </button>
                <h1 class="lams-topbar-title"><?= e($pageTitle) ?></h1>
            </div>

            <div class="d-flex align-items-center gap-3 shrink-0">
                <span class="small text-secondary d-none d-md-inline text-nowrap">
                    <?= e($operating['summary']) ?>
                </span>
                <?php if (!empty($topActionHtml)): ?>
                    <?= $topActionHtml ?>
                <?php endif; ?>
            </div>
        </header>

        <main class="lams-content">
            <?php if ($flash !== null): ?>
                <div class="lams-alert lams-alert-<?= e($flash['type']) ?>" role="alert">
                    <span><?= e($flash['message']) ?></span>
                    <button type="button" class="btn-close btn-sm" data-dismiss-alert aria-label="Dismiss notification"></button>
                </div>
            <?php endif; ?>
