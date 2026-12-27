<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Delivers security events without placing tokens or addresses in outbox payloads. */
final readonly class SecurityEmailProcessor extends OutboxEmailProcessor
{
    protected const string TRANSPORT_FAILURE = 'security_email_failure';

    public function __construct(
        Connection $connection,
        private TokenCodec $tokens,
        EmailTransport $transport,
        private string $passwordResetUrl,
        string $messageIdDomain,
    ) {
        parent::__construct($connection, $transport, $messageIdDomain, [
            'control_user.password_reset_requested' => ControlEmailPurpose::PasswordReset,
            'control_user.password_changed' => ControlEmailPurpose::SecurityNotification,
            'control_user.mfa_enabled' => ControlEmailPurpose::SecurityNotification,
            'control_user.mfa_disabled' => ControlEmailPurpose::SecurityNotification,
            'control_user.recovery_codes_regenerated' => ControlEmailPurpose::SecurityNotification,
            'control_user.passkey_registered' => ControlEmailPurpose::SecurityNotification,
            'control_user.passkey_revoked' => ControlEmailPurpose::SecurityNotification,
            'control_user.registration_attempted' => ControlEmailPurpose::SecurityNotification,
        ]);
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
        $locale = (isset($payload['locale']) && is_string($payload['locale']) && str_starts_with($payload['locale'], 'ru')) ? 'ru' : 'en';
        $body = '';

        if ($locale === 'ru') {
            $subject = 'Уведомление безопасности Platform';
            $text = 'Настройки безопасности для Platform customer account были изменены.';
            if ($event === 'control_user.password_reset_requested') {
                if (!is_string($payload['reset_id'] ?? null) || !Uuid::isValid($payload['reset_id'])) throw new \DomainException('Invalid reset event.');
                $url = $this->passwordResetUrl . (str_contains($this->passwordResetUrl, '?') ? '&' : '?') . 'token=' . rawurlencode($this->tokens->passwordResetToken($payload['reset_id']));
                $subject = '[Platform Cabinet] Сброс вашего пароля';
                $text = "[Platform Cabinet] Сброс вашего пароля для Platform customer account: $url";
                $body = '<p>Мы получили запрос на сброс пароля для вашего Platform customer account.</p>'
                    . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Выбрать новый пароль</a></p>'
                    . '<p>Если вы не запрашивали сброс пароля, вы можете проигнорировать это письмо.</p>';
            } elseif ($event === 'control_user.registration_attempted') {
                $subject = 'Попытка регистрации в Platform';
                $text = 'Кто-то указал ваш адрес при регистрации в Platform. Ваша учётная запись уже существует. Пароль не изменился, доступ к учётной записи не предоставлен.';
            } elseif ($event === 'control_user.password_changed') {
                $subject = '[Platform Cabinet] Пароль изменён';
                $text = 'Пароль для вашего Platform customer account был успешно изменён. Если это были не вы, немедленно свяжитесь со службой поддержки.';
            } elseif ($event === 'control_user.mfa_enabled') {
                $subject = 'Двухфакторная аутентификация включена';
                $text = 'Двухфакторная аутентификация была включена для вашего Platform customer account.';
            } elseif ($event === 'control_user.mfa_disabled') {
                $subject = 'Двухфакторная аутентификация отключена';
                $text = 'Двухфакторная аутентификация была отключена для вашего Platform customer account.';
            } elseif ($event === 'control_user.passkey_registered' || $event === 'control_user.passkey_revoked') {
                $subject = $event === 'control_user.passkey_registered' ? 'Добавлен ключ доступа' : 'Ключ доступа отозван';
                $text = $subject.'. Если это сделали не вы, проверьте настройки безопасности в личном кабинете Platform.';
            } elseif ($event === 'control_user.recovery_codes_regenerated') {
                $subject = 'Резервные коды созданы заново';
                $text = 'Резервные коды для вашего Platform customer account были успешно обновлены.';
            }
        } else {
            $subject = 'Platform security notice';
            $text = 'A security setting for your Platform account changed.';
            if ($event === 'control_user.password_reset_requested') {
                if (!is_string($payload['reset_id'] ?? null) || !Uuid::isValid($payload['reset_id'])) throw new \DomainException('Invalid reset event.');
                $url = $this->passwordResetUrl . (str_contains($this->passwordResetUrl, '?') ? '&' : '?') . 'token=' . rawurlencode($this->tokens->passwordResetToken($payload['reset_id']));
                $subject = '[Platform Cabinet] Reset your password';
                $text = "[Platform Cabinet] Reset your password: $url";
                $body = '<p>We received a request to reset the password for your Platform customer account.</p>'
                    . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Choose a new password</a></p>'
                    . '<p>If you did not request this, you can ignore this email.</p>';
            } elseif ($event === 'control_user.registration_attempted') {
                $subject = 'Registration attempt on Platform';
                $text = 'Someone entered your email address when registering on Platform. Your account already exists. Your password is unchanged and the attempt did not grant access.';
            } elseif ($event === 'control_user.password_changed') {
                $subject = '[Platform Cabinet] Your password changed';
                $text = 'Your Platform customer account password was changed. If this was not you, contact support immediately.';
            } elseif ($event === 'control_user.mfa_enabled') {
                $subject = 'Two-factor authentication enabled';
                $text = 'Two-factor authentication was enabled for your Platform customer account.';
            } elseif ($event === 'control_user.mfa_disabled') {
                $subject = 'Two-factor authentication disabled';
                $text = 'Two-factor authentication was disabled for your Platform customer account.';
            } elseif ($event === 'control_user.passkey_registered' || $event === 'control_user.passkey_revoked') {
                $subject = $event === 'control_user.passkey_registered' ? 'Passkey added' : 'Passkey revoked';
                $text = $subject.'. If this was not you, review the security settings of your Platform account.';
            } elseif ($event === 'control_user.recovery_codes_regenerated') {
                $subject = 'Recovery codes regenerated';
                $text = 'Your Platform recovery codes were regenerated.';
            }
        }
        if ($body === '') {
            $body = '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        return [
            'recipient' => $email,
            'subject' => $subject,
            'text' => $text,
            'html' => ControlEmailLayout::render($subject, $body, $locale),
        ];
    }
}
