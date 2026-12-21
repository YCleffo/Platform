<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { formatMoney } from '@/shared/formatting/money';
import type { RefundLine } from './refundItems';

const props = defineProps<{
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
const { locale, t } = useI18n();

function lineHint(line: RefundLine): string {
  const format = (value: number) => formatMoney(value, props.currency, locale.value);
  if (!line.remaining) return t('billing.refundExhausted');
  if (line.refundUnitMinor < line.unit_amount_minor) {
    return t('billing.refundRemainder', { amount: format(line.refundUnitMinor) });
  }
  const available = t('billing.refundAvailable', {
    quantity: line.remaining,
    amount: format(line.refundUnitMinor),
  });
  return line.separateRemainderMinor
    ? available +
        ' ' +
        t('billing.refundSeparately', { amount: format(line.separateRemainderMinor) })
    : available;
}
</script>

<template>
  <AppFormDialog
    v-model="open"
    :confirm-close="total > 0"
    :title="$t('billing.refundTitle')"
    :description="$t('billing.refundSelectionHint')"
    :native-validation="false"
    :submitting="busy"
    :action-error="error"
    :show-cancel="false"
    :submit-label="$t('billing.refundPayment')"
    @submit="emit('submit')"
  >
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
      :hint="lineHint(line)"
      @update:model-value="emit('update:quantity', line.id, $event)"
    />
    <p>
      {{ $t('billing.refundTotal') }}:
      {{ formatMoney(total, currency, locale) }}
    </p>
  </AppFormDialog>
</template>
