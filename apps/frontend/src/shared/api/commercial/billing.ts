import type { HttpClient } from '@/shared/api/http';
import { isBillingState, type BillingState } from './billingState';
import type {
  AutoRenewalDisabled,
  BillingProfilePayload,
  BillingProfileResult,
  CheckoutResult,
  EffectiveEntitlements,
  Invoice,
  Payment,
  PlanChange,
  PlanChangeCancelled,
  PlanChangeRequested,
  Receipt,
  Refund,
  RefundItemInput,
  RefundList,
  SavedPaymentMethod,
  SavedPaymentMethodList,
  Subscription,
  SubscriptionCancelled,
  SubscriptionCreated,
} from '@/shared/types';
import {
  isRecord,
  isString,
  isUuid,
  isNullableString,
  isAutoRenewalDisabled,
  isBillingProfileResult,
  isCheckoutResult,
  isEffectiveEntitlements,
  isInvoice,
  isPayment,
  isPlanChange,
  isPlanChangeCancelled,
  isPlanChangeRequested,
  isReceipt,
  isRefund,
  isRefundList,
  isSavedPaymentMethod,
  isSavedPaymentMethodList,
  isSubscription,
  isSubscriptionCancelled,
  isSubscriptionCreated,
} from '../guards';

export interface BillingRecipientAddress {
  installation_id: string;
  organization_id: string;
  account_id: string;
}
export interface BillingRecipientDeployment {
  deployment_id: string;
  installation_id: string;
  system_slug: string | null;
  binding_id: string | null;
  organization_id: string | null;
  account_id: string | null;
  status: 'none' | 'pending' | 'confirmed' | 'inactive';
}
export type BillingRecipientPage = { items: BillingRecipientDeployment[]; has_more: boolean };

export function parseRecipientAddress(address: string): BillingRecipientAddress | null {
  const parts = address.trim().toLowerCase().split(':');
  if (
    parts.length !== 3 ||
    !parts.every((part) => /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(part))
  )
    return null;
  const [installation_id, organization_id, account_id] = parts as [string, string, string];
  return { installation_id, organization_id, account_id };
}

function isRecipientPage(value: unknown): value is BillingRecipientPage {
  return (
    isRecord(value) &&
    typeof value.has_more === 'boolean' &&
    Array.isArray(value.items) &&
    value.items.every(
      (row: unknown) =>
        isRecord(row) &&
        isString(row.deployment_id) &&
        isString(row.installation_id) &&
        isNullableString(row.system_slug) &&
        isNullableString(row.binding_id) &&
        isNullableString(row.organization_id) &&
        isNullableString(row.account_id) &&
        (row.status === 'none'
          ? row.binding_id === null
          : !!row.binding_id &&
            (row.status === 'inactive' ||
              ((row.status === 'pending' || row.status === 'confirmed') &&
                !!row.account_id &&
                !!row.organization_id))),
    )
  );
}

export interface PaymentReturnStatus {
  payment_id: string;
  account_id: string;
  status: 'pending' | 'succeeded' | 'cancelled';
}

export interface CommercialBillingApi {
  recipients(
    accountId: string,
    offset: number,
    signal?: AbortSignal,
  ): Promise<BillingRecipientPage>;
  grantRecipient(
    accountId: string,
    deploymentId: string,
    body: BillingRecipientAddress,
  ): Promise<{ binding_id: string }>;
  revokeRecipient(accountId: string, deploymentId: string, bindingId: string): Promise<void>;
  state(accountId: string, limit?: number, offset?: number, query?: string): Promise<BillingState>;
  saveBillingProfile(
    accountId: string,
    payload: BillingProfilePayload,
  ): Promise<BillingProfileResult>;
  entitlements(accountId: string): Promise<EffectiveEntitlements>;
  createSubscription(
    accountId: string,
    planPriceId: string,
    quantity: number,
    idempotencyKey: string,
  ): Promise<SubscriptionCreated>;
  subscription(accountId: string, subscriptionId: string): Promise<Subscription>;
  cancelSubscription(
    accountId: string,
    subscriptionId: string,
    idempotencyKey: string,
  ): Promise<SubscriptionCancelled>;
  disableAutoRenewal(
    accountId: string,
    subscriptionId: string,
    idempotencyKey: string,
  ): Promise<AutoRenewalDisabled>;
  issueInvoice(accountId: string, subscriptionId: string, idempotencyKey: string): Promise<Invoice>;
  invoice(accountId: string, invoiceId: string): Promise<Invoice>;
  createPayment(accountId: string, invoiceId: string, idempotencyKey: string): Promise<Payment>;
  payment(accountId: string, paymentId: string): Promise<Payment>;
  checkout(
    accountId: string,
    paymentId: string,
    provider: string,
    method: string,
    savePaymentMethod: boolean,
    idempotencyKey: string,
    publicationId?: string | null,
  ): Promise<CheckoutResult>;
  resumeCheckout(accountId: string, paymentId: string, attemptId: string): Promise<CheckoutResult>;
  paymentMethods(accountId: string): Promise<SavedPaymentMethodList>;
  setDefaultPaymentMethod(
    accountId: string,
    methodId: string,
    idempotencyKey: string,
  ): Promise<SavedPaymentMethod>;
  disablePaymentMethod(accountId: string, methodId: string, idempotencyKey: string): Promise<void>;
  receipt(accountId: string, paymentId: string): Promise<Receipt>;
  refundReceipt(accountId: string, refundId: string): Promise<Receipt>;
  refunds(accountId: string, paymentId: string): Promise<RefundList>;
  createRefund(
    accountId: string,
    paymentId: string,
    items: RefundItemInput[],
    idempotencyKey: string,
  ): Promise<Refund>;
  refund(accountId: string, refundId: string): Promise<Refund>;
  requestPlanChange(
    accountId: string,
    subscriptionId: string,
    planPriceId: string,
    quantity: number,
    idempotencyKey: string,
  ): Promise<PlanChangeRequested>;
  planChange(accountId: string, changeId: string): Promise<PlanChange>;
  cancelPlanChange(
    accountId: string,
    changeId: string,
    idempotencyKey: string,
  ): Promise<PlanChangeCancelled>;
}

