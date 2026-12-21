import type { InvoiceLine, Payment, Refund, RefundItemInput } from '@/shared/types';

export type RefundLine = InvoiceLine & {
  remaining: number;
  refundUnitMinor: number;
  separateRemainderMinor: number;
};

export function refundableAmount(payment: Pick<Payment, 'status' | 'refundable_minor'>): number {
  return payment.status === 'succeeded' &&
    Number.isSafeInteger(payment.refundable_minor) &&
    payment.refundable_minor > 0
    ? payment.refundable_minor
    : 0;
}

export function remainingRefundLines(lines: InvoiceLine[], refunds: Refund[]): RefundLine[] {
  const reserved = new Map<string, number>();
  for (const refund of refunds) {
    if (refund.status === 'canceled') continue;
    for (const item of refund.items) {
      const amount = (reserved.get(item.invoice_line_id) ?? 0) + item.total_minor;
      if (!Number.isSafeInteger(amount) || item.total_minor <= 0)
        throw new Error('Invalid refund balance');
      reserved.set(item.invoice_line_id, amount);
    }
  }

  return lines.map((line) => {
    const unit = line.unit_amount_minor;
    const available = line.total_minor - (reserved.get(line.id) ?? 0);
    if (
      !Number.isSafeInteger(unit) ||
      unit < 0 ||
      !Number.isSafeInteger(available) ||
      available < 0 ||
      !Number.isSafeInteger(line.quantity) ||
      line.quantity < 1 ||
      !Number.isSafeInteger(line.total_minor) ||
      line.total_minor !== line.quantity * unit
    ) {
      throw new Error('Invalid invoice line balance');
    }
    // A refund accepts each invoice line just once. A smaller remainder can be
    // selected in a separate, explicitly confirmed refund after the whole units.
    const remainder = unit > 0 ? available % unit : 0;
    const whole = unit > 0 ? (available - remainder) / unit : 0;
    return {
      ...line,
      remaining: whole || (available > 0 ? 1 : 0),
      refundUnitMinor: Math.min(unit, available),
      separateRemainderMinor: whole > 0 ? remainder : 0,
    };
  });
}

export function refundSelection(
  lines: ReturnType<typeof remainingRefundLines>,
  quantities: Record<string, number>,
  ceiling: number,
): { items: RefundItemInput[]; total: number } {
  const items: RefundItemInput[] = [];
  let total = 0;
  for (const line of lines) {
    const quantity = Number(quantities[line.id] ?? 0);
    if (!Number.isSafeInteger(quantity) || quantity < 0 || quantity > line.remaining)
      throw new Error('Invalid refund quantity');
    if (quantity === 0) continue;
    total += quantity * line.refundUnitMinor;
    if (!Number.isSafeInteger(total) || total > ceiling)
      throw new Error('Refund exceeds available balance');
    items.push({ invoice_line_id: line.id, quantity, unit_amount_minor: line.refundUnitMinor });
  }
  if (total <= 0 || items.length === 0) throw new Error('Select refund items');
  return { items, total };
}
