<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface PaymentAttemptLookup
{
    /** @return array{ids:list<string>, cursor:?string} */
    public function lookupAttempts(ProviderAccount $account, string $attemptId, \DateTimeImmutable $createdAt, ?string $cursor): array;
}
