<?php
declare(strict_types=1);

/**
 * ReportService
 * Supplies real-time database metrics, Chart.js series, and all 7 downloadable reports.
 */
class ReportService
{
    public const REPORT_TYPES = [
        'daily'    => 'Daily Library Attendance',
        'weekly'   => 'Weekly Attendance',
        'monthly'  => 'Monthly Attendance',
        'student'  => 'Individual Student Access History',
        'inside'   => 'Students Currently Inside',
        'denied'   => 'Denied Access Attempts',
        'visitors' => 'Visitor Attendance',
    ];

    private PDO $pdo;
    private SettingsService $settings;

    public function __construct(PDO $pdo, SettingsService $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    /**
     * All seven administrator dashboard headline counters from live tables.
     *
     * @return array<string, mixed>
     */
    public function dashboardStats(): array
    {
        $occupancy = $this->settings->occupancy();
        $today = date('Y-m-d');
        $start = $today . ' 00:00:00';
        $end = $today . ' 23:59:59';

        $totalStudents = (int) $this->pdo->query('SELECT COUNT(*) FROM students')->fetchColumn();
        $activeStudents = (int) $this->pdo->query("SELECT COUNT(*) FROM students WHERE status = 'Active'")->fetchColumn();

        $entriesStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM access_logs
             WHERE action_type = 'ENTRY' AND decision = 'GRANTED'
               AND logged_at BETWEEN :s AND :e"
        );
        $entriesStmt->execute([':s' => $start, ':e' => $end]);
        $entriesToday = (int) $entriesStmt->fetchColumn();

        $exitsStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM access_logs
             WHERE action_type = 'EXIT' AND decision = 'GRANTED'
               AND logged_at BETWEEN :s AND :e"
        );
        $exitsStmt->execute([':s' => $start, ':e' => $end]);
        $exitsToday = (int) $exitsStmt->fetchColumn();

