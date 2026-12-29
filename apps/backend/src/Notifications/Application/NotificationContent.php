<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Internationalization\Application\TranslationService;

final readonly class NotificationContent
{
    public function __construct(private TranslationService $translations) {}

    /** Only the subject already cleared for this reader may reach the dashboard. */
    public function summary(string $kind, string $subject, string $locale): string
    {
        $preview = $this->format($kind, $subject, '', $locale, []);
        if (trim($preview['title']) === '') {
            return $this->translations->forAccount('notifications.generic', $locale);
        }
        return $preview['title'] . ($preview['body'] === '' ? '' : ' — ' . $preview['body']);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{title:string,body:string}
     */
    public function format(string $kind, string $title, string $body, string $locale, array $payload): array
    {
        $category = NotificationTypeRegistry::KINDS[$kind] ?? null;
        if (NotificationTypeRegistry::isSecurityKind($kind)) {
            $key = $category === 'security' && str_starts_with($kind, 'auth.') ? $kind : 'auth.security_change';
            return ['title' => $this->translations->forAccount('notifications.' . $key, $locale), 'body' => ''];
        }
        if ($category === null || in_array($kind, ['message', 'system', 'fixture'], true)) {
            return ['title' => $title, 'body' => $body];
        }
        $translate = fn(string $key, array $parameters = []): string =>
            $this->translations->forAccount('notifications.email.' . $key, $locale, $parameters);
        $family = str_starts_with($kind, 'parent_');
        $heading = $translate($family ? substr($kind, 7) : $kind);
        $detail = '';
        if ($kind === 'chat_call_missed') {
            $detail = $title;
        } elseif ($category === 'billing') {
            if (in_array($kind, ['billing.subscription.activated', 'billing.subscription.renewed', 'billing.subscription.grace_started'], true)) {
                $grace = $kind === 'billing.subscription.grace_started';
                $date = BillingNotificationEvent::period($grace ? ['grace_until' => $payload['grace_until'] ?? null] : $payload);
                if ($date !== null) {
                    $detail = $translate($grace ? 'billing.grace_until' : 'billing.until', ['date' => $date]);
                }
            } elseif (str_starts_with($kind, 'billing.payment.') || str_starts_with($kind, 'billing.refund.') || $kind === 'billing.invoice.created') {
                $amount = BillingNotificationEvent::money($payload);
                if ($amount !== null) {
                    $detail = $translate('billing.amount', ['amount' => $amount]);
                }
            }
        } elseif (!$family && !in_array($kind, ['achievement_unlocked', 'activity_assignment_revoked'], true)
            && in_array($category, ['homework', 'schedule', 'activity'], true)) {
            // Keep the author's subject. Family notices only contain machine keys and must not include names.
            $detail = $title;
            if ($kind === 'activity_submitted') {
                if (($payload['requiresManualReview'] ?? false) === true) {
                    $detail .= "\n" . $translate('manual_review');
                } elseif (is_numeric($payload['score'] ?? null) && is_numeric($payload['maxScore'] ?? null)) {
                    $detail .= "\n" . $translate('score', ['score' => $payload['score'], 'max' => $payload['maxScore']]);
                }
            }
        }
        return ['title' => $heading, 'body' => $detail];
    }
}
