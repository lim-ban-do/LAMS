<?php
declare(strict_types=1);

/**
 * Auth
 * Session authentication, login throttling, idle expiration, and role-based access control.
 */
class Auth
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 600; // 10 minutes

    private PDO $pdo;
    private AuditLogger $audit;
    private int $idleTimeoutSeconds;
    private ?array $cachedUser = null;

    public function __construct(PDO $pdo, AuditLogger $audit, int $idleMinutes = 30)
    {
        $this->pdo = $pdo;
        $this->audit = $audit;
        $this->idleTimeoutSeconds = max(300, $idleMinutes * 60);
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        );

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        session_name('LAMS_SESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public function hasAnyAdmin(): bool
    {
        $stmt = $this->pdo->query(
            "SELECT COUNT(*) FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE r.name = 'admin'"
        );
        return (int) $stmt->fetchColumn() > 0;
    }

    public function user(): ?array
    {
        if ($this->cachedUser !== null) {
            return $this->cachedUser;
        }

        $userId = $_SESSION['user_id'] ?? null;
        if (!is_int($userId) && !ctype_digit((string) $userId)) {
            return null;
        }

        // Enforce inactivity expiration
        $lastActivity = $_SESSION['last_activity'] ?? 0;
        if (is_int($lastActivity) && $lastActivity > 0 && (time() - $lastActivity) > $this->idleTimeoutSeconds) {
            $this->clearSession();
            $_SESSION['_lams_flash'] = [
                'type'    => 'warning',
                'message' => 'Your session expired due to inactivity. Please sign in again.',
            ];
            return null;
        }

        // Re-verify active status and role directly against the database on every request
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.role_id, u.student_id, u.full_name, u.username, u.email, u.is_active, u.last_login_at,
                    r.name AS role_name, r.display_name AS role_display
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => (int) $userId]);
        $row = $stmt->fetch();

        if (!$row || (int) $row['is_active'] !== 1) {
            $this->clearSession();
            return null;
        }

        $_SESSION['last_activity'] = time();
        $row['id'] = (int) $row['id'];
        $row['role_id'] = (int) $row['role_id'];
        $row['student_id'] = $row['student_id'] !== null ? (int) $row['student_id'] : null;
        $row['is_active'] = (int) $row['is_active'];

        $this->cachedUser = $row;
        return $this->cachedUser;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array{ok:bool,message:string,user?:array<string,mixed>}
     */
    public function attempt(string $identifier, string $password): array
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $password === '') {
            return ['ok' => false, 'message' => 'Enter both your username (or email) and password.'];
        }

        // Throttle repeated failed logins from the same IP address within the lockout window
        $lockRemaining = $this->remainingLockoutSeconds(AuditLogger::clientIp());
        if ($lockRemaining > 0) {
            $minutes = (int) ceil($lockRemaining / 60);
            return [
                'ok'      => false,
                'message' => "Too many failed sign-in attempts. Wait {$minutes} minute(s) before trying again.",
            ];
        }

        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.role_id, u.student_id, u.full_name, u.username, u.email, u.password_hash, u.is_active,
                    r.name AS role_name, r.display_name AS role_display
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE LOWER(u.username) = LOWER(:id1) OR LOWER(u.email) = LOWER(:id2)
             LIMIT 1'
        );
        $stmt->execute([
            ':id1' => $identifier,
            ':id2' => $identifier,
        ]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            $this->audit->log(
                $user ? (int) $user['id'] : null,
                'LOGIN_FAILED',
                'user',
                $user ? (int) $user['id'] : null,
                'Failed sign-in attempt for identifier: ' . substr($identifier, 0, 120)
            );
            return ['ok' => false, 'message' => 'Invalid username or password.'];
        }

        if ((int) $user['is_active'] !== 1) {
            $this->audit->log((int) $user['id'], 'LOGIN_BLOCKED_INACTIVE', 'user', (int) $user['id'], 'Inactive account sign-in attempt.');
            return ['ok' => false, 'message' => 'This account is inactive. Contact the library administrator.'];
        }

        // Upgrade password hash seamlessly if PHP changes its default hashing cost/algorithm
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $rehashStmt = $this->pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
            $rehashStmt->execute([':hash' => $newHash, ':id' => (int) $user['id']]);
        }

        $upd = $this->pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
        $upd->execute([':id' => (int) $user['id']]);

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role_name'] = (string) $user['role_name'];
        $_SESSION['last_activity'] = time();
        Csrf::rotate();

        unset($user['password_hash']);
        $user['id'] = (int) $user['id'];
        $user['role_id'] = (int) $user['role_id'];
        $user['student_id'] = $user['student_id'] !== null ? (int) $user['student_id'] : null;
        $user['is_active'] = (int) $user['is_active'];
        $this->cachedUser = $user;

        $this->audit->log((int) $user['id'], 'LOGIN_SUCCESS', 'user', (int) $user['id'], 'Signed in as ' . $user['role_display']);

        return ['ok' => true, 'message' => 'Signed in successfully.', 'user' => $user];
    }

    public function logout(): void
    {
        $current = $this->user();
        if ($current !== null) {
            $this->audit->log((int) $current['id'], 'LOGOUT', 'user', (int) $current['id'], 'User signed out.');
        }

        $this->clearSession();
        self::startSession();
        Csrf::rotate();
    }

    /**
     * @param array<int, string> $allowedRoles
     */
    public function requireRole(array $allowedRoles, bool $jsonResponse = false): array
    {
        $user = $this->user();
        if ($user === null) {
            if ($jsonResponse) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'message' => 'Authentication required.']);
                exit;
            }
            header('Location: login.php');
            exit;
        }

        if (!in_array($user['role_name'], $allowedRoles, true)) {
            $this->audit->log(
                (int) $user['id'],
                'UNAUTHORIZED_ACCESS',
                'route',
                null,
                'Blocked access to ' . ($_SERVER['SCRIPT_NAME'] ?? 'unknown') . ' for role ' . $user['role_name']
            );

            if ($jsonResponse) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'message' => 'You do not have permission to perform this action.']);
                exit;
            }

            $_SESSION['_lams_flash'] = [
                'type'    => 'danger',
                'message' => 'You do not have permission to view that page.',
            ];
            header('Location: ' . self::homeForRole((string) $user['role_name']));
            exit;
        }

        return $user;
    }

    public static function homeForRole(string $roleName): string
    {
        switch ($roleName) {
            case 'admin':
                return 'dashboard.php';
            case 'librarian':
                return 'scanner.php';
            case 'student':
                return 'student_portal.php';
            default:
                return 'login.php';
        }
    }

    private function remainingLockoutSeconds(string $ipAddress): int
    {
        $windowStart = date('Y-m-d H:i:s', time() - self::LOCKOUT_SECONDS);
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS fail_count, MAX(created_at) AS last_fail
             FROM audit_logs
             WHERE action = 'LOGIN_FAILED'
               AND ip_address = :ip
               AND created_at >= :window_start"
        );
        $stmt->execute([
            ':ip'           => $ipAddress,
            ':window_start' => $windowStart,
        ]);
        $row = $stmt->fetch();

        $count = (int) ($row['fail_count'] ?? 0);
        if ($count < self::MAX_FAILED_ATTEMPTS || empty($row['last_fail'])) {
            return 0;
        }

        // Check if a successful login happened after the last failure from this IP
        $okStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE action = 'LOGIN_SUCCESS'
               AND ip_address = :ip
               AND created_at > :last_fail"
        );
        $okStmt->execute([
            ':ip'        => $ipAddress,
            ':last_fail' => (string) $row['last_fail'],
        ]);
        if ((int) $okStmt->fetchColumn() > 0) {
            return 0;
        }

        $elapsed = time() - strtotime((string) $row['last_fail']);
        return max(0, self::LOCKOUT_SECONDS - $elapsed);
    }

    private function clearSession(): void
    {
        $this->cachedUser = null;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'] ?? '/',
                $params['domain'] ?? '',
                (bool) ($params['secure'] ?? false),
                (bool) ($params['httponly'] ?? true)
            );
        }
        session_destroy();
    }
}
