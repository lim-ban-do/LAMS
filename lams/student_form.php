<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

$editId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$existing = $editId > 0 ? $studentRepo->findById($editId) : null;
if ($editId > 0 && $existing === null) {
    setFlash('danger', 'Student record not found.');
    redirect('students.php');
}

$isEdit = $existing !== null;
$error = '';
$form = [
    'full_name'       => (string) ($existing['full_name'] ?? ''),
    'student_number'  => (string) ($existing['student_number'] ?? ''),
    'gender'          => (string) ($existing['gender'] ?? 'Female'),
    'programme'       => (string) ($existing['programme'] ?? ''),
    'department'      => (string) ($existing['department'] ?? ''),
    'academic_year'   => (string) ($existing['academic_year'] ?? 'Year 1'),
    'phone'           => (string) ($existing['phone'] ?? ''),
    'status'          => (string) ($existing['status'] ?? 'Active'),
    'create_portal'   => '0',
    'portal_username' => '',
    'portal_email'    => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        $error = 'Security token mismatch. Refresh the page and submit again.';
    } else {
        foreach (['full_name', 'student_number', 'gender', 'programme', 'department', 'academic_year', 'phone', 'status', 'portal_username', 'portal_email'] as $key) {
            $form[$key] = trim((string) ($_POST[$key] ?? ''));
        }
        $form['create_portal'] = !empty($_POST['create_portal']) ? '1' : '0';
        $portalPassword = (string) ($_POST['portal_password'] ?? '');
        $removePhoto = !empty($_POST['remove_photo']);
        $photoFile = $_FILES['photo'] ?? null;

        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $studentRepo->update($editId, $form, is_array($photoFile) ? $photoFile : null, $removePhoto);
                $targetId = $editId;
                $auditLogger->log((int) $currentUser['id'], 'STUDENT_UPDATED', 'student', $targetId, 'Updated student ' . strtoupper($form['student_number']));
            } else {
                $targetId = $studentRepo->create($form, is_array($photoFile) ? $photoFile : null, (int) $currentUser['id']);
                $auditLogger->log((int) $currentUser['id'], 'STUDENT_REGISTERED', 'student', $targetId, 'Registered student ' . strtoupper($form['student_number']));
            }

            if ($form['create_portal'] === '1' && (!$isEdit || empty($existing['portal_user_id']))) {
                $portalUserId = $userRepo->create([
                    'full_name'  => $form['full_name'],
                    'username'   => $form['portal_username'],
                    'email'      => $form['portal_email'],
                    'role_name'  => 'student',
                    'student_id' => $targetId,
                    'password'   => $portalPassword,
                    'is_active'  => 1,
                ]);
                $auditLogger->log((int) $currentUser['id'], 'USER_CREATED', 'user', $portalUserId, 'Created student portal login for ' . strtoupper($form['student_number']));
            }

            $pdo->commit();
            setFlash('success', $isEdit ? 'Student profile updated.' : 'Student registered and unique QR pass generated.');
            redirect('student_view.php?id=' . $targetId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$pageTitle = $isEdit ? 'Edit Student' : 'Register Student';
$activeNav = 'students';
$topActionHtml = '<a href="' . ($isEdit ? 'student_view.php?id=' . $editId : 'students.php') . '" class="btn btn-sm btn-outline-secondary">Back</a>';

require __DIR__ . '/includes/header.php';
?>

<div class="lams-panel" style="max-width: 820px;">
    <div class="lams-panel-header">
        <div>
            <h2 class="lams-panel-title"><?= $isEdit ? 'Update student record' : 'New student registration' ?></h2>
            <p class="lams-panel-sub">
                <?= $isEdit
                    ? 'Modify academic details, photograph, or library access status.'
                    : 'A unique opaque QR code identifier is created automatically when you save.' ?>
            </p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="lams-alert lams-alert-danger" role="alert">
            <span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" action="student_form.php<?= $isEdit ? '?id=' . $editId : '' ?>">
        <?= Csrf::field() ?>

        <div class="row g-3 mb-4">
            <div class="col-md-8">
                <label for="fullName" class="form-label">Student full name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="fullName" name="full_name" value="<?= e($form['full_name']) ?>" required maxlength="150">
            </div>
            <div class="col-md-4">
                <label for="studentNumber" class="form-label">Student number <span class="text-danger">*</span></label>
                <input type="text" class="form-control font-mono" id="studentNumber" name="student_number" value="<?= e($form['student_number']) ?>" placeholder="e.g. STU-2026-015" required maxlength="40">
            </div>

            <div class="col-md-4">
                <label for="gender" class="form-label">Gender <span class="text-danger">*</span></label>
                <select class="form-select" id="gender" name="gender" required>
                    <?php foreach (StudentRepository::VALID_GENDERS as $g): ?>
                        <option value="<?= e($g) ?>"<?= $form['gender'] === $g ? ' selected' : '' ?>><?= e($g) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="academicYear" class="form-label">Academic year <span class="text-danger">*</span></label>
                <select class="form-select" id="academicYear" name="academic_year" required>
                    <?php foreach (StudentRepository::VALID_YEARS as $y): ?>
                        <option value="<?= e($y) ?>"<?= $form['academic_year'] === $y ? ' selected' : '' ?>><?= e($y) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="status" class="form-label">Account status <span class="text-danger">*</span></label>
                <select class="form-select" id="status" name="status" required>
                    <?php foreach (StudentRepository::VALID_STATUSES as $st): ?>
                        <option value="<?= e($st) ?>"<?= $form['status'] === $st ? ' selected' : '' ?>><?= e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-6">
                <label for="programme" class="form-label">Programme of study <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="programme" name="programme" value="<?= e($form['programme']) ?>" placeholder="e.g. BSc Computer Science" required maxlength="150">
            </div>
            <div class="col-md-6">
                <label for="department" class="form-label">School or department <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="department" name="department" value="<?= e($form['department']) ?>" placeholder="e.g. School of Computing" required maxlength="150">
            </div>

            <div class="col-md-6">
                <label for="phone" class="form-label">Phone number (optional)</label>
                <input type="tel" class="form-control" id="phone" name="phone" value="<?= e($form['phone']) ?>" placeholder="+260 97 000 0000" maxlength="30">
            </div>
        </div>

        <div class="pt-3 border-top border-subtle mb-4">
            <label for="studentPhotoInput" class="form-label">Student photograph (optional)</label>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-1">
                <div id="studentPhotoPreview">
                    <?php if ($isEdit && !empty($existing['photo_path'])): ?>
                        <img src="<?= e($existing['photo_path']) ?>" alt="<?= e($existing['full_name']) ?>" class="lams-avatar lams-avatar-lg">
                    <?php else: ?>
                        <div class="lams-avatar lams-avatar-lg"><?= e($form['full_name'] !== '' ? nameInitials($form['full_name']) : 'ST') ?></div>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1" style="min-width:240px;">
                    <input type="file" class="form-control" id="studentPhotoInput" name="photo" accept="image/jpeg,image/png,image/webp">
                    <div class="form-text">Accepted formats: JPG, PNG, or WebP up to 2 MB.</div>
                    <?php if ($isEdit && !empty($existing['photo_path'])): ?>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" value="1" id="removePhoto" name="remove_photo">
                            <label class="form-check-label small" for="removePhoto">Remove current photograph</label>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!$isEdit || empty($existing['portal_user_id'])): ?>
            <div class="pt-3 border-top border-subtle mb-4">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" id="createPortalAccount" name="create_portal"<?= $form['create_portal'] === '1' ? ' checked' : '' ?>>
                    <label class="form-check-label fw-medium" for="createPortalAccount">
                        Create student portal sign-in account
                    </label>
                    <div class="form-text">Lets the student log in to view their access status, visit history, operating hours, and personal QR code.</div>
                </div>

                <div id="portalAccountFields" class="row g-3 mt-1 d-none">
                    <div class="col-md-4">
                        <label for="portalUsername" class="form-label">Portal username</label>
                        <input type="text" class="form-control font-mono" id="portalUsername" name="portal_username" value="<?= e($form['portal_username']) ?>" placeholder="e.g. stu2026015" data-portal-required>
                    </div>
                    <div class="col-md-4">
                        <label for="portalEmail" class="form-label">Email address</label>
                        <input type="email" class="form-control" id="portalEmail" name="portal_email" value="<?= e($form['portal_email']) ?>" placeholder="student@university.edu" data-portal-required>
                    </div>
                    <div class="col-md-4">
                        <label for="portalPassword" class="form-label">Temporary password</label>
                        <input type="password" class="form-control" id="portalPassword" name="portal_password" minlength="8" autocomplete="new-password" data-portal-required>
                        <div class="form-text">Minimum 8 characters.</div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="pt-3 border-top border-subtle mb-4 small text-secondary">
                Linked student portal username: <span class="font-mono text-dark"><?= e($existing['portal_username']) ?></span> (<?= e($existing['portal_email']) ?>). Manage login credentials in <a href="users.php">System Users</a>.
            </div>
        <?php endif; ?>

        <div class="d-flex align-items-center gap-2">
            <button type="submit" class="btn btn-primary px-4"><?= $isEdit ? 'Save changes' : 'Register student' ?></button>
            <a href="<?= $isEdit ? 'student_view.php?id=' . $editId : 'students.php' ?>" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
