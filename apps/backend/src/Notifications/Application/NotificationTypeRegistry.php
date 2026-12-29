<?php

declare(strict_types=1);

namespace App\Notifications\Application;

/**
 * Canonical registry for notification kinds.
 *
 * Every runtime producer must use a registered kind. The registry owns the
 * category fallback, default priority and grouping policy so controllers and
 * transport senders never invent independent notification semantics.
 */
final readonly class NotificationTypeRegistry
{
    public const FAMILY_RESOURCES = [
        'parent_activity_finished' => 'attempt',
        'parent_achievement_unlocked' => 'achievement',
        'parent_homework_published' => 'homework',
        'parent_homework_recipient_added' => 'homework',
        'parent_homework_reviewed' => 'homework',
        'parent_homework_returned' => 'homework',
        'parent_homework_deadline_changed' => 'homework',
        'parent_schedule_created' => 'lesson',
        'parent_schedule_changed' => 'lesson',
    ];

    public const CATEGORIES = [
        'message',
        'homework',
        'assessment',
        'activity',
        'schedule',
        'family',
        'security',
        'system',
        'storage',
        'media',
        'devices',
        'billing',
        'general',
    ];

    public const KINDS = [
        'message' => 'message',
        'chat_call_missed' => 'message',
        'homework_published' => 'homework',
        'homework_deadline_changed' => 'homework',
        'homework_submitted' => 'homework',
        'homework_reviewed' => 'homework',
        'homework_returned' => 'homework',
        'activity_assigned' => 'activity',
        'activity_assignment_revoked' => 'activity',
        'activity_submitted' => 'activity',
        'activity_evaluated' => 'activity',
        'activity_regraded' => 'activity',
        'achievement_unlocked' => 'activity',
        'parent_activity_finished' => 'activity',
        'parent_achievement_unlocked' => 'activity',
        'parent_homework_published' => 'homework',
        'parent_homework_recipient_added' => 'homework',
        'parent_homework_deadline_changed' => 'homework',
        'parent_homework_reviewed' => 'homework',
        'parent_homework_returned' => 'homework',
        'parent_schedule_changed' => 'schedule',
        'parent_schedule_created' => 'schedule',
        'schedule_changed' => 'schedule',
        'schedule_created' => 'schedule',
        'parent_family_added' => 'family',
        'parent_family_updated' => 'family',
        'parent_family_confirmed' => 'family',
        'parent_family_revoked' => 'family',
        'parent_family_invited' => 'family',
        'parent_family_invitation_revoked' => 'family',
        'parent_family_relationship_changed' => 'family',
        'storage_file_conflict' => 'storage',
        'media_processing_completed' => 'media',
        'media_processing_failed' => 'media',
        'classroom_session_needs_attention' => 'devices',
        'device_revoked' => 'devices',
        'billing.invoice.created' => 'billing',
        'billing.payment.pending' => 'billing',
        'billing.payment.succeeded' => 'billing',
        'billing.payment.failed' => 'billing',
        'billing.payment.cancelled' => 'billing',
        'billing.refund.initiated' => 'billing',
        'billing.refund.completed' => 'billing',
        'billing.refund.cancelled' => 'billing',
        'billing.subscription.activated' => 'billing',
        'billing.subscription.renewed' => 'billing',
        'billing.subscription.grace_started' => 'billing',
        'billing.subscription.expired' => 'billing',
        'billing.subscription.cancelled' => 'billing',
        'billing.workspace.recovered' => 'billing',
        'core_account_security_changed' => 'security',
        'auth.account.created' => 'security',
        'auth.email.verification' => 'security',
        'auth.external_identity.linked' => 'security',
        'auth.external_identity.unlinked' => 'security',
        'auth.mfa.recovery_requested' => 'security',
        'auth.mfa.recovery_completed' => 'security',
        'auth.passkey.registered' => 'security',
        'auth.passkey.revoked' => 'security',
        'auth.password.reset' => 'security',
        'auth.password.changed' => 'security',
        'auth.recovery_codes.regenerated' => 'security',
        'auth.totp.enabled' => 'security',
        'auth.totp.disabled' => 'security',
        'auth.security_change' => 'security',
        'system' => 'system',
        'fixture' => 'general',
    ];

    public const HIGH_PRIORITY = [
        'core_account_security_changed',
        'auth.password.reset',
        'auth.password.changed',
        'auth.mfa.recovery_completed',
        'storage_file_conflict',
        'classroom_session_needs_attention',
        'device_revoked',
        'billing.payment.failed',
        'billing.subscription.expired',
        'billing.subscription.grace_started',
    ];

    public static function isCategory(string $category): bool
    {
        return in_array($category, self::CATEGORIES, true);
    }

    public static function isKnown(string $kind): bool
    {
        return isset(self::KINDS[$kind]) || str_starts_with($kind, 'auth.');
    }

    public static function categoryFor(string $kind, ?string $requested = null): string
    {
        if ($requested !== null && self::isCategory($requested)) {
            return $requested;
        }
        return self::KINDS[$kind] ?? 'general';
    }

    public static function defaultPriority(string $kind): string
    {
        return in_array($kind, self::HIGH_PRIORITY, true) ? 'high' : 'normal';
    }

    public static function isSecurityKind(string $kind): bool
    {
        return str_starts_with($kind, 'auth.') || $kind === 'core_account_security_changed';
    }

    public static function allowsProductEmail(string $category): bool
    {
        return $category !== 'message' && $category !== 'security';
    }
}
