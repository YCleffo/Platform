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
        foreach (['registration_attempted', 'password_changed', 'mfa_enabled', 'mfa_disabled', 'recovery_codes_regenerated', 'passkey_registered', 'passkey_revoked'] as $event) {
            yield $event => [$event, 'control_security_notification', ['contact_email', 'security_notification']];
        }
    }

    /** @param list<string> $categories */
    #[DataProvider('events')]
    public function testSecurityDeliveryUsesItsApprovedPurpose(string $event, string $purpose, array $categories): void
    {
        $message = $this->deliver([
            'event_id' => '01900000-0000-7000-8000-000000000003',
            'event_type' => 'control_user.' . $event,
            'payload' => json_encode([
                'user_id' => '01900000-0000-7000-8000-000000000001',
                'reset_id' => '01900000-0000-7000-8000-000000000002',
            ], JSON_THROW_ON_ERROR),
        ]);
        self::assertIsArray($message);
        self::assertSame([$purpose, $categories], array_slice($message, 5));
    }

    /** @param array<string,string> $row */
    private function deliver(array $row, string $resetUrl = 'https://platform.test/reset-password'): mixed
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn(callable $work) => $work($db));
        $db->method('fetchAssociative')->willReturn($row + ['id' => 1, 'attempts' => 0, 'schema_version' => 1]);
        $db->method('fetchOne')->willReturn('owner@example.test');
        $transport = $this->createMock(EmailTransport::class);
        $message = null;
        $transport->expects(self::once())->method('send')->willReturnCallback(
            static function (...$arguments) use (&$message): void {
                $message = $arguments;
            },
        );
        $processor = new SecurityEmailProcessor($db, new TokenCodec(str_repeat('a', 64)), $transport, $resetUrl, 'platform.test');
        self::assertTrue($processor->processOne());
        return $message;
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function notices(): iterable
    {
        yield 'registration' => ['registration_attempted', 'Registration attempt on Platform', 'Попытка регистрации в Platform'];
        yield 'password' => ['password_changed', '[Platform Cabinet] Your password changed', '[Platform Cabinet] Пароль изменён'];
        yield 'enable MFA' => ['mfa_enabled', 'Two-factor authentication enabled', 'Двухфакторная аутентификация включена'];
        yield 'disable MFA' => ['mfa_disabled', 'Two-factor authentication disabled', 'Двухфакторная аутентификация отключена'];
        yield 'add passkey' => ['passkey_registered', 'Passkey added', 'Добавлен ключ доступа'];
        yield 'remove passkey' => ['passkey_revoked', 'Passkey revoked', 'Ключ доступа отозван'];
        yield 'codes' => ['recovery_codes_regenerated', 'Recovery codes regenerated', 'Резервные коды созданы заново'];
    }

    #[DataProvider('notices')]
    public function testNoticeUsesTheRecipientLanguageAndNeverAddsAResetLink(string $event, string $en, string $ru): void
    {
        foreach (['ru-RU' => $ru, 'en' => $en] as $locale => $subject) {
            $message = $this->deliver([
                'event_id' => '01900000-0000-7000-8000-000000000003',
                'event_type' => 'control_user.' . $event,
                'payload' => json_encode([
                    'user_id' => '01900000-0000-7000-8000-000000000001',
                    'reset_id' => '01900000-0000-7000-8000-000000000002',
                    'locale' => $locale,
                ], JSON_THROW_ON_ERROR),
            ]);
            self::assertIsArray($message);
            self::assertSame($subject, $message[1]);
            self::assertStringContainsString('<html lang="' . substr($locale, 0, 2) . '">', $message[3]);
            self::assertStringContainsString(htmlspecialchars($message[2], ENT_QUOTES, 'UTF-8'), $message[3]);
            self::assertStringNotContainsString('token=', $message[2] . $message[3]);
        }
    }

    public function testResetLinkKeepsExistingQueryAndEscapesOnlyHtml(): void
    {
        foreach (['ru', 'en'] as $locale) {
            $message = $this->deliver([
                'event_id' => '01900000-0000-7000-8000-000000000003',
                'event_type' => 'control_user.password_reset_requested',
                'payload' => json_encode([
                    'user_id' => '01900000-0000-7000-8000-000000000001',
                    'reset_id' => '01900000-0000-7000-8000-000000000002',
                    'locale' => $locale,
                ], JSON_THROW_ON_ERROR),
            ], 'https://platform.test/reset-password?from=cabinet');
            self::assertIsArray($message);
            self::assertStringContainsString('from=cabinet&token=', $message[2]);
            self::assertStringContainsString('from=cabinet&amp;token=', $message[3]);
            self::assertSame(1, substr_count($message[2], 'token='));
            self::assertSame(1, substr_count($message[3], 'token='));
        }
    }

    public function testPreviewUsesTheSameTransferScopeAsItsMessage(): void
    {
        $previews = [];
        $calls = [];
        $transport = $this->createMock(EmailTransport::class);
        $transport->expects(self::exactly(11))->method('send')->willReturnCallback(
            static function (...$arguments) use (&$calls, &$previews): void {
                $previews[] = array_slice($arguments, 1, 3);
                $calls[] = array_slice($arguments, 5);
            },
        );
        $tester = new CommandTester(new ControlPreviewEmailsCommand($transport, 'platform.test'));
        self::assertSame(0, $tester->execute([]));
        self::assertSame([
            ['control_email_verification', ['contact_email', 'verification_link']],
            ['control_account_invitation', ['contact_email', 'invitation_link', 'organization_name']],
            ['control_password_reset', ['contact_email', 'reset_link']],
            ...array_fill(0, 7, ['control_security_notification', ['contact_email', 'security_notification']]),
            ['control_refund_review_notification', ['contact_email', 'refund_review_notification']],
        ], $calls);
        foreach ([2 => 'password_reset_requested', 'password_changed', 'mfa_enabled', 'mfa_disabled'] as $offset => $event) {
            $message = $this->deliver([
                'event_id' => '01900000-0000-7000-8000-000000000003',
                'event_type' => 'control_user.' . $event,
                'payload' => json_encode([
                    'user_id' => '01900000-0000-7000-8000-000000000001',
                    'reset_id' => '01900000-0000-7000-8000-000000000002',
                ], JSON_THROW_ON_ERROR),
            ], 'https://app.platform.test/reset-password');
            self::assertIsArray($message);
            $content = array_slice($message, 1, 3);
            if ($event === 'password_reset_requested') {
                $content = preg_replace('/token=[A-Za-z0-9._%-]+/', 'token=preview', $content);
            }
            self::assertSame($previews[$offset], $content);
        }
    }

    public function testAllPreviewsIncludeBothLanguagesAndOneBilingualOperatorNotice(): void
    {
        $languages = [];
        $transport = $this->createMock(EmailTransport::class);
        $transport->expects(self::exactly(21))->method('send')->willReturnCallback(
            static function (...$arguments) use (&$languages): void {
                if (preg_match('/<html lang="(ru|en)">/', $arguments[3], $matches) !== 1) {
                    self::fail('Each preview must declare its language.');
                }
                $languages[$arguments[5]][] = $matches[1];
            },
        );
        $tester = new CommandTester(new ControlPreviewEmailsCommand($transport, 'platform.test'));
        self::assertSame(2, $tester->execute(['--locale' => 'de']));
        self::assertSame([], $languages);
        self::assertSame(0, $tester->execute(['--locale' => 'all']));
        self::assertSame([
            'control_email_verification' => ['en', 'ru'],
            'control_account_invitation' => ['en', 'ru'],
            'control_password_reset' => ['en', 'ru'],
            'control_security_notification' => [...array_fill(0, 7, 'en'), ...array_fill(0, 7, 'ru')],
            'control_refund_review_notification' => ['en'],
        ], $languages);
    }

    #[DataProvider('notices')]
    public function testPreviewShowsEveryNoticeExactlyAsDelivered(string $event, string $en, string $ru): void
    {
        foreach (['en' => $en, 'ru' => $ru] as $locale => $subject) {
            $previews = [];
            $transport = $this->createMock(EmailTransport::class);
            $transport->method('send')->willReturnCallback(static function (...$arguments) use (&$previews): void {
                $previews[] = array_slice($arguments, 1, 3);
            });
            $preview = new CommandTester(new ControlPreviewEmailsCommand($transport, 'platform.test'));
            self::assertSame(0, $preview->execute(['--locale' => $locale]));
            self::assertCount(11, $previews);
            foreach (array_slice($previews, 0, 10) as $message) {
                self::assertStringContainsString('<html lang="' . $locale . '">', $message[2]);
                self::assertStringNotContainsString('вашего Platform customer account', $message[1]);
            }
            $delivered = $this->deliver([
                'event_id' => '01900000-0000-7000-8000-000000000003',
                'event_type' => 'control_user.' . $event,
                'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'locale' => $locale], JSON_THROW_ON_ERROR),
            ]);
            self::assertIsArray($delivered);
            self::assertSame($subject, $delivered[1]);
            self::assertContains(array_slice($delivered, 1, 3), $previews);
        }
    }

    public function testResetAndChangedMessagesIdentifyTheCustomerAccount(): void
    {
        foreach (['control_user.password_reset_requested', 'control_user.password_changed'] as $type) {
            $message = $this->deliver([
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
        $reset = $this->deliver([
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'reset_id' => '01900000-0000-7000-8000-000000000002', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.password_reset_requested', 'event_id' => '01900000-0000-7000-8000-000000000003',
        ]);
        self::assertIsArray($reset);
        self::assertSame('[Platform Cabinet] Сброс вашего пароля', $reset[1]);
        self::assertStringContainsString('Мы получили запрос на сброс пароля', $reset[3]);
        self::assertStringContainsString('<html lang="ru">', $reset[3]);

        $changed = $this->deliver([
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.password_changed', 'event_id' => '01900000-0000-7000-8000-000000000004',
        ]);
        self::assertIsArray($changed);
        self::assertSame('[Platform Cabinet] Пароль изменён', $changed[1]);
        self::assertStringContainsString('Пароль для вашей учётной записи клиента Platform был успешно изменён', $changed[2]);

        $mfa = $this->deliver([
            'payload' => json_encode(['user_id' => '01900000-0000-7000-8000-000000000001', 'locale' => 'ru'], JSON_THROW_ON_ERROR),
            'event_type' => 'control_user.mfa_enabled', 'event_id' => '01900000-0000-7000-8000-000000000005',
        ]);
        self::assertIsArray($mfa);
        self::assertSame('Двухфакторная аутентификация включена', $mfa[1]);
    }
}
