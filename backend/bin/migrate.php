<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use ServiceYar\Database\Connection;

$pdo = Connection::get();
$directory = dirname(__DIR__, 2) . '/database/migrations';

$files = array_merge(glob($directory . '/*.sql') ?: [], glob($directory . '/*.php') ?: []);
sort($files, SORT_STRING);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS migrations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        migration VARCHAR(255) NOT NULL UNIQUE,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$applied = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
$applied = array_fill_keys($applied, true);

foreach ($files as $file) {
    $name = basename($file);

    if (isset($applied[$name])) {
        echo "SKIP  {$name}\n";
        continue;
    }

    $sql = file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException("Cannot read migration: {$name}");
    }

    echo "APPLY {$name}\n";

    try {
        // MySQL commits DDL implicitly. Only mark a migration after every
        // statement succeeds; wrapping DDL in a PDO transaction is misleading.
        if (pathinfo($file, PATHINFO_EXTENSION) === 'php') {
            $migration = require $file;
            if (!is_callable($migration)) throw new RuntimeException('Invalid PHP migration: '.$name);
            $migration($pdo);
        } else {
            $pdo->exec($sql);
        }
        $statement = $pdo->prepare('INSERT INTO migrations (migration) VALUES (:migration)');
        $statement->execute(['migration' => $name]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "FAILED {$name}: {$e->getMessage()}\n");
        // A disposable integration database can expose the latest InnoDB FK
        // diagnostic without ever logging production schema or row contents.
        if (getenv('SERVICEYAR_TEST_DATABASE') === '1') {
            try {
                foreach ($pdo->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC) as $warning) {
                    fwrite(STDERR, 'MYSQL WARNING: '.implode(' | ', array_map('strval', $warning))."\n");
                }
            } catch (Throwable) {
                // Preserve the migration failure if warning diagnostics are unavailable.
            }
            try {
                $status = $pdo->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC);
                $detail = $status['Status'] ?? null;
                if (is_string($detail)) {
                    $at = stripos($detail, 'LATEST FOREIGN KEY ERROR');
                    if ($at !== false) fwrite(STDERR, substr($detail, $at, 2500)."\n");
                }
            } catch (Throwable) {
                // Preserve the migration failure if the server does not expose this diagnostic.
            }
            if ($name === '0210_mobile_tracking_foundation.sql' && is_string($sql)) {
                $diagnosticSql = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql) ?? $sql;
                foreach (array_filter(array_map('trim', explode(';', $diagnosticSql))) as $statement) {
                    try {
                        $pdo->exec($statement);
                    } catch (Throwable $statementError) {
                        fwrite(STDERR, 'FAILED STATEMENT: '.substr(preg_replace('/\s+/', ' ', $statement) ?? '', 0, 360)."\n");
                        fwrite(STDERR, 'STATEMENT ERROR: '.$statementError->getMessage()."\n");
                        if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS mobile_tracking_sessions')) {
                            foreach (['agencies', 'services', 'drivers', 'users'] as $parent) {
                                $parentInfo = $pdo->prepare('SELECT t.ENGINE,c.COLUMN_TYPE,c.COLUMN_KEY FROM information_schema.TABLES t JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME AND c.COLUMN_NAME=\'id\' WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=?');
                                $parentInfo->execute([$parent]);
                                $row = $parentInfo->fetch(PDO::FETCH_ASSOC);
                                fwrite(STDERR, 'PARENT SCHEMA '.$parent.': '.($row ? implode(' | ', array_map('strval', $row)) : 'missing')."\n");
                            }
                            $withoutForeignKeys = preg_replace('/,\s*CONSTRAINT\s+fk_mobile_tracking_[a-z_]+\s+FOREIGN KEY\s*\([^)]*\)\s+REFERENCES\s+[a-z_]+\s*\([^)]*\)\s+ON DELETE (?:CASCADE|RESTRICT|SET NULL)/i', '', $statement) ?? $statement;
                            $withoutForeignKeys = preg_replace('/,\s*\)$/', ')', trim($withoutForeignKeys)) ?? $withoutForeignKeys;
                            try {
                                $pdo->exec($withoutForeignKeys);
                                preg_match_all('/CONSTRAINT\s+fk_mobile_tracking_[a-z_]+\s+FOREIGN KEY\([^)]*\)\s+REFERENCES\s+[a-z_]+\([^)]*\)\s+ON DELETE (?:CASCADE|RESTRICT|SET NULL)/i', $statement, $constraints);
                                foreach ($constraints[0] ?? [] as $constraint) {
                                    try {
                                        $pdo->exec('ALTER TABLE mobile_tracking_sessions ADD '.$constraint);
                                        fwrite(STDERR, 'FK DIAGNOSTIC OK: '.substr($constraint, 0, 180)."\n");
                                    } catch (Throwable $foreignKeyError) {
                                        fwrite(STDERR, 'FK DIAGNOSTIC FAILED: '.substr($constraint, 0, 180).' | '.$foreignKeyError->getMessage()."\n");
                                    }
                                }
                            } catch (Throwable $diagnosticError) {
                                fwrite(STDERR, 'FK DIAGNOSTIC TABLE CREATE FAILED: '.$diagnosticError->getMessage()."\n");
                            }
                        }
                        try {
                            foreach ($pdo->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC) as $warning) {
                                fwrite(STDERR, implode(' | ', array_map('strval', $warning))."\n");
                            }
                        } catch (Throwable) {
                            // Keep the original migration failure if warnings are unavailable.
                        }
                        break;
                    }
                }
            }
        }
        exit(1);
    }
}

echo "Migration complete.\n";
