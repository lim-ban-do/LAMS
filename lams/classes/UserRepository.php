<?php
declare(strict_types=1);

/**
 * UserRepository
 * Manages authenticated accounts across the three system roles: admin, librarian, student.
 */
class UserRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function roles(): array
    {
        return $this->pdo->query('SELECT id, name, display_name, description FROM roles ORDER BY id ASC')->fetchAll();
    }

    public function roleIdByName(string $name): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM roles WHERE name = :name LIMIT 1');
        $stmt->execute([':name' => $name]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new InvalidArgumentException("Role '{$name}' is not configured.");
        }
        return (int) $id;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.role_id, u.student_id, u.full_name, u.username, u.email, u.is_active, u.last_login_at, u.created_at,
                    r.name AS role_name, r.display_name AS role_display,
                    s.student_number
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             LEFT JOIN students s ON s.id = u.student_id
             WHERE u.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['role']) && in_array((string) $filters['role'], ['admin', 'librarian', 'student'], true)) {
            $where[] = 'r.name = :role';
            $params[':role'] = (string) $filters['role'];
        }

        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(u.full_name LIKE :q1 OR u.username LIKE :q2 OR u.email LIKE :q3 OR s.student_number LIKE :q4)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        $sql = 'SELECT u.id, u.role_id, u.student_id, u.full_name, u.username, u.email, u.is_active, u.last_login_at, u.created_at,
                       r.name AS role_name, r.display_name AS role_display,
                       s.student_number
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                LEFT JOIN students s ON s.id = u.student_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY r.id ASC, u.full_name ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function create(array $data): int
    {
        $clean = $this->validate($data, null, true);
        $hash = password_hash($clean['password'], PASSWORD_DEFAULT);

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (role_id, student_id, full_name, username, email, password_hash, is_active)
             VALUES (:role_id, :student_id, :full_name, :username, :email, :password_hash, :is_active)'
        );
        $stmt->execute([
            ':role_id'       => $clean['role_id'],
            ':student_id'    => $clean['student_id'],
            ':full_name'     => $clean['full_name'],
            ':username'      => $clean['username'],
            ':email'         => $clean['email'],
            ':password_hash' => $hash,
            ':is_active'     => $clean['is_active'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, array $data, int $actingAdminId): void
    {
        $existing = $this->findById($id);
        if (!$existing) {
            throw new RuntimeException('User account not found.');
        }

        $clean = $this->validate($data, $id, false);

        if ($id === $actingAdminId && ($clean['role_name'] !== 'admin' || $clean['is_active'] !== 1)) {
            throw new InvalidArgumentException('You cannot deactivate or remove Administrator privileges from your own active account.');
        }

        if ($existing['role_name'] === 'admin' && ($clean['role_name'] !== 'admin' || $clean['is_active'] !== 1)) {
            if ($this->countActiveAdmins($id) === 0) {
                throw new InvalidArgumentException('At least one active Administrator account must remain in the system.');
            }
        }

        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET role_id = :role_id,
                 student_id = :student_id,
                 full_name = :full_name,
                 username = :username,
                 email = :email,
                 is_active = :is_active
             WHERE id = :id'
        );
        $stmt->execute([
            ':role_id'    => $clean['role_id'],
            ':student_id' => $clean['student_id'],
            ':full_name'  => $clean['full_name'],
            ':username'   => $clean['username'],
            ':email'      => $clean['email'],
            ':is_active'  => $clean['is_active'],
            ':id'         => $id,
        ]);

        if ($clean['password'] !== '') {
            $this->updatePassword($id, $clean['password']);
        }
    }

    public function updatePassword(int $id, string $newPassword): void
    {
        if (strlen($newPassword) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $this->pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $stmt->execute([':hash' => $hash, ':id' => $id]);
    }

    public function toggleActive(int $id, int $actingAdminId): int
    {
        $user = $this->findById($id);
        if (!$user) {
            throw new RuntimeException('User account not found.');
        }
        if ($id === $actingAdminId) {
            throw new InvalidArgumentException('You cannot deactivate your own account.');
        }

        $next = (int) $user['is_active'] === 1 ? 0 : 1;
        if ($next === 0 && $user['role_name'] === 'admin' && $this->countActiveAdmins($id) === 0) {
            throw new InvalidArgumentException('At least one active Administrator account is required.');
        }

        $stmt = $this->pdo->prepare('UPDATE users SET is_active = :active WHERE id = :id');
        $stmt->execute([':active' => $next, ':id' => $id]);
        return $next;
    }

    public function delete(int $id, int $actingAdminId): void
    {
        $user = $this->findById($id);
        if (!$user) {
            throw new RuntimeException('User account not found.');
        }
        if ($id === $actingAdminId) {
            throw new InvalidArgumentException('You cannot delete your own signed-in account.');
        }
        if ($user['role_name'] === 'admin' && $this->countActiveAdmins($id) === 0) {
            throw new InvalidArgumentException('Cannot delete the only active Administrator account.');
        }

        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    private function countActiveAdmins(int $excludeUserId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE r.name = 'admin' AND u.is_active = 1 AND u.id <> :exclude_id"
        );
        $stmt->execute([':exclude_id' => $excludeUserId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(array $data, ?int $excludeId, bool $requirePassword): array
    {
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $username = strtolower(trim((string) ($data['username'] ?? '')));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $roleName = trim((string) ($data['role_name'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $isActive = !isset($data['is_active']) || (int) $data['is_active'] === 1 ? 1 : 0;
        $studentIdRaw = $data['student_id'] ?? null;
        $studentId = ($studentIdRaw !== null && $studentIdRaw !== '' && (int) $studentIdRaw > 0)
            ? (int) $studentIdRaw
            : null;

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            throw new InvalidArgumentException('Full name is required (max 150 characters).');
        }
        if (preg_match('/^[a-z0-9._-]{3,60}$/', $username) !== 1) {
            throw new InvalidArgumentException('Username must be 3 to 60 characters (letters, numbers, dots, hyphens, or underscores).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        if (!in_array($roleName, ['admin', 'librarian', 'student'], true)) {
            throw new InvalidArgumentException('Select one of the three valid roles.');
        }

        $roleId = $this->roleIdByName($roleName);

        if ($roleName === 'student') {
            if ($studentId === null) {
                throw new InvalidArgumentException('Student user accounts must be linked to a registered student record.');
            }
            $sStmt = $this->pdo->prepare('SELECT id FROM students WHERE id = :sid LIMIT 1');
            $sStmt->execute([':sid' => $studentId]);
            if (!$sStmt->fetch()) {
                throw new InvalidArgumentException('Selected student record does not exist.');
            }

            $linkSql = 'SELECT id FROM users WHERE student_id = :sid';
            $linkParams = [':sid' => $studentId];
            if ($excludeId !== null) {
                $linkSql .= ' AND id <> :ex';
                $linkParams[':ex'] = $excludeId;
            }
            $linkStmt = $this->pdo->prepare($linkSql . ' LIMIT 1');
            $linkStmt->execute($linkParams);
            if ($linkStmt->fetch()) {
                throw new InvalidArgumentException('That student already has a linked portal account.');
            }
        } else {
            $studentId = null;
        }

        if ($requirePassword && strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters long.');
        }
        if (!$requirePassword && $password !== '' && strlen($password) < 8) {
            throw new InvalidArgumentException('New password must be at least 8 characters long.');
        }

        $dupSql = 'SELECT id, username, email FROM users WHERE (LOWER(username) = :u OR LOWER(email) = :e)';
        $dupParams = [':u' => $username, ':e' => $email];
        if ($excludeId !== null) {
            $dupSql .= ' AND id <> :ex';
            $dupParams[':ex'] = $excludeId;
        }
        $dupStmt = $this->pdo->prepare($dupSql . ' LIMIT 1');
        $dupStmt->execute($dupParams);
        $dup = $dupStmt->fetch();
        if ($dup) {
            if (strtolower((string) $dup['username']) === $username) {
                throw new InvalidArgumentException('That username is already in use.');
            }
            throw new InvalidArgumentException('That email address is already registered.');
        }

        return [
            'role_id'    => $roleId,
            'role_name'  => $roleName,
            'student_id' => $studentId,
            'full_name'  => $fullName,
            'username'   => $username,
            'email'      => $email,
            'password'   => $password,
            'is_active'  => $isActive,
        ];
    }
}
