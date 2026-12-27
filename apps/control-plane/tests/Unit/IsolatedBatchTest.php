<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Shared\Application\BatchIncomplete;
use ControlPlane\Shared\Application\IsolatedBatch;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class IsolatedBatchTest extends TestCase
{
    public function testEveryItemIsProcessedAndFailuresAreReportedWithoutTheirMessage(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $processed = $restored = [];
        $batch = new IsolatedBatch($this->createStub(Connection::class), $logger);

        try {
            $batch->runAll('test.batch', 'correlation', ['a', 'b', 'c'], static function (string $item) use (&$processed): void {
                $processed[] = $item;
                if ($item !== 'c') throw new \RuntimeException('secret detail');
            }, static function (string $item) use (&$restored): void {
                $restored[] = $item;
                if ($item === 'a') throw new \RuntimeException('cannot record');
            });
            self::fail('A batch with failed items must not look successful.');
        } catch (BatchIncomplete $incomplete) {
            self::assertSame(2, $incomplete->failed);
        }

        self::assertSame(['a', 'b', 'c'], $processed);
        self::assertSame(['a', 'b'], $restored);
        self::assertCount(3, $logger->records);
        self::assertSame(\RuntimeException::class, $logger->records[0][1]['exception_class']);
        self::assertStringNotContainsString('secret detail', json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    public function testTransactionLeftOpenByAFailedItemIsRolledBack(): void
    {
        $nesting = 1;
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static function () use (&$nesting): int { return $nesting; });
        $connection->expects(self::exactly(2))->method('rollBack')->willReturnCallback(static function () use (&$nesting): void { --$nesting; });

        $failed = (new IsolatedBatch($connection))->run('test.batch', 'correlation', ['a', 'b'], static function (string $item) use (&$nesting): void {
            if ($item === 'a') {
                $nesting = 3;
                throw new \RuntimeException('interrupted');
            }
            self::assertSame(1, $nesting);
        });

        self::assertSame(1, $failed);
    }

    public function testUnavailableDatabaseStopsTheBatch(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willThrowException(new \RuntimeException('database is gone'));
        $processed = [];

        try {
            (new IsolatedBatch($connection))->run('test.batch', 'correlation', ['a', 'b'], static function (string $item) use (&$processed): void {
                $processed[] = $item;
                throw new \LogicException('failed');
            });
            self::fail('An unavailable database must stop the batch.');
        } catch (\RuntimeException $error) {
            self::assertSame('database is gone', $error->getMessage());
        }
        self::assertSame(['a'], $processed);
    }
}
