<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

enum ControlEmailPurpose: string
{
    case Verification = 'control_email_verification';
    case Invitation = 'control_account_invitation';
    case PasswordReset = 'control_password_reset';
    case SecurityNotification = 'control_security_notification';
    case RefundReview = 'control_refund_review_notification';

    /** @return array{string,list<string>} Purpose and categories used by both readiness and SMTP delivery. */
    public function transfer(): array
    {
        return [$this->value, match ($this) {
            self::Verification => ['contact_email', 'verification_link'],
            self::Invitation => ['contact_email', 'invitation_link', 'organization_name'],
            self::PasswordReset => ['contact_email', 'reset_link'],
            self::SecurityNotification => ['contact_email', 'security_notification'],
            self::RefundReview => ['contact_email', 'refund_review_notification'],
        }];
    }
}
