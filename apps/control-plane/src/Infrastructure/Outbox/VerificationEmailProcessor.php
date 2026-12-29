<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Shared\Domain\ControlLocale;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class VerificationEmailProcessor extends AccountLinkEmailProcessor
{
    public function __construct(Connection $connection, TokenCodec $tokens, EmailTransport $transport, string $verificationUrl, string $messageIdDomain)
    {
        parent::__construct($connection, $tokens, $transport, $verificationUrl, $messageIdDomain,
            'control_user.email_verification_requested', ControlEmailPurpose::Verification);
    }

    protected function render(array $payload, string $event): array
    {
        $verificationId = $payload['verification_id'] ?? null;
        $userId = $payload['user_id'] ?? null;
        if (!is_string($verificationId) || !Uuid::isValid($verificationId)
            || !is_string($userId) || !Uuid::isValid($userId)
        ) {
            throw new InvalidEmailEvent();
        }
        $recipient = $this->connection->fetchOne(<<<'SQL'
SELECT u.email FROM commercial.control_user_email_verifications v
 JOIN commercial.control_users u ON u.id = v.control_user_id
 WHERE v.id = ? AND v.control_user_id = ?
   AND u.status = 'pending_verification'
   AND v.consumed_at IS NULL AND v.invalidated_at IS NULL AND v.expires_at > now()
SQL, [$verificationId, $userId]);
        if (!is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidEmailEvent();
        }
        $locale = ControlLocale::normalize($payload['locale'] ?? null);
        $url = self::tokenQueryUrl($this->linkUrl, $this->tokens->verificationToken($verificationId));

        [$subject, $text, $html] = self::content($locale, $url);
        return [
            'recipient' => $recipient,
            'subject' => $subject,
            'text' => $text,
            'html' => ControlEmailLayout::render($subject, $html, $locale),
        ];
    }

    /** @return array{string,string,string} */
    public static function content(string $locale, string $url): array
    {
        if (ControlLocale::normalize($locale) === 'ru') {
            $subject = 'Подтверждение адреса электронной почты Platform';
            $text = "Подтвердите ваш адрес электронной почты Platform: $url";
            $html = '<p>Подтвердите ваш адрес электронной почты для завершения настройки аккаунта Platform.</p>'
                . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Подтвердить email</a></p>'
                . '<p>Если вы не создавали этот аккаунт, вы можете проигнорировать это письмо.</p>';
        } else {
            $subject = 'Verify your Platform email address';
            $text = "Verify your Platform email address: $url";
            $html = '<p>Confirm your email address to finish setting up your Platform account.</p>'
                . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Verify email</a></p>'
                . '<p>If you did not create this account, you can ignore this email.</p>';
        }

        return [$subject, $text, $html];
    }
}
