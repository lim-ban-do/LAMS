<?php
declare(strict_types=1);

/**
 * One-time first-run setup wizard.
 * Locks itself permanently as soon as an Administrator account exists in the database.
 */

require_once __DIR__ . '/includes/bootstrap.php';

if ($auth->hasAnyAdmin()) {
    redirect('login.php');
}

$error = '';
$form = [
    'institution_name'   => (string) $librarySettings['institution_name'],
    'library_name'       => (string) $librarySettings['library_name'],
    'max_capacity'       => (string) $librarySettings['max_capacity'],
    'timezone'           => (string) $librarySettings['timezone'],
    'admin_name'         => 'Library Administrator',
    'admin_username'     => 'admin',
    'admin_email'        => '',
    'lib_name'           => '',
    'lib_username'       => '',
    'lib_email'          => '',
    'seed_sample_data'   => '1',
    'sample_stu_user'    => 'student001',
    'sample_stu_email'   => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        $error = 'Security token verification failed. Refresh this page and submit again.';
    } else {
        foreach (array_keys($form) as $field) {
            if ($field === 'seed_sample_data') {
                $form[$field] = !empty($_POST['seed_sample_data']) ? '1' : '0';
            } else {
                $form[$field] = trim((string) ($_POST[$field] ?? ''));
            }
        }

        $adminPass = (string) ($_POST['admin_password'] ?? '');
        $adminConfirm = (string) ($_POST['admin_password_confirm'] ?? '');
        $libPass = (string) ($_POST['lib_password'] ?? '');
        $sampleStuPass = (string) ($_POST['sample_stu_password'] ?? '');

        try {
            if ($form['institution_name'] === '' || $form['library_name'] === '') {
                throw new InvalidArgumentException('Institution name and library name are required.');
            }
            $capacity = (int) $form['max_capacity'];
            if ($capacity < 1 || $capacity > 50000) {
                throw new InvalidArgumentException('Maximum capacity must be between 1 and 50,000.');
            }
            if (!in_array($form['timezone'], DateTimeZone::listIdentifiers(), true)) {
                throw new InvalidArgumentException('Select a valid timezone.');
            }
            if ($adminPass !== $adminConfirm) {
                throw new InvalidArgumentException('Administrator password confirmation does not match.');
            }
            if (strlen($adminPass) < 8) {
                throw new InvalidArgumentException('Administrator password must be at least 8 characters long.');
            }

            $createLibrarian = ($form['lib_username'] !== '' || $form['lib_email'] !== '' || $libPass !== '');
            if ($createLibrarian && strlen($libPass) < 8) {
                throw new InvalidArgumentException('Librarian password must be at least 8 characters long.');
            }

            $seedSample = $form['seed_sample_data'] === '1';
            $createSampleStudentLogin = $seedSample && $sampleStuPass !== '';
            if ($createSampleStudentLogin && strlen($sampleStuPass) < 8) {
                throw new InvalidArgumentException('Sample student portal password must be at least 8 characters (or leave blank to skip).');
            }

            $pdo->beginTransaction();

            // Atomic lock preventing duplicate setup claims
            $pdo->query('SELECT id FROM library_settings WHERE id = 1 FOR UPDATE')->fetch();
            if ($auth->hasAnyAdmin()) {
                $pdo->rollBack();
                redirect('login.php');
            }

            $adminId = $userRepo->create([
                'full_name' => $form['admin_name'],
                'username'  => $form['admin_username'],
                'email'     => $form['admin_email'],
                'role_name' => 'admin',
                'password'  => $adminPass,
                'is_active' => 1,
            ]);

            $setStmt = $pdo->prepare(
                'UPDATE library_settings
                 SET institution_name = :inst, library_name = :lib, max_capacity = :cap, timezone = :tz, updated_by = :uid
                 WHERE id = 1'
            );
            $setStmt->execute([
                ':inst' => substr($form['institution_name'], 0, 150),
                ':lib'  => substr($form['library_name'], 0, 150),
                ':cap'  => $capacity,
                ':tz'   => $form['timezone'],
                ':uid'  => $adminId,
            ]);

            date_default_timezone_set($form['timezone']);
            Database::syncTimezone($pdo, $form['timezone']);

            $librarianId = null;
            if ($createLibrarian) {
                $librarianId = $userRepo->create([
                    'full_name' => $form['lib_name'] !== '' ? $form['lib_name'] : 'Desk Security Officer',
                    'username'  => $form['lib_username'],
                    'email'     => $form['lib_email'],
                    'role_name' => 'librarian',
                    'password'  => $libPass,
                    'is_active' => 1,
                ]);
            }

            if ($seedSample) {
                $samples = [
                    ['STU-2026-001', 'Chanda Mulenga',   'Female', 'BSc Computer Science',          'School of Computing',       'Year 3', '+260971100201', 'Active'],
                    ['STU-2026-002', 'Daniel Phiri',     'Male',   'BEng Civil Engineering',        'School of Engineering',     'Year 4', '+260971100202', 'Active'],
                    ['STU-2026-003', 'Amina Osei',       'Female', 'Bachelor of Laws (LLB)',        'School of Law',             'Year 2', '+260971100203', 'Active'],
                    ['STU-2026-004', 'Samuel Banda',     'Male',   'BA Economics',                  'School of Humanities',      'Year 3', '+260971100204', 'Active'],
                    ['STU-2026-005', 'Grace Mwamba',     'Female', 'BSc Nursing',                   'School of Health Sciences', 'Year 2', '+260971100205', 'Active'],
                    ['STU-2026-006', 'Joseph Tembo',     'Male',   'BSc Information Systems',       'School of Computing',       'Year 1', '+260971100206', 'Active'],
                    ['STU-2026-007', 'Miriam Ndlovu',    'Female', 'Bachelor of Accountancy',       'School of Business',        'Year 4', '+260971100207', 'Active'],
                    ['STU-2026-008', 'Peter Lungu',      'Male',   'BSc Mechanical Engineering',    'School of Engineering',     'Year 3', '+260971100208', 'Active'],
                    ['STU-2026-009', 'Esther Kunda',     'Female', 'MSc Data Science',              'School of Computing',       'Postgraduate', '+260971100209', 'Active'],
                    ['STU-2026-010', 'David Zulu',       'Male',   'BEd Mathematics Education',     'School of Education',       'Year 2', '+260971100210', 'Active'],
                    ['STU-2026-011', 'Kelvin Chileshe',  'Male',   'BA Public Administration',      'School of Humanities',      'Year 3', '+260971100211', 'Suspended'],
                    ['STU-2026-012', 'Ruth Sikazwe',     'Female', 'Bachelor of Pharmacy',          'School of Health Sciences', 'Year 4', '+260971100212', 'Inactive'],
                ];

                $studentIds = [];
                $insStudent = $pdo->prepare(
                    'INSERT INTO students (student_number, full_name, gender, programme, department, academic_year, phone, qr_token, status, created_by)
                     VALUES (:num, :name, :gender, :prog, :dept, :yr, :phone, :token, :status, :uid)'
                );
                foreach ($samples as $row) {
                    $token = 'LAMS-' . strtoupper(bin2hex(random_bytes(16)));
                    $insStudent->execute([
                        ':num'    => $row[0],
                        ':name'   => $row[1],
                        ':gender' => $row[2],
                        ':prog'   => $row[3],
                        ':dept'   => $row[4],
                        ':yr'     => $row[5],
                        ':phone'  => $row[6],
                        ':token'  => $token,
                        ':status' => $row[7],
                        ':uid'    => $adminId,
                    ]);
                    $studentIds[$row[0]] = (int) $pdo->lastInsertId();
                }

                $operatorId = $librarianId ?? $adminId;
                $insSess = $pdo->prepare(
                    'INSERT INTO access_sessions (student_id, entry_time, exit_time, duration_minutes, entry_method, exit_method, checked_in_by, checked_out_by, status)
                     VALUES (:sid, :ent, :ext, :dur, :em, :xm, :cin, :cout, :st)'
                );
                $insLog = $pdo->prepare(
                    'INSERT INTO access_logs (student_id, session_id, identifier_submitted, action_type, method, decision, reason, processed_by, ip_address, logged_at)
                     VALUES (:sid, :sess, :ident, :act, :meth, :dec, :reason, :staff, :ip, :at)'
                );

                // Historical completed sessions over the past 6 days
                $activeNums = array_slice(array_keys($studentIds), 0, 10);
                for ($daysAgo = 6; $daysAgo >= 1; $daysAgo--) {
                    $dayStr = date('Y-m-d', strtotime("-{$daysAgo} days"));
                    $visitCount = 5 + ($daysAgo % 4);
                    for ($v = 0; $v < $visitCount; $v++) {
                        $num = $activeNums[($daysAgo * 3 + $v) % count($activeNums)];
                        $sid = $studentIds[$num];
                        $entryHour = 8 + (($v * 2) % 10);
                        $entryMin = ($v * 11) % 55;
                        $dur = 75 + (($v * 25) % 120);
                        $entryAt = sprintf('%s %02d:%02d:00', $dayStr, $entryHour, $entryMin);
                        $exitAt = date('Y-m-d H:i:s', strtotime($entryAt) + ($dur * 60));
                        $meth = ($v % 3 === 0) ? 'MANUAL' : 'QR';

                        $insSess->execute([
                            ':sid'  => $sid,
                            ':ent'  => $entryAt,
                            ':ext'  => $exitAt,
                            ':dur'  => $dur,
                            ':em'   => $meth,
                            ':xm'   => $meth,
                            ':cin'  => $operatorId,
                            ':cout' => $operatorId,
                            ':st'   => 'CLOSED',
                        ]);
                        $sessId = (int) $pdo->lastInsertId();
                        $insLog->execute([
                            ':sid' => $sid, ':sess' => $sessId, ':ident' => $num, ':act' => 'ENTRY',
                            ':meth' => $meth, ':dec' => 'GRANTED', ':reason' => 'Entry recorded.',
                            ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $entryAt,
                        ]);
                        $insLog->execute([
                            ':sid' => $sid, ':sess' => $sessId, ':ident' => $num, ':act' => 'EXIT',
                            ':meth' => $meth, ':dec' => 'GRANTED', ':reason' => 'Exit recorded.',
                            ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $exitAt,
                        ]);
                    }
                    if ($daysAgo % 2 === 0) {
                        $denyAt = $dayStr . ' 11:24:00';
                        $insLog->execute([
                            ':sid' => $studentIds['STU-2026-011'], ':sess' => null, ':ident' => 'STU-2026-011',
                            ':act' => 'ENTRY', ':meth' => 'QR', ':dec' => 'DENIED',
                            ':reason' => 'Student library privileges are suspended.',
                            ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $denyAt,
                        ]);
                    }
                }

                // Today's activity: 3 completed visits, 3 students currently inside, 1 denied scan
                $now = time();
                for ($c = 0; $c < 3; $c++) {
                    $num = $activeNums[$c + 4];
                    $sid = $studentIds[$num];
                    $entryTs = max(strtotime(date('Y-m-d 07:35:00')), $now - ((4 - $c) * 3600));
                    $exitTs = min($now - 900, $entryTs + 3900);
                    $dur = max(15, (int) round(($exitTs - $entryTs) / 60));
                    $entryAt = date('Y-m-d H:i:s', $entryTs);
                    $exitAt = date('Y-m-d H:i:s', $exitTs);
                    $insSess->execute([
                        ':sid' => $sid, ':ent' => $entryAt, ':ext' => $exitAt, ':dur' => $dur,
                        ':em' => 'QR', ':xm' => 'QR', ':cin' => $operatorId, ':cout' => $operatorId, ':st' => 'CLOSED',
                    ]);
                    $sessId = (int) $pdo->lastInsertId();
                    $insLog->execute([
                        ':sid' => $sid, ':sess' => $sessId, ':ident' => $num, ':act' => 'ENTRY',
                        ':meth' => 'QR', ':dec' => 'GRANTED', ':reason' => 'Entry recorded.',
                        ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $entryAt,
                    ]);
                    $insLog->execute([
                        ':sid' => $sid, ':sess' => $sessId, ':ident' => $num, ':act' => 'EXIT',
                        ':meth' => 'QR', ':dec' => 'GRANTED', ':reason' => 'Exit recorded.',
                        ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $exitAt,
                    ]);
                }

                foreach (['STU-2026-001' => 95, 'STU-2026-002' => 52, 'STU-2026-003' => 18] as $inNum => $minsAgo) {
                    $sid = $studentIds[$inNum];
                    $entryAt = date('Y-m-d H:i:s', $now - ($minsAgo * 60));
                    $insSess->execute([
                        ':sid' => $sid, ':ent' => $entryAt, ':ext' => null, ':dur' => null,
                        ':em' => 'QR', ':xm' => null, ':cin' => $operatorId, ':cout' => null, ':st' => 'OPEN',
                    ]);
                    $sessId = (int) $pdo->lastInsertId();
                    $insLog->execute([
                        ':sid' => $sid, ':sess' => $sessId, ':ident' => $inNum, ':act' => 'ENTRY',
                        ':meth' => 'QR', ':dec' => 'GRANTED', ':reason' => 'Entry recorded.',
                        ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => $entryAt,
                    ]);
                }

                $insLog->execute([
                    ':sid' => $studentIds['STU-2026-011'], ':sess' => null, ':ident' => 'STU-2026-011',
                    ':act' => 'ENTRY', ':meth' => 'MANUAL', ':dec' => 'DENIED',
                    ':reason' => 'Student library privileges are suspended.',
                    ':staff' => $operatorId, ':ip' => '127.0.0.1', ':at' => date('Y-m-d H:i:s', $now - 1800),
                ]);

                // Sample visitors (1 inside, 2 signed out)
                $insVis = $pdo->prepare(
                    'INSERT INTO visitors (full_name, id_number, organization, purpose, authorized_by, entry_time, exit_time, registered_by, checked_out_by)
                     VALUES (:fn, :idn, :org, :purp, :authb, :ent, :ext, :reg, :out)'
                );
                $insVis->execute([
                    ':fn' => 'Dr. Beatrice Kapata', ':idn' => 'NRC-442190/10/1', ':org' => 'National Research Institute',
                    ':purp' => 'Archival journal consultation', ':authb' => 'Chief Librarian',
                    ':ent' => date('Y-m-d H:i:s', $now - 2700), ':ext' => null,
                    ':reg' => $operatorId, ':out' => null,
                ]);
                $insVis->execute([
                    ':fn' => 'Martin Dube', ':idn' => 'ID-8834120', ':org' => 'Ministry of Higher Education',
                    ':purp' => 'Library accreditation review', ':authb' => 'University Registrar',
                    ':ent' => date('Y-m-d H:i:s', strtotime('-1 day 09:30:00')),
                    ':ext' => date('Y-m-d H:i:s', strtotime('-1 day 12:15:00')),
                    ':reg' => $operatorId, ':out' => $operatorId,
                ]);
                $insVis->execute([
                    ':fn' => 'Lillian Mbewe', ':idn' => 'PASS-ZM90421', ':org' => 'Open Access Publishers',
                    ':purp' => 'Print catalogue delivery', ':authb' => 'Acquisitions Office',
                    ':ent' => date('Y-m-d H:i:s', strtotime('-2 days 14:00:00')),
                    ':ext' => date('Y-m-d H:i:s', strtotime('-2 days 15:10:00')),
                    ':reg' => $operatorId, ':out' => $operatorId,
                ]);

                if ($createSampleStudentLogin) {
                    $stuUser = $form['sample_stu_user'] !== '' ? $form['sample_stu_user'] : 'student001';
                    $stuEmail = $form['sample_stu_email'] !== '' ? $form['sample_stu_email'] : 'student001@university.edu';
                    $userRepo->create([
                        'full_name'  => 'Chanda Mulenga',
                        'username'   => $stuUser,
                        'email'      => $stuEmail,
                        'role_name'  => 'student',
                        'student_id' => $studentIds['STU-2026-001'],
                        'password'   => $sampleStuPass,
                        'is_active'  => 1,
                    ]);
                }
            }

            $pdo->commit();

            $auditLogger->log($adminId, 'INITIAL_SETUP', 'system', 1, 'Completed initial installation. Sample data: ' . ($seedSample ? 'Yes' : 'No'));
            setFlash('success', 'Setup complete. Sign in with the administrator credentials you just created.');
            redirect('login.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$timezones = DateTimeZone::listIdentifiers();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Initial Setup — Library Access Management System</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500&family=Plus+Jakarta+Sans:wght@500;600;700&family=Public+Sans:wght@400;500;600&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="assets/css/lams.css">
</head>
<body class="bg-light">
<div class="container py-5">
    <div class="lams-auth-box lams-setup-box mx-auto">
        <div class="mb-4 pb-3 border-bottom border-subtle">
            <div class="small text-secondary mb-1">First-run installation</div>
            <h1 class="h3 fw-bold mb-1">Configure your university library</h1>
            <p class="text-secondary small mb-0">
                Create the initial Administrator account to lock this setup page. You can add additional staff or student portal logins anytime from System Users.
            </p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="lams-alert lams-alert-danger" role="alert">
                <span><?= e($error) ?></span>
            </div>
        <?php endif; ?>

        <form method="post" action="setup.php" autocomplete="off">
            <?= Csrf::field() ?>

            <h2 class="h6 fw-semibold mb-3">1. Library identity and capacity</h2>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="institutionName" class="form-label">Institution name</label>
                    <input type="text" class="form-control" id="institutionName" name="institution_name" value="<?= e($form['institution_name']) ?>" required maxlength="150">
                </div>
                <div class="col-md-6">
                    <label for="libraryName" class="form-label">Library name</label>
                    <input type="text" class="form-control" id="libraryName" name="library_name" value="<?= e($form['library_name']) ?>" required maxlength="150">
                </div>
                <div class="col-md-4">
                    <label for="maxCapacity" class="form-label">Maximum capacity</label>
                    <input type="number" class="form-control tabular-nums" id="maxCapacity" name="max_capacity" value="<?= e($form['max_capacity']) ?>" min="1" max="50000" required>
                </div>
                <div class="col-md-8">
                    <label for="timezoneSelect" class="form-label">Local timezone</label>
                    <select class="form-select" id="timezoneSelect" name="timezone" required>
                        <?php foreach ($timezones as $tz): ?>
                            <option value="<?= e($tz) ?>"<?= $form['timezone'] === $tz ? ' selected' : '' ?>><?= e($tz) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <h2 class="h6 fw-semibold mb-3 pt-3 border-top border-subtle">2. Administrator account (required)</h2>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="adminName" class="form-label">Full name</label>
                    <input type="text" class="form-control" id="adminName" name="admin_name" value="<?= e($form['admin_name']) ?>" required maxlength="150">
                </div>
                <div class="col-md-6">
                    <label for="adminUsername" class="form-label">Username</label>
                    <input type="text" class="form-control font-mono" id="adminUsername" name="admin_username" value="<?= e($form['admin_username']) ?>" required maxlength="60">
                </div>
                <div class="col-12">
                    <label for="adminEmail" class="form-label">Email address</label>
                    <input type="email" class="form-control" id="adminEmail" name="admin_email" value="<?= e($form['admin_email']) ?>" placeholder="admin@university.edu" required maxlength="150">
                </div>
                <div class="col-md-6">
                    <label for="adminPassword" class="form-label">Password</label>
                    <input type="password" class="form-control" id="adminPassword" name="admin_password" required minlength="8" autocomplete="new-password">
                    <div class="form-text">Minimum 8 characters.</div>
                </div>
                <div class="col-md-6">
                    <label for="adminPasswordConfirm" class="form-label">Confirm password</label>
                    <input type="password" class="form-control" id="adminPasswordConfirm" name="admin_password_confirm" required minlength="8" autocomplete="new-password">
                </div>
            </div>

            <h2 class="h6 fw-semibold mb-1 pt-3 border-top border-subtle">3. Librarian / Security officer account (optional)</h2>
            <p class="small text-secondary mb-3">Leave these fields blank if you prefer to add gate officers later.</p>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="libName" class="form-label">Full name</label>
                    <input type="text" class="form-control" id="libName" name="lib_name" value="<?= e($form['lib_name']) ?>" placeholder="e.g. Desk Officer" maxlength="150">
                </div>
                <div class="col-md-6">
                    <label for="libUsername" class="form-label">Username</label>
                    <input type="text" class="form-control font-mono" id="libUsername" name="lib_username" value="<?= e($form['lib_username']) ?>" placeholder="e.g. librarian" maxlength="60">
                </div>
                <div class="col-md-6">
                    <label for="libEmail" class="form-label">Email address</label>
                    <input type="email" class="form-control" id="libEmail" name="lib_email" value="<?= e($form['lib_email']) ?>" placeholder="librarian@university.edu" maxlength="150">
                </div>
                <div class="col-md-6">
                    <label for="libPassword" class="form-label">Password</label>
                    <input type="password" class="form-control" id="libPassword" name="lib_password" minlength="8" autocomplete="new-password">
                </div>
            </div>

            <div class="pt-3 border-top border-subtle mb-4">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" id="seedSampleData" name="seed_sample_data"<?= $form['seed_sample_data'] === '1' ? ' checked' : '' ?>>
                    <label class="form-check-label fw-medium" for="seedSampleData">
                        Load sample testing records
                    </label>
                    <div class="form-text">Inserts 12 students (10 Active, 1 Suspended, 1 Inactive), 3 currently inside, 7 days of attendance history, and 3 visitor entries.</div>
                </div>
                <div id="seedSampleOptions" class="row g-3 mt-1">
                    <div class="col-md-4">
                        <label for="sampleStuUser" class="form-label">Sample student username</label>
                        <input type="text" class="form-control font-mono" id="sampleStuUser" name="sample_stu_user" value="<?= e($form['sample_stu_user']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label for="sampleStuEmail" class="form-label">Sample student email</label>
                        <input type="email" class="form-control" id="sampleStuEmail" name="sample_stu_email" value="<?= e($form['sample_stu_email']) ?>" placeholder="student001@university.edu">
                    </div>
                    <div class="col-md-4">
                        <label for="sampleStuPassword" class="form-label">Portal password (optional)</label>
                        <input type="password" class="form-control" id="sampleStuPassword" name="sample_stu_password" minlength="8" placeholder="Leave blank to skip" autocomplete="new-password">
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100 py-2">Complete setup</button>
        </form>
    </div>
</div>
<script src="assets/js/app.js"></script>
</body>
</html>
