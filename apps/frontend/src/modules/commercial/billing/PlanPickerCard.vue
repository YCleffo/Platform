<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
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
  <AppPageSection
    :title="subscription ? $t('billing.changePlan') : $t('billing.startSubscription')"
  >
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
        stepper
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
        leading-icon="check"
        :disabled="!canManage || actionBusy"
        :loading="actionBusy"
        @click="emit('request-plan-change')"
      >
        {{ $t('billing.requestPlanChange') }}
      </AppButton>
      <AppButton
        v-else
        leading-icon="check"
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
    <p
      v-if="!subscription && !readyForSubscription"
      class="billing__muted"
      role="status"
    >
      {{ $t('billing.catalogPending') }}
    </p>
    <p class="billing__muted">
      {{ $t('billing.enableMfaHint') }}
    </p>
    <AppDisclosure
      v-if="lastInvoice || lastPayment"
      :label="$t('menus.details')"
    >
      <p
        v-if="lastInvoice"
        class="billing__muted"
      >
        {{ $t('billing.lastInvoice') }} {{ lastInvoice.id }}
      </p>
      <p
        v-if="lastPayment"
        class="billing__muted"
      >
        {{ $t('billing.lastPayment') }} {{ lastPayment.id }}
      </p>
    </AppDisclosure>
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

.billing__plan-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 140px;
  gap: var(--space-12);
  align-items: start;
}

.billing__quantity-input {
  width: 100%;
}

.billing__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}

.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

@media (max-width: 640px) {
  .billing__plan-grid {
    grid-template-columns: 1fr;
  }
}
</style>
