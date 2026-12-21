<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthIdentifierNormalizer;
use App\Core\Auth\Application\IdentifierRepository;
use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Messaging\Application\OutboxEvent;
use InvalidArgumentException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationEmailGuard implements ProductNotificationEmailGuard
{
    public function __construct(
        private ConnectionInterface $db,
        private BillingNotificationRecipientPolicy $billing,
        private IdentifierRepository $identifiers,
        private AuthIdentifierNormalizer $normalizer,
        private NotificationAccess $access,
    ) {}

    public function allowed(OutboxEvent $event, string $recipient): bool
    {
        if ($event->aggregateType !== 'notification' || !is_string($event->aggregateId)
            || !BillingNotificationBinding::isUuid($event->aggregateId) || !$this->access->availability->enabled()) {
            return false;
        }
        $row = $this->db->createCommand(<<<'SQL'
            SELECT category, organization_id::text AS org, account_id::text AS account, person_id::text AS person,
                   parent_student_id::text AS student, payload->>'billingBindingId' AS binding
            FROM notifications.items WHERE id = CAST(:id AS uuid) AND archived_at IS NULL
            SQL, [':id' => $event->aggregateId])->queryOne();
        if (!is_array($row) || !NotificationTypeRegistry::allowsProductEmail((string) $row['category'])) {
            return false;
        }

        try {
            $address = $this->normalizer->normalize('email', $recipient);
        } catch (InvalidArgumentException) {
            return false;
        }
        $identifier = $this->identifiers->findByNormalized('email', $address);
        if ($identifier === null || $identifier->verifiedAt === null || $identifier->value !== $recipient
            || ($row['account'] !== null && $row['account'] !== $identifier->accountId)) {
            return false;
        }
        if ($row['category'] === 'billing') {
            return is_string($row['account'])
                && $this->billing->noticeAllowed($row['binding'], (string) $row['org'], $row['account'], (string) $row['person']);
        }

        return $this->access->canDeliverStored(
            (string) $row['org'],
            $identifier->accountId,
            (string) $row['person'],
            $event->aggregateId,
            is_string($row['student']) ? $row['student'] : null,
        );
    }
}
