<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

final readonly class ControlPrivacyRetentionPolicy
{
    /** Every entry is required for readiness. Only true entries support bounded direct cleanup. */
    private const array DIRECT_CLEANUP = [
        'verification' => true,
        'password_reset' => true,
        'auth_challenge' => true,
        'totp_pending' => true,
        'session' => true,
        'rate_limit' => true,
        'idempotency' => true,
        'outbox' => true,
        'audit' => true,
        'service_credential' => true,
        'invitation' => true,
        'financial_documents' => false,
    ];

    /** @var array<string, int> */
    private array $daysByCategory;

    /** @param array<string, mixed> $daysByCategory */
    public function __construct(array $daysByCategory)
    {
        $validated = [];
        foreach ($daysByCategory as $category => $days) {
            if (!isset(self::DIRECT_CLEANUP[$category]) || !is_int($days) || $days < 1) {
                throw new \InvalidArgumentException('Invalid Control Plane retention policy.');
            }
            $validated[$category] = $days;
        }
        $this->daysByCategory = $validated;
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return array_keys(self::DIRECT_CLEANUP);
    }

    /** @return list<string> */
    public static function cleanupCategories(): array
    {
        return array_keys(self::DIRECT_CLEANUP, true, true);
    }

    public function days(string $category): int
    {
        if (!isset($this->daysByCategory[$category])) {
            throw new \DomainException('Control Plane retention category is not configured: ' . $category);
        }

        return $this->daysByCategory[$category];
    }

    /** @return list<string> */
    public function missingCategories(): array
    {
        return array_values(array_diff(self::categories(), array_keys($this->daysByCategory)));
    }
}
