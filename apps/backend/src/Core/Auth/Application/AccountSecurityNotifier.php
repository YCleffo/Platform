<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Communication\Application\EmailService;
use App\Core\Communication\Application\QueueEmailCommand;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Notification\Application\NotificationPreferenceResolver;
use App\Core\Organization\Application\OrganizationRepository;
use App\Notifications\Application\NotificationsService;

final readonly class AccountSecurityNotifier
{
    public function __construct(
        private IdentifierRepository $identifiers,
        private EmailService $email,
        private AccountSecurityRepository $accounts,
        private SupportedLocales $supportedLocales,
        private NotificationPreferenceResolver $preferences,
        private ?NotificationsService $inbox = null,
        private ?OrganizationRepository $organizations = null,
    ) {}

    public function notify(string $accountId, string $templateCode, ?string $locale = null): void
    {
        if (!$this->preferences->allows($accountId, 'security', 'email')) {
            throw new \LogicException('Security email policy must not be disabled by account preferences.');
        }
        $state = $this->accounts->findSecurityState($accountId);
        $personId = $state?->personId;
        if ($this->inbox !== null && $this->organizations !== null && $personId !== null) {
            foreach ($this->organizations->listFor($personId) as $organization) {
                $this->inbox->notify(
                    organizationId: $organization->id,
                    personId: $personId,
                    category: 'security',
                    kind: 'core_account_security_changed',
                    title: 'Account security updated',
                    resourcePath: '/admin/security',
                    priority: 'high',
                    accountId: $accountId,
                );
            }
        }
        $target = $this->identifiers->findRecoveryEmailByAccount($accountId);
        if ($target === null) {
            return;
        }
        $accountLocale = $state?->locale;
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
}
