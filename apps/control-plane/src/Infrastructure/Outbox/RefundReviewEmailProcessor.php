<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Privacy\ControlEmailPurpose;
use ControlPlane\Refund\Application\ReviewRefund;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class RefundReviewEmailProcessor extends OutboxEmailProcessor
{
    public function __construct(Connection $connection, EmailTransport $transport, string $messageIdDomain)
    {
        parent::__construct($connection, $transport, $messageIdDomain, [ReviewRefund::NOTIFICATION => ControlEmailPurpose::RefundReview]);
    }

    protected function render(array $payload, string $event): ?array
    {
        $refund = $payload['refund_id'] ?? null;
        $operator = $payload['operator_id'] ?? null;
        if (!is_string($refund) || !Uuid::isValid($refund) || !is_string($operator) || !Uuid::isValid($operator)) {
            throw new InvalidEmailEvent();
        }
        $recipient = ReviewRefund::notificationRecipient($this->connection, $refund, $operator);
        if ($recipient === null) {
            return null;
        }
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidEmailEvent();
        }
        [$subject, $text, $body] = self::content();
        return [
            'recipient' => $recipient,
            'subject' => $subject,
            'text' => $text,
            'html' => ControlEmailLayout::render($subject, $body),
        ];
    }

    /** @return array{string,string,string} */
    public static function content(): array
    {
        $en = 'A new refund request is waiting for review. Open Refund requests in Control Plane.';
        $ru = 'Поступила новая заявка на возврат. Откройте раздел «Запросы на возврат» в Control Plane.';
        return [
            'Platform · Refund request / Заявка на возврат',
            $en . "\n\n" . $ru,
            '<p lang="en">' . $en . '</p><p lang="ru">' . $ru . '</p>',
        ];
    }
}
