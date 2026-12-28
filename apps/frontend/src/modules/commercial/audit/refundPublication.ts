import { formatMoney } from '@/shared/formatting/money';
import type { AuditEvent } from '@/shared/types';
import { billingStatusLabel } from '../billing/billingPresentation';

const statuses = new Map([
  ['refund.requested', 'requested'],
  ['refund.approved', 'approved'],
  ['refund.rejected', 'rejected'],
  ['refund.succeeded', 'succeeded'],
  ['refund.canceled', 'canceled'],
]);

// The customer API filters before counting and paging. A new refund code must
// never fall through to the generic diagnostic-code or metadata renderer.
export function supportsAuditAction(action: string, resourceType?: string): boolean {
  if (!action.startsWith('refund.')) return resourceType !== 'refund';
  return (resourceType === undefined || resourceType === 'refund') && statuses.has(action);
}

export function refundPublicationLabel(
  action: string,
  t: (key: string) => string,
): string | undefined {
  const status = statuses.get(action);
  if (!status) return undefined;
  const label = billingStatusLabel(status, t);
  return status === 'succeeded' || status === 'canceled'
    ? [t('audit.resources.refund'), label].join(' · ')
    : label;
}

export function refundPublicationAmount(event: AuditEvent, locale: string): string {
  const { amount_minor: amount, currency } = event.metadata;
  return typeof amount === 'number' &&
    Number.isSafeInteger(amount) &&
    typeof currency === 'string' &&
    /^[A-Z]{3}$/.test(currency)
    ? formatMoney(amount, currency, locale)
    : '—';
}

export function refundPublicationReason(event: AuditEvent): string {
  const reason = event.metadata.customer_rejection_reason;
  return event.action === 'refund.rejected' && typeof reason === 'string' ? reason : '';
}
