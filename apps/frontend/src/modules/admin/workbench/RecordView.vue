<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppStructuredData from '@/shared/ui/surfaces/AppStructuredData.vue';
import { useWorkbenchPresentation } from './useWorkbenchPresentation';

defineProps<{ data: unknown; depth?: number }>();
const { t } = useI18n();
const { label, display: format } = useWorkbenchPresentation();
function display(value: unknown, field?: string): unknown {
  if (value === null) return '—';
  if (Array.isArray(value)) return t('workbench.noRecords');
  if (typeof value === 'object') return '';
  if (field === undefined) return value;
  return format(value, field);
}
</script>

<template>
  <AppStructuredData
    :data="data"
    :depth="depth"
    :max-depth="8"
    :field-label="label"
    :format-value="display"
  />
</template>
