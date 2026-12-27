import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { computed, defineComponent, h, ref } from 'vue';
import { describe, expect, it, onTestFinished, vi } from 'vitest';
import { commercialBilling } from '@/core/api';
import { isRefund } from '@/shared/api/guards';
import { formatMoney } from '@/shared/formatting/money';
import { i18n } from '@/shared/i18n';
import type { Invoice, Payment, Refund } from '@/shared/types';
import RefundDialog from './RefundDialog.vue';
import BillingDocumentsCard from './BillingDocumentsCard.vue';
import { type BillingDocumentsOptions, useBillingDocuments } from './useBillingDocuments';

const t = i18n.global.t;
const date = '2026-01-01T00:00:00Z';
const invoice = {
  id: 'invoice',
  lines: [
    { id: 'line', description: 'Period', quantity: 2, unit_amount_minor: 1000, total_minor: 2000 },
  ],
} as Invoice;
function refund(id: string, status: Refund['status'], amount: number): Refund {
  return {
    id,
    status,
    payment_id: 'payment',
    amount_minor: amount,
    currency: 'RUB',
    provider_refund_id: null,
    created_at: date,
    last_attempted_at: null,
    completed_at: null,
    receipt: null,
    items: [
      {
        invoice_line_id: 'line',
        quantity: 1,
        unit_amount_minor: amount,
        total_minor: amount,
        description: 'Period',
        currency: 'RUB',
        vat_code: 1,
        payment_subject: 'service',
        payment_mode: 'full_payment',
      },
    ],
  };
}

function fixture(result: Refund['status'] = 'pending') {
  const history = [refund('first', 'succeeded', 500)];
  const payment = {
    id: 'payment',
    invoice_id: 'invoice',
    status: 'succeeded',
    currency: 'RUB',
    refundable_minor: 1500,
  } as Payment;
  const createRefund = vi.fn<typeof commercialBilling.createRefund>(
    async (_account, _payment, items) => {
      const amount = items[0]!.unit_amount_minor;
      const record = refund('refund-' + history.length, result, amount);
      history.push(record);
      if (result !== 'canceled') payment.refundable_minor -= amount;
      return record;
    },
  );
  const askConfirm = vi.fn<BillingDocumentsOptions['askConfirm']>();
  const showToast = vi.fn();
  const canManage = ref(true);
  let docs!: ReturnType<typeof useBillingDocuments>;
  const wrapper = mount(
    defineComponent({
      setup() {
        docs = useBillingDocuments({
          accountId: computed(() => 'account'),
          billingApi: {
            ...commercialBilling,
            invoice: async () => invoice,
            payment: async () => ({ ...payment }),
            refunds: async () => ({ items: history }),
            refund: async (_account, id) => history.find((item) => item.id === id)!,
            createRefund,
          },
          canManage: computed(() => canManage.value),
          actionBusy: ref(false),
          askConfirm,
          showToast,
          locale: ref(i18n.global.locale.value),
          translate: (key, values) => (values ? t(key, values) : t(key)),
        });
        return () =>
          h(RefundDialog, {
            modelValue: docs.refundOpen.value,
            lines: docs.refundLines.value,
            quantities: docs.refundQuantities,
            currency: 'RUB',
            total: docs.refundTotal.value,
            error: docs.refundError.value,
            busy: false,
            onSubmit: docs.submitRefund,
          });
      },
    }),
    { global: { plugins: [createPinia(), i18n] } },
  );
  onTestFinished(() => wrapper.unmount());
  docs.viewPayment('payment');
  return { docs, createRefund, askConfirm, showToast, canManage, payment };
}
function amount(minor: number) {
  return formatMoney(minor, 'RUB', i18n.global.locale.value);
}

