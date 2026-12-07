<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import type { RadioOption } from '@/shared/ui/fields/AppRadioGroup.vue';
import { useI18n } from 'vue-i18n';
import type { DropdownOption } from '@/shared/ui/menus/types';
import type { Invoice, Payment, Subscription } from '@/shared/types';

defineProps<{
  subscription: Subscription | null;
  readyForSubscription: boolean;
  canManage: boolean;
  actionBusy: boolean;
  priceOptions: readonly DropdownOption[];
  selectedPriceId: string;
  quantity: number;
  changeTargetPriceId: string;
  changeQuantity: number;
  showCheckout: boolean;
  lastInvoice: Invoice | null;
  lastPayment: Payment | null;
}>();

const { t } = useI18n();
const emit = defineEmits<{
  'update:plan': [value: string | number | string[]];
  'update:quantity': [value: string | number];
  'request-plan-change': [];
  'start-subscription': [];
  'open-checkout': [];
}>();

const checkoutMethod = defineModel<'bank_card' | 'sbp'>('checkoutMethod', { required: true });
const paymentOptions = computed<RadioOption[]>(() => [
  { value: 'bank_card', label: t('billing.bankCard') },
  { value: 'sbp', label: t('billing.sbp') },
]);
const savePaymentMethod = defineModel<boolean>('savePaymentMethod', { required: true });
</script>

<template>
  <AppCard>
    <div class="billing__card-head">
      <div>
        <h3>{{ subscription ? $t('billing.changePlan') : $t('billing.startSubscription') }}</h3>
        <p class="billing__muted">
          {{ readyForSubscription ? $t('billing.planHint') : $t('billing.catalogPending') }}
        </p>
      </div>
    </div>
    <div class="billing__plan-grid">
      <AppDropdown
        id="billing-plan"
        :model-value="subscription ? changeTargetPriceId : selectedPriceId"
        :label="$t('billing.plan')"
        :options="priceOptions"
        show-label
        :disabled="!canManage || actionBusy"
        @update:model-value="emit('update:plan', $event)"
      />
      <AppInput
        id="billing-quantity"
        class="billing__quantity-input"
        :model-value="subscription ? changeQuantity : quantity"
        :label="$t('billing.quantity')"
        type="number"
        min="1"
        size="m"
        :disabled="!canManage || actionBusy"
        @update:model-value="emit('update:quantity', $event)"
      />
    </div>
    <div
      v-if="!subscription"
      class="billing__form-grid"
    >
      <AppRadioGroup
        name="billing-payment-method"
        :label="$t('billing.paymentMethod')"
        :model-value="checkoutMethod"
        :options="paymentOptions"
        :disabled="!canManage || actionBusy"
        @update:model-value="checkoutMethod = $event as 'bank_card' | 'sbp'"
      />
      <AppSwitch
        id="billing-save-method"
        v-model="savePaymentMethod"
        :label="$t('billing.saveMethod')"
        :disabled="!canManage || actionBusy"
      />
    </div>
    <div class="billing__actions">
      <AppButton
        v-if="subscription"
        :disabled="!canManage || actionBusy"
        :loading="actionBusy"
        @click="emit('request-plan-change')"
      >
        {{ $t('billing.requestPlanChange') }}
      </AppButton>
      <AppButton
        v-else
        :disabled="!canManage || !readyForSubscription"
        :loading="actionBusy"
        @click="emit('start-subscription')"
      >
        {{ $t('billing.startCheckout') }}
      </AppButton>
      <AppButton
        v-if="showCheckout"
        variant="secondary"
        @click="emit('open-checkout')"
      >
        {{ $t('billing.openCheckout') }}
      </AppButton>
    </div>
    <p class="billing__muted">
      {{ $t('billing.enableMfaHint') }}
      <RouterLink :to="{ name: 'security' }">{{ $t('security.goToSecurity') }}</RouterLink>
    </p>
    <p
      v-if="lastInvoice || lastPayment"
      class="billing__muted"
    >
      {{ $t('billing.lastInvoice') }}: {{ lastInvoice?.id ?? '—' }} ·
      {{ $t('billing.lastPayment') }}: {{ lastPayment?.id ?? '—' }}
    </p>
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
.billing__plan-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 140px;
  gap: var(--space-12);
  align-items: start;
  margin-top: var(--space-12);
}
@media (max-width: 640px) {
  .billing__plan-grid {
    grid-template-columns: 1fr;
  }
}
.billing__quantity-input {
  width: 100%;
}
.billing__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
  margin-top: var(--space-12);
}

.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
</style>
