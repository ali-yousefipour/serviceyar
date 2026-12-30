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
                $status = $pdo->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_ASSOC);
                $detail = $status['Status'] ?? null;
                if (is_string($detail)) {
                    $at = stripos($detail, 'LATEST FOREIGN KEY ERROR');
                    fwrite(STDERR, $at === false ? substr($detail, -2500) : substr($detail, $at, 2500));
                    fwrite(STDERR, "\n");
                }
            } catch (Throwable) {
                // Preserve the migration failure if the server does not expose this diagnostic.
            }
        }
        exit(1);
    }
}

echo "Migration complete.\n";
