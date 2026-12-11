<?php
declare(strict_types=1);

/**
 * SettingsService
 * Manages the single university library configuration, operating hours checks, and live occupancy.
 */
class SettingsService
{
    private PDO $pdo;
    private ?array $cached = null;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(bool $fresh = false): array
    {
        if ($this->cached !== null && !$fresh) {
            return $this->cached;
        }

        $stmt = $this->pdo->query('SELECT * FROM library_settings WHERE id = 1 LIMIT 1');
        $row = $stmt->fetch();

        if (!$row) {
            $this->pdo->exec(
                "INSERT IGNORE INTO library_settings (id, institution_name, library_name, max_capacity)
                 VALUES (1, 'Alderbrook University', 'Main University Library', 300)"
            );
            $row = $this->pdo->query('SELECT * FROM library_settings WHERE id = 1 LIMIT 1')->fetch();
        }

        $this->cached = [
            'id'                        => 1,
            'institution_name'          => (string) ($row['institution_name'] ?? 'Alderbrook University'),
            'library_name'              => (string) ($row['library_name'] ?? 'Main University Library'),
            'max_capacity'              => max(1, (int) ($row['max_capacity'] ?? 300)),
            'open_time'                 => (string) ($row['open_time'] ?? '07:30:00'),
            'close_time'                => (string) ($row['close_time'] ?? '22:00:00'),
            'is_open_weekends'          => (int) ($row['is_open_weekends'] ?? 1),
            'weekend_open_time'         => (string) ($row['weekend_open_time'] ?? '09:00:00'),
            'weekend_close_time'        => (string) ($row['weekend_close_time'] ?? '18:00:00'),
            'allow_entry_outside_hours' => (int) ($row['allow_entry_outside_hours'] ?? 0),
            'enforce_capacity'          => (int) ($row['enforce_capacity'] ?? 1),
            'scan_cooldown_seconds'     => max(0, (int) ($row['scan_cooldown_seconds'] ?? 10)),
            'timezone'                  => (string) ($row['timezone'] ?? 'UTC'),
            'updated_at'                => (string) ($row['updated_at'] ?? ''),
        ];

        return $this->cached;
    }

    /**
     * @return array<string, mixed>
     */
    public function update(array $data, int $adminUserId): array
    {
        $institutionName = trim((string) ($data['institution_name'] ?? ''));
        $libraryName = trim((string) ($data['library_name'] ?? ''));
        $maxCapacity = (int) ($data['max_capacity'] ?? 0);
        $openTime = self::normalizeTime((string) ($data['open_time'] ?? '07:30'));
        $closeTime = self::normalizeTime((string) ($data['close_time'] ?? '22:00'));
        $isOpenWeekends = !empty($data['is_open_weekends']) ? 1 : 0;
        $weekendOpen = self::normalizeTime((string) ($data['weekend_open_time'] ?? '09:00'));
        $weekendClose = self::normalizeTime((string) ($data['weekend_close_time'] ?? '18:00'));
        $allowOutside = !empty($data['allow_entry_outside_hours']) ? 1 : 0;
        $enforceCapacity = !empty($data['enforce_capacity']) ? 1 : 0;
        $cooldown = max(0, min(300, (int) ($data['scan_cooldown_seconds'] ?? 10)));
        $timezone = trim((string) ($data['timezone'] ?? 'UTC'));

        if ($institutionName === '' || $libraryName === '') {
            throw new InvalidArgumentException('Institution name and library name are required.');
        }

        if ($maxCapacity < 1 || $maxCapacity > 50000) {
            throw new InvalidArgumentException('Maximum capacity must be between 1 and 50,000.');
        }

        if ($openTime === null || $closeTime === null || $openTime >= $closeTime) {
            throw new InvalidArgumentException('Weekday closing time must be later than opening time.');
        }

        if ($isOpenWeekends === 1 && ($weekendOpen === null || $weekendClose === null || $weekendOpen >= $weekendClose)) {
            throw new InvalidArgumentException('Weekend closing time must be later than weekend opening time.');
        }

        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Select a valid timezone.');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE library_settings
             SET institution_name = :institution_name,
                 library_name = :library_name,
                 max_capacity = :max_capacity,
                 open_time = :open_time,
                 close_time = :close_time,
                 is_open_weekends = :is_open_weekends,
                 weekend_open_time = :weekend_open_time,
                 weekend_close_time = :weekend_close_time,
                 allow_entry_outside_hours = :allow_outside,
                 enforce_capacity = :enforce_capacity,
                 scan_cooldown_seconds = :cooldown,
                 timezone = :timezone,
                 updated_by = :updated_by
             WHERE id = 1'
        );
        $stmt->execute([
            ':institution_name'   => substr($institutionName, 0, 150),
            ':library_name'       => substr($libraryName, 0, 150),
            ':max_capacity'       => $maxCapacity,
            ':open_time'          => $openTime,
            ':close_time'         => $closeTime,
            ':is_open_weekends'   => $isOpenWeekends,
            ':weekend_open_time'  => $weekendOpen ?? '09:00:00',
            ':weekend_close_time' => $weekendClose ?? '18:00:00',
            ':allow_outside'      => $allowOutside,
            ':enforce_capacity'   => $enforceCapacity,
            ':cooldown'           => $cooldown,
            ':timezone'           => $timezone,
            ':updated_by'         => $adminUserId,
        ]);

