<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Notifications\Application\NotificationTypeRegistry;
use Codeception\Test\Unit;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

final class NotificationTypeRegistryTest extends Unit
{
    public function testCategoriesAreUniqueAndIncludeTransportDomains(): void
    {
        assertSame(NotificationTypeRegistry::CATEGORIES, array_values(array_unique(NotificationTypeRegistry::CATEGORIES)));
        assertContains('message', NotificationTypeRegistry::CATEGORIES);
        assertContains('storage', NotificationTypeRegistry::CATEGORIES);
        assertContains('media', NotificationTypeRegistry::CATEGORIES);
        assertContains('devices', NotificationTypeRegistry::CATEGORIES);
        assertContains('billing', NotificationTypeRegistry::CATEGORIES);
        assertContains('security', NotificationTypeRegistry::CATEGORIES);
    }

    public function testRequestedCategoryWinsWhenCanonical(): void
    {
        assertSame('assessment', NotificationTypeRegistry::categoryFor('activity_assigned', 'assessment'));
        assertSame('activity', NotificationTypeRegistry::categoryFor('custom_event', 'activity'));
    }

    public function testInvalidCategoryFallsBackToRegisteredCategory(): void
    {
        assertSame('media', NotificationTypeRegistry::categoryFor('media_processing_failed', 'unknown'));
        assertSame('general', NotificationTypeRegistry::categoryFor('custom_event', 'unknown'));
    }

    public function testSecurityEventsAreHighPriorityAndRecognised(): void
    {
        assertSame('high', NotificationTypeRegistry::defaultPriority('auth.password.changed'));
        assertTrue(NotificationTypeRegistry::isSecurityKind('auth.password.changed'));
        assertTrue(NotificationTypeRegistry::isSecurityKind('core_account_security_changed'));
        assertFalse(NotificationTypeRegistry::isSecurityKind('homework_published'));
    }

    public function testProductEmailNeverCarriesMessengerOrSecurityContent(): void
    {
        assertFalse(NotificationTypeRegistry::allowsProductEmail('message'));
        assertFalse(NotificationTypeRegistry::allowsProductEmail('security'));
        assertTrue(NotificationTypeRegistry::allowsProductEmail('homework'));
        assertTrue(NotificationTypeRegistry::allowsProductEmail('storage'));
    }

    public function testRegisteredTransportKindsHaveCanonicalCategories(): void
    {
        assertTrue(NotificationTypeRegistry::isKnown('chat_call_missed'));
        assertSame('message', NotificationTypeRegistry::categoryFor('chat_call_missed'));
        assertSame('storage', NotificationTypeRegistry::categoryFor('storage_file_conflict'));
        assertSame('devices', NotificationTypeRegistry::categoryFor('classroom_session_needs_attention'));
        assertSame('devices', NotificationTypeRegistry::categoryFor('device_revoked'));
        assertSame('billing', NotificationTypeRegistry::categoryFor('billing.payment.failed'));
        assertSame('high', NotificationTypeRegistry::defaultPriority('billing.payment.failed'));
        assertSame('schedule', NotificationTypeRegistry::categoryFor('parent_schedule_created'));
    }
}
