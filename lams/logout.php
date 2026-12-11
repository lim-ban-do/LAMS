<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && Csrf::verifyPost()) {
    $auth->logout();
    setFlash('info', 'You have been signed out.');
    redirect('login.php');
}

$user = $auth->user();
if ($user !== null) {
    redirect(Auth::homeForRole((string) $user['role_name']));
}

redirect('login.php');
