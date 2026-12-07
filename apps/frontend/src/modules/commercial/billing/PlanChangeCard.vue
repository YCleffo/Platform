<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import type { PlanChange } from '@/shared/types';
import { billingStatusLabel, planChangeStatusVariant } from './billingPresentation';

defineProps<{
  planChange: PlanChange;
  canPay: boolean;
  canManage: boolean;
  actionBusy: boolean;
  showCheckout: boolean;
}>();

const emit = defineEmits<{
  pay: [];
  'open-checkout': [];
  cancel: [];
}>();

const { t, locale } = useI18n();

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}
</script>

<template>
  <AppCard>
    <div class="billing__card-head">
      <div>
        <h3>{{ $t('billing.planChange') }}</h3>
        <p class="billing__muted">
          {{ $t(`billing.changeKind.${planChange.change_kind}`) }} ·
          {{ statusLabel(planChange.status) }} ·
          {{ formatMoney(planChange.amount_due_minor, planChange.currency, locale) }}
        </p>
      </div>
      <AppBadge :variant="planChangeStatusVariant(planChange.status)">
        {{ statusLabel(planChange.status) }}
      </AppBadge>
    </div>
    <p class="billing__muted">
      {{ formatDateTime(planChange.period_start, locale) }} —
      {{ formatDateTime(planChange.period_end, locale) }}
    </p>
    <div class="billing__actions">
      <AppButton
        v-if="canPay"
        size="s"
        :disabled="!canManage || actionBusy"
        :loading="actionBusy"
        @click="emit('pay')"
      >
        {{ $t('billing.payPlanChange') }}
      </AppButton>
      <AppButton
        v-if="showCheckout"
        size="s"
        variant="secondary"
        @click="emit('open-checkout')"
      >
        {{ $t('billing.openCheckout') }}
      </AppButton>
      <AppButton
        size="s"
        variant="secondary"
        :disabled="!canManage || actionBusy"
        :loading="actionBusy"
        @click="emit('cancel')"
      >
        {{ $t('billing.cancelPlanChange') }}
      </AppButton>
    </div>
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
</style>
