<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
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
    <AppFormPage
      width="full"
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
        :hint="`${$t('billing.refundAvailable')}: ${line.remaining}`"
        @update:model-value="emit('update:quantity', line.id, $event)"
      />
      <p>
        {{ $t('billing.refundTotal') }}:
        {{ formatMoney(total, currency, locale) }}
      </p>
    </AppFormPage>
  </AppDialog>
</template>
