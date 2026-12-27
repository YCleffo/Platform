<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialBilling } from '@/core/api';
import { useAccountStore } from '@/core/account/accountStore';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { useToast } from '@/shared/composables/useToast';
import type { SavedPaymentMethod } from '@/shared/types';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import ReauthenticateDialog from '@/modules/commercial/security/ReauthenticateDialog.vue';
import { useBillingApi } from './useBillingApi';
import { useBillingOverview } from './useBillingOverview';
import { useBillingCommand } from './useBillingCommand';
import { useBillingProfile } from './useBillingProfile';
import { useBillingCheckout } from './useBillingCheckout';
import { useBillingDocuments } from './useBillingDocuments';
import { useBillingHistory } from './useBillingHistory';
import SubscriptionCard from './SubscriptionCard.vue';
import PlanChangeCard from './PlanChangeCard.vue';
import PlanPickerCard from './PlanPickerCard.vue';
import BillingCheckoutMethod from './BillingCheckoutMethod.vue';
import BillingHistoryCard from './BillingHistoryCard.vue';
import BillingProfileCard from './BillingProfileCard.vue';
import PaymentMethodsCard from './PaymentMethodsCard.vue';
import BillingRecipientsCard from './BillingRecipientsCard.vue';
import { sessionEpoch } from '@/core/auth/session';
import BillingDocumentsCard from './BillingDocumentsCard.vue';
import RefundDialog from './RefundDialog.vue';
import CatalogReviewButton from '../account/CatalogReviewButton.vue';

const route = useRoute();
const store = useAccountStore();
const toast = useToast();
const { t, te, locale } = useI18n();

const accountId = computed(() => String(route.params.accountId ?? ''));
const billingApi = useBillingApi(commercialBilling, () => accountId.value);
const detail = computed(() => store.accountDetail);
const canManage = computed(() => detail.value?.permissions.manage_billing === true);
const readyForSubscription = computed(
  () =>
    detail.value?.onboarding_state === 'ready_for_subscription' ||
    (detail.value?.onboarding_state === 'completed' && detail.value?.status === 'active'),
);
const reviewingCatalog = ref(false);

const overview = useBillingOverview(accountId, billingApi, applyLoaded);
const command = useBillingCommand({
  accountId,
  load: overview.load,
  showToast: (message) => toast.show(message, 'success'),
});
const checkout = useBillingCheckout({
  accountId,
  billingApi,
  canManage,
  perform: command.perform,
  actionBusy: command.actionBusy,
  catalogPlans: overview.catalogPlans,
  billingState: overview.billingState,
  subscription: overview.subscription,
  lastInvoice: overview.lastInvoice,
  lastPayment: overview.lastPayment,
  planChange: overview.planChange,
  loadAccount: store.loadAccount,
  translate: (key) => t(key),
  has: (key) => te(key),
  locale,
});
const billingProfile = useBillingProfile({
  accountId,
  billingApi,
  detail,
  canManage,
  perform: command.perform,
  refreshAccount: store.refreshAccount,
  translate: (key) => t(key),
});
const billingDocuments = useBillingDocuments({
  accountId,
  billingApi,
  canManage,
  actionBusy: command.actionBusy,
  askConfirm: command.askConfirm,
  showToast: (message, kind) => toast.show(message, kind),
  locale,
  translate: (key, values) => (values ? t(key, values) : t(key)),
});
const billingHistory = useBillingHistory({
  accountId,
  billingApi,
  billingState: overview.billingState,
  documents: {
    viewInvoice: billingDocuments.viewInvoice,
    viewPayment: billingDocuments.viewPayment,
    viewPlanChange: billingDocuments.viewPlanChange,
  },
  translate: (key) => t(key),
});

const requestedPlan = computed(() =>
  typeof route.query.planPrice === 'string' ? route.query.planPrice : '',
);
watch(requestedPlan, (price) => {
  if (overview.billingState.value && !overview.loading.value) checkout.applyCatalogSelection(price);
});