const accountBase = (accountId: string) => `/accounts/${encodeURIComponent(accountId)}`;

export function createCommercialBillingApi(http: HttpClient): CommercialBillingApi & {
  paymentReturnStatus(paymentId: string, signal: AbortSignal): Promise<PaymentReturnStatus>;
} {
  return {
    paymentReturnStatus: (paymentId, signal) =>
      http.get<PaymentReturnStatus>(`/me/payments/${encodeURIComponent(paymentId)}/return`, {
        signal,
        validate: (value: unknown): value is PaymentReturnStatus =>
          isRecord(value) &&
          isUuid(value.payment_id) &&
          value.payment_id === paymentId &&
          isUuid(value.account_id) &&
          (value.status === 'pending' ||
            value.status === 'succeeded' ||
            value.status === 'cancelled'),
      }),
    recipients: (accountId, offset, signal) =>
      http.get<BillingRecipientPage>(`${accountBase(accountId)}/billing-recipients`, {
        query: { offset },
        signal,
        validate: isRecipientPage,
      }),
    grantRecipient: (accountId, deploymentId, body) =>
      http.put<{ binding_id: string }>(
        `${accountBase(accountId)}/deployments/${encodeURIComponent(deploymentId)}/billing-recipient`,
        body,
        {
          validate: (v: unknown) => isRecord(v) && isString(v.binding_id),
        },
      ),
    revokeRecipient: (accountId, deploymentId, bindingId) =>
      http.request<void>(
        `${accountBase(accountId)}/deployments/${encodeURIComponent(deploymentId)}/billing-recipient/${encodeURIComponent(bindingId)}`,
        { method: 'DELETE' },
      ),
    state: (accountId, limit = 25, offset = 0, query = '') =>
      http.get<BillingState>(`${accountBase(accountId)}/billing-state`, {
        query: { limit, offset, q: query },
        validate: isBillingState,
      }),
    saveBillingProfile: (accountId, payload) =>
      http.put<BillingProfileResult>(`${accountBase(accountId)}/billing-profile`, payload, {
        validate: isBillingProfileResult,
      }),
    entitlements: (accountId) =>
      http.get<EffectiveEntitlements>(`${accountBase(accountId)}/entitlements`, {
        validate: isEffectiveEntitlements,
      }),
    createSubscription: (accountId, planPriceId, quantity, idempotencyKey) =>
      http.post<SubscriptionCreated>(
        `${accountBase(accountId)}/subscriptions`,
        { plan_price_id: planPriceId, quantity },
        { idempotencyKey, validate: isSubscriptionCreated },
      ),
    subscription: (accountId, subscriptionId) =>
      http.get<Subscription>(
        `${accountBase(accountId)}/subscriptions/${encodeURIComponent(subscriptionId)}`,
        { validate: isSubscription },
      ),
    cancelSubscription: (accountId, subscriptionId, idempotencyKey) =>
      http.post<SubscriptionCancelled>(
        `${accountBase(accountId)}/subscriptions/${encodeURIComponent(subscriptionId)}/cancel`,
        {},
        { idempotencyKey, validate: isSubscriptionCancelled },
      ),
    disableAutoRenewal: (accountId, subscriptionId, idempotencyKey) =>
      http.post<AutoRenewalDisabled>(
        `${accountBase(accountId)}/subscriptions/${encodeURIComponent(subscriptionId)}/auto-renew/cancel`,
        {},
        { idempotencyKey, validate: isAutoRenewalDisabled },
      ),
    issueInvoice: (accountId, subscriptionId, idempotencyKey) =>
      http.post<Invoice>(
        `${accountBase(accountId)}/subscriptions/${encodeURIComponent(subscriptionId)}/invoice`,
        {},
        { idempotencyKey, validate: isInvoice },
      ),
    invoice: (accountId, invoiceId) =>
      http.get<Invoice>(`${accountBase(accountId)}/invoices/${encodeURIComponent(invoiceId)}`, {
        validate: isInvoice,
      }),
    createPayment: (accountId, invoiceId, idempotencyKey) =>
      http.post<Payment>(
        `${accountBase(accountId)}/invoices/${encodeURIComponent(invoiceId)}/payment`,
        {},
        { idempotencyKey, validate: isPayment },
      ),
    payment: (accountId, paymentId) =>
      http.get<Payment>(`${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}`, {
        validate: isPayment,
      }),
    checkout: (
      accountId,
      paymentId,
      provider,
      method,
      savePaymentMethod,
      idempotencyKey,
      publicationId,
    ) =>
      http.post<CheckoutResult>(
        `${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}/checkout`,
        {
          provider,
          method,
          save_payment_method: savePaymentMethod,
          ...(publicationId ? { offer_version: publicationId } : {}),
          ...(publicationId && savePaymentMethod ? { recurring_version: publicationId } : {}),
        },
        { idempotencyKey, validate: isCheckoutResult },
      ),
    resumeCheckout: (accountId, paymentId, attemptId) =>
      http.post<CheckoutResult>(
        `${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}/attempts/${encodeURIComponent(attemptId)}/resume`,
        {},
        {
          validate: (value): value is CheckoutResult =>
            isCheckoutResult(value) &&
            value.payment_id === paymentId &&
            value.attempt_id === attemptId,
        },
      ),
    paymentMethods: (accountId) =>
      http.get<SavedPaymentMethodList>(`${accountBase(accountId)}/payment-methods`, {
        validate: isSavedPaymentMethodList,
      }),
    setDefaultPaymentMethod: (accountId, methodId, idempotencyKey) =>
      http.post<SavedPaymentMethod>(
        `${accountBase(accountId)}/payment-methods/${encodeURIComponent(methodId)}/default`,
        {},
        { idempotencyKey, validate: isSavedPaymentMethod },
      ),
    disablePaymentMethod: (accountId, methodId, idempotencyKey) =>
      http.request<void>(
        `${accountBase(accountId)}/payment-methods/${encodeURIComponent(methodId)}`,
        {
          method: 'DELETE',
          body: {},
          idempotencyKey,
        },
      ),
    receipt: (accountId, paymentId) =>
      http.get<Receipt>(
        `${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}/receipt`,
        { validate: isReceipt },
      ),
    refundReceipt: (accountId, refundId) =>
      http.get<Receipt>(
        `${accountBase(accountId)}/refunds/${encodeURIComponent(refundId)}/receipt`,
        { validate: isReceipt },
      ),
    refunds: (accountId, paymentId) =>
      http.get<RefundList>(
        `${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}/refunds`,
        { validate: isRefundList },
      ),
    createRefund: (accountId, paymentId, items, idempotencyKey) =>
      http.post<Refund>(
        `${accountBase(accountId)}/payments/${encodeURIComponent(paymentId)}/refunds`,
        { items },
        { idempotencyKey, validate: isRefund },
      ),
    refund: (accountId, refundId) =>
      http.get<Refund>(`${accountBase(accountId)}/refunds/${encodeURIComponent(refundId)}`, {
        validate: isRefund,
      }),
    requestPlanChange: (accountId, subscriptionId, planPriceId, quantity, idempotencyKey) =>
      http.post<PlanChangeRequested>(
        `${accountBase(accountId)}/subscriptions/${encodeURIComponent(subscriptionId)}/plan-changes`,
        { plan_price_id: planPriceId, quantity },
        { idempotencyKey, validate: isPlanChangeRequested },
      ),
    planChange: (accountId, changeId) =>
      http.get<PlanChange>(
        `${accountBase(accountId)}/plan-changes/${encodeURIComponent(changeId)}`,
        { validate: isPlanChange },
      ),
    cancelPlanChange: (accountId, changeId, idempotencyKey) =>
      http.post<PlanChangeCancelled>(
        `${accountBase(accountId)}/plan-changes/${encodeURIComponent(changeId)}/cancel`,
        {},
        { idempotencyKey, validate: isPlanChangeCancelled },
      ),
  };
}
