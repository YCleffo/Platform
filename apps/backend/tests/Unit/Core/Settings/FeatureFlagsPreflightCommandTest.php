<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Settings;

use App\Console\RuntimeFeatureFlagsPreflightCommand;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Settings\Application\FeatureFlagCodes;
use App\Core\Settings\Application\FeatureFlagRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FeatureFlagsPreflightCommandTest extends TestCase
{
    public function testEmptyInstallationReadsOnlyCodesAndReportsNoCandidates(): void
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->expects(self::never())->method('findAll');
        $modules->expects(self::once())->method('codes')->willReturn(['core', 'chat']);
        $flags = $this->createMock(FeatureFlagRepository::class);
        $flags->expects(self::never())->method('findAll');
        $flags->expects(self::once())->method('codes')->willReturn([]);
        $tester = new CommandTester(new RuntimeFeatureFlagsPreflightCommand(new FeatureFlagCodes($modules), $flags));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame("Review saved flags: 0\nUnrecognized codes: 0\n", $tester->getDisplay(true));
    }

    public function testReadFailureDoesNotLeakDatabaseDetailsOrImplyAnEmptyResult(): void
    {
        $modules = $this->createStub(ModuleRepository::class);
        $flags = $this->createStub(FeatureFlagRepository::class);
        $flags->method('codes')->willThrowException(new RuntimeException('private@example.test'));
        $tester = new CommandTester(new RuntimeFeatureFlagsPreflightCommand(new FeatureFlagCodes($modules), $flags));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame("Feature flag preflight: read_failed\n", $tester->getDisplay(true));
    }
}