function applyLoaded(recovered: BillingState): void {
  checkout.applyCatalogSelection(requestedPlan.value);
  billingProfile.resetProfile();
  billingProfile.applySavedProfile(recovered.billing_profile);
}

const {
  billingState,
  subscription,
  methods,
  lastInvoice,
  lastPayment,
  planChange,
  loading,
  loadError,
  load,
} = overview;
const {
  actionError,
  actionFailure,
  confirmOpen,
  confirmTitle,
  confirmDescription,
  confirmLabel,
  reauthOpen,
  perform,
  askConfirm,
  confirm,
  onReauthenticated,
  cancelReauth,
} = command;
const {
  selectedPriceId,
  selectedPrice,
  quantity,
  checkoutMethod,
  checkoutProvider,
  availableProviders,
  canCheckout,
  savePaymentMethod,
  acceptOffer,
  checkoutMessage,
  hasPendingAttempt,
  retryAfterDecline,
  changeTargetPriceId,
  changeQuantity,
  priceOptions,
  planChangeRequested,
  canPayPlanChange,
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
} = checkout;
const { profile, dirty: profileDirty, profileError, saveProfile } = billingProfile;
const {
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
  viewReceipt,
  closeReceipt,
  viewRefunds,
  viewRefund,
  openRefundDialog,
  submitRefund,
} = billingDocuments;
const {
  historyQuery,
  appliedQuery,
  historyBusy,
  historyError,
  loadHistory,
  searchHistory,
  openHistory,
} = billingHistory;

const hasUnfinished = computed(() =>
  Boolean(
    billingState.value?.pending_invoice_id ||
    billingState.value?.pending_payment_id ||
    subscription.value?.status === 'draft',
  ),
);
const actionBusy = computed(() => command.actionBusy.value || reviewingCatalog.value);
const canAct = computed(() => canManage.value && actionFailure.value !== 'network');
const reconciling = ref(false);

async function recheckOperation(): Promise<void> {
  if (reconciling.value) return;
  reconciling.value = true;
  const account = accountId.value;
  try {
    await load();
    if (accountId.value === account && !loadError.value) command.clearFailure();
  } finally {
    reconciling.value = false;
  }
}

async function setDefaultMethod(method: SavedPaymentMethod): Promise<void> {
  const account = accountId.value;
  const key = createIdempotencyKey();
  await perform(async () => {
    await billingApi.setDefaultPaymentMethod(account, method.id, key);
    const list = await billingApi.paymentMethods(account);
    methods.value = list.items;
  }, t('billing.defaultMethodSaved'));
}

function disableMethod(method: SavedPaymentMethod): void {
  const account = accountId.value;
  const key = createIdempotencyKey();
  askConfirm(
    t('billing.disableMethodTitle'),
    t('billing.disableMethodText'),
    t('billing.disableMethod'),
    async () => {
      await billingApi.disablePaymentMethod(account, method.id, key);
      const list = await billingApi.paymentMethods(account);
      methods.value = list.items;
    },
  );
}

function onCancelAutoRenew(): void {
  const action = prepareCancellation('renewal');
  if (!action) return;
  askConfirm(
    t('billing.cancelAutoRenewTitle'),
    t('billing.cancelAutoRenewText'),
    t('billing.cancelAutoRenew'),
    action,
    t('billing.autoRenewCancelled'),
  );
}

function onCancelSubscription(): void {
  const action = prepareCancellation('subscription');
  if (!action) return;
  askConfirm(
    t('billing.cancelSubscriptionTitle'),
    t('billing.cancelSubscriptionText'),
    t('billing.cancelSubscription'),
    action,
    t('billing.subscriptionCancelled'),
  );
}

function onRefundQuantity(lineId: string, value: string | number): void {
  refundQuantities[lineId] = Number(value);
}

onMounted(() => {
  void load();
});

watch(
  accountId,
  () => {
    overview.invalidate();
    command.reset();
    checkout.reset();
    billingProfile.resetProfile();
    billingDocuments.reset();
    billingHistory.reset();
    void load();
  },
  { flush: 'sync' },
);
</script>

