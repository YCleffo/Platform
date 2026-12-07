<script setup lang="ts">
import { computed, onMounted, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialBilling } from '@/core/api';
import { useAccountStore } from '@/core/account/accountStore';
import type { BillingState } from '@/shared/api/commercial/billingState';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { useToast } from '@/shared/composables/useToast';
import type { SavedPaymentMethod } from '@/shared/types';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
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
import BillingHistoryCard from './BillingHistoryCard.vue';
import BillingProfileCard from './BillingProfileCard.vue';
import PaymentMethodsCard from './PaymentMethodsCard.vue';
import BillingDocumentsCard from './BillingDocumentsCard.vue';
import RefundDialog from './RefundDialog.vue';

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
const canReviewCatalog = computed(
  () => detail.value?.role === 'owner' || detail.value?.role === 'admin',
);

let applyLoaded: (recovered: BillingState) => void = () => {};

const overview = useBillingOverview(accountId, billingApi, {
  onLoaded: ({ recovered }) => applyLoaded(recovered),
});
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
  entitlements: overview.entitlements,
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
  showToast: (message) => toast.show(message, 'success'),
  translate: (key) => t(key),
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

applyLoaded = (recovered) => {
  const requestedPlan = typeof route.query.planPrice === 'string' ? route.query.planPrice : '';
  checkout.applyCatalogSelection(requestedPlan);
  billingProfile.resetProfile();
  billingProfile.applySavedProfile(recovered.billing_profile);
};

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
  actionBusy,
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
  quantity,
  checkoutMethod,
  savePaymentMethod,
  checkoutResult,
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
  cancelAutoRenew,
  cancelSubscription,
  openCheckout,
  resumeBilling,
} = checkout;
const { profile, profileError, saveProfile, reviewCatalog } = billingProfile;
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
  viewRefunds,
  viewRefund,
  openRefundDialog,
  submitRefund,
} = billingDocuments;
const { historyQuery, historyBusy, historyError, loadHistory, openHistory } = billingHistory;

const showCheckout = computed(() => Boolean(checkoutResult.value?.confirmation));

async function setDefaultMethod(method: SavedPaymentMethod): Promise<void> {
  await perform(async () => {
    await billingApi.setDefaultPaymentMethod(accountId.value, method.id, createIdempotencyKey());
    const list = await billingApi.paymentMethods(accountId.value);
    methods.value = list.items;
  }, t('billing.defaultMethodSaved'));
}

function disableMethod(method: SavedPaymentMethod): void {
  askConfirm(
    t('billing.disableMethodTitle'),
    t('billing.disableMethodText'),
    t('billing.disableMethod'),
    async () => {
      await billingApi.disablePaymentMethod(accountId.value, method.id, createIdempotencyKey());
      const list = await billingApi.paymentMethods(accountId.value);
      methods.value = list.items;
    },
  );
}

function onCancelAutoRenew(): void {
  askConfirm(
    t('billing.cancelAutoRenewTitle'),
    t('billing.cancelAutoRenewText'),
    t('billing.cancelAutoRenew'),
    cancelAutoRenew,
    t('billing.autoRenewCancelled'),
  );
}

