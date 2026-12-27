<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\MachineCode;
use DateTimeImmutable;
use DomainException;

final readonly class DestructionEvidencePolicy
{
    /** @param array<string, mixed> $configuration */
    public function __construct(private PrivacyDeadlinePolicy $calendar, #[\SensitiveParameter] private array $configuration = []) {}

    public function available(): bool
    {
        $code = $this->configuration['code'] ?? null;
        $duration = $this->configuration['duration'] ?? null;
        $unit = $this->configuration['unit'] ?? null;
        $key = $this->configuration['hmacKey'] ?? null;
        try {
            $minimum = match ($unit) {
                'calendar_days', 'working_days' => 1096,
                'hours' => 26304,
                default => null,
            };
            if (!is_string($code) || !is_int($duration) || $minimum === null
                || $duration < $minimum
                || !in_array($unit, ['calendar_days', 'working_days', 'hours'], true)
                || !is_string($key) || strlen($key) < 32) {
                return false;
            }
            $history = array_key_exists('previousHmacKeys', $this->configuration)
                ? $this->configuration['previousHmacKeys'] : [];
            if (!is_array($history) || !array_is_list($history)) {
                return false;
            }
            $known = [$key];
            foreach ($history as $old) {
                if (!is_string($old) || strlen($old) < 32 || in_array($old, $known, true)) {
                    return false;
                }
                $known[] = $old;
            }
            MachineCode::assert($code);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function code(): string
    {
        return $this->configured()['code'];
    }

    public function retainUntil(DateTimeImmutable $executedAt): DateTimeImmutable
    {
        $configuration = $this->configured();
        $due = $this->calendar->dueAt(
            $configuration['unit'],
            $configuration['duration'],
            $executedAt,
        );
        if ($due < $executedAt->modify('+3 years')) {
            throw new DomainException('Destruction evidence retention is shorter than three years.');
        }
        return $due;
    }

    public function referenceHash(string $resourceType, string $resourceId): string
    {
        $configuration = $this->configured();
        return hash_hmac('sha256', $resourceType . ':' . $resourceId, $configuration['hmacKey']);
    }

    public function referenceKeyId(): string
    {
        return self::keyId($this->configured()['hmacKey']);
    }

    public function matchesReference(string $type, string $id, string $hash, ?string $keyId): bool
    {
        foreach ($this->verificationKeys() as $key) {
            if ($keyId !== null && !hash_equals(self::keyId($key), $keyId)) {
                continue;
            }
            if (hash_equals(hash_hmac('sha256', $type . ':' . $id, $key), $hash)) {
                return true;
            }
        }
        return false;
    }

    private static function keyId(#[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'platform.privacy.evidence-key.v1', $key);
    }

    /** @return non-empty-list<string> */
    private function verificationKeys(): array
    {
        $configuration = $this->configured();
        return [$configuration['hmacKey'], ...($configuration['previousHmacKeys'] ?? [])];
    }

    public function sealJournal(string $installationId, string $payload): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = $this->journalKey($installationId, $this->configured()['hmacKey']);
        return base64_encode($nonce . sodium_crypto_secretbox($payload, $nonce, $key));
    }

    public function openJournal(string $installationId, string $sealed): string
    {
        $bytes = base64_decode($sealed, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($bytes === false || strlen($bytes) <= $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new DomainException('Invalid restore journal.');
        }
        $ciphertext = substr($bytes, $size);
        $nonce = substr($bytes, 0, $size);
        foreach ($this->verificationKeys() as $key) {
            $payload = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->journalKey($installationId, $key));
            if ($payload !== false) {
                return $payload;
            }
        }
        throw new DomainException('Restore journal authentication failed.');
    }

    private function journalKey(string $installationId, #[\SensitiveParameter] string $key): string
    {
        if ($installationId === '') {
            throw new DomainException('Local installation is unavailable.');
        }
        return hash_hkdf(
            'sha256',
            $key,
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            'platform.privacy.erasure-restore.v1:' . $installationId,
        );
    }

    /** @return array{code:string, duration:int, unit:string, hmacKey:string, previousHmacKeys?:list<string>} */
    private function configured(): array
    {
        $this->assertConfigured();
        /** @var array{code:string, duration:int, unit:string, hmacKey:string, previousHmacKeys?:list<string>} $configuration */
        $configuration = $this->configuration;
        return $configuration;
    }

    private function assertConfigured(): void
    {
        if (!$this->available()) {
            throw new DomainException('Destruction evidence retention policy is unavailable.');
        }
    }
}
