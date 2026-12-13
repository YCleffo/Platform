<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Storage\Application\StorageError;
use DateTimeImmutable;

/** A transfer read from storage.transfers, including its original expiry and part geometry. */
final readonly class TransferRecord
{
    public string $id;
    public string $ticketId;
    public string $spaceId;
    public ?string $actorAccountId;
    public ?string $deviceId;
    public string $direction;
    public string $path;
    public string $status;
    public string $mode;
    public int $expectedSize;
    public string $expectedSha256;
    public string $stagingKey;
    public string $finalStorageKey;
    public ?string $uploadId;
    public ?int $partSize;
    public ?int $totalParts;
    public DateTimeImmutable $expiresAt;
    public ?array $result;

    public function __construct(array $row)
    {
        $this->id = self::text($row['id']);
        $this->ticketId = self::text($row['ticketId']);
        $this->spaceId = self::text($row['spaceId']);
        $this->actorAccountId = $row['actorAccountId'] === null ? null : self::text($row['actorAccountId']);
        $this->deviceId = $row['deviceId'] === null ? null : self::text($row['deviceId']);
        $this->direction = self::text($row['direction']);
        $this->path = self::text($row['path']);
        $this->status = self::text($row['status']);
        $this->mode = self::text($row['mode']);
        $this->expectedSize = self::size($row['expectedSize']);
        $this->expectedSha256 = self::text($row['expectedSha256']);
        $this->stagingKey = self::text($row['stagingKey']);
        $this->finalStorageKey = self::text($row['finalStorageKey']);
        $this->uploadId = $row['uploadId'] === null ? null : self::text($row['uploadId']);
        $this->partSize = $row['partSize'] === null ? null : self::size($row['partSize']);
        $this->totalParts = $row['totalParts'] === null ? null : self::size($row['totalParts']);
        $this->expiresAt = new DateTimeImmutable(self::text($row['expiresAt']));
        $receipt = $row['result'];
        if (is_string($receipt)) {
            $receipt = json_decode($receipt, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($receipt !== null && !is_array($receipt)) {
            throw new StorageError(409, 'transfer_metadata_required');
        }
        $this->result = $receipt;
    }

    public function expectedPartSize(int $number): int
    {
        if ($this->partSize === null || $this->totalParts === null || $number < 1 || $number > $this->totalParts) {
            throw new StorageError(422, 'invalid_parts');
        }
        return $number === $this->totalParts
            ? $this->expectedSize - ($number - 1) * $this->partSize
            : $this->partSize;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['pending', 'uploading', 'verifying'], true);
    }

    public function assertOpen(): void
    {
        if (!$this->isOpen()) {
            throw new StorageError(409, 'transfer_closed');
        }
        if ($this->expiresAt <= new DateTimeImmutable()) {
            throw new StorageError(409, 'transfer_expired');
        }
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new StorageError(409, 'transfer_metadata_required');
        }
        return $value;
    }

    private static function size(mixed $value): int
    {
        if ((!is_int($value) || $value < 0) && (!is_string($value) || !ctype_digit($value))) {
            throw new StorageError(409, 'transfer_metadata_required');
        }
        return (int) $value;
    }
}