        $deniedStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM access_logs
             WHERE decision = 'DENIED'
               AND logged_at BETWEEN :s AND :e"
        );
        $deniedStmt->execute([':s' => $start, ':e' => $end]);
        $deniedToday = (int) $deniedStmt->fetchColumn();

        $weekStart = date('Y-m-d 00:00:00', strtotime('-6 days'));
        $deniedWeekStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM access_logs WHERE decision = 'DENIED' AND logged_at >= :ws"
        );
        $deniedWeekStmt->execute([':ws' => $weekStart]);
        $deniedWeek = (int) $deniedWeekStmt->fetchColumn();

        return [
            'total_students'   => $totalStudents,
            'active_students'  => $activeStudents,
            'students_inside'  => $occupancy['students_inside'],
            'available_spaces' => $occupancy['available_spaces'],
            'max_capacity'     => $occupancy['capacity'],
            'occupancy_pct'    => $occupancy['percentage'],
            'occupancy_level'  => $occupancy['level'],
            'occupancy_label'  => $occupancy['level_label'],
            'entries_today'    => $entriesToday,
            'exits_today'      => $exitsToday,
            'denied_today'     => $deniedToday,
            'denied_week'      => $deniedWeek,
            'visitors_inside'  => $occupancy['visitors_inside'],
            'operating'        => $occupancy['operating'],
        ];
    }

    /**
     * Hourly entry/exit counts for a given date (default today).
     *
     * @return array{labels:array<int,string>,entries:array<int,int>,exits:array<int,int>}
     */
    public function dailyHourlyChart(?string $date = null): array
    {
        $target = self::safeDate($date, date('Y-m-d'));
        $stmt = $this->pdo->prepare(
            "SELECT HOUR(logged_at) AS hr, action_type, COUNT(*) AS total
             FROM access_logs
             WHERE decision = 'GRANTED'
               AND logged_at BETWEEN :s AND :e
             GROUP BY HOUR(logged_at), action_type
             ORDER BY hr ASC"
        );
        $stmt->execute([
            ':s' => $target . ' 00:00:00',
            ':e' => $target . ' 23:59:59',
        ]);

        $entryMap = [];
        $exitMap = [];
        foreach ($stmt->fetchAll() as $row) {
            $hr = (int) $row['hr'];
            if ($row['action_type'] === 'ENTRY') {
                $entryMap[$hr] = (int) $row['total'];
            } else {
                $exitMap[$hr] = (int) $row['total'];
            }
        }

        $s = $this->settings->get();
        $minHour = max(0, min(7, (int) substr((string) $s['open_time'], 0, 2)));
        $maxHour = min(23, max(21, (int) substr((string) $s['close_time'], 0, 2)));

        foreach (array_keys($entryMap + $exitMap) as $h) {
            if ($h < $minHour) {
                $minHour = $h;
            }
            if ($h > $maxHour) {
                $maxHour = $h;
            }
        }

        $labels = [];
        $entries = [];
        $exits = [];
        for ($h = $minHour; $h <= $maxHour; $h++) {
            $labels[] = sprintf('%02d:00', $h);
            $entries[] = $entryMap[$h] ?? 0;
            $exits[] = $exitMap[$h] ?? 0;
        }

        return ['labels' => $labels, 'entries' => $entries, 'exits' => $exits];
    }

    /**
     * 7-day daily counts ending on $endDate (default today).
     *
     * @return array{labels:array<int,string>,entries:array<int,int>,exits:array<int,int>,denied:array<int,int>}
     */
    public function weeklyChart(?string $endDate = null): array
    {
        $end = self::safeDate($endDate, date('Y-m-d'));
        $start = date('Y-m-d', strtotime($end . ' -6 days'));

        $stmt = $this->pdo->prepare(
            "SELECT DATE(logged_at) AS day_key,
                    SUM(CASE WHEN action_type = 'ENTRY' AND decision = 'GRANTED' THEN 1 ELSE 0 END) AS entries,
                    SUM(CASE WHEN action_type = 'EXIT' AND decision = 'GRANTED' THEN 1 ELSE 0 END) AS exits,
                    SUM(CASE WHEN decision = 'DENIED' THEN 1 ELSE 0 END) AS denied
             FROM access_logs
             WHERE logged_at BETWEEN :s AND :e
             GROUP BY DATE(logged_at)
             ORDER BY day_key ASC"
        );
        $stmt->execute([
            ':s' => $start . ' 00:00:00',
            ':e' => $end . ' 23:59:59',
        ]);

        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['day_key']] = $row;
        }

        $labels = [];
        $entries = [];
        $exits = [];
        $denied = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime($end . " -{$i} days"));
            $labels[] = date('D d M', strtotime($d));
            $entries[] = (int) ($map[$d]['entries'] ?? 0);
            $exits[] = (int) ($map[$d]['exits'] ?? 0);
            $denied[] = (int) ($map[$d]['denied'] ?? 0);
        }

        return ['labels' => $labels, 'entries' => $entries, 'exits' => $exits, 'denied' => $denied];
    }

    /**
     * Unified report builder shared by reports.php, api/export_excel.php, and api/export_pdf.php.
     *
     * @return array{type:string,title:string,subtitle:string,columns:array<int,string>,rows:array<int,array<int,string>>,summary:array<string,string>,chart:?array<string,mixed>,student:?array<string,mixed>,filename:string}
     */
    public function generate(string $type, array $params = []): array
    {
        if (!array_key_exists($type, self::REPORT_TYPES)) {
            $type = 'daily';
        }

        $date = self::safeDate($params['date'] ?? null, date('Y-m-d'));
        $dateFrom = self::safeDate($params['date_from'] ?? null, date('Y-m-d', strtotime('-6 days')));
        $dateTo = self::safeDate($params['date_to'] ?? null, date('Y-m-d'));
        $month = self::safeMonth($params['month'] ?? null, date('Y-m'));
        $studentNumber = strtoupper(trim((string) ($params['student_number'] ?? '')));

        switch ($type) {
            case 'daily':
                return $this->buildDailyReport($date, $studentNumber);
            case 'weekly':
                return $this->buildRangeReport('weekly', $dateFrom, $dateTo, $studentNumber);
            case 'monthly':
                $mStart = $month . '-01';
                $mEnd = date('Y-m-t', strtotime($mStart));
                return $this->buildRangeReport('monthly', $mStart, $mEnd, $studentNumber, $month);
            case 'student':
                return $this->buildStudentHistoryReport($studentNumber, $params['date_from'] ?? null, $params['date_to'] ?? null);
            case 'inside':
                return $this->buildCurrentlyInsideReport($studentNumber);
            case 'denied':
                return $this->buildDeniedReport($dateFrom, $dateTo, $studentNumber);
            case 'visitors':
                return $this->buildVisitorReport($dateFrom, $dateTo, $studentNumber);
        }

        return $this->buildDailyReport($date, $studentNumber);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDailyReport(string $date, string $studentNumber): array
    {
        $where = ['ase.entry_time BETWEEN :s AND :e'];
        $bind = [':s' => $date . ' 00:00:00', ':e' => $date . ' 23:59:59'];
        if ($studentNumber !== '') {
            $where[] = 'UPPER(s.student_number) LIKE :sn';
            $bind[':sn'] = '%' . $studentNumber . '%';
        }

        $stmt = $this->pdo->prepare(
            "SELECT s.student_number, s.full_name, s.programme, ase.entry_time, ase.exit_time,
                    ase.entry_method, ase.status,
                    CASE WHEN ase.status = 'OPEN'
                         THEN TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW())
                         ELSE ase.duration_minutes
                    END AS mins
             FROM access_sessions ase
             INNER JOIN students s ON s.id = ase.student_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY ase.entry_time DESC'
        );
        $stmt->execute($bind);
        $records = $stmt->fetchAll();

        $rows = [];
        $openCount = 0;
        $uniqueStudents = [];
        $totalMins = 0;
        foreach ($records as $r) {
            $uniqueStudents[$r['student_number']] = true;
            if ($r['status'] === 'OPEN') {
                $openCount++;
            }
            $mins = (int) ($r['mins'] ?? 0);
            $totalMins += $mins;
            $rows[] = [
                (string) $r['student_number'],
                (string) $r['full_name'],
                (string) $r['programme'],
                date('H:i', strtotime((string) $r['entry_time'])),
                $r['exit_time'] ? date('H:i', strtotime((string) $r['exit_time'])) : 'Inside',
                formatDuration($mins),
                (string) $r['entry_method'],
                $r['status'] === 'OPEN' ? 'Inside' : 'Completed',
            ];
        }

        $avgMins = count($records) > 0 ? (int) round($totalMins / count($records)) : 0;
        $subtitle = 'Date: ' . date('d M Y', strtotime($date))
            . ($studentNumber !== '' ? " | Student filter: {$studentNumber}" : '');

        return [
            'type'     => 'daily',
            'title'    => 'Daily Library Attendance Report',
            'subtitle' => $subtitle,
            'columns'  => ['Student No.', 'Full Name', 'Programme', 'Entry', 'Exit', 'Duration', 'Method', 'Status'],
            'rows'     => $rows,
            'summary'  => [
                'Total visits'    => (string) count($records),
                'Unique students' => (string) count($uniqueStudents),
                'Still inside'    => (string) $openCount,
                'Average stay'    => formatDuration($avgMins),
            ],
            'chart'    => $this->dailyHourlyChart($date),
            'student'  => null,
            'filename' => 'lams_daily_attendance_' . $date,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRangeReport(
        string $type,
        string $startDate,
        string $endDate,
        string $studentNumber,
        ?string $monthLabel = null
    ): array {
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $where = ['al.logged_at BETWEEN :s AND :e'];
        $bind = [':s' => $startDate . ' 00:00:00', ':e' => $endDate . ' 23:59:59'];
        if ($studentNumber !== '') {
            $where[] = 'UPPER(s.student_number) LIKE :sn';
            $bind[':sn'] = '%' . $studentNumber . '%';
        }

        $stmt = $this->pdo->prepare(
            "SELECT DATE(al.logged_at) AS day_key,
                    SUM(CASE WHEN al.action_type = 'ENTRY' AND al.decision = 'GRANTED' THEN 1 ELSE 0 END) AS entries,
                    SUM(CASE WHEN al.action_type = 'EXIT' AND al.decision = 'GRANTED' THEN 1 ELSE 0 END) AS exits,
                    COUNT(DISTINCT CASE WHEN al.action_type = 'ENTRY' AND al.decision = 'GRANTED' THEN al.student_id END) AS unique_students,
                    SUM(CASE WHEN al.decision = 'DENIED' THEN 1 ELSE 0 END) AS denied
             FROM access_logs al
             LEFT JOIN students s ON s.id = al.student_id
             WHERE " . implode(' AND ', $where) . '
             GROUP BY DATE(al.logged_at)
             ORDER BY day_key ASC'
        );
        $stmt->execute($bind);
        $map = [];
        foreach ($stmt->fetchAll() as $r) {
            $map[(string) $r['day_key']] = $r;
        }

        $rows = [];
        $labels = [];
        $chartEntries = [];
        $chartExits = [];
        $totalEntries = 0;
        $totalExits = 0;
        $totalDenied = 0;

        $cursor = new DateTimeImmutable($startDate);
        $endDt = new DateTimeImmutable($endDate);
        $daysGuard = 0;
        while ($cursor <= $endDt && $daysGuard < 92) {
            $d = $cursor->format('Y-m-d');
            $en = (int) ($map[$d]['entries'] ?? 0);
            $ex = (int) ($map[$d]['exits'] ?? 0);
            $uq = (int) ($map[$d]['unique_students'] ?? 0);
            $dn = (int) ($map[$d]['denied'] ?? 0);

            $totalEntries += $en;
            $totalExits += $ex;
            $totalDenied += $dn;

            $labels[] = $type === 'monthly' ? $cursor->format('d') : $cursor->format('D d M');
            $chartEntries[] = $en;
            $chartExits[] = $ex;

            $rows[] = [
                $cursor->format('Y-m-d'),
                $cursor->format('l'),
                (string) $en,
                (string) $ex,
                (string) $uq,
                (string) $dn,
            ];

            $cursor = $cursor->modify('+1 day');
            $daysGuard++;
        }

        $title = $type === 'monthly' ? 'Monthly Attendance Report' : 'Weekly Attendance Report';
        $period = $type === 'monthly' && $monthLabel
            ? date('F Y', strtotime($startDate))
            : date('d M Y', strtotime($startDate)) . ' to ' . date('d M Y', strtotime($endDate));
        $subtitle = 'Period: ' . $period . ($studentNumber !== '' ? " | Student filter: {$studentNumber}" : '');

        return [
            'type'     => $type,
            'title'    => $title,
            'subtitle' => $subtitle,
            'columns'  => ['Date', 'Day', 'Entries', 'Exits', 'Unique Students', 'Denied'],
            'rows'     => $rows,
            'summary'  => [
                'Total entries' => (string) $totalEntries,
                'Total exits'   => (string) $totalExits,
                'Denied scans'  => (string) $totalDenied,
                'Daily average' => $daysGuard > 0 ? (string) round($totalEntries / $daysGuard, 1) : '0',
            ],
            'chart'    => ['labels' => $labels, 'entries' => $chartEntries, 'exits' => $chartExits],
            'student'  => null,
            'filename' => $type === 'monthly'
                ? 'lams_monthly_attendance_' . ($monthLabel ?? date('Y-m'))
                : 'lams_weekly_attendance_' . $startDate . '_to_' . $endDate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStudentHistoryReport(string $studentNumber, ?string $fromRaw, ?string $toRaw): array
    {
        if ($studentNumber === '') {
            return [
                'type'     => 'student',
                'title'    => 'Individual Student Access History',
                'subtitle' => 'Enter a student number to generate their personal attendance history.',
                'columns'  => ['Entry Time', 'Exit Time', 'Duration', 'Entry Method', 'Exit Method', 'Status'],
                'rows'     => [],
                'summary'  => ['Total visits' => '0', 'Total time' => '0m', 'Status' => 'None selected'],
                'chart'    => null,
                'student'  => null,
                'filename' => 'lams_student_history',
            ];
        }

        $sStmt = $this->pdo->prepare('SELECT * FROM students WHERE UPPER(student_number) = UPPER(:sn) LIMIT 1');
        $sStmt->execute([':sn' => $studentNumber]);
        $student = $sStmt->fetch() ?: null;

        if (!$student) {
            return [
                'type'     => 'student',
                'title'    => 'Individual Student Access History',
                'subtitle' => "No student found matching '{$studentNumber}'.",
                'columns'  => ['Entry Time', 'Exit Time', 'Duration', 'Entry Method', 'Exit Method', 'Status'],
                'rows'     => [],
                'summary'  => ['Total visits' => '0', 'Total time' => '0m', 'Status' => 'Not found'],
                'chart'    => null,
                'student'  => null,
                'filename' => 'lams_student_history_' . preg_replace('/[^A-Z0-9_-]/', '_', $studentNumber),
            ];
        }

        $where = ['ase.student_id = :sid'];
        $bind = [':sid' => (int) $student['id']];
        $rangeNote = 'All recorded dates';

        $from = self::optionalDate($fromRaw);
        $to = self::optionalDate($toRaw);
        if ($from !== null) {
            $where[] = 'ase.entry_time >= :df';
            $bind[':df'] = $from . ' 00:00:00';
            $rangeNote = 'From ' . $from;
        }
        if ($to !== null) {
            $where[] = 'ase.entry_time <= :dt';
            $bind[':dt'] = $to . ' 23:59:59';
            $rangeNote .= $from !== null ? ' to ' . $to : 'Until ' . $to;
        }

        $stmt = $this->pdo->prepare(
            "SELECT ase.*,
                    CASE WHEN ase.status = 'OPEN'
                         THEN TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW())
                         ELSE ase.duration_minutes
                    END AS mins
             FROM access_sessions ase
             WHERE " . implode(' AND ', $where) . '
             ORDER BY ase.entry_time DESC
             LIMIT 500'
        );
        $stmt->execute($bind);
        $records = $stmt->fetchAll();

        $rows = [];
        $totalMins = 0;
        foreach ($records as $r) {
            $mins = (int) ($r['mins'] ?? 0);
            $totalMins += $mins;
            $rows[] = [
                date('Y-m-d H:i', strtotime((string) $r['entry_time'])),
                $r['exit_time'] ? date('Y-m-d H:i', strtotime((string) $r['exit_time'])) : 'Currently inside',
                formatDuration($mins),
                (string) $r['entry_method'],
                $r['exit_method'] ? (string) $r['exit_method'] : '-',
                $r['status'] === 'OPEN' ? 'Inside' : 'Completed',
            ];
        }

        return [
            'type'     => 'student',
            'title'    => 'Individual Student Access History',
            'subtitle' => $student['full_name'] . ' (' . $student['student_number'] . ') | ' . $student['programme'] . ' | ' . $rangeNote,
            'columns'  => ['Entry Time', 'Exit Time', 'Duration', 'Entry Method', 'Exit Method', 'Status'],
            'rows'     => $rows,
            'summary'  => [
                'Account status' => (string) $student['status'],
                'Total visits'   => (string) count($records),
                'Total time'     => formatDuration($totalMins),
            ],
            'chart'    => null,
            'student'  => $student,
            'filename' => 'lams_student_' . preg_replace('/[^A-Z0-9_-]/', '_', (string) $student['student_number']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCurrentlyInsideReport(string $studentNumber): array
    {
        $occ = $this->settings->occupancy();
        $where = ["ase.status = 'OPEN'"];
        $bind = [];
        if ($studentNumber !== '') {
            $where[] = 'UPPER(s.student_number) LIKE :sn';
            $bind[':sn'] = '%' . $studentNumber . '%';
        }

        $stmt = $this->pdo->prepare(
            'SELECT s.student_number, s.full_name, s.programme, s.department, s.academic_year,
                    ase.entry_time, ase.entry_method,
                    TIMESTAMPDIFF(MINUTE, ase.entry_time, NOW()) AS mins
             FROM access_sessions ase
             INNER JOIN students s ON s.id = ase.student_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY ase.entry_time ASC'
        );
        $stmt->execute($bind);
        $records = $stmt->fetchAll();

        $rows = [];
        foreach ($records as $r) {
            $rows[] = [
                (string) $r['student_number'],
                (string) $r['full_name'],
                (string) $r['programme'],
                (string) $r['academic_year'],
                date('Y-m-d H:i', strtotime((string) $r['entry_time'])),
                formatDuration((int) ($r['mins'] ?? 0)),
                (string) $r['entry_method'],
            ];
        }

        return [
            'type'     => 'inside',
            'title'    => 'Students Currently Inside Library',
            'subtitle' => 'Snapshot at ' . date('d M Y H:i') . ($studentNumber !== '' ? " | Student filter: {$studentNumber}" : ''),
            'columns'  => ['Student No.', 'Full Name', 'Programme', 'Year', 'Entry Time', 'Elapsed', 'Method'],
            'rows'     => $rows,
            'summary'  => [
                'Students inside'  => (string) $occ['students_inside'],
                'Capacity'         => (string) $occ['capacity'],
                'Available spaces' => (string) $occ['available_spaces'],
                'Occupancy'        => $occ['percentage'] . '%',
            ],
            'chart'    => null,
            'student'  => null,
            'filename' => 'lams_currently_inside_' . date('Y-m-d_Hi'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeniedReport(string $startDate, string $endDate, string $studentNumber): array
    {
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $where = ["al.decision = 'DENIED'", 'al.logged_at BETWEEN :s AND :e'];
        $bind = [':s' => $startDate . ' 00:00:00', ':e' => $endDate . ' 23:59:59'];
        if ($studentNumber !== '') {
            $where[] = '(UPPER(s.student_number) LIKE :sn1 OR UPPER(al.identifier_submitted) LIKE :sn2)';
            $bind[':sn1'] = '%' . $studentNumber . '%';
            $bind[':sn2'] = '%' . $studentNumber . '%';
        }

        $stmt = $this->pdo->prepare(
            'SELECT al.logged_at, al.identifier_submitted, al.action_type, al.method, al.reason,
                    s.student_number, s.full_name, u.full_name AS staff_name
             FROM access_logs al
             LEFT JOIN students s ON s.id = al.student_id
             LEFT JOIN users u ON u.id = al.processed_by
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY al.logged_at DESC
             LIMIT 1000'
        );
        $stmt->execute($bind);
        $records = $stmt->fetchAll();

        $rows = [];
        $unknown = 0;
        foreach ($records as $r) {
            if (empty($r['student_number'])) {
                $unknown++;
            }
            $rows[] = [
                date('Y-m-d H:i', strtotime((string) $r['logged_at'])),
                (string) ($r['student_number'] ?? $r['identifier_submitted']),
                (string) ($r['full_name'] ?? 'Unregistered ID'),
                (string) $r['action_type'],
                (string) $r['method'],
                (string) $r['reason'],
                (string) ($r['staff_name'] ?? 'System'),
            ];
        }

        return [
            'type'     => 'denied',
            'title'    => 'Denied Access Attempts Report',
            'subtitle' => 'Period: ' . date('d M Y', strtotime($startDate)) . ' to ' . date('d M Y', strtotime($endDate))
                . ($studentNumber !== '' ? " | Filter: {$studentNumber}" : ''),
            'columns'  => ['Timestamp', 'Identifier', 'Student Name', 'Action', 'Method', 'Reason', 'Staff'],
            'rows'     => $rows,
            'summary'  => [
                'Total denied'    => (string) count($records),
                'Unregistered ID' => (string) $unknown,
                'Registered ID'   => (string) (count($records) - $unknown),
            ],
            'chart'    => null,
            'student'  => null,
            'filename' => 'lams_denied_access_' . $startDate . '_to_' . $endDate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVisitorReport(string $startDate, string $endDate, string $query): array
    {
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $where = ['v.entry_time BETWEEN :s AND :e'];
        $bind = [':s' => $startDate . ' 00:00:00', ':e' => $endDate . ' 23:59:59'];
        if ($query !== '') {
            $like = '%' . $query . '%';
            $where[] = '(v.full_name LIKE :q1 OR v.id_number LIKE :q2 OR v.organization LIKE :q3)';
            $bind[':q1'] = $like;
            $bind[':q2'] = $like;
            $bind[':q3'] = $like;
        }

        $stmt = $this->pdo->prepare(
            'SELECT v.*,
                    CASE WHEN v.exit_time IS NULL
                         THEN TIMESTAMPDIFF(MINUTE, v.entry_time, NOW())
                         ELSE TIMESTAMPDIFF(MINUTE, v.entry_time, v.exit_time)
                    END AS mins
             FROM visitors v
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY v.entry_time DESC
             LIMIT 1000'
        );
        $stmt->execute($bind);
        $records = $stmt->fetchAll();

        $rows = [];
        $stillInside = 0;
        foreach ($records as $r) {
            if ($r['exit_time'] === null) {
                $stillInside++;
            }
            $rows[] = [
                (string) $r['full_name'],
                (string) $r['id_number'],
                (string) $r['organization'],
                (string) $r['purpose'],
                (string) $r['authorized_by'],
                date('Y-m-d H:i', strtotime((string) $r['entry_time'])),
                $r['exit_time'] ? date('Y-m-d H:i', strtotime((string) $r['exit_time'])) : 'Inside',
                formatDuration((int) ($r['mins'] ?? 0)),
            ];
        }

        return [
            'type'     => 'visitors',
            'title'    => 'Visitor Attendance Report',
            'subtitle' => 'Period: ' . date('d M Y', strtotime($startDate)) . ' to ' . date('d M Y', strtotime($endDate))
                . ($query !== '' ? " | Filter: {$query}" : ''),
            'columns'  => ['Visitor Name', 'ID Number', 'Organisation', 'Purpose', 'Authorised By', 'Entry Time', 'Exit Time', 'Duration'],
            'rows'     => $rows,
            'summary'  => [
                'Total visitors' => (string) count($records),
                'Still inside'   => (string) $stillInside,
                'Signed out'     => (string) (count($records) - $stillInside),
            ],
            'chart'    => null,
            'student'  => null,
            'filename' => 'lams_visitor_attendance_' . $startDate . '_to_' . $endDate,
        ];
    }

    public static function safeDate(?string $input, string $fallback): string
    {
        return self::optionalDate($input) ?? $fallback;
    }

    public static function optionalDate(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $trimmed = trim($input);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $trimmed);
        return ($dt && $dt->format('Y-m-d') === $trimmed) ? $trimmed : null;
    }

    public static function safeMonth(?string $input, string $fallback): string
    {
        if ($input === null) {
            return $fallback;
        }
        $trimmed = trim($input);
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $trimmed) === 1 ? $trimmed : $fallback;
    }
}
