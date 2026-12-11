<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!$auth->hasAnyAdmin()) {
    redirect('setup.php');
}

$currentUser = $auth->user();
if ($currentUser !== null) {
    redirect(Auth::homeForRole((string) $currentUser['role_name']));
}

redirect('login.php');
