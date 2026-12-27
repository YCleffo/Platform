<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Console\ControlPreviewEmailsCommand;
use ControlPlane\Infrastructure\Outbox\EmailTransport;
use ControlPlane\Infrastructure\Outbox\SecurityEmailProcessor;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SecurityEmailContextTest extends TestCase
{
    /** @return iterable<string, array{string,string,list<string>}> */
    public static function events(): iterable
    {
        yield 'reset link' => ['password_reset_requested', 'control_password_reset', ['contact_email', 'reset_link']];
        foreach (['password_changed', 'mfa_enabled', 'mfa_disabled', 'recovery_codes_regenerated', 'passkey_registered', 'passkey_revoked'] as $event) {
            yield $event => [$event, 'control_security_notification', ['contact_email', 'security_notification']];
        }
    }

    /** @param list<string> $categories */
    #[DataProvider('events')]
    public function testSecurityDeliveryUsesItsApprovedPurpose(string $event, string $purpose, array $categories): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn(callable $work) => $work($db));
        $db->method('fetchAssociative')->willReturn([
            'id' => 1, 'event_id' => '01900000-0000-7000-8000-000000000003',
            'event_type' => 'control_user.' . $event,
            'payload' => json_encode([
                'user_id' => '01900000-0000-7000-8000-000000000001',
                'reset_id' => '01900000-0000-7000-8000-000000000002',
            ], JSON_THROW_ON_ERROR),
        ]);
        $db->method('fetchOne')->willReturn('owner@example.test');
        $calls = [];
        $transport = $this->createMock(EmailTransport::class);
        $transport->expects(self::once())->method('send')->willReturnCallback(
            static function (...$arguments) use (&$calls): void {
                $calls[] = array_slice($arguments, 5);
            },
        );
        $processor = new SecurityEmailProcessor($db, new TokenCodec(str_repeat('a', 64)), $transport, 'https://platform.test/reset-password', 'platform.test');
        self::assertTrue($processor->processOne());
        self::assertSame([[$purpose, $categories]], $calls);
    }

    public function testPreviewUsesTheSameTransferScopeAsItsMessage(): void
    {
        $calls = [];
        $transport = $this->createMock(EmailTransport::class);
        $transport->expects(self::exactly(9))->method('send')->willReturnCallback(
            static function (...$arguments) use (&$calls): void {
                $calls[] = array_slice($arguments, 5);
            },
        );
        $tester = new CommandTester(new ControlPreviewEmailsCommand($transport, 'platform.test'));
        self::assertSame(0, $tester->execute([]));
        self::assertSame([
            ['control_email_verification', ['contact_email', 'verification_link']],
            ['control_account_invitation', ['contact_email', 'invitation_link', 'organization_name']],
            ['control_password_reset', ['contact_email', 'reset_link']],
            ...array_fill(0, 5, ['control_security_notification', ['contact_email', 'security_notification']]),
            ['control_refund_review_notification', ['contact_email', 'refund_review_notification']],
        ], $calls);
    }

    public function testResetAndChangedMessagesIdentifyTheCustomerAccount(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturn('owner@example.test');
        $processor = new SecurityEmailProcessor($db, new TokenCodec(str_repeat('a', 64)), $this->createMock(EmailTransport::class), 'https://platform.test/reset-password', 'platform.test');
        $method = new \ReflectionMethod($processor, 'message');
        foreach (['control_user.password_reset_requested', 'control_user.password_changed'] as $type) {
            $message = $method->invoke($processor, [
                'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'reset_id' => '01900000-0000-7000-8000-000000000002'], JSON_THROW_ON_ERROR),
                'event_type' => $type, 'event_id' => '01900000-0000-7000-8000-000000000003',
            ]);
            self::assertIsArray($message);
            self::assertStringStartsWith('[Platform Cabinet]', $message[1]);
            self::assertStringContainsString('Platform customer account', $message[2] . $message[3]);
            self::assertSame('01900000-0000-7000-8000-000000000003@platform.test', $message[4]);
        }
    }

    public function testRussianSecurityEmailsRenderWithRussianContent(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturn('owner@example.test');
        $processor = new SecurityEmailProcessor($db, new TokenCodec(str_repeat('a', 64)), $this->createMock(EmailTransport::class), 'https://platform.test/reset-password', 'platform.test');
        $method = new \ReflectionMethod($processor, 'message');

        $reset = $method->invoke($processor, [
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'reset_id' => '01900000-0000-7000-8000-000000000002', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.password_reset_requested', 'event_id' => '01900000-0000-7000-8000-000000000003',
        ]);
        self::assertIsArray($reset);
        self::assertSame('[Platform Cabinet] Сброс вашего пароля', $reset[1]);
        self::assertStringContainsString('Мы получили запрос на сброс пароля', $reset[3]);
        self::assertStringContainsString('<html lang="ru">', $reset[3]);

        $changed = $method->invoke($processor, [
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.password_changed', 'event_id' => '01900000-0000-7000-8000-000000000004',
        ]);
        self::assertIsArray($changed);
        self::assertSame('[Platform Cabinet] Пароль изменён', $changed[1]);
        self::assertStringContainsString('Пароль для вашего Platform customer account был успешно изменён', $changed[2]);

        $mfa = $method->invoke($processor, [
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.mfa_enabled', 'event_id' => '01900000-0000-7000-8000-000000000005',
        ]);
        self::assertIsArray($mfa);
        self::assertSame('Двухфакторная аутентификация включена', $mfa[1]);
    }
}
