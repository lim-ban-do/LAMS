<?php
declare(strict_types=1);

/**
 * AccessService
 * Transactional entry and exit verification engine with row-level locking
 * to prevent duplicate open sessions and capacity overflows.
 */
class AccessService
{
    private PDO $pdo;
    private SettingsService $settings;

    public function __construct(PDO $pdo, SettingsService $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    /**
     * Processes a QR code scan or manually submitted student number.
     *
     * @param string $identifier Scanned opaque qr_token or student_number
     * @param string $mode       'AUTO', 'ENTRY', or 'EXIT'
     * @param string $method     'QR' or 'MANUAL'
     * @param int    $staffId    Authenticated librarian or admin user id
     * @return array<string, mixed>
     */
    public function processScan(string $identifier, string $mode, string $method, int $staffId): array
    {
        $identifier = trim($identifier);
        $mode = strtoupper(trim($mode));
        $method = strtoupper(trim($method)) === 'QR' ? 'QR' : 'MANUAL';

        if (!in_array($mode, ['AUTO', 'ENTRY', 'EXIT'], true)) {
            $mode = 'AUTO';
        }

        if ($identifier === '' || mb_strlen($identifier) > 120) {
            return [
                'ok'        => false,
                'severity'  => 'warning',
                'decision'  => 'INVALID',
                'action'    => $mode,
                'headline'  => 'Empty identifier',
                'reason'    => 'Scan a student QR pass or enter a valid student number.',
                'timestamp' => date('Y-m-d H:i:s'),
                'student'   => null,
                'session'   => null,
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        $ip = AuditLogger::clientIp();

        try {
            $this->pdo->beginTransaction();

            // Lock the single library_settings row to serialize concurrent gate decisions
            $lockStmt = $this->pdo->query('SELECT * FROM library_settings WHERE id = 1 FOR UPDATE');
            $settingsRow = $lockStmt->fetch();
            if (!$settingsRow) {
                $this->pdo->rollBack();
                throw new RuntimeException('Library settings row is missing.');
            }

            $studentStmt = $this->pdo->prepare(
                'SELECT id, student_number, full_name, gender, programme, department, academic_year, phone, photo_path, status
                 FROM students
                 WHERE qr_token = :ident1 OR UPPER(student_number) = UPPER(:ident2)
                 LIMIT 1
                 FOR UPDATE'
            );
            $studentStmt->execute([
                ':ident1' => $identifier,
                ':ident2' => $identifier,
            ]);
            $student = $studentStmt->fetch();

            if (!$student) {
                $actionType = $mode === 'EXIT' ? 'EXIT' : 'ENTRY';
                $reason = 'Student record not found in the register.';
                $this->recordLog(null, null, $identifier, $actionType, $method, 'DENIED', $reason, $staffId, $ip);
                $this->pdo->commit();

                return [
                    'ok'        => false,
                    'severity'  => 'danger',
                    'decision'  => 'DENIED',
                    'action'    => $actionType,
                    'headline'  => 'Access denied',
                    'reason'    => $reason,
                    'timestamp' => date('Y-m-d H:i:s'),
                    'student'   => null,
                    'session'   => null,
                    'occupancy' => $this->settings->occupancy(true),
                ];
            }

            $studentId = (int) $student['id'];

            // Check for an active OPEN session
            $openStmt = $this->pdo->prepare(
                "SELECT id, entry_time, entry_method
                 FROM access_sessions
                 WHERE student_id = :student_id AND status = 'OPEN'
                 ORDER BY entry_time DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $openStmt->execute([':student_id' => $studentId]);
            $openSession = $openStmt->fetch() ?: null;

            // Accidental rapid double-scan guard for AUTO mode
            $cooldown = max(0, (int) ($settingsRow['scan_cooldown_seconds'] ?? 10));
            if ($mode === 'AUTO' && $cooldown > 0) {
                $recentStmt = $this->pdo->prepare(
                    "SELECT action_type, logged_at
                     FROM access_logs
                     WHERE student_id = :student_id
                       AND decision = 'GRANTED'
                     ORDER BY logged_at DESC, id DESC
                     LIMIT 1"
                );
                $recentStmt->execute([':student_id' => $studentId]);
                $lastGranted = $recentStmt->fetch();
                if ($lastGranted && !empty($lastGranted['logged_at'])) {
                    $secondsSince = time() - strtotime((string) $lastGranted['logged_at']);
                    if ($secondsSince >= 0 && $secondsSince < $cooldown) {
                        $wait = $cooldown - $secondsSince;
                        $this->pdo->commit();
                        return [
                            'ok'        => false,
                            'severity'  => 'warning',
                            'decision'  => 'COOLDOWN',
                            'action'    => (string) $lastGranted['action_type'],
                            'headline'  => 'Duplicate scan ignored',
                            'reason'    => "This pass was already processed {$secondsSince}s ago. Wait {$wait}s before scanning again.",
                            'timestamp' => date('Y-m-d H:i:s'),
                            'student'   => $this->formatStudentPayload($student),
                            'session'   => $openSession ? ['id' => (int) $openSession['id'], 'entry_time' => $openSession['entry_time']] : null,
                            'occupancy' => $this->settings->occupancy(true),
                        ];
                    }
                }
            }

            $effectiveAction = $mode === 'AUTO' ? ($openSession ? 'EXIT' : 'ENTRY') : $mode;

            if ($effectiveAction === 'EXIT') {
                return $this->completeExit($student, $openSession, $identifier, $method, $staffId, $ip);
            }

            return $this->completeEntry($student, $openSession, $settingsRow, $identifier, $method, $staffId, $ip);
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string) $e->getCode() === '23000') {
                return [
                    'ok'        => false,
                    'severity'  => 'warning',
                    'decision'  => 'DENIED',
                    'action'    => 'ENTRY',
                    'headline'  => 'Already inside library',
                    'reason'    => 'This student already has an active entry session. Record an exit first.',
                    'timestamp' => date('Y-m-d H:i:s'),
                    'student'   => null,
                    'session'   => null,
                    'occupancy' => $this->settings->occupancy(true),
                ];
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Records a manual desk exit directly from an open session id.
     *
     * @return array<string, mixed>
     */
    public function forceExitSession(int $sessionId, int $staffId, string $note = 'Desk quick check-out'): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.student_number
             FROM access_sessions ase
             INNER JOIN students s ON s.id = ase.student_id
             WHERE ase.id = :id AND ase.status = 'OPEN'
             LIMIT 1"
        );
        $stmt->execute([':id' => $sessionId]);
        $studentNumber = $stmt->fetchColumn();

        if ($studentNumber === false) {
            return [
                'ok'        => false,
                'severity'  => 'warning',
                'decision'  => 'DENIED',
                'action'    => 'EXIT',
                'headline'  => 'Session already closed',
                'reason'    => 'That active entry session has already been closed.',
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        $result = $this->processScan((string) $studentNumber, 'EXIT', 'MANUAL', $staffId);
        if (!empty($result['ok']) && $note !== '') {
            $noteStmt = $this->pdo->prepare('UPDATE access_sessions SET notes = :note WHERE id = :id');
            $noteStmt->execute([':note' => substr($note, 0, 255), ':id' => $sessionId]);
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCurrentlyInside(string $search = '', int $limit = 100): array
    {
        $where = ["ase.status = 'OPEN'"];
        $params = [];

        if (trim($search) !== '') {
            $like = '%' . trim($search) . '%';
            $where[] = '(s.student_number LIKE :q1 OR s.full_name LIKE :q2 OR s.programme LIKE :q3)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }

        $sql = 'SELECT ase.id AS session_id, ase.student_id, ase.entry_time, ase.entry_method,
                       TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW()) AS minutes_inside,
                       s.student_number, s.full_name, s.programme, s.department, s.academic_year, s.photo_path,
                       u.full_name AS checked_in_by_name
                FROM access_sessions ase
                INNER JOIN students s ON s.id = ase.student_id
                LEFT JOIN users u ON u.id = ase.checked_in_by
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY ase.entry_time DESC
                LIMIT :limit';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRecentLogs(int $limit = 15): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT al.id, al.student_id, al.identifier_submitted, al.action_type, al.method,
                    al.decision, al.reason, al.logged_at,
                    s.student_number, s.full_name, s.programme, s.photo_path,
                    u.full_name AS staff_name
             FROM access_logs al
             LEFT JOIN students s ON s.id = al.student_id
             LEFT JOIN users u ON u.id = al.processed_by
             ORDER BY al.logged_at DESC, al.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchLogs(array $filters, int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->buildLogWhere($filters);
        $sql = "SELECT al.*, s.student_number, s.full_name, s.programme, u.full_name AS staff_name
                FROM access_logs al
                LEFT JOIN students s ON s.id = al.student_id
                LEFT JOIN users u ON u.id = al.processed_by
                WHERE {$whereSql}
                ORDER BY al.logged_at DESC, al.id DESC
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

    public function countLogs(array $filters): int
    {
        [$whereSql, $params] = $this->buildLogWhere($filters);
        $sql = "SELECT COUNT(*)
                FROM access_logs al
                LEFT JOIN students s ON s.id = al.student_id
                WHERE {$whereSql}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchSessions(array $filters, int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->buildSessionWhere($filters);
        $sql = "SELECT ase.*,
                       CASE WHEN ase.status = 'OPEN'
                            THEN TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW())
                            ELSE ase.duration_minutes
                       END AS computed_minutes,
                       s.student_number, s.full_name, s.programme, s.department,
                       uin.full_name AS checked_in_by_name,
                       uout.full_name AS checked_out_by_name
                FROM access_sessions ase
                INNER JOIN students s ON s.id = ase.student_id
                LEFT JOIN users uin ON uin.id = ase.checked_in_by
                LEFT JOIN users uout ON uout.id = ase.checked_out_by
                WHERE {$whereSql}
                ORDER BY ase.entry_time DESC, ase.id DESC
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

    public function countSessions(array $filters): int
    {
        [$whereSql, $params] = $this->buildSessionWhere($filters);
        $sql = "SELECT COUNT(*)
                FROM access_sessions ase
                INNER JOIN students s ON s.id = ase.student_id
                WHERE {$whereSql}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function completeEntry(
        array $student,
        ?array $openSession,
        array $settingsRow,
        string $identifier,
        string $method,
        int $staffId,
        string $ip
    ): array {
        $studentId = (int) $student['id'];
        $nowStr = date('Y-m-d H:i:s');

        // 1. Check account status
        $status = (string) $student['status'];
        if ($status !== 'Active') {
            $reason = $status === 'Suspended'
                ? 'Student library privileges are suspended.'
                : 'Student account is marked inactive.';
            $this->recordLog($studentId, null, $identifier, 'ENTRY', $method, 'DENIED', $reason, $staffId, $ip);
            $this->pdo->commit();

            return [
                'ok'        => false,
                'severity'  => 'danger',
                'decision'  => 'DENIED',
                'action'    => 'ENTRY',
                'headline'  => 'Access denied — ' . $status,
                'reason'    => $reason,
                'timestamp' => $nowStr,
                'student'   => $this->formatStudentPayload($student),
                'session'   => null,
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        // 2. Prevent duplicate entry without a prior exit
        if ($openSession !== null) {
            $enteredAt = date('H:i', strtotime((string) $openSession['entry_time']));
            $reason = "Already checked in at {$enteredAt}. Record an exit before allowing another entry.";
            $this->recordLog($studentId, (int) $openSession['id'], $identifier, 'ENTRY', $method, 'DENIED', $reason, $staffId, $ip);
            $this->pdo->commit();

            return [
                'ok'        => false,
                'severity'  => 'warning',
                'decision'  => 'DENIED',
                'action'    => 'ENTRY',
                'headline'  => 'Already inside library',
                'reason'    => $reason,
                'timestamp' => $nowStr,
                'student'   => $this->formatStudentPayload($student),
                'session'   => [
                    'id'         => (int) $openSession['id'],
                    'entry_time' => (string) $openSession['entry_time'],
                ],
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        // 3. Check library operating hours
        $hours = $this->settings->operatingStatus($settingsRow);
        if (!$hours['is_open'] && (int) ($settingsRow['allow_entry_outside_hours'] ?? 0) !== 1) {
            $reason = 'Outside operating hours. ' . $hours['summary'] . '.';
            $this->recordLog($studentId, null, $identifier, 'ENTRY', $method, 'DENIED', $reason, $staffId, $ip);
            $this->pdo->commit();

            return [
                'ok'        => false,
                'severity'  => 'danger',
                'decision'  => 'DENIED',
                'action'    => 'ENTRY',
                'headline'  => 'Library is closed',
                'reason'    => $reason,
                'timestamp' => $nowStr,
                'student'   => $this->formatStudentPayload($student),
                'session'   => null,
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        // 4. Check maximum library capacity
        $capacity = max(1, (int) ($settingsRow['max_capacity'] ?? 300));
        $currentInside = (int) $this->pdo->query("SELECT COUNT(*) FROM access_sessions WHERE status = 'OPEN'")->fetchColumn();
        if ((int) ($settingsRow['enforce_capacity'] ?? 1) === 1 && $currentInside >= $capacity) {
            $reason = "Library is at full capacity ({$currentInside} / {$capacity}). Wait for a student to exit.";
            $this->recordLog($studentId, null, $identifier, 'ENTRY', $method, 'DENIED', $reason, $staffId, $ip);
            $this->pdo->commit();

            return [
                'ok'        => false,
                'severity'  => 'danger',
                'decision'  => 'DENIED',
                'action'    => 'ENTRY',
                'headline'  => 'Library at capacity',
                'reason'    => $reason,
                'timestamp' => $nowStr,
                'student'   => $this->formatStudentPayload($student),
                'session'   => null,
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        // 5. Grant entry and open session
        $insertSess = $this->pdo->prepare(
            "INSERT INTO access_sessions (student_id, entry_time, entry_method, checked_in_by, status)
             VALUES (:student_id, :entry_time, :method, :staff_id, 'OPEN')"
        );
        $insertSess->execute([
            ':student_id' => $studentId,
            ':entry_time' => $nowStr,
            ':method'     => $method,
            ':staff_id'   => $staffId,
        ]);
        $sessionId = (int) $this->pdo->lastInsertId();

        $this->recordLog($studentId, $sessionId, $identifier, 'ENTRY', $method, 'GRANTED', 'Entry recorded.', $staffId, $ip);
        $this->pdo->commit();

        return [
            'ok'        => true,
            'severity'  => 'success',
            'decision'  => 'GRANTED',
            'action'    => 'ENTRY',
            'headline'  => 'Access granted — Entry recorded',
            'reason'    => 'Welcome to ' . (string) $settingsRow['library_name'] . '.',
            'timestamp' => $nowStr,
            'student'   => $this->formatStudentPayload($student),
            'session'   => [
                'id'         => $sessionId,
                'entry_time' => $nowStr,
                'exit_time'  => null,
            ],
            'occupancy' => $this->settings->occupancy(true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function completeExit(
        array $student,
        ?array $openSession,
        string $identifier,
        string $method,
        int $staffId,
        string $ip
    ): array {
        $studentId = (int) $student['id'];
        $nowStr = date('Y-m-d H:i:s');

        if ($openSession === null) {
            $reason = 'No active entry session found for this student.';
            $this->recordLog($studentId, null, $identifier, 'EXIT', $method, 'DENIED', $reason, $staffId, $ip);
            $this->pdo->commit();

            return [
                'ok'        => false,
                'severity'  => 'warning',
                'decision'  => 'DENIED',
                'action'    => 'EXIT',
                'headline'  => 'No active entry found',
                'reason'    => $reason,
                'timestamp' => $nowStr,
                'student'   => $this->formatStudentPayload($student),
                'session'   => null,
                'occupancy' => $this->settings->occupancy(true),
            ];
        }

        $sessionId = (int) $openSession['id'];
        $entryTime = (string) $openSession['entry_time'];
        $durationMinutes = max(0, (int) round((strtotime($nowStr) - strtotime($entryTime)) / 60));

        $upd = $this->pdo->prepare(
            "UPDATE access_sessions
             SET exit_time = :exit_time,
                 exit_method = :method,
                 checked_out_by = :staff_id,
                 duration_minutes = :duration,
                 status = 'CLOSED'
             WHERE id = :id"
        );
        $upd->execute([
            ':exit_time' => $nowStr,
            ':method'    => $method,
            ':staff_id'  => $staffId,
            ':duration'  => $durationMinutes,
            ':id'        => $sessionId,
        ]);

        $this->recordLog($studentId, $sessionId, $identifier, 'EXIT', $method, 'GRANTED', 'Exit recorded.', $staffId, $ip);
        $this->pdo->commit();

        return [
            'ok'        => true,
            'severity'  => 'success',
            'decision'  => 'GRANTED',
            'action'    => 'EXIT',
            'headline'  => 'Exit recorded',
            'reason'    => 'Session closed. Duration: ' . formatDuration($durationMinutes) . '.',
            'timestamp' => $nowStr,
            'student'   => $this->formatStudentPayload($student),
            'session'   => [
                'id'               => $sessionId,
                'entry_time'       => $entryTime,
                'exit_time'        => $nowStr,
                'duration_minutes' => $durationMinutes,
            ],
            'occupancy' => $this->settings->occupancy(true),
        ];
    }

    private function recordLog(
        ?int $studentId,
        ?int $sessionId,
        string $identifier,
        string $actionType,
        string $method,
        string $decision,
        string $reason,
        int $staffId,
        string $ip
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO access_logs (
                student_id, session_id, identifier_submitted, action_type,
                method, decision, reason, processed_by, ip_address, logged_at
             ) VALUES (
                :student_id, :session_id, :identifier, :action_type,
                :method, :decision, :reason, :processed_by, :ip_address, NOW()
             )'
        );
        $stmt->execute([
            ':student_id'   => $studentId,
            ':session_id'   => $sessionId,
            ':identifier'   => substr($identifier, 0, 120),
            ':action_type'  => $actionType,
            ':method'       => $method,
            ':decision'     => $decision,
            ':reason'       => substr($reason, 0, 255),
            ':processed_by' => $staffId,
            ':ip_address'   => $ip,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatStudentPayload(array $student): array
    {
        return [
            'id'             => (int) $student['id'],
            'student_number' => (string) $student['student_number'],
            'full_name'      => (string) $student['full_name'],
            'programme'      => (string) $student['programme'],
            'department'     => (string) $student['department'],
            'academic_year'  => (string) $student['academic_year'],
            'status'         => (string) $student['status'],
            'photo_path'     => $student['photo_path'] ? (string) $student['photo_path'] : null,
            'initials'       => nameInitials((string) $student['full_name']),
        ];
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function buildLogWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['decision']) && in_array($filters['decision'], ['GRANTED', 'DENIED'], true)) {
            $where[] = 'al.decision = :decision';
            $params[':decision'] = (string) $filters['decision'];
        }
        if (!empty($filters['action_type']) && in_array($filters['action_type'], ['ENTRY', 'EXIT'], true)) {
            $where[] = 'al.action_type = :action_type';
            $params[':action_type'] = (string) $filters['action_type'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'al.logged_at >= :date_from';
            $params[':date_from'] = (string) $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'al.logged_at <= :date_to';
            $params[':date_to'] = (string) $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(s.student_number LIKE :q1 OR s.full_name LIKE :q2 OR al.identifier_submitted LIKE :q3 OR al.reason LIKE :q4)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function buildSessionWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['status']) && in_array($filters['status'], ['OPEN', 'CLOSED'], true)) {
            $where[] = 'ase.status = :status';
            $params[':status'] = (string) $filters['status'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'ase.entry_time >= :date_from';
            $params[':date_from'] = (string) $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'ase.entry_time <= :date_to';
            $params[':date_to'] = (string) $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['q'])) {
            $like = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(s.student_number LIKE :q1 OR s.full_name LIKE :q2 OR s.programme LIKE :q3)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }

        return [implode(' AND ', $where), $params];
    }
}
