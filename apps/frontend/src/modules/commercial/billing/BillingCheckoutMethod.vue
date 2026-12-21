<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppRadioGroup, { type RadioOption } from '@/shared/ui/fields/AppRadioGroup.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';

defineProps<{ disabled: boolean }>();

const { t } = useI18n();
const checkoutMethod = defineModel<'bank_card' | 'sbp'>('checkoutMethod', { required: true });
const paymentOptions = computed<RadioOption[]>(() => [
  { value: 'bank_card', label: t('billing.bankCard') },
  { value: 'sbp', label: t('billing.sbp') },
]);
const savePaymentMethod = defineModel<boolean>('savePaymentMethod', { required: true });
</script>

<template>
  <div class="billing__form-grid">
    <AppRadioGroup
      name="billing-payment-method"
      :label="$t('billing.paymentMethod')"
      :model-value="checkoutMethod"
      :options="paymentOptions"
      :disabled="disabled"
      @update:model-value="checkoutMethod = $event as 'bank_card' | 'sbp'"
    />
    <AppSwitch
      v-if="checkoutMethod === 'bank_card'"
      id="billing-save-method"
      v-model="savePaymentMethod"
      :label="$t('billing.saveMethod')"
      :disabled="disabled"
    />
  </div>
</template>

<style scoped>
.billing__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}
</style>
