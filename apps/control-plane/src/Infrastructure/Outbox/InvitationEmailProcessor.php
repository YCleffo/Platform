<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Shared\Domain\ControlLocale;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class InvitationEmailProcessor extends AccountLinkEmailProcessor
{
    public function __construct(Connection $connection, TokenCodec $tokens, EmailTransport $transport, string $invitationUrl, string $messageIdDomain)
    {
        parent::__construct($connection, $tokens, $transport, $invitationUrl, $messageIdDomain,
            'commercial_account.invitation_requested', ControlEmailPurpose::Invitation);
    }

    protected function render(array $payload, string $event): array
    {
        $invitationId = $payload['invitation_id'] ?? null;
        $accountId = $payload['account_id'] ?? null;
        if (!is_string($invitationId) || !Uuid::isValid($invitationId)
            || !is_string($accountId) || !Uuid::isValid($accountId)
        ) {
            throw new InvalidEmailEvent();
        }
        $invitation = $this->connection->fetchAssociative(<<<'SQL'
SELECT i.id, i.email, i.role, i.token_version, i.expires_at, a.display_name
FROM commercial.commercial_account_invitations i
JOIN commercial.commercial_accounts a ON a.id = i.commercial_account_id
WHERE i.id = ? AND i.commercial_account_id = ? AND i.status = 'pending' AND i.expires_at > now()
SQL, [$invitationId, $accountId]);
        if ($invitation === false || filter_var($invitation['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidEmailEvent();
        }
        $locale = ControlLocale::normalize($payload['locale'] ?? null);
        $token = $this->tokens->invitationToken($invitationId, (int) $invitation['token_version']);
        $url = rtrim($this->linkUrl, '#') . '#token=' . rawurlencode($token);
        $organization = (string) $invitation['display_name'];
        $roleKey = (string) $invitation['role'];
        $expires = new \DateTimeImmutable((string) $invitation['expires_at']);

        [$subject, $text, $html] = self::content($locale, $url, $organization, $roleKey, $expires);
        return [
            'recipient' => $invitation['email'],
            'subject' => $subject,
            'text' => $text,
            'html' => ControlEmailLayout::render($subject, $html, $locale),
        ];
    }

    /** @return array{string,string,string} */
    public static function content(string $locale, string $url, string $organization, string $roleKey, \DateTimeImmutable $expiration): array
    {
        $ru = ControlLocale::normalize($locale) === 'ru';
        $expires = $expiration->setTimezone(new \DateTimeZone('UTC'))->format($ru ? 'd.m.Y H:i T' : 'Y-m-d H:i T');
        if ($ru) {
            $role = match ($roleKey) {
                'admin' => 'Администратор',
                'billing' => 'Биллинг',
                'technical' => 'Технический специалист',
                default => 'Участник',
            };
            $subject = 'Приглашение в организацию ' . $organization . ' на Platform';
            $text = "Вас пригласили присоединиться к организации $organization на Platform в роли $role.\n\nПринять приглашение: $url\n\nСрок действия приглашения истекает $expires. Если вы не ожидали этого письма, проигнорируйте его.";
            $html = '<p>Вас пригласили присоединиться к <strong>' . htmlspecialchars($organization, ENT_QUOTES, 'UTF-8')
                . '</strong> на Platform в роли <strong>' . htmlspecialchars($role, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
                . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Принять приглашение</a></p>'
                . '<p>Срок действия приглашения истекает ' . htmlspecialchars($expires, ENT_QUOTES, 'UTF-8')
                . '. Если вы не ожидали этого письма, проигнорируйте его.</p>';
        } else {
            $role = match ($roleKey) {
                'admin' => 'Administrator',
                'billing' => 'Billing',
                'technical' => 'Technical',
                default => 'Member',
            };
            $subject = 'Invitation to join ' . $organization . ' on Platform';
            $text = "You have been invited to join $organization on Platform as $role.\n\nAccept the invitation: $url\n\nThis invitation expires on $expires. If you were not expecting it, you can ignore this email.";
            $html = '<p>You have been invited to join <strong>' . htmlspecialchars($organization, ENT_QUOTES, 'UTF-8')
                . '</strong> on Platform as <strong>' . htmlspecialchars($role, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
                . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Accept invitation</a></p>'
                . '<p>This invitation expires on ' . htmlspecialchars($expires, ENT_QUOTES, 'UTF-8')
                . '. If you were not expecting it, you can ignore this email.</p>';
        }

        return [$subject, $text, $html];
    }
}
