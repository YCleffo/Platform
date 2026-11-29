<?php

declare(strict_types=1);

use App\Shared\Database\MigrationTimeline;

require dirname(__DIR__) . '/src/Shared/Database/MigrationTimeline.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    $host = getenv('DB_HOST') ?: getenv('PGHOST') ?: 'postgres';
    $port = (int) (getenv('DB_PORT') ?: getenv('PGPORT') ?: 5432);
    $database = getenv('DB_NAME') ?: getenv('POSTGRES_DB');
    $user = getenv('DB_USER') ?: getenv('POSTGRES_USER');
    $password = getenv('DB_PASSWORD') ?: getenv('POSTGRES_PASSWORD');
    $passwordFile = getenv('DB_PASSWORD_FILE') ?: getenv('POSTGRES_PASSWORD_FILE');
    if ($passwordFile !== false) {
        if ($passwordFile !== '/run/provisioning-secrets/db_password' || !is_readable($passwordFile)) {
            throw new RuntimeException('Migration password file is unavailable.');
        }
        $value = file_get_contents($passwordFile);
        $password = $value === false ? false : trim($value);
    }
    if (!is_string($database) || !preg_match('/\A[a-zA-Z0-9_]+\z/', $database)
        || !is_string($user) || $user === '' || !is_string($password) || $password === '') {
        throw new RuntimeException('Migration database credentials are incomplete.');
    }

    $dsn = "pgsql:host=$host;port=$port;dbname=$database;connect_timeout=3";
    $deadline = hrtime(true) + 30_000_000_000;
    while (true) {
        try {
            $db = new PDO($dsn, $user, $password);
            break;
        } catch (PDOException $error) {
            // A deployment can start the migrator before PostgreSQL accepts connections.
            if (($error->errorInfo[0] ?? null) !== '08006' || hrtime(true) >= $deadline) {
                throw $error;
            }
            sleep(1);
        }
    }
    (new MigrationTimeline($db, dirname(__DIR__) . '/migrations'))->apply(getenv('EDUCATION_ENABLED') === '1');
    fwrite(STDOUT, "Database migrations applied.\n");
} catch (Throwable $error) {
    // PDO diagnostics may contain private record values or connection details.
    $location = preg_match('/\AMigration failed: [a-z_]+\/[a-zA-Z0-9_.-]+\.sql\z/', $error->getMessage())
        ? $error->getMessage()
        : 'Database migration failed';
    $cause = $error->getPrevious() ?? $error;
    $state = $cause instanceof PDOException ? ' (SQLSTATE ' . $cause->getCode() . ')' : '';
    fwrite(STDERR, $location . $state . "\n");
    exit(1);
}
