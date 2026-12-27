import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { sessionEpoch } from '@/core/auth/session';
import { formatMoney } from '@/shared/formatting/money';
import type {
  CheckoutResult,
  Invoice,
  Payment,
  Plan,
  PlanChange,
  PlanPrice,
  Subscription,
} from '@/shared/types';
import {
  billingPeriodLabel,
  paymentReview,
  resumableAttempt,
  useCheckoutResume,
} from './billingPresentation';

export interface BillingCheckoutOptions {
  accountId: ComputedRef<string>;
  billingApi: CommercialBillingApi;
  canManage: ComputedRef<boolean>;
  perform: (action: () => Promise<void>, successMessage?: string) => Promise<void>;
  actionBusy: Ref<boolean>;
  catalogPlans: Ref<Plan[]>;
  billingState: Ref<BillingState | null>;
  subscription: Ref<Subscription | null>;
  lastInvoice: Ref<Invoice | null>;
  lastPayment: Ref<Payment | null>;
  planChange: Ref<PlanChange | null>;
  loadAccount: (id: string) => Promise<void>;
  translate: (key: string) => string;
  has: (key: string) => boolean;
  locale: Ref<string>;
}

interface CheckoutFlow {
  subscriptionKey: string;
  invoiceKey: string;
  paymentKey: string;
  subscriptionId: string | null;
  invoice: Invoice | null;
  payment: Payment | null;
}

interface InvoiceFlow {
  invoiceId: string;
  paymentKey: string;
  payment: Payment | null;
}
type CheckoutNotice = Pick<CheckoutResult, 'payment_id' | 'status' | 'confirmation'> & {
  attempt_id?: string;
};

