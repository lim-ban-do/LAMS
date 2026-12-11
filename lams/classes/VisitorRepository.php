<?php
declare(strict_types=1);

/**
 * VisitorRepository
 * Manages external library visitor check-ins, exits, and filtered logs.
 */
class VisitorRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function create(array $data, int $staffId): int
    {
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $idNumber = strtoupper(trim((string) ($data['id_number'] ?? '')));
        $organization = trim((string) ($data['organization'] ?? ''));
        $purpose = trim((string) ($data['purpose'] ?? ''));
        $authorizedBy = trim((string) ($data['authorized_by'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        $entryRaw = trim((string) ($data['entry_time'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            throw new InvalidArgumentException('Visitor full name is required.');
        }
        if ($idNumber === '' || mb_strlen($idNumber) > 60) {
            throw new InvalidArgumentException('Identification number is required.');
        }
        if ($organization === '' || mb_strlen($organization) > 150) {
            throw new InvalidArgumentException('Institution or organisation is required.');
        }
        if ($purpose === '' || mb_strlen($purpose) > 255) {
            throw new InvalidArgumentException('Purpose of visit is required.');
        }
        if ($authorizedBy === '' || mb_strlen($authorizedBy) > 150) {
            throw new InvalidArgumentException('Person authorising the visit is required.');
        }

        $entryTime = date('Y-m-d H:i:s');
        if ($entryRaw !== '') {
            $ts = strtotime(str_replace('T', ' ', $entryRaw));
            if ($ts === false) {
                throw new InvalidArgumentException('Provide a valid entry date and time.');
            }
            $entryTime = date('Y-m-d H:i:s', $ts);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO visitors (
                full_name, id_number, organization, purpose, authorized_by,
                entry_time, registered_by, notes
             ) VALUES (
                :full_name, :id_number, :organization, :purpose, :authorized_by,
                :entry_time, :registered_by, :notes
             )'
        );
        $stmt->execute([
            ':full_name'     => $fullName,
            ':id_number'     => $idNumber,
            ':organization'  => $organization,
            ':purpose'       => $purpose,
            ':authorized_by' => $authorizedBy,
            ':entry_time'    => $entryTime,
            ':registered_by' => $staffId,
            ':notes'         => $notes !== '' ? substr($notes, 0, 255) : null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function recordExit(int $visitorId, int $staffId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE visitors
             SET exit_time = NOW(), checked_out_by = :staff_id
             WHERE id = :id AND exit_time IS NULL'
        );
        $stmt->execute([
            ':staff_id' => $staffId,
            ':id'       => $visitorId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM visitors WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);
        $sql = "SELECT v.*,
                       CASE WHEN v.exit_time IS NULL
                            THEN TIMESTAMPDIFF(MINUTE, v.entry_time, NOW())
                            ELSE TIMESTAMPDIFF(MINUTE, v.entry_time, v.exit_time)
                       END AS duration_minutes,
                       reg.full_name AS registered_by_name,
                       outu.full_name AS checked_out_by_name
                FROM visitors v
                LEFT JOIN users reg ON reg.id = v.registered_by
                LEFT JOIN users outu ON outu.id = v.checked_out_by
                WHERE {$whereSql}
                ORDER BY (v.exit_time IS NULL) DESC, v.entry_time DESC, v.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function count(array $filters = []): int
    {
        [$whereSql, $params] = $this->buildWhere($filters);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM visitors v WHERE {$whereSql}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{inside:int,today_total:int,today_exited:int}
     */
    public function summaryCounts(): array
    {
        $inside = (int) $this->pdo->query('SELECT COUNT(*) FROM visitors WHERE exit_time IS NULL')->fetchColumn();
        $today = date('Y-m-d');

        $tStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM visitors WHERE entry_time >= :s AND entry_time <= :e'
        );
        $tStmt->execute([':s' => $today . ' 00:00:00', ':e' => $today . ' 23:59:59']);
        $todayTotal = (int) $tStmt->fetchColumn();

        $eStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM visitors WHERE exit_time >= :s AND exit_time <= :e'
        );
        $eStmt->execute([':s' => $today . ' 00:00:00', ':e' => $today . ' 23:59:59']);
        $todayExited = (int) $eStmt->fetchColumn();

        return [
            'inside'       => $inside,
            'today_total'  => $todayTotal,
            'today_exited' => $todayExited,
        ];
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function buildWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        $state = (string) ($filters['state'] ?? '');
        if ($state === 'inside') {
            $where[] = 'v.exit_time IS NULL';
        } elseif ($state === 'exited') {
            $where[] = 'v.exit_time IS NOT NULL';
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'v.entry_time >= :date_from';
            $params[':date_from'] = (string) $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'v.entry_time <= :date_to';
            $params[':date_to'] = (string) $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(v.full_name LIKE :q1 OR v.id_number LIKE :q2 OR v.organization LIKE :q3 OR v.authorized_by LIKE :q4)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        return [implode(' AND ', $where), $params];
    }
}
