<?php
// Shared read-only database access. Credentials come only from config.php (outside the web root);
// connection and query errors are logged, never echoed to the client.

declare(strict_types=1);

namespace ImmGen\Api;

use PDO;
use PDOException;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $cfg = immgen_config()['db'] ?? [];
            try {
                self::$pdo = new PDO((string) ($cfg['dsn'] ?? ''), $cfg['user'] ?? null, $cfg['password'] ?? null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                error_log('ImmGen API database connection failed: ' . $e->getMessage());
                throw new Problem(503, 'backend-unavailable', 'Cannot reach the ImmGen database.');
            }
        }
        return self::$pdo;
    }

    public static function name(): string
    {
        return self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function rows(string $sql, array $args = [], int $mode = PDO::FETCH_ASSOC): array
    {
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute(array_values($args));
            return $st->fetchAll($mode);
        } catch (PDOException $e) {
            error_log('ImmGen API query failed: ' . $e->getMessage());
            throw new Problem(503, 'backend-unavailable', 'A database query failed.');
        }
    }

    /** Backtick-quote a table or column name taken from server-side constants. */
    public static function col(string $name): string
    {
        if (str_contains($name, '`')) {
            throw new \InvalidArgumentException($name);
        }
        return '`' . $name . '`';
    }
}
