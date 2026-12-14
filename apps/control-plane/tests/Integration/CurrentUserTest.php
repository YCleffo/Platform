<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\CurrentUser;

final class CurrentUserTest extends DatabaseTestCase
{
    public function testReturnsNonSecretProfileFields(): void
    {
        $user = $this->user('profile@example.test');

        $profile = (new CurrentUser($this->connection))->profile($user);

        self::assertSame($user, $profile['id']);
        self::assertSame('profile@example.test', $profile['email']);
        self::assertSame('active', $profile['status']);
        self::assertNotNull($profile['email_verified_at']);
        self::assertArrayNotHasKey('password_hash', $profile);
        self::assertArrayNotHasKey('email_normalized', $profile);
        self::assertArrayNotHasKey('password_changed_at', $profile);
    }

    public function testUnknownUserIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        (new CurrentUser($this->connection))->profile($this->uuid());
    }

    public function testInterfacePreferencesFollowTheUserAndSaveOneKeyAtATime(): void
    {
        $owner = $this->user('preferences-owner@example.test');
        $other = $this->user('preferences-other@example.test');
        $settings = new CurrentUser($this->connection);
        $sidebar = 'shell.operator.sidebar.collapsed';
        $page = 'collections.operator.catalog.pagination';

        self::assertSame([], (array) $settings->interfacePreferences($owner));
        $settings->saveInterfacePreference($owner, $sidebar, true);
        $settings->saveInterfacePreference($owner, $page, ['size' => 50, 'offset' => 0]);
        $settings->saveInterfacePreference($owner, $sidebar, false);
        $stored = $settings->interfacePreferences($owner);
        self::assertFalse($stored->{$sidebar});
        self::assertSame(50, $stored->{$page}->size);
        self::assertSame([], (array) $settings->interfacePreferences($other));

        $this->expectException(\InvalidArgumentException::class);
        $settings->saveInterfacePreference($owner, 'invalid key', true);
    }
}
