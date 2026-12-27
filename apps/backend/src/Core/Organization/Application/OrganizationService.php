<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

use App\Core\Audit\Application\AuditWriter;
use App\Core\Audit\Application\WriteAuditEventCommand;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class OrganizationService
{
    public function __construct(
        private OrganizationRepository $organizations,
        private AuditWriter $audit,
        private ConnectionInterface $db,
    ) {}

    /** @return list<Organization> */
    public function listFor(?string $personId): array
    {
        return $this->organizations->listFor($personId);
    }

    public function pageFor(?string $personId, OrganizationPageQuery $query): OrganizationPage
    {
        return $this->organizations->pageFor($personId, $query);
    }

    /** @return array{items:list<array<string,string|null>>,pagination:array{limit:int,offset:int,total:int}} */
    public function memberPage(string $organizationId, int $limit, int $offset): array
    {
        $items = [];
        $total = 0;
        foreach ($this->organizations->members($organizationId) as $membership) {
            if ($total >= $offset && count($items) < $limit) {
                $items[] = $membership->toArray();
            }
            ++$total;
        }
        return ['items' => $items, 'pagination' => compact('limit', 'offset', 'total')];
    }

    public function create(string $code, string $name, string $actorAccountId): ?Organization
    {
        return $this->db->transaction(function () use ($code, $name, $actorAccountId): ?Organization {
            $organization = $this->organizations->create($code, $name);
            if ($organization !== null) {
                $this->record(
                    'organization.created',
                    'core.organization',
                    $organization->id,
                    $actorAccountId,
                    ['organizationId' => $organization->id, 'organizationCode' => $organization->code],
                );
            }
            return $organization;
        });
    }

    public function addMember(string $organizationId, string $personId, string $actorAccountId): ?OrganizationMembership
    {
        return $this->db->transaction(function () use ($organizationId, $personId, $actorAccountId): ?OrganizationMembership {
            $membership = $this->organizations->addMember($organizationId, $personId);
            if ($membership !== null) {
                $this->record(
                    'organization_membership.added',
                    'core.organization_membership',
                    $membership->id,
                    $actorAccountId,
                    ['organizationId' => $organizationId, 'personId' => $personId],
                );
            }
            return $membership;
        });
    }

    public function leave(string $organizationId, string $personId, string $actorAccountId): ?OrganizationMembership
    {
        return $this->db->transaction(function () use ($organizationId, $personId, $actorAccountId): ?OrganizationMembership {
            $membership = $this->organizations->leave($organizationId, $personId);
            if ($membership !== null) {
                $this->record(
                    'organization_membership.left',
                    'core.organization_membership',
                    $membership->id,
                    $actorAccountId,
                    ['organizationId' => $organizationId, 'personId' => $personId],
                );
            }
            return $membership;
        });
    }

    /** @param array<string, string> $metadata */
    private function record(string $action, string $resourceType, string $resourceId, string $actorAccountId, array $metadata): void
    {
        $this->audit->write(new WriteAuditEventCommand(
            actorType: 'account',
            actorAccountId: $actorAccountId,
            action: $action,
            resourceType: $resourceType,
            resourceId: $resourceId,
            metadata: $metadata,
        ));
    }
}
