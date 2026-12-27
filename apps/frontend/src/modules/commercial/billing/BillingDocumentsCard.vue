<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import type { Invoice, Payment, PlanChange, Receipt, Refund, RefundList } from '@/shared/types';
import {
  billingStatusLabel,
  paymentReview,
  refundStatus,
  useCheckoutResume,
} from './billingPresentation';
import { refundableAmount } from './refundItems';
import ReceiptDialog from './ReceiptDialog.vue';

const props = defineProps<{
  invoiceDoc: Invoice | null;
  paymentDoc: Payment | null;
  receiptDoc: Receipt | null;
  refundsDoc: RefundList | null;
  refundDoc: Refund | null;
  planChangeDoc: PlanChange | null;
  documentLoading: boolean;
  documentError: string | null;
  canManage: boolean;
  actionBusy: boolean;
}>();

const emit = defineEmits<{
  'view-receipt': [id: string, type: Receipt['type']];
  'close-receipt': [];
  'view-refunds': [id: string];
  'view-refund': [id: string];
  'continue-payment': [id: string, resumeAttemptId?: string];
  'refund-payment': [];
}>();

const { t, locale } = useI18n();
const resumeAttemptId = useCheckoutResume(() => props.paymentDoc);

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}
</script>

<template>
  <AppPageSection :title="$t('billing.documents')">
    <template
      v-if="documentLoading"
      #actions
    >
      <AppButton
        size="s"
        variant="secondary"
        loading
      >
        {{ $t('common.loading') }}
      </AppButton>
    </template>

    <AppErrorState
      v-if="documentError"
      :message="documentError"
      inline
    />
    <AppEntityPage
      v-if="planChangeDoc"
      :title="`${$t('billing.planChange')} ${planChangeDoc.id}`"
      :heading-level="3"
      header-size="m"
    >
      <template #status>
        <AppBadge>{{ statusLabel(planChangeDoc.status) }}</AppBadge>
      </template>
      <template #meta>
        {{ formatMoney(planChangeDoc.amount_due_minor, planChangeDoc.currency, locale) }}
      </template>
    </AppEntityPage>
    <AppEntityPage
      v-if="invoiceDoc"
      :title="`${$t('billing.invoice')} ${invoiceDoc.id}`"
      :heading-level="3"
      header-size="m"
    >
      <template #status>
        <AppBadge>{{ statusLabel(invoiceDoc.status) }}</AppBadge>
      </template>
      <template #meta>
        {{ formatMoney(invoiceDoc.total_minor, invoiceDoc.currency, locale) }}
      </template>
      <div
        v-for="line in invoiceDoc.lines"
        :key="line.id"
        class="billing__line"
      >
        <span>{{ line.description }} ×{{ line.quantity }}</span>
        <span>{{ formatMoney(line.total_minor, invoiceDoc.currency, locale) }}</span>
      </div>
    </AppEntityPage>
    <AppEntityPage
      v-if="paymentDoc"
      :title="`${$t('billing.payment')} ${paymentDoc.id}`"
      :heading-level="3"
      header-size="m"
    >
      <template #status>
        <AppBadge>{{ statusLabel(paymentReview(paymentDoc) ?? paymentDoc.status) }}</AppBadge>
      </template>
      <template #meta>
        {{ formatMoney(paymentDoc.amount_minor, paymentDoc.currency, locale) }} ·
        {{ $t('billing.refundable') }}
        {{ formatMoney(refundableAmount(paymentDoc), paymentDoc.currency, locale) }}
      </template>
      <template #actions>
        <AppButton
          size="s"
          variant="secondary"
          @click="emit('view-receipt', paymentDoc.id, 'payment')"
        >
          {{ $t('billing.receipt') }}
        </AppButton>
        <AppButton
          size="s"
          variant="secondary"
          @click="emit('view-refunds', paymentDoc.id)"
        >
          {{ $t('billing.refunds') }}
        </AppButton>
        <AppButton
          v-if="
            canManage &&
            paymentDoc.status === 'pending' &&
            (!paymentReview(paymentDoc) || resumeAttemptId)
          "
          size="s"
          :loading="actionBusy"
          @click="emit('continue-payment', paymentDoc.id, resumeAttemptId ?? undefined)"
        >
          {{ $t('billing.continuePayment') }}
        </AppButton>
        <AppButton
          v-if="canManage && refundableAmount(paymentDoc) > 0"
          size="s"
          variant="danger"
          :loading="actionBusy"
          @click="emit('refund-payment')"
        >
          {{ $t('billing.refundPayment') }}
        </AppButton>
      </template>
    </AppEntityPage>
    <ReceiptDialog
      v-if="receiptDoc"
      :receipt="receiptDoc"
      @close="emit('close-receipt')"
    />
    <AppPageSection
      v-if="refundsDoc"
      :title="$t('billing.refunds')"
      :heading-level="3"
    >
      <p
        v-if="refundsDoc.items.length === 0"
        class="app-secondary-text"
      >
        {{ $t('billing.noRefunds') }}
      </p>
      <div
        v-for="refund in refundsDoc.items"
        :key="refund.id"
        class="billing__line"
      >
        <span>{{ statusLabel(refundStatus(refund)) }} · {{ refund.id }}</span>
        <span>{{ formatMoney(refund.amount_minor, refund.currency, locale) }}</span>
        <AppButton
          size="s"
          variant="secondary"
          :aria-label="$t('billing.viewRefund', { id: refund.id })"
          :aria-expanded="refundDoc?.id === refund.id"
          @click="emit('view-refund', refund.id)"
        >
          {{ $t('billing.refundDetails') }}
        </AppButton>
      </div>
    </AppPageSection>
    <AppEntityPage
      v-if="refundDoc"
      :title="`${$t('billing.refundDetails')} ${refundDoc.id}`"
      :aria-label="`${$t('billing.refundDetails')} ${refundDoc.id}`"
      :heading-level="3"
      header-size="m"
    >
      <template #status>
        <AppBadge>{{ statusLabel(refundStatus(refundDoc)) }}</AppBadge>
      </template>
      <template #meta>
        {{ formatMoney(refundDoc.amount_minor, refundDoc.currency, locale) }} ·
        {{ formatDateTime(refundDoc.completed_at ?? refundDoc.created_at, locale) }}
      </template>
      <p
        v-if="refundDoc.review_status === 'rejected' && refundDoc.customer_rejection_reason"
        class="app-multiline"
      >
        <strong>{{ $t('billing.refundRejectionReason') }}</strong>
        {{ refundDoc.customer_rejection_reason }}
      </p>
      <div
        v-for="item in refundDoc.items"
        :key="item.invoice_line_id"
        class="billing__line"
      >
        <span>{{ item.description }} × {{ item.quantity }}</span>
        <span>{{ formatMoney(item.total_minor, item.currency, locale) }}</span>
      </div>
      <p
        v-if="refundDoc.receipt"
        class="app-secondary-text"
      >
        {{ $t('billing.receipt') }} {{ refundDoc.receipt.id }} ·
        {{ statusLabel(refundDoc.receipt.status) }}
      </p>
      <AppButton
        v-if="refundDoc.receipt"
        size="s"
        variant="secondary"
        @click="emit('view-receipt', refundDoc.id, 'refund')"
      >
        {{ $t('billing.receiptDocument.refund') }}
      </AppButton>
    </AppEntityPage>
  </AppPageSection>
</template>

<style scoped>
.billing__line {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-12);
  padding-bottom: var(--space-8);
  border-bottom: var(--control-stroke) solid var(--border);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}
</style>