describe('refund dialog and confirmation', () => {
  it('distinguishes a request from settlement and shows the financial review outcome', async () => {
    const pending = { ...refund('request', 'pending', 500), review_status: 'requested' as const };
    expect(isRefund(pending)).toBe(true);
    expect(isRefund({ ...pending, review_status: 'unverified' })).toBe(false);
    const wrapper = mount(BillingDocumentsCard, {
      props: {
        invoiceDoc: null,
        paymentDoc: null,
        receiptDoc: null,
        refundsDoc: { items: [pending] },
        refundDoc: pending,
        planChangeDoc: null,
        documentLoading: false,
        documentError: null,
        canManage: true,
        actionBusy: false,
      },
      global: { plugins: [createPinia(), i18n] },
    });
    onTestFinished(() => wrapper.unmount());
    expect(wrapper.text()).toContain(t('billing.status.requested'));
    await wrapper.setProps({
      refundDoc: { ...pending, status: 'canceled', review_status: 'rejected' },
    });
    expect(wrapper.text()).toContain(t('billing.status.rejected'));
    expect(wrapper.text()).not.toContain(t('billing.refundRejectionReason'));
    const rejected = {
      ...pending,
      status: 'canceled' as const,
      review_status: 'rejected' as const,
      customer_rejection_reason: '<b>Customer explanation</b>',
      last_error_code: 'private-review-note',
    };
    expect(isRefund(rejected)).toBe(true);
    expect(isRefund({ ...rejected, customer_rejection_reason: {} })).toBe(false);
    expect(isRefund({ ...rejected, customer_rejection_reason: ' ' })).toBe(false);
    expect(isRefund({ ...pending, customer_rejection_reason: 'private-review-note' })).toBe(false);
    await wrapper.setProps({ refundDoc: rejected });
    expect(wrapper.text()).toContain(t('billing.refundRejectionReason'));
    expect(wrapper.text()).toContain(rejected.customer_rejection_reason);
    expect(wrapper.text()).not.toContain(rejected.last_error_code);
    expect(wrapper.html()).not.toContain(rejected.customer_rejection_reason);
    await wrapper.setProps({
      refundDoc: { ...pending, status: 'succeeded', review_status: 'approved' },
    });
    expect(wrapper.text()).toContain(t('billing.status.succeeded'));
    expect(wrapper.text()).not.toContain(rejected.customer_rejection_reason);
  });

  it('displays and confirms each part separately and never requests the remainder automatically', async () => {
    const { docs, createRefund, askConfirm, showToast } = fixture();
    await flushPromises();
    docs.openRefundDialog();
    await flushPromises();
    expect(docs.refundTotal.value).toBe(1000);
    expect(document.body.textContent).toContain(
      t('billing.refundSeparately', { amount: amount(500) }),
    );
    docs.submitRefund();
    expect(askConfirm.mock.calls[0]?.[1]).toBe(
      t('billing.refundConfirmAmount', { amount: amount(1000) }),
    );
    expect(createRefund).not.toHaveBeenCalled();
    await askConfirm.mock.calls[0]![3]();
    await flushPromises();
    expect(createRefund).toHaveBeenCalledExactlyOnceWith(
      'account',
      'payment',
      [{ invoice_line_id: 'line', quantity: 1, unit_amount_minor: 1000 }],
      expect.any(String),
    );
    expect(showToast).toHaveBeenCalledWith(t('billing.refundPending'), 'info');
    expect(docs.refundDoc.value?.status).toBe('pending');
    expect(docs.refundOpen.value).toBe(false);
    docs.openRefundDialog();
    await flushPromises();
    expect(document.body.textContent).toContain(
      t('billing.refundRemainder', { amount: amount(500) }),
    );
    expect(docs.refundTotal.value).toBe(500);
    docs.submitRefund();
    expect(askConfirm.mock.calls[1]?.[1]).toBe(
      t('billing.refundConfirmAmount', { amount: amount(500) }),
    );
    expect(createRefund).toHaveBeenCalledOnce();
    await askConfirm.mock.calls[1]![3]();
    expect(createRefund.mock.calls[1]?.[2]).toEqual([
      { invoice_line_id: 'line', quantity: 1, unit_amount_minor: 500 },
    ]);
    expect(createRefund.mock.calls[1]?.[3]).not.toBe(createRefund.mock.calls[0]?.[3]);
    expect(docs.paymentDoc.value?.refundable_minor).toBe(0);
    docs.openRefundDialog();
    await flushPromises();
    expect(docs.refundOpen.value).toBe(false);
  });

  it('reports a cancelled refund and keeps the available balance', async () => {
    const { docs, askConfirm, showToast } = fixture('canceled');
    await flushPromises();
    docs.openRefundDialog();
    await flushPromises();
    docs.submitRefund();
    await askConfirm.mock.calls[0]![3]();
    expect(showToast).toHaveBeenCalledExactlyOnceWith(t('billing.refundCancelled'), 'error');
    expect(docs.paymentDoc.value?.refundable_minor).toBe(1500);
    expect(isRefund(docs.refundDoc.value)).toBe(true);
    expect(isRefund({ ...docs.refundDoc.value, status: 'unknown' })).toBe(false);
  });
  it('rechecks the latest available balance and role before showing a refund form', async () => {
    const { docs, payment, canManage, createRefund } = fixture();
    await flushPromises();
    canManage.value = false;
    docs.openRefundDialog();
    await flushPromises();
    expect(docs.refundOpen.value).toBe(false);
    canManage.value = true;
    payment.refundable_minor = 0;
    docs.openRefundDialog();
    await flushPromises();
    expect(docs.refundOpen.value).toBe(false);
    expect(docs.paymentDoc.value?.refundable_minor).toBe(0);
    expect(createRefund).not.toHaveBeenCalled();
  });
});
