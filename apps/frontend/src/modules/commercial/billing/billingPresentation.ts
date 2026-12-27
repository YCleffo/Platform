import { ref, watchEffect } from 'vue';
import type { AppBadgeVariant } from '@/shared/ui/feedback/AppBadge.vue';
import type { Payment, RefundSummary } from '@/shared/types';

const KNOWN_BILLING_STATUSES = [
  'draft',
  'active',
  'issued',
  'paid',
  'void',
  'pending',
  'pending_reconciliation',
  'manual_review',
  'requested',
  'approved',
  'rejected',
  'waiting_for_capture',
  'succeeded',
  'cancelled',
  'applied',
  'scheduled',
  'payment_required',
  'paid_unapplied',
  'refunded',
  'failed',
  'expired',
  'canceled',
  'current',
  'past_due',
] as const;

const KNOWN_BILLING_STATUS_SET = new Set<string>(KNOWN_BILLING_STATUSES);

function pendingAttempt(payment: Payment | null) {
  return payment?.status === 'pending'
    ? payment.attempts.find((attempt) => attempt.status === 'pending')
    : null;
}

export function paymentReview(payment: Payment | null) {
  return pendingAttempt(payment)?.reconciliation_status;
}

export function resumableAttempt(payment: Payment | null) {
  const attempt = pendingAttempt(payment);
  if (attempt?.reconciliation_status !== 'pending_reconciliation' || !attempt.resume_until)
    return null;
  const deadline = Date.parse(attempt.resume_until);
  return deadline > Date.now() ? { id: attempt.id, deadline } : null;
}

/** Expire the action in an idle tab. The server always rechecks the original deadline. */
export function useCheckoutResume(payment: () => Payment | null) {
  const attemptId = ref<string | null>(null);
  watchEffect(
    (onCleanup) => {
      const attempt = resumableAttempt(payment());
      attemptId.value = attempt?.id ?? null;
      if (!attempt) return;
      const timer = window.setTimeout(() => {
        attemptId.value = null;
      }, attempt.deadline - Date.now());
      onCleanup(() => window.clearTimeout(timer));
    },
    { flush: 'sync' },
  );
  return attemptId;
}

export function refundStatus(refund: RefundSummary): string {
  if (refund.review_status === 'rejected') return 'rejected';
  return refund.status === 'pending' ? (refund.review_status ?? refund.status) : refund.status;
}

export function billingPeriodLabel(
  period: string,
  has: (key: string) => boolean,
  translate: (key: string) => string,
): string {
  const key = `catalog.period_${period}`;
  return has(key) ? translate(key) : period;
}

export function billingStatusLabel(status: string, translate: (key: string) => string): string {
  return translate(
    KNOWN_BILLING_STATUS_SET.has(status) ? `billing.status.${status}` : 'billing.processingStatus',
  );
}

export function subscriptionStatusVariant(status: string): AppBadgeVariant {
  return status === 'active' ? 'success' : 'warning';
}

export function subscriptionBillingVariant(status: string): AppBadgeVariant {
  return status === 'past_due' ? 'danger' : 'neutral';
}

export function planChangeStatusVariant(status: string): AppBadgeVariant {
  return status === 'payment_required' ? 'warning' : 'neutral';
}

export function documentNumber(id: string): string {
  return id.slice(-8).toUpperCase();
}
