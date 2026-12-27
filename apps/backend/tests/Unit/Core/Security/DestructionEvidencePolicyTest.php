<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Security;

use App\Core\Privacy\Application\BusinessCalendarInterface;
use App\Core\Privacy\Application\DestructionEvidencePolicy;
use App\Core\Privacy\Application\PrivacyDeadlinePolicy;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class DestructionEvidencePolicyTest extends TestCase
{
    public function testOnlyConfiguredKeysOpenJournalsAndVerifyHistoricalReferences(): void
    {
        $calendar = new PrivacyDeadlinePolicy($this->createStub(BusinessCalendarInterface::class));
        $configuration = ['code' => 'evidence.test', 'duration' => 26304, 'unit' => 'hours'];
        $old = str_repeat('o', 32);
        $new = str_repeat('n', 32);
        $original = new DestructionEvidencePolicy($calendar, $configuration + ['hmacKey' => $old]);
        $current = new DestructionEvidencePolicy($calendar, $configuration + ['hmacKey' => $new, 'previousHmacKeys' => [$old]]);
        $retired = new DestructionEvidencePolicy($calendar, $configuration + ['hmacKey' => $new]);
        $sealed = $original->sealJournal('test', '[]');
        self::assertSame('[]', $current->openJournal('test', $sealed));
        self::assertSame('[]', $retired->openJournal('test', $current->sealJournal('test', '[]')));
        self::assertNotSame($original->referenceKeyId(), $current->referenceKeyId());
        self::assertSame($retired->referenceKeyId(), $current->referenceKeyId());
        $hash = $original->referenceHash('type', 'resource');
        self::assertTrue($current->matchesReference('type', 'resource', $hash, null));
        self::assertTrue($current->matchesReference('type', 'resource', $hash, $original->referenceKeyId()));
        self::assertFalse($current->matchesReference('type', 'other', $hash, $original->referenceKeyId()));
        self::assertFalse($current->matchesReference('type', 'resource', $hash, $current->referenceKeyId()));
        self::assertFalse($retired->matchesReference('type', 'resource', $hash, null));
        foreach ([null, 'invalid', ['short'], [$new], [$old, $old], ['old' => $old], [123]] as $invalid) {
            self::assertFalse((new DestructionEvidencePolicy($calendar, $configuration + [
                'hmacKey' => $new, 'previousHmacKeys' => $invalid,
            ]))->available());
        }
        $this->expectException(DomainException::class);
        $retired->openJournal('test', $sealed);
    }

    public function testShortDestructionEvidencePolicyIsUnavailable(): void
    {
        $calendar = new PrivacyDeadlinePolicy(new class implements BusinessCalendarInterface {
            public function isWorkingDay(DateTimeImmutable $date): bool
            {
                return true;
            }
            public function addWorkingDays(DateTimeImmutable $from, int $days): DateTimeImmutable
            {
                return $from->modify('+' . $days . ' days');
            }
        });
        foreach ([
            ['duration' => 1, 'unit' => 'hours'],
            ['duration' => 1095, 'unit' => 'calendar_days'],
        ] as $short) {
            self::assertFalse((new DestructionEvidencePolicy($calendar, [
                'code' => 'evidence.test', 'hmacKey' => str_repeat('x', 32), ...$short,
            ]))->available());
        }
        self::assertTrue((new DestructionEvidencePolicy($calendar, [
            'code' => 'evidence.test', 'hmacKey' => str_repeat('x', 32),
            'duration' => 26304, 'unit' => 'hours',
        ]))->available());
    }
}