function onCancelSubscription(): void {
  askConfirm(
    t('billing.cancelSubscriptionTitle'),
    t('billing.cancelSubscriptionText'),
    t('billing.cancelSubscription'),
    cancelSubscription,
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
  <section class="billing">
    <header class="billing__header">
      <div>
        <h2 class="billing__title">{{ $t('billing.title') }}</h2>
        <p class="billing__subtitle">{{ $t('billing.subtitle') }}</p>
      </div>
      <RouterLink :to="{ name: 'security' }">{{ $t('security.goToSecurity') }}</RouterLink>
    </header>

    <p
      v-if="actionError"
      class="billing__error"
      role="alert"
    >
      {{ actionError }}
      <RouterLink :to="{ name: 'security' }">{{ $t('security.mfaRequired') }}</RouterLink>
    </p>

    <AppSkeleton
      v-if="loading"
      variant="card"
      :lines="5"
    />
    <AppErrorState
      v-else-if="loadError"
      :message="loadError"
    >
      <AppButton
        variant="secondary"
        @click="load"
      >
        {{ $t('common.retry') }}
      </AppButton>
    </AppErrorState>

    <template v-else>
      <AppCard
        v-if="
          billingState?.pending_invoice_id ||
          billingState?.pending_payment_id ||
          subscription?.status === 'draft'
        "
      >
        <h3>{{ $t('billing.unfinishedTitle') }}</h3>
        <p class="billing__muted">{{ $t('billing.unfinishedHint') }}</p>
        <div class="billing__actions">
          <AppButton
            :disabled="!canManage || actionBusy"
            :loading="actionBusy"
            @click="resumeBilling"
          >
            {{ $t('billing.resumeBilling') }}
          </AppButton>
          <AppButton
            variant="secondary"
            :disabled="actionBusy"
            @click="load"
          >
            {{ $t('billing.recheckStatus') }}
          </AppButton>
          <AppButton
            v-if="showCheckout"
            variant="secondary"
            @click="openCheckout"
          >
            {{ $t('billing.openCheckout') }}
          </AppButton>
        </div>
      </AppCard>

      <AppCard
        v-if="!subscription && !billingState?.pending_invoice_id && billingState?.latest_invoice_id"
        role="status"
      >
        <h3>{{ $t('billing.inactiveTitle') }}</h3>
        <p class="billing__muted">{{ $t('billing.inactiveHint') }}</p>
      </AppCard>

      <SubscriptionCard
        v-if="subscription"
        :subscription="subscription"
        :can-manage="canManage"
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
        :can-pay="canPayPlanChange"
        :can-manage="canManage"
        :action-busy="actionBusy"
        :show-checkout="showCheckout"
        @pay="payPlanChange"
        @open-checkout="openCheckout"
        @cancel="cancelPlanChange"
      />

      <PlanPickerCard
        v-if="subscription?.status !== 'draft'"
        v-model:checkout-method="checkoutMethod"
        v-model:save-payment-method="savePaymentMethod"
        :subscription="subscription"
        :ready-for-subscription="readyForSubscription"
        :can-manage="canManage"
        :action-busy="actionBusy"
        :price-options="priceOptions"
        :selected-price-id="selectedPriceId"
        :quantity="quantity"
        :change-target-price-id="changeTargetPriceId"
        :change-quantity="changeQuantity"
        :show-checkout="showCheckout"
        :last-invoice="lastInvoice"
        :last-payment="lastPayment"
        @update:plan="onPlanChange"
        @update:quantity="onQuantityChange"
        @request-plan-change="requestPlanChange"
        @start-subscription="startSubscription"
        @open-checkout="openCheckout"
      />

      <BillingHistoryCard
        :history="billingState?.history ?? null"
        :query="historyQuery"
        :busy="historyBusy"
        :error="historyError"
        @update:query="historyQuery = $event"
        @search="loadHistory(0)"
        @open="openHistory"
        @page="loadHistory"
      />

      <BillingProfileCard
        v-model:legal-name="profile.legal_name"
        v-model:country-code="profile.country_code"
        v-model:contact-name="profile.contact_name"
        v-model:contact-email="profile.contact_email"
        v-model:tax-identifier="profile.tax_identifier"
        v-model:city="profile.city"
        v-model:line1="profile.line1"
        v-model:postal-code="profile.postal_code"
        :can-manage="canManage"
        :action-busy="actionBusy"
        :profile-error="profileError"
        :show-catalog-review="
          canReviewCatalog && detail?.onboarding_state === 'catalog_selection_pending'
        "
        @save="saveProfile"
        @review-catalog="reviewCatalog"
      />

      <PaymentMethodsCard
        :methods="methods"
        :can-manage="canManage"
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
        :can-manage="canManage"
        :action-busy="actionBusy"
        @view-receipt="viewReceipt"
        @view-refunds="viewRefunds"
        @view-refund="viewRefund"
        @continue-payment="continuePayment"
        @refund-payment="openRefundDialog"
      />
    </template>

    <RefundDialog
      v-model="refundOpen"
      :lines="refundLines"
      :quantities="refundQuantities"
      :currency="paymentDoc?.currency ?? 'RUB'"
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
      :busy="actionBusy"
      @confirm="confirm"
    />
    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="onReauthenticated"
      @cancelled="cancelReauth"
    />
  </section>
</template>

<style scoped>
.billing {
  display: grid;
  gap: var(--space-16);
}
.billing__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-12);
}
.billing__title {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--text-1);
}
.billing__subtitle,
.billing__muted {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing h3 {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
.billing__error {
  padding: var(--space-12);
  border: 1px solid var(--danger);
  border-radius: var(--radius-control-m);
  background: var(--danger-soft);
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
</style>
