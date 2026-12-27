<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Security;

use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\ReleasesErasureReferences;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ErasureOrderTest extends TestCase
{
    public function testDependencyRanksAreIndependentOfRegistrationOrderAndRejectCycles(): void
    {
        $middle = $this->handler('test.middle', ['test.final']);
        $first = $this->handler('test.first', ['test.middle']);
        $registry = new PersonalDataErasureHandlerRegistry([$middle, $first]);
        $order = $registry->executionOrder();
        self::assertSame(1, $order['test.middle']);
        self::assertSame(2, $order['test.final']);
        self::assertSame(['test.middle'], $registry->prerequisites('test.final'));
        self::assertSame([], $registry->prerequisites('test.unrelated'));
        $this->expectException(DomainException::class);
        new PersonalDataErasureHandlerRegistry([$first, $middle, $this->handler('test.final', ['test.first'])]);
    }

    private function handler(string $type, array $targets): ReleasesErasureReferences
    {
        $handler = $this->createStub(ReleasesErasureReferences::class);
        $handler->method('resourceType')->willReturn($type);
        $handler->method('code')->willReturn($type);
        $handler->method('referencedResourceTypes')->willReturn($targets);
        return $handler;
    }
}
