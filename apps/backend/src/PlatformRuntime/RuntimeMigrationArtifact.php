<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

use App\Shared\Database\MigrationTimeline;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/** Migration boundary executed inside the immutable target runtime image. */
final readonly class RuntimeMigrationArtifact
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function validateHistory(string $directory = '/app/migrations/sql'): array
    {
        $files = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        $available = array_map('basename', $files);
        sort($available, SORT_STRING);
        if ($available === []) {
            throw new DomainException('Migration artifact is empty.');
        }
        $table = $this->db->createCommand("SELECT to_regclass('public.platform_migrations')")->queryScalar();
        if ($table === false || $table === null) {
            return $available;
        }
        $applied = $this->db->createCommand('SELECT migration_name FROM public.platform_migrations ORDER BY migration_name')->queryColumn();
        foreach ($applied as $name) {
            if (!is_string($name) || !in_array($name, $available, true)) {
                throw new DomainException('Applied migration is absent from target artifact.');
            }
        }
        return $available;
    }

    public function apply(bool $education = false): void
    {
        if (!$this->db instanceof PdoConnectionInterface) {
            throw new DomainException('Runtime migrations require the PostgreSQL PDO adapter.');
        }
        (new MigrationTimeline($this->db->getActivePdo(), dirname(__DIR__, 2) . '/migrations'))->apply($education);
    }
}
