<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/**
 * Core's account projection for authorized data exports and erasure.
 * Resolve links in the same statement as the resource, including archived and disabled accounts.
 */
final readonly class SubjectAccountScope
{
    /** @var array{':subject':string} */
    public array $params;

    public string $sql;

    public function __construct(string $subjectPersonId)
    {
        $this->params = [':subject' => $subjectPersonId];
        $this->sql = 'SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid)';
    }
}
