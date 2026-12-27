<?php

declare(strict_types=1);

namespace ControlPlane\Shared\Application;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Processes batch items independently: a failed item is reported and never stops the rest. */
final readonly class IsolatedBatch
{
    public function __construct(private Connection $connection, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * @param array<array-key, mixed> $items
     * @param callable(mixed): mixed $process
     * @param null|callable(mixed): void $onFailure Puts the failed item back, outside the failed transaction.
     * @return int number of failed items
     */
    public function run(string $operation, string $correlationId, array $items, callable $process, ?callable $onFailure = null): int
    {
        $failed = 0;
        $nesting = $this->connection->getTransactionNestingLevel();
        foreach ($items as $item) {
            try {
                $process($item);
            } catch (\Throwable $failure) {
                ++$failed;
                $this->report($operation, $correlationId, $item, $failure);
                while ($this->connection->getTransactionNestingLevel() > $nesting) {
                    $this->connection->rollBack();
                }
                // Without a database nothing can be recorded: stop instead of failing every remaining item.
                $this->connection->fetchOne('SELECT 1');
                if ($onFailure !== null) {
                    try {
                        $onFailure($item);
                    } catch (\Throwable $unrecorded) {
                        $this->report($operation, $correlationId, $item, $unrecorded);
                    }
                }
            }
        }

        return $failed;
    }

    /**
     * Same as run(), but the batch itself fails once every item had its turn.
     *
     * @param array<array-key, mixed> $items
     * @param callable(mixed): mixed $process
     * @param null|callable(mixed): void $onFailure
     */
    public function runAll(string $operation, string $correlationId, array $items, callable $process, ?callable $onFailure = null): void
    {
        $failed = $this->run($operation, $correlationId, $items, $process, $onFailure);
        if ($failed > 0) {
            throw new BatchIncomplete($operation, $failed);
        }
    }

    private function report(string $operation, string $correlationId, mixed $item, \Throwable $failure): void
    {
        // Messages may carry SQL parameters or provider data, so only the type and origin are logged.
        $this->logger->error('Batch item failed.', [
            'operation' => $operation,
            'item' => is_scalar($item) ? (string) $item : null,
            'correlation_id' => $correlationId,
            'exception_class' => $failure::class,
            'exception_origin' => basename($failure->getFile()) . ':' . $failure->getLine(),
        ]);
    }
}
