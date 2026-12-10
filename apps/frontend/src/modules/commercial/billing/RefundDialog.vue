<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { formatMoney } from '@/shared/formatting/money';
import type { RefundLine } from './refundItems';

defineProps<{
  lines: RefundLine[];
  quantities: Record<string, number>;
  currency: string;
  total: number;
  error: string | null;
  busy: boolean;
}>();

const emit = defineEmits<{
  'update:quantity': [lineId: string, value: string | number];
  submit: [];
}>();

const open = defineModel<boolean>({ default: false });
const { locale } = useI18n();
</script>

<template>
  <AppDialog
    v-model="open"
    :persistent="busy"
    :confirm-close="total > 0"
    :title="$t('billing.refundTitle')"
    :description="$t('billing.refundSelectionHint')"
  >
    <div class="billing__items">
      <AppInput
        v-for="line in lines"
        :id="`refund-${line.id}`"
        :key="line.id"
        :model-value="quantities[line.id]"
        :label="line.description"
        type="number"
        stepper
        min="0"
        :max="line.remaining"
        step="1"
        :disabled="line.remaining === 0 || busy"
        :hint="`${$t('billing.refundAvailable')}: ${line.remaining}`"
        @update:model-value="emit('update:quantity', line.id, $event)"
      />
      <p>
        {{ $t('billing.refundTotal') }}:
        {{ formatMoney(total, currency, locale) }}
      </p>
      <p
        v-if="error"
        role="alert"
        class="billing__error"
      >
        {{ error }}
      </p>
      <AppButton
        :disabled="busy"
        @click="emit('submit')"
      >
        {{ $t('billing.refundPayment') }}
      </AppButton>
    </div>
  </AppDialog>
</template>

<style scoped>
.billing__items {
  display: grid;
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