export function useBillingCheckout(options: BillingCheckoutOptions) {
  const {
    accountId,
    billingApi,
    canManage,
    perform,
    actionBusy,
    catalogPlans,
    billingState,
    subscription,
    lastInvoice,
    lastPayment,
    planChange,
    loadAccount,
    translate,
    has,
    locale,
  } = options;

  const selectedPriceId = ref('');
  let appliedPrice: string | null = null;
  const quantity = ref(1);
  const checkoutProvider = ref('');
  const checkoutMethod = ref('');
  const savePaymentMethod = ref(false);
  const acceptOffer = ref(false);
  const checkoutResult = ref<CheckoutNotice | null>(null);
  const changeTargetPriceId = ref('');
  const changeQuantity = ref(1);
  const checkoutFlow = ref<CheckoutFlow | null>(null);
  const invoiceFlow = ref<InvoiceFlow | null>(null);
  const planChangeKey = ref<string | null>(null);
  let request: { target: string; key: string; save: boolean } | null = null;

  const pendingPayment = computed(() =>
    lastPayment.value?.id === billingState.value?.pending_payment_id ? lastPayment.value : null,
  );
  const resumeAttemptId = useCheckoutResume(() => pendingPayment.value);
  const hasPendingAttempt = computed(
    () => pendingPayment.value?.attempts.some((attempt) => attempt.status === 'pending') ?? false,
  );
  const retryAfterDecline = computed(
    () =>
      !hasPendingAttempt.value &&
      pendingPayment.value?.attempts.some(
        (attempt) => attempt.status === 'cancelled' || attempt.status === 'failed',
      ),
  );
  const checkoutMessage = computed(() => {
    const review = paymentReview(pendingPayment.value);
    const result = checkoutResult.value;
    if (review) {
      if (!resumeAttemptId.value) return 'billing.status.' + review;
      if (
        result?.payment_id !== pendingPayment.value?.id ||
        result?.attempt_id !== resumeAttemptId.value
      )
        return 'billing.resumeCheckoutHint';
    }
    if (!result) return null;
    const payment = lastPayment.value?.id === result.payment_id ? lastPayment.value : null;
    if (payment?.status === 'succeeded' || result.status === 'succeeded')
      return 'billing.paymentReturnSucceeded';
    if (payment?.status === 'cancelled') return 'billing.paymentReturnCancelled';
    const attempt = payment?.attempts.find((row) => row.id === result.attempt_id);
    if (
      result.status === 'cancelled' ||
      attempt?.status === 'cancelled' ||
      attempt?.status === 'failed'
    )
      return 'billing.checkoutDeclined';
    if (
      result.status === 'pending' &&
      result.confirmation?.url &&
      payment?.status !== 'waiting_for_capture'
    )
      return 'billing.checkoutReady';
    return 'billing.paymentReturnPending';
  });

  const priceOptions = computed(() =>
    catalogPlans.value.flatMap((plan) =>
      plan.prices.map((price) => ({
        value: price.id,
        label: `${plan.name} · ${billingPeriodLabel(price.billing_period, has, translate)} · ${formatMoney(price.amount_minor, price.currency, locale.value)}`,
      })),
    ),
  );

  const selectedPrice = computed<PlanPrice | null>(() => {
    for (const plan of catalogPlans.value) {
      const price = plan.prices.find((item) => item.id === selectedPriceId.value);
      if (price !== undefined) {
        return price;
      }
    }
    return null;
  });

  const availableProviders = computed(() => {
    const currency =
      pendingPayment.value?.currency ??
      (billingState.value?.pending_invoice_id
        ? lastInvoice.value?.currency
        : selectedPrice.value?.currency);
    return (billingState.value?.payment_providers ?? []).filter(
      (item) => item.currency === currency,
    );
  });
  const chosenProvider = computed(() =>
    availableProviders.value.find((item) => item.provider === checkoutProvider.value),
  );
  const availableMethods = computed(() => chosenProvider.value?.methods ?? []);
  const currentMethod = computed(() =>
    availableMethods.value.find((item) => item.code === checkoutMethod.value),
  );
  const canCheckout = computed(
    () =>
      (!paymentReview(pendingPayment.value) || resumeAttemptId.value !== null) &&
      (hasPendingAttempt.value ||
        (currentMethod.value !== undefined &&
          (!chosenProvider.value?.publication_id || acceptOffer.value))),
  );
  watch(
    availableProviders,
    (providers) => {
      if (!providers.some((item) => item.provider === checkoutProvider.value)) {
        checkoutProvider.value = providers[0]?.provider ?? '';
      }
    },
    { immediate: true, flush: 'sync' },
  );
  watch(
    availableMethods,
    (methods) => {
      if (!methods.some((item) => item.code === checkoutMethod.value)) {
        checkoutMethod.value = methods[0]?.code ?? '';
      }
    },
    { immediate: true, flush: 'sync' },
  );
  watch(
    [checkoutProvider, checkoutMethod, () => chosenProvider.value?.publication_id],
    () => {
      savePaymentMethod.value = false;
      acceptOffer.value = false;
    },
    { flush: 'sync' },
  );

  const planChangeRequested = computed(
    () => planChange.value !== null && planChange.value.status !== 'cancelled',
  );
  const canPayPlanChange = computed(
    () =>
      canManage.value &&
      planChange.value?.status === 'payment_required' &&
      planChange.value.invoice_id !== null,
  );

  watch([selectedPriceId, quantity], () => {
    if (!actionBusy.value) checkoutFlow.value = null;
  });

  watch([changeTargetPriceId, changeQuantity], () => {
    planChangeKey.value = null;
  });

  function applyCatalogSelection(requestedPlan: string): void {
    if (subscription.value?.status === 'active') checkoutFlow.value = null;
    const available = (id: string) => priceOptions.value.some((option) => option.value === id);
    // Apply the URL once per selection. A subsequent refresh must preserve the
    // user's edits and never silently substitute another price for a missing one.
    if (appliedPrice !== requestedPlan) {
      appliedPrice = requestedPlan;
      const price = requestedPlan || priceOptions.value[0]?.value || '';
      selectedPriceId.value = available(price) ? price : '';
      changeTargetPriceId.value = selectedPriceId.value;
    } else {
      if (!available(selectedPriceId.value)) selectedPriceId.value = '';
      if (!available(changeTargetPriceId.value)) changeTargetPriceId.value = '';
    }
  }

  // A declined attempt is terminal, but its invoice can still be paid. A pending
  // attempt must keep its method and key across retries of any entry point.
  async function checkoutPayment(account: string, payment: Payment): Promise<void> {
    if (paymentReview(payment)) return;
    const active = payment.attempts.find((attempt) => attempt.status === 'pending');
    const provider = active?.provider ?? checkoutProvider.value;
    const method = active?.method_type ?? checkoutMethod.value;
    if (payment.status !== 'pending') {
      checkoutResult.value = { payment_id: payment.id, status: payment.status, confirmation: null };
      return;
    }
    const terminal = payment.attempts
      .filter((attempt) => attempt.status === 'cancelled' || attempt.status === 'failed')
      .map((attempt) => attempt.id);
    const providerOptions = billingState.value?.payment_providers.find(
      (item) => item.provider === provider && item.currency === payment.currency,
    );
    const selected = providerOptions?.methods.find((item) => item.code === method);
    if (!active && !selected) throw new Error(translate('billing.noCheckoutMethods'));
    const publication = active ? active.publication_id : providerOptions?.publication_id;
    if (!active && publication && !acceptOffer.value)
      throw new Error(translate('billing.offerRequired'));
    const target = JSON.stringify([account, payment.id, provider, method, terminal, publication]);
    const save =
      active?.save_payment_method ?? (selected?.can_save === true && savePaymentMethod.value);
    if (request?.target !== target || request.save !== save) {
      request = { target, key: createIdempotencyKey(), save };
    }
    checkoutResult.value = await billingApi.checkout(
      account,
      payment.id,
      provider,
      method,
      save,
      request.key,
      publication,
    );
    if (checkoutResult.value.status === 'cancelled') request = null;
  }

  async function startSubscription(): Promise<void> {
    if (
      !canManage.value ||
      (selectedPrice.value?.amount_minor !== 0 && !canCheckout.value) ||
      (subscription.value?.status !== 'draft' && selectedPrice.value === null) ||
      quantity.value < 1
    ) {
      return;
    }
    const account = accountId.value;
    const price = selectedPriceId.value;
    const units = quantity.value;
    await perform(async () => {
      checkoutResult.value = null;
      const current = checkoutFlow.value ?? {
        subscriptionKey: createIdempotencyKey(),
        invoiceKey: createIdempotencyKey(),
        paymentKey: createIdempotencyKey(),
        subscriptionId: subscription.value?.status === 'draft' ? subscription.value.id : null,
        invoice: null,
        payment: null,
      };
      checkoutFlow.value = current;

      if (current.subscriptionId === null) {
        const created = await billingApi.createSubscription(
          account,
          price,
          units,
          current.subscriptionKey,
        );
        current.subscriptionId = created.id;
      }
      if (current.invoice === null) {
        current.invoice = await billingApi.issueInvoice(
          account,
          current.subscriptionId,
          current.invoiceKey,
        );
        lastInvoice.value = current.invoice;
      }
      if (current.payment === null) {
        current.payment = await billingApi.createPayment(
          account,
          current.invoice.id,
          current.paymentKey,
        );
      } else {
        current.payment = await billingApi.payment(account, current.payment.id);
      }
      lastPayment.value = current.payment;
      await checkoutPayment(account, current.payment);
    });
  }

  async function payInvoiceById(invoiceId: string): Promise<void> {
    const account = accountId.value;
    const epoch = sessionEpoch.value;
    if (!canManage.value) {
      await loadAccount(accountId.value);
    }
    if (!canManage.value || accountId.value !== account || sessionEpoch.value !== epoch) {
      return;
    }
    await perform(async () => {
      checkoutResult.value = null;
      const current =
        invoiceFlow.value?.invoiceId === invoiceId
          ? invoiceFlow.value
          : {
              invoiceId,
              paymentKey: createIdempotencyKey(),
              payment: null,
            };
      invoiceFlow.value = current;
      current.payment = current.payment
        ? await billingApi.payment(account, current.payment.id)
        : await billingApi.createPayment(account, invoiceId, current.paymentKey);
      lastPayment.value = current.payment;
      await checkoutPayment(account, current.payment);
    });
  }

  async function payPlanChange(): Promise<void> {
    const account = accountId.value;
    const epoch = sessionEpoch.value;
    if (!canManage.value) {
      await loadAccount(accountId.value);
    }
    if (!canManage.value || accountId.value !== account || sessionEpoch.value !== epoch) {
      return;
    }
    const paymentId = planChange.value?.payment_id;
    if (paymentId) {
      await continuePayment(paymentId);
      return;
    }
    const invoiceId = planChange.value?.invoice_id;
    if (invoiceId !== null && invoiceId !== undefined) {
      await payInvoiceById(invoiceId);
    }
  }

  async function continuePayment(paymentId: string, displayedAttemptId?: string): Promise<void> {
    const account = accountId.value;
    const epoch = sessionEpoch.value;
    const current = () =>
      canManage.value && accountId.value === account && sessionEpoch.value === epoch;
    const shown = lastPayment.value?.id === paymentId ? lastPayment.value : null;
    const resumeId = displayedAttemptId ?? resumableAttempt(shown)?.id;
    if (!resumeId && paymentReview(shown)) return;
    if (!canManage.value) await loadAccount(account);
    if (!current()) return;
    await perform(async () => {
      checkoutResult.value = null;
      const payment = await billingApi.payment(account, paymentId);
      if (!current() || payment.id !== paymentId) return;
      lastPayment.value = payment;
      if (resumeId) {
        // Never turn a stale resume action into a new checkout or a different attempt.
        if (resumableAttempt(payment)?.id !== resumeId) return;
        const result = await billingApi.resumeCheckout(account, paymentId, resumeId);
        if (current()) checkoutResult.value = result;
        return;
      }
      await checkoutPayment(account, payment);
    });
  }

  function onPlanChange(value: string | number | string[]): void {
    const next = Array.isArray(value) ? (value[0] ?? '') : String(value);
    if (subscription.value !== null) {
      changeTargetPriceId.value = next;
    } else {
      selectedPriceId.value = next;
    }
  }

  function onQuantityChange(value: string | number): void {
    const parsed = Number(value);
    if (Number.isFinite(parsed) && parsed >= 1) {
      if (subscription.value !== null) {
        changeQuantity.value = parsed;
      } else {
        quantity.value = parsed;
      }
    }
  }

  async function requestPlanChange(): Promise<void> {
    if (!canManage.value || subscription.value === null || changeTargetPriceId.value === '') {
      return;
    }
    const account = accountId.value;
    const from = subscription.value.id;
    const price = changeTargetPriceId.value;
    const units = changeQuantity.value;
    await perform(async () => {
      const key = (planChangeKey.value ??= createIdempotencyKey());
      const requested = await billingApi.requestPlanChange(account, from, price, units, key);
      planChange.value = await billingApi.planChange(account, requested.id);
    }, translate('billing.planChangeRequested'));
  }

  async function cancelPlanChange(): Promise<void> {
    if (planChange.value === null) {
      return;
    }
    const account = accountId.value;
    const id = planChange.value.id;
    const key = createIdempotencyKey();
    await perform(async () => {
      await billingApi.cancelPlanChange(account, id, key);
      planChange.value = null;
    }, translate('billing.planChangeCancelled'));
  }

  function prepareCancellation(kind: 'renewal' | 'subscription'): (() => Promise<void>) | null {
    if (!canManage.value || subscription.value === null) return null;
    const id = subscription.value.id;
    const account = accountId.value;
    const key = createIdempotencyKey();
    return async () => {
      if (kind === 'renewal') await billingApi.disableAutoRenewal(account, id, key);
      else await billingApi.cancelSubscription(account, id, key);
    };
  }

  function openCheckout(): void {
    const url = checkoutResult.value?.confirmation?.url;
    if (
      checkoutMessage.value === 'billing.checkoutReady' &&
      canManage.value &&
      !actionBusy.value &&
      url
    ) {
      window.location.assign(url);
    }
  }

  function resumeBilling(): void {
    if (billingState.value?.pending_payment_id)
      void continuePayment(billingState.value.pending_payment_id);
    else if (billingState.value?.pending_invoice_id)
      void payInvoiceById(billingState.value.pending_invoice_id);
    else if (subscription.value?.status === 'draft') void startSubscription();
  }

  function reset(): void {
    checkoutFlow.value = null;
    invoiceFlow.value = null;
    request = null;
    checkoutProvider.value = '';
    checkoutMethod.value = '';
    savePaymentMethod.value = false;
    acceptOffer.value = false;
    planChangeKey.value = null;
    checkoutResult.value = null;
    appliedPrice = null;
    selectedPriceId.value = '';
    changeTargetPriceId.value = '';
    quantity.value = 1;
    changeQuantity.value = 1;
  }

  return {
    selectedPriceId,
    quantity,
    availableProviders,
    canCheckout,
    checkoutProvider,
    checkoutMethod,
    savePaymentMethod,
    acceptOffer,
    checkoutMessage,
    hasPendingAttempt,
    retryAfterDecline,
    changeTargetPriceId,
    changeQuantity,
    priceOptions,
    selectedPrice,
    planChangeRequested,
    canPayPlanChange,
    applyCatalogSelection,
    onPlanChange,
    onQuantityChange,
    startSubscription,
    payInvoiceById,
    payPlanChange,
    continuePayment,
    requestPlanChange,
    cancelPlanChange,
    prepareCancellation,
    openCheckout,
    resumeBilling,
    reset,
  };
}
