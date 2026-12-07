<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Communication\Application\EmailService;
use App\Core\Communication\Application\QueueEmailCommand;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Notification\Application\NotificationPreferenceResolver;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Notification\Application\SecurityNotificationPort;

final readonly class AccountSecurityNotifier
{
    public function __construct(
        private IdentifierRepository $identifiers,
        private EmailService $email,
        private AccountSecurityRepository $accounts,
        private SupportedLocales $supportedLocales,
        private NotificationPreferenceResolver $preferences,
        private ?SecurityNotificationPort $inbox = null,
        private ?OrganizationRepository $organizations = null,
    ) {}

    public function notify(string $accountId, string $templateCode, ?string $locale = null): void
    {
        if (!$this->preferences->allows($accountId, 'security', 'email')) {
            throw new \LogicException('Security email policy must not be disabled by account preferences.');
        }
        $this->notifyInbox($accountId, $templateCode);
        $target = $this->identifiers->findRecoveryEmailByAccount($accountId);
        if ($target === null) {
            return;
        }
        $accountLocale = $this->accounts->findSecurityState($accountId)?->locale;
        $resolvedLocale = $this->supportedLocales->resolve($locale ?? $accountLocale ?? '')->tag;
        $this->email->queue(new QueueEmailCommand(
            producerModule: 'core.auth',
            recipientAddress: $target->value,
            recipientName: null,
            locale: $resolvedLocale,
            templateCode: $templateCode,
            variables: [],
            aggregateType: 'core.account',
            aggregateId: $accountId,
        ));
    }

    /**
     * Writes only the canonical in-app security notice (used when the caller
     * already queued its own out-of-band transactional email).
     */
    public function notifyInbox(string $accountId, string $templateCode): void
    {
        $state = $this->accounts->findSecurityState($accountId);
        $personId = $state?->personId;
        if ($this->inbox !== null && $this->organizations !== null && $personId !== null) {
            foreach ($this->organizations->listFor($personId) as $organization) {
                $this->inbox->accountSecurityUpdated($accountId, $personId, $organization->id, $templateCode);
            }
        }
    }
}
