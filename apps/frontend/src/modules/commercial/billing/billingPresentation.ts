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

export function paymentReview(payment: Payment | null) {
  return payment?.status === 'pending'
    ? payment.attempts.find((attempt) => attempt.status === 'pending')?.reconciliation_status
    : null;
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
