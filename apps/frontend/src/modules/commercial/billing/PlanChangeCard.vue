<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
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
  <AppPageSection :title="$t('billing.planChange')">
    <template #actions>
      <AppBadge :variant="planChangeStatusVariant(planChange.status)">
        {{ statusLabel(planChange.status) }}
      </AppBadge>
    </template>

    <p class="billing__muted">
      {{ $t(`billing.changeKind.${planChange.change_kind}`) }} ·
      {{ statusLabel(planChange.status) }} ·
      {{ formatMoney(planChange.amount_due_minor, planChange.currency, locale) }}
    </p>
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
  </AppPageSection>
</template>

<style scoped>
.billing__muted {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
