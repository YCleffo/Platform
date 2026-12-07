<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import type { Invoice, Payment, PlanChange, Receipt, Refund, RefundList } from '@/shared/types';
import { billingStatusLabel } from './billingPresentation';

defineProps<{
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
  'view-receipt': [id: string];
  'view-refunds': [id: string];
  'view-refund': [id: string];
  'continue-payment': [id: string];
  'refund-payment': [];
}>();

const { t, locale } = useI18n();

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}
</script>

<template>
  <AppCard>
    <div class="billing__card-head">
      <h3>{{ $t('billing.documents') }}</h3>
      <AppButton
        v-if="documentLoading"
        size="s"
        variant="secondary"
        loading
      >
        {{ $t('common.loading') }}
      </AppButton>
    </div>
    <p
      v-if="documentError"
      class="billing__error"
      role="alert"
    >
      {{ documentError }}
    </p>
    <section
      v-if="planChangeDoc"
      class="billing__document"
    >
      <h4>{{ $t('billing.planChange') }} {{ planChangeDoc.id }}</h4>
      <p>
        {{ statusLabel(planChangeDoc.status) }} ·
        {{ formatMoney(planChangeDoc.amount_due_minor, planChangeDoc.currency, locale) }}
      </p>
    </section>
    <section
      v-if="invoiceDoc"
      class="billing__document"
    >
      <h4>{{ $t('billing.invoice') }} {{ invoiceDoc.id }}</h4>
      <p class="billing__muted">
        {{ statusLabel(invoiceDoc.status) }} ·
        {{ formatMoney(invoiceDoc.total_minor, invoiceDoc.currency, locale) }}
      </p>
      <div
        v-for="line in invoiceDoc.lines"
        :key="line.id"
        class="billing__line"
      >
        <span>{{ line.description }} ×{{ line.quantity }}</span>
        <span>{{ formatMoney(line.total_minor, invoiceDoc.currency, locale) }}</span>
      </div>
    </section>
    <section
      v-if="paymentDoc"
      class="billing__document"
    >
      <h4>{{ $t('billing.payment') }} {{ paymentDoc.id }}</h4>
      <p class="billing__muted">
        {{ statusLabel(paymentDoc.status) }} ·
        {{ formatMoney(paymentDoc.amount_minor, paymentDoc.currency, locale) }} ·
        {{ $t('billing.refundable') }}
        {{ formatMoney(paymentDoc.refundable_minor, paymentDoc.currency, locale) }}
      </p>
      <div class="billing__actions">
        <AppButton
          size="s"
          variant="secondary"
          @click="emit('view-receipt', paymentDoc.id)"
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
          v-if="paymentDoc.status === 'pending' || paymentDoc.status === 'waiting_for_capture'"
          size="s"
          :loading="actionBusy"
          @click="emit('continue-payment', paymentDoc.id)"
        >
          {{ $t('billing.continuePayment') }}
        </AppButton>
        <AppButton
          v-if="paymentDoc.refundable_minor > 0 && canManage"
          size="s"
          variant="danger"
          :loading="actionBusy"
          @click="emit('refund-payment')"
        >
          {{ $t('billing.refundPayment') }}
        </AppButton>
      </div>
    </section>
    <section
      v-if="receiptDoc"
      class="billing__document"
    >
      <h4>{{ $t('billing.receipt') }} {{ receiptDoc.id }}</h4>
      <p class="billing__muted">
        {{ statusLabel(receiptDoc.status) }} ·
        {{ formatMoney(receiptDoc.amount_minor, receiptDoc.currency, locale) }}
      </p>
      <div
        v-for="item in receiptDoc.items"
        :key="`${item.description}-${item.total_minor}`"
        class="billing__line"
      >
        <span>{{ item.description }}</span>
        <span>{{ formatMoney(item.total_minor, item.currency, locale) }}</span>
      </div>
    </section>
    <section
      v-if="refundsDoc"
      class="billing__document"
    >
      <h4>{{ $t('billing.refunds') }}</h4>
      <p
        v-if="refundsDoc.items.length === 0"
        class="billing__muted"
      >
        {{ $t('billing.noRefunds') }}
      </p>
      <div
        v-for="refund in refundsDoc.items"
        :key="refund.id"
        class="billing__line"
      >
        <span>{{ statusLabel(refund.status) }} · {{ refund.id }}</span>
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
    </section>
    <section
      v-if="refundDoc"
      class="billing__document"
      aria-labelledby="refund-details-title"
    >
      <h4 id="refund-details-title">{{ $t('billing.refundDetails') }} {{ refundDoc.id }}</h4>
      <p class="billing__muted">
        {{ statusLabel(refundDoc.status) }} ·
        {{ formatMoney(refundDoc.amount_minor, refundDoc.currency, locale) }} ·
        {{ formatDateTime(refundDoc.completed_at ?? refundDoc.created_at, locale) }}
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
        class="billing__muted"
      >
        {{ $t('billing.receipt') }} {{ refundDoc.receipt.id }} ·
        {{ statusLabel(refundDoc.receipt.status) }}
      </p>
    </section>
  </AppCard>
</template>

<style scoped>
.billing__muted {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing__card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-12);
}
.billing__card-head h3,
.billing h3,
.billing h4 {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.billing__document h4,
.billing__document .billing__line span {
  overflow-wrap: anywhere;
  min-width: 0;
}
.billing__document {
  margin-top: var(--space-16);
  display: grid;
  gap: var(--space-8);
}
.billing__document h4 {
  margin-bottom: var(--space-4);
}
.billing__line {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-12);
  padding-bottom: var(--space-8);
  border-bottom: 1px solid var(--border);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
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
