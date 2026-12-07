import { onBeforeUnmount, ref, type ComputedRef } from 'vue';
import { commercialCatalog } from '@/core/api';
import { RequestAbortedError, SupersededOperationError } from '@/shared/api/errors';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type {
  EffectiveEntitlements,
  Invoice,
  Payment,
  Plan,
  PlanChange,
  SavedPaymentMethod,
  Subscription,
} from '@/shared/types';

export interface BillingOverviewLoadResult {
  recovered: BillingState;
  plans: Plan[];
}

export interface BillingOverviewOptions {
  onLoaded: (result: BillingOverviewLoadResult) => void;
}

/**
 * Owns the server snapshot for the billing page. One compound load fetches every card's data;
 * cards must not start their own snapshot reads.
 */
export function useBillingOverview(
  accountId: ComputedRef<string>,
  billingApi: CommercialBillingApi,
  options: BillingOverviewOptions,
) {
  const billingState = ref<BillingState | null>(null);
  const entitlements = ref<EffectiveEntitlements | null>(null);
  const subscription = ref<Subscription | null>(null);
  const methods = ref<SavedPaymentMethod[]>([]);
  const catalogPlans = ref<Plan[]>([]);
  const lastInvoice = ref<Invoice | null>(null);
  const lastPayment = ref<Payment | null>(null);
  const planChange = ref<PlanChange | null>(null);
  const loading = ref(true);
  const loadError = ref<string | null>(null);
  let live = true;
  let loadGeneration = 0;

  onBeforeUnmount(() => {
    live = false;
    loadGeneration += 1;
  });

  async function load(): Promise<void> {
    const id = accountId.value;
    const generation = ++loadGeneration;
    const current = () => live && generation === loadGeneration && id === accountId.value;
    if (id === '') {
      return;
    }
    loading.value = true;
    loadError.value = null;
    try {
      const [nextEntitlements, catalog, recovered, methodList] = await Promise.all([
        billingApi.entitlements(id),
        commercialCatalog.listPlans(),
        billingApi.state(id),
        billingApi.paymentMethods(id),
      ]);
      if (!current()) {
        return;
      }
      const [nextSubscription, nextInvoice, nextPayment, nextChange] = await Promise.all([
        recovered.subscription_id ? billingApi.subscription(id, recovered.subscription_id) : null,
        recovered.latest_invoice_id ? billingApi.invoice(id, recovered.latest_invoice_id) : null,
        recovered.latest_payment_id ? billingApi.payment(id, recovered.latest_payment_id) : null,
        recovered.plan_change_id ? billingApi.planChange(id, recovered.plan_change_id) : null,
      ]);
      if (!current()) return;
      billingState.value = recovered;
      subscription.value = nextSubscription;
      lastInvoice.value = nextInvoice;
      lastPayment.value = nextPayment;
      planChange.value = nextChange;
      entitlements.value = nextEntitlements;
      catalogPlans.value = catalog.plans;
      methods.value = methodList.items;
      options.onLoaded({ recovered, plans: catalog.plans });
    } catch (error) {
      if (
        error instanceof RequestAbortedError ||
        error instanceof SupersededOperationError ||
        !current()
      ) {
        return;
      }
      loadError.value = resolveErrorMessage(error);
    } finally {
      if (current()) loading.value = false;
    }
  }

  /** Drop the previous account's snapshot and reject late responses before the next load. */
  function invalidate(): void {
    loadGeneration += 1;
    billingState.value = null;
    subscription.value = null;
    lastInvoice.value = null;
    lastPayment.value = null;
    planChange.value = null;
    entitlements.value = null;
    methods.value = [];
    catalogPlans.value = [];
  }

  return {
    billingState,
    entitlements,
    subscription,
    methods,
    catalogPlans,
    lastInvoice,
    lastPayment,
    planChange,
    loading,
    loadError,
    load,
    invalidate,
  };
}
