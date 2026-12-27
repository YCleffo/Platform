<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Security;

use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\DataCategoryDefinition;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use Codeception\Test\Unit;
use InvalidArgumentException;

final class PrivacyRegistryTest extends Unit
{
    public function testRejectsUnknownRetentionAndContradictoryPurpose(): void
    {
        $categories = new DataCategoryRegistry();
        $definition = new ProcessingPurposeDefinition('test.purpose', 'consent', true, false, ['identity'], ['person'], 'test.unknown', 'operator');
        $this->expectException(InvalidArgumentException::class);
        new ProcessingPurposeRegistry([$definition], $categories, new RetentionPolicyRegistry());
    }

    public function testModuleDeclarationAndDeploymentCategoryRetainExplicitClassification(): void
    {
        $configured = new DataCategoryDefinition('chat', sensitive: true);
        $declared = new DataCategoryDefinition('chat');
        $categories = new DataCategoryRegistry([$configured], [$declared]);
        self::assertSame($configured, $categories->get('chat'));
        self::assertTrue($categories->get('chat')->sensitive);

        $this->expectException(InvalidArgumentException::class);
        new DataCategoryRegistry([$declared], [$configured]);
    }

    public function testTwoModuleOwnersCannotRegisterTheSameCategory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DataCategoryRegistry([], [new DataCategoryDefinition('chat'), new DataCategoryDefinition('chat')]);
    }

    public function testConfiguredCategoriesReplaceDefaultsAndDuplicatesFail(): void
    {
        $categories = new DataCategoryRegistry([new DataCategoryDefinition('identity')]);
        self::assertNotNull($categories->get('identity'));
        self::assertNull($categories->get('contact'));
        try {
            new DataCategoryRegistry([new DataCategoryDefinition('identity'), new DataCategoryDefinition('identity')]);
            self::fail('Duplicate configured category was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $this->expectException(InvalidArgumentException::class);
        new RetentionPolicyDefinition('Invalid Code', 'withdrawal', null, 'delete');
    }

    public function testConsentBasisRequiresConsentAndProcessingRoleIsExplicit(): void
    {
        foreach ([
            ['consent', false, 'operator'],
            ['contract', true, 'operator'],
            ['contract', false, 'unknown_role'],
        ] as [$basis, $requiresConsent, $role]) {
            try {
                new ProcessingPurposeDefinition('test.purpose', $basis, $requiresConsent, false, ['identity'], ['person'], 'test.retention', $role);
                self::fail('Contradictory purpose was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
