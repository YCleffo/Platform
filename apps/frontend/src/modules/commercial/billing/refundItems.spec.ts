import { describe, expect, it } from 'vitest';
import type { InvoiceLine, Refund } from '@/shared/types';
import { refundableAmount, refundSelection, remainingRefundLines } from './refundItems';

const lines = [
  { id: 'line-a', quantity: 5, unit_amount_minor: 100, total_minor: 500 },
  { id: 'line-b', quantity: 2, unit_amount_minor: 250, total_minor: 500 },
] as InvoiceLine[];
const refund = (status: Refund['status'], quantity: number, unit = 100) =>
  ({
    status,
    items: [
      {
        invoice_line_id: 'line-a',
        quantity,
        unit_amount_minor: unit,
        total_minor: quantity * unit,
      },
    ],
  }) as Refund;
describe('partial refund selection', () => {
  it.each(['pending', 'cancelled', 'waiting_for_capture'] as const)(
    'hides stale refundable values for %s payments',
    (status) => {
      expect(refundableAmount({ status, refundable_minor: 300 })).toBe(0);
    },
  );
  it('uses the available balance only on succeeded payments', () => {
    expect(refundableAmount({ status: 'succeeded', refundable_minor: 0 })).toBe(0);
    expect(refundableAmount({ status: 'succeeded', refundable_minor: 300 })).toBe(300);
  });
  it('reserves pending and completed quantities, but releases canceled refunds', () => {
    const remaining = remainingRefundLines(lines, [
      refund('succeeded', 1),
      refund('pending', 2),
      refund('canceled', 3),
    ]);
    expect(remaining.map((line) => line.remaining)).toEqual([2, 2]);
    expect(refundSelection(remaining, { 'line-a': 1, 'line-b': 1 }, 350)).toEqual({
      total: 350,
      items: [
        { invoice_line_id: 'line-a', quantity: 1, unit_amount_minor: 100 },
        { invoice_line_id: 'line-b', quantity: 1, unit_amount_minor: 250 },
      ],
    });
  });
  it('reserves amounts and keeps a partially refunded single unit selectable', () => {
    const invoice = [{ ...lines[0]!, quantity: 1, unit_amount_minor: 1000, total_minor: 1000 }];
    const available = remainingRefundLines(invoice, [refund('succeeded', 1, 500)]);
    expect(available[0]).toMatchObject({
      remaining: 1,
      refundUnitMinor: 500,
      separateRemainderMinor: 0,
    });
    expect(refundSelection(available, { 'line-a': 1 }, 500)).toEqual({
      total: 500,
      items: [{ invoice_line_id: 'line-a', quantity: 1, unit_amount_minor: 500 }],
    });
    expect(() => refundSelection(available, { 'line-a': 1 }, 499)).toThrow();
  });
  it('requires a separate selection for the remainder of 1500 and closes a fully refunded line', () => {
    const invoice = [{ ...lines[0]!, quantity: 2, unit_amount_minor: 1000, total_minor: 2000 }];
    const history = [refund('succeeded', 1, 500)];
    const first = remainingRefundLines(invoice, history);
    expect(first[0]).toMatchObject({
      remaining: 1,
      refundUnitMinor: 1000,
      separateRemainderMinor: 500,
    });
    expect(refundSelection(first, { 'line-a': 1 }, 1500)).toEqual({
      total: 1000,
      items: [{ invoice_line_id: 'line-a', quantity: 1, unit_amount_minor: 1000 }],
    });
    expect(() => refundSelection(first, { 'line-a': 2 }, 1500)).toThrow();
    history.push(refund('pending', 1, 1000));
    const remainder = remainingRefundLines(invoice, history);
    expect(refundSelection(remainder, { 'line-a': 1 }, 500).total).toBe(500);
    history.push(refund('succeeded', 1, 500));
    const exhausted = remainingRefundLines(invoice, history);
    expect(exhausted[0]?.remaining).toBe(0);
    expect(() => refundSelection(exhausted, { 'line-a': 1 }, 0)).toThrow();
  });
  it.each([-1, 0.5, 6, Infinity, NaN])('rejects invalid or excessive quantity %s', (quantity) => {
    expect(() =>
      refundSelection(remainingRefundLines(lines, []), { 'line-a': quantity }, 10000),
    ).toThrow();
  });
  it('rejects empty selection and cumulative overspend', () => {
    const remaining = remainingRefundLines(lines, []);
    expect(() => refundSelection(remaining, {}, 10000)).toThrow();
    expect(() => refundSelection(remaining, { 'line-a': 1, 'line-b': 1 }, 349)).toThrow();
  });
});
