<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Core\Privacy\Application\ModulePersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Export activity metadata without exposing payloads, other recipients or replay credentials. */
final readonly class RealtimePrivacyContributor implements ModulePersonalDataContributor
{
    public function __construct(private ConnectionInterface $db, private RealtimeRetention $inventory) {}

    public function isInstalled(): bool
    {
        return $this->inventory->installed();
    }

    public function code(): string
    {
        return 'realtime.export';
    }

    public function categories(): array
    {
        return [$this->inventory->category()];
    }

    public function collect(PersonalDataExportContext $context): PersonalDataSection
    {
        $params = $this->inventory->bindings($context->subjectPersonId);
        /** @var list<array<string,mixed>> $records */
        $records = $this->db->createCommand(
            'SELECT organization_id::text AS "organizationId", event_type AS "eventType", count(*) AS total,
                min(created_at)::text AS "firstAt", max(created_at)::text AS "lastAt"'
            . RealtimeRetention::events() . ' GROUP BY organization_id, event_type ORDER BY 1, 2',
            $params,
        )->queryAll();
        /** @var list<array<string,mixed>> $connections */
        $connections = $this->db->createCommand(
            'SELECT organization_id::text AS "organizationId", status, count(*) AS total,
                min(connected_at)::text AS "firstAt", max(last_seen_at)::text AS "lastAt"'
            . RealtimeRetention::CONNECTIONS . ' GROUP BY organization_id, status ORDER BY 1, 2',
            $params,
        )->queryAll();
        return new PersonalDataSection($this->code(), $this->categories(), [...$records, ...$connections]);
    }
}
