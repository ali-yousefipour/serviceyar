<?php

declare(strict_types=1);

namespace ServiceYar\Database;

use PDO;
use RuntimeException;

final class Connection
{
    private static ?PDO $pdo = null;

    public static function get(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = (string) config('DB_HOST', 'localhost');
        $port = (string) config('DB_PORT', '3306');
        $database = (string) config('DB_DATABASE', 'challi_ali');
        $username = (string) config('DB_USERNAME', $database);
        $password = (string) config('DB_PASSWORD', '');

        try {
            self::$pdo = new PDO(
                "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
        } catch (\PDOException $e) {
            // Keep credentials and DSN out of logs and public API responses.
            $errorInfo = is_array($e->errorInfo ?? null) ? $e->errorInfo : [];
            $sqlState = (string) ($errorInfo[0] ?? $e->getCode() ?? 'unknown');
            $driverCode = isset($errorInfo[1]) ? (string) $errorInfo[1] : 'unknown';
            // No DSN, credentials, query, driver message or arguments in logs.
            $line=sprintf("[%s][ServiceYar][DB_CONNECT] sqlstate=%s driver_code=%s\n",date('c'),
                preg_replace('/[^A-Za-z0-9_-]/','?', $sqlState)??'unknown',
                preg_replace('/[^0-9]/','?', $driverCode)??'unknown');

            // The deployment creates /public_html/storage. Write the diagnostic
            // there because shared hosts may not expose PHP's configured error log
            // over FTP. The root .htaccess denies HTTP access to /storage.
            $storageLog = dirname(__DIR__, 3) . '/storage/serviceyar-error.log';
            $written = @file_put_contents($storageLog, $line, FILE_APPEND | LOCK_EX);
            if ($written === false) {
                error_log(trim($line));
            }

            throw new RuntimeException('Database connection failed.', 0, $e);
        }

        \ServiceYar\Monitoring\AuditContext::attach(self::$pdo);
        return self::$pdo;
    }
}
