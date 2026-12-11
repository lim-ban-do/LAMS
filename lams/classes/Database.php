<?php
declare(strict_types=1);

/**
 * Database
 * Reusable singleton PDO connector configured with strict prepared statements.
 */
class Database
{
    private static ?PDO $instance = null;

    private function __construct()
    {
    }

    /**
     * @param array{host:string,port:string,name:string,user:string,pass:string,charset:string} $dbConfig
     */
    public static function connect(array $dbConfig): PDO
    {
        if (self::$instance instanceof PDO) {
            return self::$instance;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $dbConfig['host'],
            $dbConfig['port'],
            $dbConfig['name'],
            $dbConfig['charset']
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        self::$instance = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], $options);
        return self::$instance;
    }

    /**
     * Synchronizes the MySQL/MariaDB session timezone offset with PHP's active timezone
     * so NOW() and CURRENT_TIMESTAMP stay aligned with operating-hour validation.
     */
    public static function syncTimezone(PDO $pdo, string $timezoneName): void
    {
        try {
            $tz = new DateTimeZone($timezoneName);
            $now = new DateTimeImmutable('now', $tz);
            $offsetSeconds = $now->getOffset();
            $sign = $offsetSeconds >= 0 ? '+' : '-';
            $abs = abs($offsetSeconds);
            $hours = intdiv($abs, 3600);
            $minutes = intdiv($abs % 3600, 60);
            $offset = sprintf('%s%02d:%02d', $sign, $hours, $minutes);

            $stmt = $pdo->prepare('SET time_zone = :tz_offset');
            $stmt->execute([':tz_offset' => $offset]);
        } catch (Throwable $e) {
            // Keep default database timezone if offset sync cannot be applied.
        }
    }
}
