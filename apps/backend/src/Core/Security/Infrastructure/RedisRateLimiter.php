<?php

declare(strict_types=1);

namespace App\Core\Security\Infrastructure;

use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\RateLimiterUnavailableException;
use Predis\ClientInterface;
use Throwable;

final readonly class RedisRateLimiter implements RateLimiterInterface
{
    private const string SCRIPT = <<<'LUA'
        if tonumber(redis.call('GET', KEYS[1]) or '0') >= tonumber(ARGV[2]) then
            return 0
        end
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return redis.call('PEXPIRETIME', KEYS[1])
        LUA;

    // A verification may finish after the key expired and the next window began.
    private const string RELEASE = <<<'LUA'
        if redis.call('PEXPIRETIME', KEYS[1]) == tonumber(ARGV[1]) and tonumber(redis.call('GET', KEYS[1])) > 0 then
            return redis.call('DECR', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(
        private ClientInterface $redis,
        private string $prefix,
    ) {}

    public function consume(string $scope, string $subjectDigest, int $limit, int $windowSeconds): bool
    {
        return $this->take($this->key($scope, $subjectDigest), $limit, $windowSeconds) !== 0;
    }

    public function reserve(string $scope, string $subjectDigest, int $limit, int $windowSeconds): ?\Closure
    {
        $key = $this->key($scope, $subjectDigest);
        $expires = $this->take($key, $limit, $windowSeconds);
        if ($expires === 0) {
            return null;
        }
        $released = false;
        return function () use ($key, $expires, &$released): void {
            if (!$released) {
                $released = true;
                $this->evaluate(self::RELEASE, $key, (string) $expires);
            }
        };
    }

    private function key(string $scope, string $digest): string
    {
        return sprintf('%s:%s:%s', $this->prefix, $scope, $digest);
    }

    private function take(string $key, int $limit, int $windowSeconds): int
    {
        return $this->evaluate(self::SCRIPT, $key, (string) $windowSeconds, (string) $limit);
    }

    private function evaluate(string $script, string $key, string ...$arguments): int
    {
        try {
            $result = $this->redis->eval($script, 1, $key, ...$arguments);
        } catch (Throwable $exception) {
            throw new RateLimiterUnavailableException(
                'Authentication rate limiting is unavailable.',
                previous: $exception,
            );
        }
        if (!is_int($result) || $result < 0) {
            throw new RateLimiterUnavailableException('Invalid authentication rate limiter response.');
        }

        return $result;
    }
}
