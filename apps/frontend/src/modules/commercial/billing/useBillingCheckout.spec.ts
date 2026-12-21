import { mount } from '@vue/test-utils';
import { computed, defineComponent, h, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { commercialBilling } from '@/core/api';
import { beginSession, endSession } from '@/core/auth/session';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { i18n } from '@/shared/i18n';
import type { CheckoutResult, Invoice, Payment, PaymentAttempt, Plan } from '@/shared/types';
import BillingCheckoutMethod from './BillingCheckoutMethod.vue';
import { useBillingCheckout } from './useBillingCheckout';

const request = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();
const plan: Plan = {
  id: 'plan',
  code: 'test',
  version: 1,
  name: 'Test',
  features: {},
  prices: [
    { id: 'price', billing_period: 'month', amount_minor: 1000, currency: 'RUB' },
    { id: 'second', billing_period: 'month', amount_minor: 2000, currency: 'RUB' },
  ],
};
function payment(status: Payment['status'] = 'pending', attempts: PaymentAttempt[] = []): Payment {
  return {
    id: 'payment',
    invoice_id: 'invoice',
    status,
    attempts,
    amount_minor: 1000,
    refundable_minor: 0,
    refunded_minor: 0,
    currency: 'RUB',
    created_at: '2026-01-01T00:00:00Z',
    succeeded_at: null,
    cancelled_at: null,
  };
}

function attempt(status: string, method = 'sbp'): PaymentAttempt {
  return {
    id: 'attempt',
    provider_account_id: 'merchant',
    provider_payment_id: 'provider-id',
    method_type: method,
    status,
    failure_code: null,
    created_at: '2026-01-01T00:00:00Z',
    completed_at: null,
  };
}

function response(status: CheckoutResult['status'], redirect = false): Response {
  return new Response(
    JSON.stringify({
      payment_id: 'payment',
      attempt_id: 'attempt',
      status,
      provider: 'yookassa',
      method: 'sbp',
      confirmation: redirect ? { type: 'redirect', url: 'https://example.test/confirm' } : null,
    }),
  );
}

function fixture() {
  const available = ref(payment());
  const lastPayment = ref<Payment | null>(null);
  const perform = vi.fn(async (action: () => Promise<void>, _success?: string) => action());
  const canManage = ref(true);
  let checkout!: ReturnType<typeof useBillingCheckout>;
  const wrapper = mount(
    defineComponent({
      setup() {
        checkout = useBillingCheckout({
          accountId: computed(() => 'account'),
          billingApi: {
            ...commercialBilling,
            createSubscription: async () => ({ id: 'subscription', status: 'draft' }),
            issueInvoice: async () => ({ id: 'invoice' }) as Invoice,
            createPayment: async () => available.value,
            payment: async () => available.value,
          },
          canManage: computed(() => canManage.value),
          perform,
          actionBusy: ref(false),
          catalogPlans: ref([plan]),
          billingState: ref({ pending_payment_id: 'payment' } as BillingState),
          subscription: ref(null),
          lastInvoice: ref(null),
          lastPayment,
          planChange: ref(null),
          loadAccount: async () => {},
          translate: (key) => key,
          has: () => false,
          locale: ref('en'),
        });
        checkout.applyCatalogSelection('price');
        return () =>
          h(BillingCheckoutMethod, {
            disabled: !canManage.value,
            checkoutMethod: checkout.checkoutMethod.value,
            savePaymentMethod: checkout.savePaymentMethod.value,
            'onUpdate:checkoutMethod': (method: 'sbp' | 'bank_card') => {
              checkout.checkoutMethod.value = method;
            },
            'onUpdate:savePaymentMethod': (value: boolean) => {
              checkout.savePaymentMethod.value = value;
            },
          });
      },
    }),
    { global: { plugins: [i18n] } },
  );
  onTestFinished(() => wrapper.unmount());
  return { wrapper, checkout, available, lastPayment, perform, canManage };
}
function submitted(index = 0) {
  const [, init] = request.mock.calls[index]!;
  return {
    body: JSON.parse(String(init.body)) as Record<string, unknown>,
    key: new Headers(init.headers).get('Idempotency-Key'),
  };
}

describe('Commercial checkout', () => {
  beforeEach(() => {
    request.mockReset();
    vi.stubGlobal('fetch', request);
    beginSession('owner');
  });
  afterEach(() => {
    endSession();
    vi.unstubAllGlobals();
  });

  it('applies the requested price once and never silently replaces a removed price', async () => {
    const { checkout, perform } = fixture();
    checkout.applyCatalogSelection('second');
    expect(checkout.selectedPriceId.value).toBe('second');
    expect(checkout.changeTargetPriceId.value).toBe('second');
    checkout.onPlanChange('price');
    checkout.applyCatalogSelection('second');
    expect(checkout.selectedPriceId.value).toBe('price');

    checkout.reset();
    checkout.applyCatalogSelection('removed');
    expect(checkout.selectedPriceId.value).toBe('');
    expect(checkout.changeTargetPriceId.value).toBe('');
    await checkout.startSubscription();
    expect(perform).not.toHaveBeenCalled();
    expect(request).not.toHaveBeenCalled();
    checkout.reset();
    checkout.applyCatalogSelection('');
    expect(checkout.selectedPriceId.value).toBe('price');
  });

  it('switches from a saved card selection to an SBP request without saving it', async () => {
    const { wrapper, checkout, perform } = fixture();
    await wrapper.get('#billing-save-method').setValue(true);
    await wrapper.get('input[value="sbp"]').setValue();
    expect(wrapper.find('#billing-save-method').exists()).toBe(false);
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.startSubscription();
    expect(request).toHaveBeenCalledOnce();
    expect(submitted().body).toEqual({
      method: 'sbp',
      provider: 'yookassa',
      save_payment_method: false,
    });
    expect(checkout.checkoutMessage.value).toBe('billing.checkoutReady');
    expect(perform.mock.calls[0]?.[1]).toBeUndefined();
  });

  it('keeps an explicit card choice for this account and clears it on a context switch', async () => {
    const { wrapper, checkout } = fixture();
    await wrapper.get('#billing-save-method').setValue(true);
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.payInvoiceById('invoice');
    expect(submitted().body).toMatchObject({ method: 'bank_card', save_payment_method: true });
    checkout.reset();
    expect(checkout.savePaymentMethod.value).toBe(false);
    expect(checkout.checkoutMessage.value).toBeNull();
  });

  it('recovers the pending SBP attempt after reload, then retries only after a confirmed cancellation', async () => {
    const { available, checkout, lastPayment } = fixture();
    available.value = payment('pending', [attempt('pending')]);
    request
      .mockResolvedValueOnce(response('pending', true))
      .mockResolvedValueOnce(response('cancelled'))
      .mockResolvedValueOnce(response('pending', true));
    await checkout.continuePayment('payment');
    expect(submitted().body).toMatchObject({ method: 'sbp', save_payment_method: false });
    expect(checkout.hasPendingAttempt.value).toBe(true);
    await checkout.continuePayment('payment');
    expect(submitted(1).key).toBe(submitted().key);
    expect(checkout.checkoutMessage.value).toBe('billing.checkoutDeclined');
    available.value = payment('pending', [attempt('cancelled')]);
    lastPayment.value = available.value;
    expect(checkout.retryAfterDecline.value).toBe(true);
    expect(request).toHaveBeenCalledTimes(2);
    checkout.checkoutMethod.value = 'sbp';
    await checkout.continuePayment('payment');
    expect(submitted(2).key).not.toBe(submitted().key);
    expect(submitted(2).body).toMatchObject({ method: 'sbp', save_payment_method: false });
  });

  it('reuses the same key and card choice when an interrupted request left an open attempt', async () => {
    const { checkout, available } = fixture();
    checkout.savePaymentMethod.value = true;
    request
      .mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce(response('pending'));
    await expect(checkout.payInvoiceById('invoice')).rejects.toThrow();
    expect(checkout.checkoutMessage.value).toBeNull();
    available.value = payment('pending', [attempt('pending', 'bank_card')]);
    await checkout.continuePayment('payment');
    expect(submitted().key).toBeTruthy();
    expect(submitted(1)).toEqual(submitted());
    expect(checkout.checkoutMessage.value).toBe('billing.paymentReturnPending');
  });

  it.each([
    ['pending', 'billing.paymentReturnPending'],
    ['waiting_for_capture', 'billing.paymentReturnPending'],
    ['succeeded', 'billing.paymentReturnSucceeded'],
    ['cancelled', 'billing.checkoutDeclined'],
  ] as const)(
    'shows the real %s status without an available payment page',
    async (status, label) => {
      const { checkout } = fixture();
      request.mockResolvedValueOnce(response(status));
      await checkout.payInvoiceById('invoice');
      expect(checkout.checkoutMessage.value).toBe(label);
    },
  );

  it('hides an old redirect after a settlement or role change and skips checkout for a free invoice', async () => {
    const { checkout, available, lastPayment, canManage } = fixture();
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.continuePayment('payment');
    lastPayment.value = payment('succeeded');
    expect(checkout.checkoutMessage.value).toBe('billing.paymentReturnSucceeded');
    available.value = { ...payment('succeeded'), amount_minor: 0 };
    await checkout.startSubscription();
    expect(checkout.checkoutMessage.value).toBe('billing.paymentReturnSucceeded');
    canManage.value = false;
    await checkout.continuePayment('payment');
    expect(request).toHaveBeenCalledOnce();
  });
});
