import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { formatMoney } from '@/shared/formatting/money';
import type {
  CheckoutResult,
  EffectiveEntitlements,
  Invoice,
  Payment,
  Plan,
  PlanChange,
  PlanPrice,
  Subscription,
} from '@/shared/types';
import { billingPeriodLabel } from './billingPresentation';

export interface BillingCheckoutOptions {
  accountId: ComputedRef<string>;
  billingApi: CommercialBillingApi;
  canManage: ComputedRef<boolean>;
  perform: (action: () => Promise<void>, successMessage?: string) => Promise<void>;
  actionBusy: Ref<boolean>;
  catalogPlans: Ref<Plan[]>;
  billingState: Ref<BillingState | null>;
  subscription: Ref<Subscription | null>;
  entitlements: Ref<EffectiveEntitlements | null>;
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
  checkoutKey: string;
  subscriptionId: string | null;
  invoice: Invoice | null;
  payment: Payment | null;
}

interface InvoiceFlow {
  invoiceId: string;
  paymentKey: string;
  checkoutKey: string;
  payment: Payment | null;
}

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
    entitlements,
    lastInvoice,
    lastPayment,
    planChange,
    loadAccount,
    translate,
    has,
    locale,
  } = options;

  const selectedPriceId = ref('');
  const quantity = ref(1);
  const checkoutMethod = ref<'bank_card' | 'sbp'>('bank_card');
  const savePaymentMethod = ref(true);
  const checkoutResult = ref<CheckoutResult | null>(null);
  const changeTargetPriceId = ref('');
  const changeQuantity = ref(1);
  const checkoutFlow = ref<CheckoutFlow | null>(null);
  const invoiceFlow = ref<InvoiceFlow | null>(null);
  const planChangeKey = ref<string | null>(null);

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
    if (!actionBusy.value) {
      checkoutFlow.value = null;
      checkoutResult.value = null;
    }
  });

  watch(checkoutMethod, () => {
    if (checkoutFlow.value !== null && !actionBusy.value) {
      checkoutFlow.value.checkoutKey = createIdempotencyKey();
      checkoutResult.value = null;
    }
  });

  watch([changeTargetPriceId, changeQuantity], () => {
    planChangeKey.value = null;
  });

  function applyCatalogSelection(requestedPlan: string): void {
    if (
      requestedPlan !== '' &&
      priceOptions.value.some((option) => option.value === requestedPlan)
    ) {
      selectedPriceId.value = requestedPlan;
    } else if (selectedPriceId.value === '') {
      selectedPriceId.value = priceOptions.value[0]?.value ?? '';
    }
    if (changeTargetPriceId.value === '') {
      changeTargetPriceId.value = selectedPriceId.value;
    }
    if (
      subscription.value !== null &&
      !priceOptions.value.some((option) => option.value === changeTargetPriceId.value)
    ) {
      changeTargetPriceId.value = subscription.value.items[0]?.price.id ?? selectedPriceId.value;
    }
  }

  async function startSubscription(): Promise<void> {
    if (
      !canManage.value ||
      (subscription.value?.status !== 'draft' && selectedPrice.value === null) ||
      quantity.value < 1
    ) {
      return;
    }
    await perform(async () => {
      const current = checkoutFlow.value ?? {
        subscriptionKey: createIdempotencyKey(),
        invoiceKey: createIdempotencyKey(),
        paymentKey: createIdempotencyKey(),
        checkoutKey: createIdempotencyKey(),
        subscriptionId: subscription.value?.status === 'draft' ? subscription.value.id : null,
        invoice: null,
        payment: null,
      };
      checkoutFlow.value = current;

      if (current.subscriptionId === null) {
        const created = await billingApi.createSubscription(
          accountId.value,
          selectedPriceId.value,
          quantity.value,
          current.subscriptionKey,
        );
        current.subscriptionId = created.id;
      }
      if (current.invoice === null) {
        current.invoice = await billingApi.issueInvoice(
          accountId.value,
          current.subscriptionId,
          current.invoiceKey,
        );
        lastInvoice.value = current.invoice;
      }
      if (current.payment === null) {
        current.payment = await billingApi.createPayment(
          accountId.value,
          current.invoice.id,
          current.paymentKey,
        );
        lastPayment.value = current.payment;
      }
      checkoutResult.value =
        current.payment.status === 'succeeded'
          ? null
          : await billingApi.checkout(
              accountId.value,
              current.payment.id,
              checkoutMethod.value,
              savePaymentMethod.value,
              current.checkoutKey,
            );
      subscription.value = await billingApi.subscription(accountId.value, current.subscriptionId);
      entitlements.value = await billingApi.entitlements(accountId.value);
    }, translate('billing.checkoutReady'));
  }

  async function payInvoiceById(invoiceId: string): Promise<void> {
    if (!canManage.value) {
      await loadAccount(accountId.value);
    }
    if (!canManage.value) {
      return;
    }
    await perform(async () => {
      const current =
        invoiceFlow.value?.invoiceId === invoiceId
          ? invoiceFlow.value
          : {
              invoiceId,
              paymentKey: createIdempotencyKey(),
              checkoutKey: createIdempotencyKey(),
              payment: null,
            };
      invoiceFlow.value = current;
      current.payment ??= await billingApi.createPayment(
        accountId.value,
        invoiceId,
        current.paymentKey,
      );
      checkoutResult.value =
        current.payment.status === 'succeeded'
          ? null
          : await billingApi.checkout(
              accountId.value,
              current.payment.id,
              checkoutMethod.value,
              savePaymentMethod.value,
              current.checkoutKey,
            );
      lastInvoice.value = await billingApi.invoice(accountId.value, invoiceId);
      lastPayment.value = current.payment;
    }, translate('billing.checkoutReady'));
  }

  async function payPlanChange(): Promise<void> {
    if (!canManage.value) {
      await loadAccount(accountId.value);
    }
    if (!canManage.value) {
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

  async function continuePayment(paymentId: string): Promise<void> {
    if (!canManage.value) {
      await loadAccount(accountId.value);
    }
    if (!canManage.value) {
      return;
    }
    await perform(async () => {
      checkoutResult.value = await billingApi.checkout(
        accountId.value,
        paymentId,
        checkoutMethod.value,
        savePaymentMethod.value,
        createIdempotencyKey(),
      );
      lastPayment.value = await billingApi.payment(accountId.value, paymentId);
    }, translate('billing.checkoutReady'));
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
    await perform(async () => {
      planChangeKey.value ??= createIdempotencyKey();
      const requested = await billingApi.requestPlanChange(
        accountId.value,
        subscription.value!.id,
        changeTargetPriceId.value,
        changeQuantity.value,
        planChangeKey.value,
      );
      planChange.value = await billingApi.planChange(accountId.value, requested.id);
    }, translate('billing.planChangeRequested'));
  }

  async function cancelPlanChange(): Promise<void> {
    if (planChange.value === null) {
      return;
    }
    await perform(async () => {
      await billingApi.cancelPlanChange(
        accountId.value,
        planChange.value!.id,
        createIdempotencyKey(),
      );
      planChange.value = null;
    }, translate('billing.planChangeCancelled'));
  }

  async function cancelAutoRenew(): Promise<void> {
    if (subscription.value === null) {
      return;
    }
    await billingApi.disableAutoRenewal(
      accountId.value,
      subscription.value!.id,
      createIdempotencyKey(),
    );
    subscription.value = await billingApi.subscription(accountId.value, subscription.value!.id);
  }

  async function cancelSubscription(): Promise<void> {
    if (subscription.value === null) {
      return;
    }
    await billingApi.cancelSubscription(
      accountId.value,
      subscription.value!.id,
      createIdempotencyKey(),
    );
    subscription.value = await billingApi.subscription(accountId.value, subscription.value!.id);
  }

  function openCheckout(): void {
    const url = checkoutResult.value?.confirmation?.url;
    if (url !== undefined) {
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
    checkoutResult.value = null;
    selectedPriceId.value = '';
    changeTargetPriceId.value = '';
  }

  return {
    selectedPriceId,
    quantity,
    checkoutMethod,
    savePaymentMethod,
    checkoutResult,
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
    cancelAutoRenew,
    cancelSubscription,
    openCheckout,
    resumeBilling,
    reset,
  };
}
