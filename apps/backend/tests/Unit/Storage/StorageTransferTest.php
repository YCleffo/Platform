<?php

declare(strict_types=1);

namespace App\Tests\Unit\Storage;

use App\Storage\Application\StorageError;
use App\Storage\Infrastructure\S3ClientFactory;
use App\Storage\Infrastructure\S3Config;
use App\Storage\Infrastructure\S3Objects;
use App\Storage\Infrastructure\S3StorageFileAdapter;
use App\Storage\Infrastructure\TransferRecord;
use PHPUnit\Framework\TestCase;

final class StorageTransferTest extends TestCase
{
    public function testMultipartUsesOneBasedPositionsAndActualLastPartSize(): void
    {
        $transfer = $this->record();
        $transfer->assertOpen();
        self::assertSame(5242880, $transfer->expectedPartSize(1));
        self::assertSame(5242880, $transfer->expectedPartSize(2));
        self::assertSame(11, $transfer->expectedPartSize(3));
        foreach ([0, 4] as $part) {
            try {
                $transfer->expectedPartSize($part);
                self::fail('Out-of-range part was accepted.');
            } catch (StorageError $error) {
                self::assertSame('invalid_parts', $error->reason);
            }
        }
    }

    public function testExpiredTransferAndTerminalReceiptAreDistinct(): void
    {
        $confirmed = $this->record(['status' => 'confirmed', 'result' => '{"version":4}']);
        self::assertSame(['version' => 4], $confirmed->result);
        foreach (['transfer_closed' => $confirmed, 'transfer_expired' => $this->record(['expiresAt' => '-1 day'])] as $reason => $transfer) {
            try {
                $transfer->assertOpen();
                self::fail('Inactive transfer was open.');
            } catch (StorageError $error) {
                self::assertSame($reason, $error->reason);
            }
        }
    }

    public function testHashRewindsAfterConsumingExactlyOneBuffer(): void
    {
        $config = new S3Config();
        $adapter = new S3StorageFileAdapter(new S3Objects(new S3ClientFactory($config), $config), $config);
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        try {
            $bytes = str_repeat('a', 8192);
            fwrite($stream, $bytes);
            self::assertSame(hash('sha256', $bytes), $adapter->hash($stream));
            self::assertSame(0, ftell($stream));
            self::assertSame($bytes, stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testSdkSerializationOmitsDefaultAclForBucketManagedPermissions(): void
    {
        $key = getenv('S3_ACCESS_KEY_ID');
        $secret = getenv('S3_SECRET_ACCESS_KEY');
        try {
            putenv('S3_ACCESS_KEY_ID=unit-test');
            putenv('S3_SECRET_ACCESS_KEY=unit-test');
            $config = new S3Config();
            $client = (new S3ClientFactory($config))->internal();
            foreach (['PutObject', 'CreateMultipartUpload', 'CopyObject'] as $operation) {
                $params = ['Bucket' => $config->bucketStorage, 'Key' => 'unit', 'ACL' => 'private'];
                if ($operation === 'CopyObject') {
                    $params['CopySource'] = $config->bucketStorage . '/source';
                }
                $request = \Aws\serialize($client->getCommand($operation, $params));
                self::assertFalse($request->hasHeader('x-amz-acl'));
            }
        } finally {
            putenv($key === false ? 'S3_ACCESS_KEY_ID' : 'S3_ACCESS_KEY_ID=' . $key);
            putenv($secret === false ? 'S3_SECRET_ACCESS_KEY' : 'S3_SECRET_ACCESS_KEY=' . $secret);
        }
    }

    private function record(array $fields = []): TransferRecord
    {
        return new TransferRecord($fields + [
            'id' => 'transfer', 'ticketId' => 'ticket', 'spaceId' => 'space',
            'actorAccountId' => 'user', 'deviceId' => null, 'direction' => 'upload', 'path' => 'unit.bin',
            'status' => 'uploading', 'mode' => 'multipart', 'expectedSize' => '10485771',
            'expectedSha256' => str_repeat('a', 64), 'stagingKey' => 'staging/transfer', 'finalStorageKey' => 'key',
            'uploadId' => 'upload', 'partSize' => '5242880', 'totalParts' => 3, 'expiresAt' => '+1 day', 'result' => null,
        ]);
    }
}
