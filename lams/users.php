<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$currentUser = $auth->requireRole(['admin']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Csrf::verifyPost()) {
        setFlash('danger', 'Security token mismatch. Refresh and try again.');
        redirect('users.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    $targetId = (int) ($_POST['user_id'] ?? 0);
    $adminId = (int) $currentUser['id'];

    try {
        if ($action === 'create') {
            $newId = $userRepo->create([
                'full_name'  => $_POST['full_name'] ?? '',
                'username'   => $_POST['username'] ?? '',
                'email'      => $_POST['email'] ?? '',
                'role_name'  => $_POST['role_name'] ?? '',
                'student_id' => $_POST['student_id'] ?? null,
                'password'   => $_POST['password'] ?? '',
                'is_active'  => !empty($_POST['is_active']) ? 1 : 0,
            ]);
            $auditLogger->log($adminId, 'USER_CREATED', 'user', $newId, 'Created ' . ($_POST['role_name'] ?? '') . ' user ' . ($_POST['username'] ?? ''));
            setFlash('success', 'User account created.');
        } elseif ($action === 'update' && $targetId > 0) {
            $userRepo->update($targetId, [
                'full_name'  => $_POST['full_name'] ?? '',
                'username'   => $_POST['username'] ?? '',
                'email'      => $_POST['email'] ?? '',
                'role_name'  => $_POST['role_name'] ?? '',
                'student_id' => $_POST['student_id'] ?? null,
                'password'   => $_POST['password'] ?? '',
                'is_active'  => !empty($_POST['is_active']) ? 1 : 0,
            ], $adminId);
            $auditLogger->log($adminId, 'USER_UPDATED', 'user', $targetId, 'Updated user account ' . ($_POST['username'] ?? ('#' . $targetId)));
            setFlash('success', 'User account updated.');
        } elseif ($action === 'toggle_active' && $targetId > 0) {
            $next = $userRepo->toggleActive($targetId, $adminId);
            $auditLogger->log($adminId, 'USER_STATUS_CHANGED', 'user', $targetId, $next === 1 ? 'Activated account' : 'Deactivated account');
            setFlash('success', $next === 1 ? 'User account activated.' : 'User account deactivated.');
        } elseif ($action === 'delete' && $targetId > 0) {
            $old = $userRepo->findById($targetId);
            $userRepo->delete($targetId, $adminId);
            $auditLogger->log($adminId, 'USER_DELETED', 'user', $targetId, 'Deleted user ' . ($old['username'] ?? ('#' . $targetId)));
            setFlash('success', 'User account deleted.');
        }
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }

    redirect('users.php');
}

$filters = [
    'role' => (string) ($_GET['role'] ?? ''),
    'q'    => trim((string) ($_GET['q'] ?? '')),
];
$users = $userRepo->list($filters);
$roles = $userRepo->roles();
$unlinkedStudents = $studentRepo->listUnlinked();

$pageTitle = 'System Users';
$activeNav = 'users';
$topActionHtml = '<button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createUserModal"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add user</button>';

require __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
    <div class="lams-segmented" role="navigation" aria-label="Filter users by role">
        <a href="users.php" class="lams-segmented-item<?= $filters['role'] === '' ? ' is-active' : '' ?>">All roles</a>
        <a href="users.php?role=admin" class="lams-segmented-item<?= $filters['role'] === 'admin' ? ' is-active' : '' ?>">Administrators</a>
        <a href="users.php?role=librarian" class="lams-segmented-item<?= $filters['role'] === 'librarian' ? ' is-active' : '' ?>">Librarians / Security</a>
        <a href="users.php?role=student" class="lams-segmented-item<?= $filters['role'] === 'student' ? ' is-active' : '' ?>">Students</a>
    </div>

    <form method="get" action="users.php" class="d-flex gap-2">
        <?php if ($filters['role'] !== ''): ?>
            <input type="hidden" name="role" value="<?= e($filters['role']) ?>">
        <?php endif; ?>
        <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="min-width:220px;" placeholder="Search name, username, email..." aria-label="Search users">
        <button type="submit" class="btn btn-sm btn-outline-secondary">Filter</button>
    </form>
</div>

<section class="lams-panel lams-panel-flush">
    <?php if (empty($users)): ?>
        <div class="lams-empty-state">
            <div class="fw-medium text-dark">No user accounts found</div>
            <p>Add an Administrator, Librarian/Security Officer, or linked Student account.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="lams-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last sign-in</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php $isSelf = (int) $u['id'] === (int) $currentUser['id']; ?>
                        <tr>
                            <td class="fw-medium">
                                <?= e($u['full_name']) ?>
                                <?php if (!empty($u['student_number'])): ?>
                                    <div class="font-mono small text-muted"><?= e($u['student_number']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="font-mono small"><?= e($u['username']) ?></td>
                            <td class="small text-secondary"><?= e($u['email']) ?></td>
                            <td class="small"><?= e($u['role_display']) ?></td>
                            <td class="small <?= (int) $u['is_active'] === 1 ? 'status-text-success' : 'status-text-warning' ?>">
                                <?= (int) $u['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                            </td>
                            <td class="font-mono small tabular-nums text-secondary text-nowrap">
                                <?= $u['last_login_at'] ? e(formatDateTime((string) $u['last_login_at'])) : 'Never' ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <button
                                    type="button"
                                    class="btn btn-sm btn-outline-secondary"
                                    data-bs-toggle="modal"
                                    data-bs-target="#editUserModal"
                                    data-user-id="<?= (int) $u['id'] ?>"
                                    data-full-name="<?= e($u['full_name']) ?>"
                                    data-username="<?= e($u['username']) ?>"
                                    data-email="<?= e($u['email']) ?>"
                                    data-role-name="<?= e($u['role_name']) ?>"
                                    data-is-active="<?= (int) $u['is_active'] ?>"
                                    data-student-id="<?= $u['student_id'] !== null ? (int) $u['student_id'] : '' ?>"
                                    data-student-label="<?= !empty($u['student_number']) ? e($u['student_number'] . ' — ' . $u['full_name']) : '' ?>"
                                >Edit</button>
                                <?php if (!$isSelf): ?>
                                    <form method="post" class="d-inline">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                                            <?= (int) $u['is_active'] === 1 ? 'Disable' : 'Enable' ?>
                                        </button>
                                    </form>
                                    <form method="post" class="d-inline" data-confirm="Delete user account <?= e($u['username']) ?>? Historical scan records will be preserved." data-confirm-title="Delete user" data-confirm-label="Delete" data-confirm-variant="danger">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<!-- Create User Modal -->
<div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="createUserTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border">
            <form method="post" action="users.php" autocomplete="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="create">
                <div class="modal-header border-bottom">
                    <h2 class="modal-title h6 fw-semibold mb-0" id="createUserTitle">Add system user</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="cFullName" class="form-label">Full name</label>
                        <input type="text" class="form-control" id="cFullName" name="full_name" required maxlength="150">
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="cUsername" class="form-label">Username</label>
                            <input type="text" class="form-control font-mono" id="cUsername" name="username" required maxlength="60">
                        </div>
                        <div class="col-md-6">
                            <label for="cRoleName" class="form-label">Role</label>
                            <select class="form-select" id="cRoleName" name="role_name" data-role-select="createStudentWrap" required>
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= e($r['name']) ?>"><?= e($r['display_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div id="createStudentWrap" class="mb-3 d-none">
                        <label for="cStudentId" class="form-label">Linked student record</label>
                        <select class="form-select" id="cStudentId" name="student_id">
                            <option value="">Select registered student...</option>
                            <?php foreach ($unlinkedStudents as $us): ?>
                                <option value="<?= (int) $us['id'] ?>"><?= e($us['student_number'] . ' — ' . $us['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="cEmail" class="form-label">Email address</label>
                        <input type="email" class="form-control" id="cEmail" name="email" required maxlength="150">
                    </div>
                    <div class="mb-3">
                        <label for="cPassword" class="form-label">Password</label>
                        <input type="password" class="form-control" id="cPassword" name="password" required minlength="8" autocomplete="new-password">
                        <div class="form-text">Minimum 8 characters.</div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="cIsActive" name="is_active" checked>
                        <label class="form-check-label small" for="cIsActive">Account active</label>
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">Create user</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit User Modal -->
<div class="modal fade" id="editUserModal" tabindex="-1" aria-labelledby="editUserTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border">
            <form method="post" action="users.php" autocomplete="off">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" id="editUserId" name="user_id" value="">
                <div class="modal-header border-bottom">
                    <h2 class="modal-title h6 fw-semibold mb-0" id="editUserTitle">Edit user account</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="editFullName" class="form-label">Full name</label>
                        <input type="text" class="form-control" id="editFullName" name="full_name" required maxlength="150">
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="editUsername" class="form-label">Username</label>
                            <input type="text" class="form-control font-mono" id="editUsername" name="username" required maxlength="60">
                        </div>
                        <div class="col-md-6">
                            <label for="editRoleName" class="form-label">Role</label>
                            <select class="form-select" id="editRoleName" name="role_name" data-role-select="editStudentWrap" required>
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= e($r['name']) ?>"><?= e($r['display_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div id="editStudentWrap" class="mb-3 d-none">
                        <label for="editStudentId" class="form-label">Linked student record</label>
                        <select class="form-select" id="editStudentId" name="student_id">
                            <option value="">Select registered student...</option>
                            <?php foreach ($unlinkedStudents as $us): ?>
                                <option value="<?= (int) $us['id'] ?>"><?= e($us['student_number'] . ' — ' . $us['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="editEmail" class="form-label">Email address</label>
                        <input type="email" class="form-control" id="editEmail" name="email" required maxlength="150">
                    </div>
                    <div class="mb-3">
                        <label for="editPassword" class="form-label">New password (optional)</label>
                        <input type="password" class="form-control" id="editPassword" name="password" minlength="8" placeholder="Leave blank to keep current password" autocomplete="new-password">
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" id="editIsActive" name="is_active">
                        <label class="form-check-label small" for="editIsActive">Account active</label>
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
