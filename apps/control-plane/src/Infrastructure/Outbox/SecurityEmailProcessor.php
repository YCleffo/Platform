<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Shared\Domain\ControlLocale;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Delivers security events without placing tokens or addresses in outbox payloads. */
final readonly class SecurityEmailProcessor extends OutboxEmailProcessor
{
    protected const string TRANSPORT_FAILURE = 'security_email_failure';

    /** Delivery and preview share this list. */
    public const array PURPOSES = [
        'control_user.password_reset_requested' => ControlEmailPurpose::PasswordReset,
        'control_user.password_changed' => ControlEmailPurpose::SecurityNotification,
        'control_user.mfa_enabled' => ControlEmailPurpose::SecurityNotification,
        'control_user.mfa_disabled' => ControlEmailPurpose::SecurityNotification,
        'control_user.recovery_codes_regenerated' => ControlEmailPurpose::SecurityNotification,
        'control_user.passkey_registered' => ControlEmailPurpose::SecurityNotification,
        'control_user.passkey_revoked' => ControlEmailPurpose::SecurityNotification,
        'control_user.registration_attempted' => ControlEmailPurpose::SecurityNotification,
    ];

    public function __construct(
        Connection $connection,
        private TokenCodec $tokens,
        EmailTransport $transport,
        private string $passwordResetUrl,
        string $messageIdDomain,
    ) {
        parent::__construct($connection, $transport, $messageIdDomain, self::PURPOSES);
    }

    protected function retryDelay(int $attempt): int
    {
        return 30;
    }

    protected function render(array $payload, string $event): array
    {
        if (!is_string($payload['user_id'] ?? null) || !Uuid::isValid($payload['user_id'])) {
            throw new \DomainException('Invalid security email event.');
        }
        $email = $this->connection->fetchOne(
            "SELECT email FROM commercial.control_users WHERE id = ? AND status = 'active' AND archived_at IS NULL",
            [$payload['user_id']],
        );
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException('No active recipient.');
        }
        $locale = ControlLocale::normalize($payload['locale'] ?? null);
        $url = null;
        if ($event === 'control_user.password_reset_requested') {
            if (!is_string($payload['reset_id'] ?? null) || !Uuid::isValid($payload['reset_id'])) {
                throw new \DomainException('Invalid reset event.');
            }
            $url = self::tokenQueryUrl($this->passwordResetUrl, $this->tokens->passwordResetToken($payload['reset_id']));
        }
        [$subject, $text, $body] = self::content($event, $locale, $url);

        return [
            'recipient' => $email,
            'subject' => $subject,
            'text' => $text,
            'html' => ControlEmailLayout::render($subject, $body, $locale),
        ];
    }

    /** @return array{string,string,string} Subject, plain text and HTML body for delivery and preview. */
    public static function content(string $event, string $locale, ?string $url = null): array
    {
        $ru = ControlLocale::normalize($locale) === 'ru';
        if ($event === 'control_user.password_reset_requested') {
            if ($url === null) {
                throw new InvalidEmailEvent();
            }
            $href = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
            return $ru ? [
                '[Platform Cabinet] Сброс вашего пароля',
                "[Platform Cabinet] Сброс вашего пароля для Platform customer account: $url",
                '<p>Мы получили запрос на сброс пароля для вашей учётной записи клиента Platform.</p>'
                    . '<p><a href="' . $href . '">Выбрать новый пароль</a></p>'
                    . '<p>Если вы не запрашивали сброс пароля, вы можете проигнорировать это письмо.</p>',
            ] : [
                '[Platform Cabinet] Reset your password',
                "[Platform Cabinet] Reset your password: $url",
                '<p>We received a request to reset the password for your Platform customer account.</p>'
                    . '<p><a href="' . $href . '">Choose a new password</a></p>'
                    . '<p>If you did not request this, you can ignore this email.</p>',
            ];
        }

        [$subject, $text] = match ($event) {
            'control_user.registration_attempted' => $ru
                ? ['Попытка регистрации в Platform', 'Кто-то указал ваш адрес при регистрации в Platform. Ваша учётная запись уже существует. Пароль не изменился, доступ к учётной записи не предоставлен.']
                : ['Registration attempt on Platform', 'Someone entered your email address when registering on Platform. Your account already exists. Your password is unchanged and the attempt did not grant access.'],
            'control_user.password_changed' => $ru
                ? ['[Platform Cabinet] Пароль изменён', 'Пароль для вашей учётной записи клиента Platform был успешно изменён. Если это были не вы, немедленно свяжитесь со службой поддержки.']
                : ['[Platform Cabinet] Your password changed', 'Your Platform customer account password was changed. If this was not you, contact support immediately.'],
            'control_user.mfa_enabled' => $ru
                ? ['Двухфакторная аутентификация включена', 'Двухфакторная аутентификация была включена для вашей учётной записи клиента Platform.']
                : ['Two-factor authentication enabled', 'Two-factor authentication was enabled for your Platform customer account.'],
            'control_user.mfa_disabled' => $ru
                ? ['Двухфакторная аутентификация отключена', 'Двухфакторная аутентификация была отключена для вашей учётной записи клиента Platform.']
                : ['Two-factor authentication disabled', 'Two-factor authentication was disabled for your Platform customer account.'],
            'control_user.recovery_codes_regenerated' => $ru
                ? ['Резервные коды созданы заново', 'Резервные коды для вашей учётной записи клиента Platform созданы заново.']
                : ['Recovery codes regenerated', 'Your Platform recovery codes were regenerated.'],
            'control_user.passkey_registered', 'control_user.passkey_revoked' => self::passkeyContent(
                $event === 'control_user.passkey_registered',
                $ru,
            ),
            default => throw new InvalidEmailEvent(),
        };

        return [$subject, $text, '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>'];
    }

    /** @return array{string,string} */
    private static function passkeyContent(bool $added, bool $ru): array
    {
        $subject = $ru ? ($added ? 'Добавлен ключ доступа' : 'Ключ доступа отозван') : ($added ? 'Passkey added' : 'Passkey revoked');
        $text = $ru ? '. Если это сделали не вы, проверьте настройки безопасности в личном кабинете Platform.'
            : '. If this was not you, review the security settings of your Platform account.';

        return [$subject, $subject . $text];
    }
}
