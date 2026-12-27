<?php

declare(strict_types=1);

namespace App\Core\Settings\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\PlatformRuntime\InstallationAccess;
use Yiisoft\RequestProvider\RequestNotSetException;
use Yiisoft\RequestProvider\RequestProviderInterface;

final readonly class OptionalFeatureAccess
{
    public function __construct(
        private InstallationAccess $installation,
        private FeatureFlagService $flags,
        private RequestProviderInterface $requests,
    ) {}

    public function allows(string $code, string $organizationId, ?string $accountId = null): bool
    {
        if (!$this->installation->allows('feature.' . $code)) {
            return false;
        }
        if ($accountId === null) {
            try {
                $actor = $this->requests->get()->getAttribute(AuthenticatedIdentity::ATTRIBUTE);
                $accountId = $actor instanceof AuthenticatedIdentity ? $actor->accountId : null;
            } catch (RequestNotSetException) {
                // No user override for scheduled or organization-wide operations.
            }
        }

        return $this->flags->allowsWhenConfigured($code, $accountId, $organizationId);
    }
}
