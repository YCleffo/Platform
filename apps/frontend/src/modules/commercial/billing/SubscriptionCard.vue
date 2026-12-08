<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import type { Subscription } from '@/shared/types';
import {
  billingPeriodLabel,
  billingStatusLabel,
  subscriptionBillingVariant,
  subscriptionStatusVariant,
} from './billingPresentation';

defineProps<{
  subscription: Subscription;
  canManage: boolean;
  actionBusy: boolean;
}>();

const emit = defineEmits<{
  'view-invoice': [id: string];
  'view-payment': [id: string];
  'continue-payment': [id: string];
  'pay-invoice': [id: string];
  'cancel-auto-renew': [];
  'cancel-subscription': [];
}>();

const { t, te, locale } = useI18n();

function periodLabel(period: string): string {
  return billingPeriodLabel(period, te, t);
}

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}
</script>

<template>
  <AppPageSection :title="$t('billing.currentPlan')">
    <template #actions>
      <div class="billing__badges">
        <AppBadge :variant="subscriptionStatusVariant(subscription.status)">
          {{ statusLabel(subscription.status) }}
        </AppBadge>
        <AppBadge :variant="subscriptionBillingVariant(subscription.billing_status)">
          {{ statusLabel(subscription.billing_status) }}
        </AppBadge>
      </div>
    </template>

    <p class="billing__muted">
      {{ $t('billing.subscriptionId') }}:
      <code>{{ subscription.id }}</code>
    </p>
    <dl class="billing__facts">
      <div>
        <dt>{{ $t('billing.period') }}</dt>
        <dd>
          {{ formatDateTime(subscription.current_period_start, locale) }} —
          {{ formatDateTime(subscription.current_period_end, locale) }}
        </dd>
      </div>
      <div>
        <dt>{{ $t('billing.autoRenew') }}</dt>
        <dd>
          {{ subscription.auto_renew_enabled ? $t('common.enabled') : $t('common.disabled') }}
        </dd>
      </div>
      <div v-if="subscription.grace_until">
        <dt>{{ $t('billing.graceUntil') }}</dt>
        <dd>{{ formatDateTime(subscription.grace_until, locale) }}</dd>
      </div>
    </dl>
    <div class="billing__items">
      <div
        v-for="item in subscription.items"
        :key="item.id"
        class="billing__item"
      >
        <div>
          <strong>{{ item.plan.name }}</strong>
          <span class="billing__muted">
            {{ periodLabel(item.price.billing_period) }} · ×{{ item.quantity }}
          </span>
        </div>
        <span>
          {{ formatMoney(item.price.amount_minor * item.quantity, item.price.currency, locale) }}
        </span>
      </div>
    </div>
    <div
      v-if="subscription.renewal"
      class="billing__renewal"
    >
      <p class="billing__muted">
        {{ $t('billing.renewal') }}: {{ subscription.renewal.invoice_status }} ·
        {{ subscription.renewal.payment_status ?? '—' }}
      </p>
      <div class="billing__actions">
        <AppButton
          size="s"
          variant="secondary"
          @click="emit('view-invoice', subscription.renewal.invoice_id)"
        >
          {{ $t('billing.viewInvoice') }}
        </AppButton>
        <AppButton
          v-if="subscription.renewal.payment_id"
          size="s"
          variant="secondary"
          @click="emit('view-payment', subscription.renewal.payment_id)"
        >
          {{ $t('billing.viewPayment') }}
        </AppButton>
        <AppButton
          v-if="
            subscription.renewal.payment_id &&
            subscription.renewal.payment_status !== 'succeeded' &&
            subscription.renewal.payment_status !== 'cancelled' &&
            canManage
          "
          size="s"
          :loading="actionBusy"
          @click="emit('continue-payment', subscription.renewal.payment_id)"
        >
          {{ $t('billing.continuePayment') }}
        </AppButton>
        <AppButton
          v-if="
            subscription.renewal.invoice_status === 'issued' &&
            subscription.renewal.payment_id === null &&
            canManage
          "
          size="s"
          :loading="actionBusy"
          @click="emit('pay-invoice', subscription.renewal.invoice_id)"
        >
          {{ $t('billing.payRenewal') }}
        </AppButton>
      </div>
    </div>
    <div class="billing__actions">
      <AppButton
        v-if="subscription.auto_renew_enabled && canManage"
        size="s"
        variant="secondary"
        :loading="actionBusy"
        @click="emit('cancel-auto-renew')"
      >
        {{ $t('billing.cancelAutoRenew') }}
      </AppButton>
      <AppButton
        v-if="subscription.status !== 'cancelled' && subscription.status !== 'expired' && canManage"
        size="s"
        variant="danger"
        :loading="actionBusy"
        @click="emit('cancel-subscription')"
      >
        {{ $t('billing.cancelSubscription') }}
      </AppButton>
    </div>
  </AppPageSection>
</template>

<style scoped>
.billing__facts code {
  overflow-wrap: anywhere;
}

.billing__muted {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.billing__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.billing__facts {
  display: grid;
  gap: var(--space-8);
}

.billing__facts div {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-12);
  padding-bottom: var(--space-8);
  border-bottom: 1px solid var(--border);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.billing__facts dt {
  color: var(--text-2);
}

.billing__facts dd {
  margin: 0;
  color: var(--text-1);
  text-align: end;
}

.billing__items {
  display: grid;
  gap: var(--space-8);
}

.billing__item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
}

.billing__item div {
  display: grid;
  gap: var(--space-4);
}

.billing__renewal {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding-top: var(--space-12);
  border-top: 1px solid var(--border);
}

.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
