<?php
declare(strict_types=1);

/**
 * AuditLogger
 * Persists authentication, authorization, and administrative changes to audit_logs.
 */
class AuditLogger
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function log(
        ?int $userId,
        string $action,
        string $entityType,
        ?int $entityId = null,
        ?string $details = null
    ): void {
        try {
            $ip = self::clientIp();
            $ua = isset($_SERVER['HTTP_USER_AGENT'])
                ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255)
                : null;

            $stmt = $this->pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, ip_address, user_agent)
                 VALUES (:user_id, :action, :entity_type, :entity_id, :details, :ip_address, :user_agent)'
            );
            $stmt->execute([
                ':user_id'     => $userId,
                ':action'      => substr($action, 0, 80),
                ':entity_type' => substr($entityType, 0, 50),
                ':entity_id'   => $entityId,
                ':details'     => $details,
                ':ip_address'  => $ip,
                ':user_agent'  => $ua,
            ]);
        } catch (Throwable $e) {
            // Avoid interrupting user-facing workflows if audit insert fails unexpectedly.
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(array $filters = [], int $limit = 100, int $offset = 0): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['action'])) {
            $where[] = 'al.action = :action';
            $params[':action'] = (string) $filters['action'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'al.created_at >= :date_from';
            $params[':date_from'] = (string) $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'al.created_at <= :date_to';
            $params[':date_to'] = (string) $filters['date_to'] . ' 23:59:59';
        }

        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(u.username LIKE :q1 OR u.full_name LIKE :q2 OR al.entity_type LIKE :q3 OR al.details LIKE :q4 OR al.action LIKE :q5)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }

        $sql = 'SELECT al.*, u.username, u.full_name AS actor_name, r.display_name AS actor_role
                FROM audit_logs al
                LEFT JOIN users u ON u.id = al.user_id
                LEFT JOIN roles r ON r.id = u.role_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY al.created_at DESC, al.id DESC
                LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function countFiltered(array $filters = []): int
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['action'])) {
            $where[] = 'al.action = :action';
            $params[':action'] = (string) $filters['action'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'al.created_at >= :date_from';
            $params[':date_from'] = (string) $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'al.created_at <= :date_to';
            $params[':date_to'] = (string) $filters['date_to'] . ' 23:59:59';
        }

        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(u.username LIKE :q1 OR u.full_name LIKE :q2 OR al.entity_type LIKE :q3 OR al.details LIKE :q4 OR al.action LIKE :q5)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }

        $sql = 'SELECT COUNT(*) FROM audit_logs al
                LEFT JOIN users u ON u.id = al.user_id
                WHERE ' . implode(' AND ', $where);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<int, string>
     */
    public function distinctActions(): array
    {
        $stmt = $this->pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action ASC');
        return array_column($stmt->fetchAll(), 'action');
    }

    public static function clientIp(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return substr((string) $remote, 0, 45);
    }
}
