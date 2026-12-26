import { computed, onBeforeUnmount, reactive, ref, type ComputedRef, type Ref } from 'vue';
import { sessionEpoch } from '@/core/auth/session';
import { SupersededOperationError } from '@/shared/api/errors';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatMoney } from '@/shared/formatting/money';
import type { Invoice, Payment, PlanChange, Receipt, Refund, RefundList } from '@/shared/types';
import {
  refundableAmount,
  remainingRefundLines,
  refundSelection,
  type RefundLine,
} from './refundItems';

export interface BillingDocumentsOptions {
  accountId: ComputedRef<string>;
  billingApi: CommercialBillingApi;
  canManage: ComputedRef<boolean>;
  actionBusy: Ref<boolean>;
  askConfirm: (
    title: string,
    description: string,
    label: string,
    action: () => Promise<void>,
    successMessage?: string,
  ) => void;
  showToast: (message: string, kind: 'success' | 'info' | 'error') => void;
  locale: Readonly<Ref<string>>;
  translate: (key: string, values?: Record<string, string>) => string;
}

export function useBillingDocuments(options: BillingDocumentsOptions) {
  const { accountId, billingApi, canManage, actionBusy, askConfirm, showToast, locale, translate } =
    options;

  const invoiceDoc = ref<Invoice | null>(null);
  const paymentDoc = ref<Payment | null>(null);
  const receiptDoc = ref<Receipt | null>(null);
  const refundsDoc = ref<RefundList | null>(null);
  const refundDoc = ref<Refund | null>(null);
  const planChangeDoc = ref<PlanChange | null>(null);
  const documentError = ref<string | null>(null);
  const documentLoading = ref(false);
  const refundOpen = ref(false);
  const refundLines = ref<RefundLine[]>([]);
  const refundQuantities = reactive<Record<string, number>>({});
  const refundError = ref<string | null>(null);
  let live = true;
  let documentGeneration = 0;

  const refundRequest = computed(() => {
    if (!paymentDoc.value) return null;
    try {
      return refundSelection(
        refundLines.value,
        refundQuantities,
        refundableAmount(paymentDoc.value),
      );
    } catch {
      return null;
    }
  });
  const refundTotal = computed(() => refundRequest.value?.total ?? 0);

  const hasDocuments = computed(
    () =>
      invoiceDoc.value !== null ||
      paymentDoc.value !== null ||
      receiptDoc.value !== null ||
      refundsDoc.value !== null ||
      planChangeDoc.value !== null,
  );

  onBeforeUnmount(() => {
    live = false;
    documentGeneration += 1;
  });

  async function loadDocument(action: (current: () => boolean) => Promise<void>): Promise<void> {
    const generation = ++documentGeneration;
    const epoch = sessionEpoch.value;
    const current = () => live && generation === documentGeneration && epoch === sessionEpoch.value;
    documentLoading.value = true;
    documentError.value = null;
    try {
      await action(current);
    } catch (error) {
      if (current() && !(error instanceof SupersededOperationError))
        documentError.value = resolveErrorMessage(error);
    } finally {
      if (current()) documentLoading.value = false;
    }
  }

  function viewInvoice(id: string): void {
    void loadDocument(async (current) => {
      const invoice = await billingApi.invoice(accountId.value, id);
      if (!current()) return;
      invoiceDoc.value = invoice;
      paymentDoc.value = null;
      receiptDoc.value = null;
      refundsDoc.value = null;
      refundDoc.value = null;
    });
  }

  function viewPayment(id: string): void {
    void loadDocument(async (current) => {
      const payment = await billingApi.payment(accountId.value, id);
      const invoice = await billingApi.invoice(accountId.value, payment.invoice_id);
      if (!current()) return;
      paymentDoc.value = payment;
      invoiceDoc.value = invoice;
      receiptDoc.value = null;
      refundsDoc.value = null;
      refundDoc.value = null;
    });
  }

  function viewPlanChange(id: string): void {
    void loadDocument(async (current) => {
      const change = await billingApi.planChange(accountId.value, id);
      if (current()) planChangeDoc.value = change;
    });
  }

  function openRefundDialog(): void {
    const payment = paymentDoc.value;
    const invoice = invoiceDoc.value;
    if (
      payment === null ||
      invoice === null ||
      !canManage.value ||
      !refundableAmount(payment) ||
      actionBusy.value
    ) {
      return;
    }
    void loadDocument(async (current) => {
      const [latest, list] = await Promise.all([
        billingApi.payment(accountId.value, payment.id),
        billingApi.refunds(accountId.value, payment.id),
      ]);
      if (!current()) return;
      paymentDoc.value = latest;
      if (!refundableAmount(latest)) return;
      const refunds = await Promise.all(
        list.items
          .filter((item) => item.status !== 'canceled')
          .map((item) => billingApi.refund(accountId.value, item.id)),
      );
      if (!current()) return;
      refundLines.value = remainingRefundLines(invoice.lines, refunds);
      for (const key of Object.keys(refundQuantities)) delete refundQuantities[key];
      for (const line of refundLines.value) refundQuantities[line.id] = line.remaining;
      refundError.value = null;
      refundOpen.value = true;
    });
  }

  function submitRefund(): void {
    const payment = paymentDoc.value;
    if (payment === null || !canManage.value || actionBusy.value) return;
    const selected = refundRequest.value;
    if (!selected) {
      refundError.value = translate('billing.refundSelectionInvalid');
      return;
    }
    const account = accountId.value;
    const key = createIdempotencyKey();
    const amount = formatMoney(selected.total, payment.currency, locale.value);
    refundOpen.value = false;
    askConfirm(
      translate('billing.refundTitle'),
      translate('billing.refundConfirmAmount', { amount }),
      translate('billing.refundPayment'),
      async () => {
        const refund = await billingApi.createRefund(account, payment.id, selected.items, key);
        if (refund.status === 'canceled') showToast(translate('billing.refundCancelled'), 'error');
        else if (refund.status === 'pending') showToast(translate('billing.refundPending'), 'info');
        else showToast(translate('billing.refundCreated'), 'success');
        if (paymentDoc.value?.id !== payment.id) return;
        refundDoc.value = refund;
        refundsDoc.value = null;
        paymentDoc.value = null;
        await loadDocument(async (current) => {
          const updated = await billingApi.payment(account, payment.id);
          if (current()) paymentDoc.value = updated;
        });
      },
    );
  }

  function viewReceipt(id: string, type: Receipt['type'] = 'payment'): void {
    receiptDoc.value = null;
    void loadDocument(async (current) => {
      const receipt = await (type === 'payment'
        ? billingApi.receipt(accountId.value, id)
        : billingApi.refundReceipt(accountId.value, id));
      if (current()) receiptDoc.value = receipt;
    });
  }

  function closeReceipt(): void {
    receiptDoc.value = null;
  }

  function viewRefunds(id: string): void {
    refundDoc.value = null;
    void loadDocument(async (current) => {
      const refunds = await billingApi.refunds(accountId.value, id);
      if (current()) refundsDoc.value = refunds;
    });
  }

  function viewRefund(id: string): void {
    refundDoc.value = null;
    void loadDocument(async (current) => {
      const refund = await billingApi.refund(accountId.value, id);
      if (current()) refundDoc.value = refund;
    });
  }

  function reset(): void {
    documentGeneration += 1;
    invoiceDoc.value = null;
    paymentDoc.value = null;
    receiptDoc.value = null;
    refundsDoc.value = null;
    refundDoc.value = null;
    planChangeDoc.value = null;
    documentLoading.value = false;
    documentError.value = null;
    refundOpen.value = false;
    refundError.value = null;
    refundLines.value = [];
    for (const key of Object.keys(refundQuantities)) delete refundQuantities[key];
  }

  return {
    invoiceDoc,
    paymentDoc,
    receiptDoc,
    refundsDoc,
    refundDoc,
    planChangeDoc,
    documentError,
    documentLoading,
    refundOpen,
    refundLines,
    refundQuantities,
    refundError,
    refundTotal,
    hasDocuments,
    viewInvoice,
    viewPayment,
    viewPlanChange,
    openRefundDialog,
    submitRefund,
    viewReceipt,
    closeReceipt,
    viewRefunds,
    viewRefund,
    reset,
  };
}