        date_default_timezone_set($timezone);
        Database::syncTimezone($this->pdo, $timezone);
        return $this->get(true);
    }

    /**
     * Evaluates whether the library is currently within scheduled operating hours.
     *
     * @return array{is_open:bool,is_weekend:bool,open_label:string,close_label:string,summary:string,day_name:string}
     */
    public function operatingStatus(?array $settings = null): array
    {
        $s = $settings ?? $this->get();
        $now = new DateTimeImmutable('now');
        $dayOfWeek = (int) $now->format('N'); // 6 = Saturday, 7 = Sunday
        $isWeekend = $dayOfWeek >= 6;
        $dayName = $now->format('l');

        if ($isWeekend && (int) $s['is_open_weekends'] !== 1) {
            return [
                'is_open'     => false,
                'is_weekend'  => true,
                'open_label'  => 'Closed',
                'close_label' => 'Closed',
                'summary'     => "Closed on {$dayName}s (Weekday hours " . self::formatClock($s['open_time']) . ' - ' . self::formatClock($s['close_time']) . ')',
                'day_name'    => $dayName,
            ];
        }

        $openStr = $isWeekend ? (string) $s['weekend_open_time'] : (string) $s['open_time'];
        $closeStr = $isWeekend ? (string) $s['weekend_close_time'] : (string) $s['close_time'];
        $currentTime = $now->format('H:i:s');
        $isOpen = ($currentTime >= $openStr && $currentTime <= $closeStr);

        $openLabel = self::formatClock($openStr);
        $closeLabel = self::formatClock($closeStr);

        return [
            'is_open'     => $isOpen,
            'is_weekend'  => $isWeekend,
            'open_label'  => $openLabel,
            'close_label' => $closeLabel,
            'summary'     => $isOpen
                ? "Open today until {$closeLabel}"
                : "Closed (Hours today: {$openLabel} - {$closeLabel})",
            'day_name'    => $dayName,
        ];
    }

    /**
     * Computes live student occupancy and active visitors strictly from database tables.
     *
     * @return array{capacity:int,students_inside:int,available_spaces:int,percentage:float,is_full:bool,level:string,level_label:string,visitors_inside:int,operating:array<string,mixed>}
     */
    public function occupancy(?array $settings = null): array
    {
        $s = $settings ?? $this->get();
        $capacity = max(1, (int) $s['max_capacity']);

        $studentsInside = (int) $this->pdo->query("SELECT COUNT(*) FROM access_sessions WHERE status = 'OPEN'")->fetchColumn();
        $visitorsInside = (int) $this->pdo->query('SELECT COUNT(*) FROM visitors WHERE exit_time IS NULL')->fetchColumn();

        $available = max(0, $capacity - $studentsInside);
        $percentage = round(min(100, ($studentsInside / $capacity) * 100), 1);
        $isFull = $studentsInside >= $capacity;

        if ($isFull) {
            $level = 'danger';
            $levelLabel = 'At capacity';
        } elseif ($percentage >= 80.0) {
            $level = 'warning';
            $levelLabel = 'Near capacity';
        } else {
            $level = 'info';
            $levelLabel = 'Normal';
        }

        return [
            'capacity'         => $capacity,
            'students_inside'  => $studentsInside,
            'available_spaces' => $available,
            'percentage'       => $percentage,
            'is_full'          => $isFull,
            'level'            => $level,
            'level_label'      => $levelLabel,
            'visitors_inside'  => $visitorsInside,
            'operating'        => $this->operatingStatus($s),
        ];
    }

    public static function formatClock(string $timeStr): string
    {
        $dt = DateTimeImmutable::createFromFormat('H:i:s', strlen($timeStr) === 5 ? $timeStr . ':00' : $timeStr);
        return $dt ? $dt->format('H:i') : $timeStr;
    }

    private static function normalizeTime(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m) !== 1) {
            return null;
        }
        $seconds = $m[3] ?? '00';
        return $m[1] . ':' . $m[2] . ':' . $seconds;
    }
}
