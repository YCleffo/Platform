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

    /** @return array{problems: list<string>, pending: list<string>} */
    public function validateHistory(bool $education = false): array
    {
        return $this->timeline()->validateHistory($education);
    }

    public function apply(bool $education = false): void
    {
        $this->timeline()->apply($education);
    }

    private function timeline(): MigrationTimeline
    {
        if (!$this->db instanceof PdoConnectionInterface) {
            throw new DomainException('Runtime migrations require the PostgreSQL PDO adapter.');
        }
        return new MigrationTimeline($this->db->getActivePdo(), dirname(__DIR__, 2) . '/migrations');
    }
}
