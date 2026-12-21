<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Core\Security\Application\RateLimiterUnavailableException;
use App\Core\Security\Infrastructure\RedisRateLimiter;
use App\Environment;
use App\Tests\Support\FunctionalTester;
use Predis\Client;
use Predis\ClientInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertTrue;
use function PHPUnit\Framework\fail;

final readonly class WorkspaceRateLimitCest
{
    public function verifiedSubjectsShareAnAddressWithoutSharingTheirQuota(FunctionalTester $tester): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $redis = $container->get(ClientInterface::class);
        $prefix = 'test:workspace:' . bin2hex(random_bytes(12));
        $limiter = new RedisRateLimiter($redis, $prefix);
        try {
            // Each verified login leaves room for the next person using the same address.
            foreach (['a', 'b', 'c'] as $subject) {
                $release = $limiter->reserve('ip', 'shared', 2, 60);
                assertNotNull($release);
                $release();
                assertTrue($limiter->consume('user', $subject, 1, 60));
            }
            assertFalse($limiter->consume('user', 'a', 1, 60));
            assertTrue($limiter->consume('user', 'd', 1, 60));

            // Keep the first rejection. An in-flight check fills the last slot.
            assertNotNull($limiter->reserve('ip', 'shared', 2, 60));
            $success = $limiter->reserve('ip', 'shared', 2, 60);
            assertNotNull($success);
            assertNull($limiter->reserve('ip', 'shared', 2, 60));
            $success();
            $success();
            assertNotNull($limiter->reserve('ip', 'shared', 2, 60));
            assertNull($limiter->reserve('ip', 'shared', 2, 60));

            // Expire only this test key. The previous request cannot free a new slot.
            $late = $limiter->reserve('ip', 'next', 1, 60);
            assertNotNull($late);
            $redis->expire($prefix . ':ip:next', 0);
            assertTrue($limiter->consume('ip', 'next', 1, 120));
            $late();
            assertFalse($limiter->consume('ip', 'next', 1, 120));
        } finally {
            $redis->del(array_map(
                static fn(string $key): string => $prefix . ':' . $key,
                ['ip:shared', 'ip:next', 'user:a', 'user:b', 'user:c', 'user:d'],
            ));
        }
    }

    public function issuerExchangeStopsWhenProtectionIsUnavailable(FunctionalTester $tester): void
    {
        $client = new Client(['scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1]);
        try {
            (new RedisRateLimiter($client, 'test'))->reserve('ip', 'shared', 1, 60);
            fail('The request must fail closed.');
        } catch (RateLimiterUnavailableException $exception) {
            assertNotNull($exception->getPrevious());
        }
    }
}
