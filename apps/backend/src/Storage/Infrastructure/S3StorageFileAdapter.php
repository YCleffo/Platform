<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Storage\Application\StorageError;
use App\Storage\Application\StorageObjectAdapter;
use DateTimeImmutable;

final readonly class S3StorageFileAdapter implements StorageObjectAdapter
{
    public function __construct(private S3Objects $objects, private S3Config $config) {}

    public function write(string $key, $stream): void
    {
        self::prepareStream($stream);
        $this->objects->put($this->config->bucketStorage, S3Objects::objectKey($key), $stream);
    }

    public function open(string $key)
    {
        return $this->objects->open($this->config->bucketStorage, S3Objects::objectKey($key));
    }

    /** @return resource */
    public function openRange(string $key, int $start, int $end)
    {
        return $this->objects->openRange($this->config->bucketStorage, S3Objects::objectKey($key), $start, $end);
    }

    public function delete(string $key): void
    {
        $this->objects->delete($this->config->bucketStorage, S3Objects::objectKey($key));
    }

    public function exists(string $key): bool
    {
        return $this->objects->head($this->config->bucketStorage, S3Objects::objectKey($key)) !== null;
    }

    public function hash($stream): string
    {
        self::prepareStream($stream, true);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (!feof($stream) || !rewind($stream)) {
            throw new StorageError(503, 'stream_read_failed');
        }
        return hash_final($hash);
    }

    private static function prepareStream(mixed $stream, bool $requireSeekable = false): void
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new StorageError(422, $requireSeekable ? 'seekable_stream_required' : 'invalid_stream');
        }
        if (stream_get_meta_data($stream)['seekable']) {
            if (!rewind($stream)) {
                throw new StorageError(503, 'stream_read_failed');
            }
        } elseif ($requireSeekable) {
            throw new StorageError(422, 'seekable_stream_required');
        }
    }

    public function verify(string $key): array
    {
        return $this->objects->verify($this->config->bucketStorage, S3Objects::objectKey($key));
    }

    public function copy(string $sourceKey, string $destinationKey): void
    {
        $this->objects->copy(
            $this->config->bucketStorage,
            S3Objects::objectKey($sourceKey),
            S3Objects::objectKey($destinationKey),
        );
    }

    public function keyPagesBefore(DateTimeImmutable $cutoff, int $pageSize): iterable
    {
        foreach ($this->objects->keyPagesBefore($this->config->bucketStorage, 'objects/', $cutoff, $pageSize) as $page) {
            $keys = [];
            foreach ($page as $path) {
                $key = substr($path, strlen('objects/'));
                if (\App\Api\Shared\Uuid::isAny($key)) {
                    $keys[] = $key;
                }
            }
            yield $keys;
        }
    }
}