<template>
  <AppPage
    embedded
    class="billing"
  >
    <AppErrorState
      v-if="actionError"
      :message="
        actionFailure === 'network'
          ? $t('billing.operationUncertain')
          : actionFailure === 'step-up'
            ? $t('billing.reauthenticationFailed')
            : actionError
      "
    >
      <AppButton
        v-if="actionFailure === 'enrollment'"
        :to="{ name: 'security', query: { billingAccount: accountId }, hash: '#commercial-mfa' }"
        variant="secondary"
      >
        {{ $t('security.goToSecurity') }}
      </AppButton>
      <AppButton
        v-else-if="actionFailure === 'network'"
        variant="secondary"
        :loading="reconciling"
        @click="recheckOperation"
      >
        {{ $t('billing.recheckStatus') }}
      </AppButton>
    </AppErrorState>

    <AppContentState
      :loading="loading"
      :error="loadError"
      :loading-lines="5"
      retry
      @retry="load"
    >
      <AppPageSection
        v-if="hasUnfinished || checkoutMessage"
        :title="hasUnfinished ? $t('billing.unfinishedTitle') : $t('billing.payment')"
      >
        <p
          class="billing__muted"
          role="status"
        >
          {{ checkoutMessage ? $t(checkoutMessage) : $t('billing.unfinishedHint') }}
        </p>
        <BillingCheckoutMethod
          v-if="hasUnfinished && !hasPendingAttempt"
          v-model:checkout-provider="checkoutProvider"
          :providers="availableProviders"
          v-model:checkout-method="checkoutMethod"
          v-model:save-payment-method="savePaymentMethod"
          v-model:accept-offer="acceptOffer"
          :disabled="!canAct || actionBusy"
        />
        <div class="billing__actions">
          <AppButton
            v-if="checkoutMessage === 'billing.checkoutReady'"
            :disabled="!canAct || actionBusy"
            @click="openCheckout"
          >
            {{ $t('billing.openCheckout') }}
          </AppButton>
          <AppButton
            v-else-if="hasUnfinished"
            :disabled="!canAct || actionBusy || !canCheckout"
            :loading="actionBusy"
            @click="resumeBilling"
          >
            {{
              checkoutMessage === 'billing.resumeCheckoutHint'
                ? $t('billing.continuePayment')
                : retryAfterDecline
                  ? $t('billing.newCheckoutAttempt')
                  : $t('billing.resumeBilling')
            }}
          </AppButton>
          <AppButton
            v-if="hasUnfinished"
            variant="secondary"
            :disabled="actionBusy"
            @click="load"
          >
            {{ $t('billing.recheckStatus') }}
          </AppButton>
        </div>
      </AppPageSection>

      <AppPageSection
        v-if="!subscription && !billingState?.pending_invoice_id && billingState?.latest_invoice_id"
        :title="$t('billing.inactiveTitle')"
        role="status"
      >
        <p class="billing__muted">{{ $t('billing.inactiveHint') }}</p>
      </AppPageSection>

      <SubscriptionCard
        v-if="subscription"
        :subscription="subscription"
        :can-manage="canAct"
        :checkout-available="canCheckout"
        :action-busy="actionBusy"
        @view-invoice="viewInvoice"
        @view-payment="viewPayment"
        @continue-payment="continuePayment"
        @pay-invoice="payInvoiceById"
        @cancel-auto-renew="onCancelAutoRenew"
        @cancel-subscription="onCancelSubscription"
      />

      <PlanChangeCard
        v-if="planChangeRequested && planChange"
        :plan-change="planChange"
        :can-pay="canPayPlanChange && canAct"
        :checkout-available="canCheckout"
        :can-manage="canAct"
        :action-busy="actionBusy"
        @pay="payPlanChange"
        @cancel="cancelPlanChange"
      />

      <PlanPickerCard
        v-if="subscription?.status !== 'draft'"
        :subscription="subscription"
        :ready-for-subscription="readyForSubscription"
        :can-manage="canAct"
        :action-busy="actionBusy"
        :price-options="priceOptions"
        :selected-price-id="selectedPriceId"
        :checkout-available="selectedPrice?.amount_minor === 0 || canCheckout"
        :quantity="quantity"
        :change-target-price-id="changeTargetPriceId"
        :change-quantity="changeQuantity"
        :last-invoice="lastInvoice"
        :last-payment="lastPayment"
        @update:plan="onPlanChange"
        @update:quantity="onQuantityChange"
        @request-plan-change="requestPlanChange"
        @start-subscription="startSubscription"
      >
        <BillingCheckoutMethod
          v-if="!hasUnfinished && selectedPrice?.amount_minor !== 0"
          v-model:checkout-provider="checkoutProvider"
          :providers="availableProviders"
          v-model:checkout-method="checkoutMethod"
          v-model:save-payment-method="savePaymentMethod"
          v-model:accept-offer="acceptOffer"
          :disabled="!canAct || actionBusy"
        />
      </PlanPickerCard>

      <BillingHistoryCard
        :history="billingState?.history ?? null"
        :query="historyQuery"
        :applied-query="appliedQuery"
        :busy="historyBusy"
        :error="historyError"
        @update:query="historyQuery = $event"
        @search="searchHistory"
        @open="openHistory"
        @page="loadHistory"
      />

      <BillingProfileCard
        :dirty="profileDirty"
        v-model:legal-name="profile.legal_name"
        v-model:country-code="profile.country_code"
        v-model:contact-name="profile.contact_name"
        v-model:contact-email="profile.contact_email"
        v-model:tax-identifier="profile.tax_identifier"
        v-model:city="profile.city"
        v-model:line1="profile.line1"
        v-model:postal-code="profile.postal_code"
        :can-manage="canAct"
        :action-busy="actionBusy"
        :profile-error="profileError"
        @save="saveProfile"
      >
        <template #catalogReview>
          <CatalogReviewButton
            :disabled="!canAct || command.actionBusy.value || profileDirty"
            @busy="reviewingCatalog = $event"
          />
        </template>
      </BillingProfileCard>

      <BillingRecipientsCard
        v-if="detail?.role === 'owner' && detail.status === 'active' && detail.id === accountId"
        :key="`${accountId}:${sessionEpoch}`"
        :api="billingApi"
        :account-id="accountId"
      />

      <PaymentMethodsCard
        :methods="methods"
        :can-manage="canAct"
        :action-busy="actionBusy"
        @set-default="setDefaultMethod"
        @disable="disableMethod"
      />

      <BillingDocumentsCard
        v-if="hasDocuments"
        :invoice-doc="invoiceDoc"
        :payment-doc="paymentDoc"
        :receipt-doc="receiptDoc"
        :refunds-doc="refundsDoc"
        :refund-doc="refundDoc"
        :plan-change-doc="planChangeDoc"
        :document-loading="documentLoading"
        :document-error="documentError"
        :can-manage="canAct"
        :action-busy="actionBusy"
        @view-receipt="viewReceipt"
        @close-receipt="closeReceipt"
        @view-refunds="viewRefunds"
        @view-refund="viewRefund"
        @continue-payment="continuePayment"
        @refund-payment="openRefundDialog"
      />
    </AppContentState>

    <RefundDialog
      v-if="paymentDoc"
      v-model="refundOpen"
      :lines="refundLines"
      :quantities="refundQuantities"
      :currency="paymentDoc.currency"
      :total="refundTotal"
      :error="refundError"
      :busy="actionBusy"
      @update:quantity="onRefundQuantity"
      @submit="submitRefund"
    />
    <AppConfirmDialog
      v-model="confirmOpen"
      :title="confirmTitle"
      :description="confirmDescription"
      :confirm-label="confirmLabel"
      danger
      :busy="actionBusy"
      @confirm="confirm"
    />
    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="onReauthenticated"
      @cancelled="cancelReauth"
    />
  </AppPage>
</template>

<style scoped>
.billing__muted {
  margin: 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
</style>
