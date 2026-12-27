import { mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { computed, defineComponent, h, ref } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { commercialBilling } from '@/core/api';
import { isPayment } from '@/shared/api/guards';
import { beginSession, endSession } from '@/core/auth/session';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { i18n } from '@/shared/i18n';
import type { CheckoutResult, Invoice, Payment, PaymentAttempt, Plan } from '@/shared/types';
import BillingCheckoutMethod from './BillingCheckoutMethod.vue';
import BillingDocumentsCard from './BillingDocumentsCard.vue';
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
    provider: 'yookassa',
    save_payment_method: method === 'bank_card',
    publication_id: null,
    provider_payment_id: 'provider-id',
    method_type: method,
    status,
    failure_code: null,
    created_at: '2026-01-01T00:00:00Z',
    completed_at: null,
  };
}

function uncertain(until = Date.now() + 60_000): PaymentAttempt {
  return {
    ...attempt('pending'),
    provider_payment_id: null,
    reconciliation_status: 'pending_reconciliation',
    resume_until: new Date(until).toISOString(),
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

function fixture(publication: string | null = null) {
  const available = ref(payment());
  const lastPayment = ref<Payment | null>(null);
  const perform = vi.fn(async (action: () => Promise<void>, _success?: string) => action());
  const canManage = ref(true);
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/legal/:id/:document', name: 'legal', component: { template: '<div />' } },
    ],
  });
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
          billingState: ref({
            pending_payment_id: 'payment',
            payment_providers: [
              {
                provider: 'yookassa',
                currency: 'RUB',
                publication_id: publication,
                test: publication !== null,
                methods: [
                  { code: 'bank_card', can_save: true },
                  { code: 'sbp', can_save: false },
                ],
              },
            ],
          } as BillingState),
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
            providers: checkout.availableProviders.value,
            checkoutProvider: checkout.checkoutProvider.value,
            'onUpdate:checkoutProvider': (name: string) => {
              checkout.checkoutProvider.value = name;
            },
            checkoutMethod: checkout.checkoutMethod.value,
            acceptOffer: checkout.acceptOffer.value,
            'onUpdate:acceptOffer': (value: boolean) => {
              checkout.acceptOffer.value = value;
            },
            savePaymentMethod: checkout.savePaymentMethod.value,
            'onUpdate:checkoutMethod': (method: string) => {
              checkout.checkoutMethod.value = method;
            },
            'onUpdate:savePaymentMethod': (value: boolean) => {
              checkout.savePaymentMethod.value = value;
            },
          });
      },
    }),
    { global: { plugins: [i18n, router] } },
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
  it.each(['pending_reconciliation', 'manual_review'] as const)(
    'does not submit another checkout when the provider result is %s',
    async (state) => {
      const { checkout, available, lastPayment } = fixture();
      const unresolved = {
        ...attempt('pending'),
        provider_payment_id: null,
        reconciliation_status: state,
      };
      available.value = lastPayment.value = payment('pending', [unresolved]);
      expect(isPayment(available.value)).toBe(true);
      expect(
        isPayment({
          ...available.value,
          attempts: [{ ...unresolved, reconciliation_status: 'unknown' }],
        }),
      ).toBe(false);
      expect(checkout.checkoutMessage.value).toBe('billing.status.' + state);
      expect(checkout.canCheckout.value).toBe(false);
      await checkout.continuePayment('payment');
      expect(request).not.toHaveBeenCalled();
    },
  );

  it('continues only the existing server attempt after reload and never sends a new key', async () => {
    const { checkout, available, lastPayment } = fixture();
    available.value = lastPayment.value = payment('pending', [uncertain()]);
    expect(isPayment(available.value)).toBe(true);
    expect(checkout.canCheckout.value).toBe(true);
    expect(checkout.checkoutMessage.value).toBe('billing.resumeCheckoutHint');
    expect(request).not.toHaveBeenCalled();
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.continuePayment('payment');
    expect(request).toHaveBeenCalledTimes(1);
    expect(String(request.mock.calls[0]![0])).toMatch(
      /\/accounts\/account\/payments\/payment\/attempts\/attempt\/resume$/,
    );
    expect(submitted()).toEqual({ body: {}, key: null });
    expect(checkout.checkoutMessage.value).toBe('billing.checkoutReady');
  });

  it('never starts a replacement when a stale resume action finds a different attempt or a cancellation', async () => {
    const { checkout, available, lastPayment } = fixture();
    for (const refreshed of [
      attempt('cancelled'),
      { ...uncertain(), id: 'replacement' },
      { ...uncertain(), resume_until: null, reconciliation_status: 'manual_review' as const },
      uncertain(Date.now() - 1),
      attempt('pending'),
    ]) {
      lastPayment.value = payment('pending', [uncertain()]);
      available.value = payment('pending', [refreshed]);
      await checkout.continuePayment('payment');
      expect(request).not.toHaveBeenCalled();
      expect(lastPayment.value).toEqual(available.value);
    }
  });

  it('requires a valid deadline for a pending provider lookup and expires it without polling', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    const { checkout, available, lastPayment } = fixture();
    const row = uncertain(Date.now() + 1500);
    available.value = lastPayment.value = payment('pending', [row]);
    expect(isPayment(payment('pending', [{ ...row, resume_until: 'invalid' }]))).toBe(false);
    expect(
      isPayment(payment('pending', [{ ...row, reconciliation_status: 'manual_review' }])),
    ).toBe(false);
    expect(checkout.canCheckout.value).toBe(true);
    await vi.advanceTimersByTimeAsync(1499);
    expect(checkout.canCheckout.value).toBe(true);
    await vi.advanceTimersByTimeAsync(1);
    expect(checkout.canCheckout.value).toBe(false);
    expect(checkout.checkoutMessage.value).toBe('billing.status.pending_reconciliation');
    await checkout.continuePayment('payment');
    expect(request).not.toHaveBeenCalled();
  });

  it('does not restore a prior session or start a POST after its payment read', async () => {
    const { checkout, available, lastPayment } = fixture();
    available.value = lastPayment.value = payment('pending', [uncertain()]);
    const action = checkout.continuePayment('payment');
    beginSession('other');
    lastPayment.value = null;
    await action;
    expect(lastPayment.value).toBeNull();
    expect(request).not.toHaveBeenCalled();
  });

  it('does not start a retry during invoice recovery even with a valid window', async () => {
    const { checkout, available } = fixture();
    available.value = payment('pending', [uncertain()]);
    await checkout.payInvoiceById('invoice');
    expect(request).not.toHaveBeenCalled();
  });

  it('offers the same bounded action on a document and pins its displayed attempt', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    const wrapper = mount(BillingDocumentsCard, {
      props: {
        invoiceDoc: null,
        paymentDoc: payment('pending', [uncertain(Date.now() + 2000)]),
        receiptDoc: null,
        refundsDoc: null,
        refundDoc: null,
        planChangeDoc: null,
        documentLoading: false,
        documentError: null,
        canManage: false,
        actionBusy: false,
      },
      global: { plugins: [createPinia(), i18n] },
    });
    onTestFinished(() => wrapper.unmount());
    const button = () =>
      wrapper
        .findAll('button')
        .find((element) => element.text() === i18n.global.t('billing.continuePayment'));
    expect(button()).toBeUndefined();
    await wrapper.setProps({ canManage: true });
    expect(button()).toBeDefined();
    await button()!.trigger('click');
    expect(wrapper.emitted('continue-payment')).toEqual([['payment', 'attempt']]);
    await vi.advanceTimersByTimeAsync(2000);
    expect(button()).toBeUndefined();
    expect(request).not.toHaveBeenCalled();
  });

  beforeEach(() => {
    request.mockReset().mockRejectedValue(new Error('Unexpected billing request'));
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

  it('requires the current offer and leaves recurring consent optional for a one-time card payment', async () => {
    const version = '019c0000-0000-7000-8000-000000000001';
    const { checkout, wrapper, perform } = fixture(version);
    expect(wrapper.get('a[href="/legal/' + version + '/offer"]').attributes('target')).toBe(
      '_blank',
    );
    expect(wrapper.get('a[href="/legal/' + version + '/recurring"]').attributes('rel')).toBe(
      'noopener noreferrer',
    );
    expect(wrapper.text()).toContain(i18n.global.t('billing.testShop'));
    expect(checkout.canCheckout.value).toBe(false);
    await checkout.startSubscription();
    expect(perform).not.toHaveBeenCalled();
    expect(request).not.toHaveBeenCalled();
    await wrapper.get('#billing-accept-offer').setValue(true);
    expect(checkout.canCheckout.value).toBe(true);
    expect(checkout.savePaymentMethod.value).toBe(false);
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.startSubscription();
    expect(submitted().body).toEqual({
      method: 'bank_card',
      provider: 'yookassa',
      save_payment_method: false,
      offer_version: version,
    });
  });

  it('pins both acceptances to the card payment and clears them on a method change', async () => {
    const version = '019c0000-0000-7000-8000-000000000001';
    const { checkout, wrapper } = fixture(version);
    await wrapper.get('#billing-save-method').setValue(true);
    expect(checkout.canCheckout.value).toBe(false);
    await wrapper.get('#billing-accept-offer').setValue(true);
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.startSubscription();
    expect(submitted().body).toMatchObject({
      save_payment_method: true,
      offer_version: version,
      recurring_version: version,
    });
    await wrapper.get('input[value="sbp"]').setValue();
    expect(checkout.canCheckout.value).toBe(false);
    expect(checkout.savePaymentMethod.value).toBe(false);
    expect(wrapper.find('#billing-save-method').exists()).toBe(false);
    expect(wrapper.find('a[href="/legal/' + version + '/recurring"]').exists()).toBe(false);
    await wrapper.get('#billing-accept-offer').setValue(true);
    checkout.reset();
    expect(checkout.acceptOffer.value).toBe(false);
  });

  it('resumes a pending payment with its original legal version after the merchant publishes a new one', async () => {
    const original = '019c0000-0000-7000-8000-000000000001';
    const { checkout, available } = fixture('019c0000-0000-7000-8000-000000000002');
    available.value = payment('pending', [
      { ...attempt('pending', 'bank_card'), publication_id: original },
    ]);
    request.mockResolvedValueOnce(response('pending', true));
    await checkout.continuePayment('payment');
    expect(submitted().body).toMatchObject({
      method: 'bank_card',
      save_payment_method: true,
      offer_version: original,
      recurring_version: original,
    });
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

  it('resumes the original provider and saved choice independently of the current selection', async () => {
    const { checkout, available } = fixture();
    available.value = payment('pending', [
      { ...attempt('pending', 'bank_card'), provider: 'other_shop' },
    ]);
    request.mockResolvedValueOnce(
      new Response(
        JSON.stringify({
          payment_id: 'payment',
          attempt_id: 'attempt',
          provider: 'other_shop',
          method: 'bank_card',
          status: 'pending',
          confirmation: null,
        }),
      ),
    );
    await checkout.continuePayment('payment');
    expect(submitted().body).toMatchObject({
      provider: 'other_shop',
      method: 'bank_card',
      save_payment_method: true,
    });
  });

  it('refuses to create a subscription when there are no methods for its currency', async () => {
    const { checkout, available, perform } = fixture();
    available.value = { ...payment(), currency: 'USD' };
    await expect(checkout.payInvoiceById('invoice')).rejects.toThrow('billing.noCheckoutMethods');
    expect(perform).toHaveBeenCalledOnce();
    expect(request).not.toHaveBeenCalled();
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
