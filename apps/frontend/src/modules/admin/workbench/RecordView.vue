<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppStructuredData from '@/shared/ui/surfaces/AppStructuredData.vue';

defineProps<{ data: unknown; depth?: number }>();
const { t, te } = useI18n();
function canonical(key: string): string {
  return key.replace(/_([a-z])/g, (_, letter: string) => letter.toUpperCase());
}
function label(key: string): string {
  const name = canonical(key);
  return te('workbench.fields.' + name)
    ? t('workbench.fields.' + name)
    : name.replace(/([a-z])([A-Z])/g, '$1 $2');
}
function display(value: unknown, field?: string): unknown {
  if (value === null) return '—';
  if (Array.isArray(value)) return t('workbench.noRecords');
  if (typeof value === 'object') return '';
  if (field === undefined) return value;
  if (typeof value === 'boolean') return t(value ? 'configuration.yes' : 'configuration.no');
  if (typeof value === 'string' && /status|state|Type|kind/i.test(canonical(field))) {
    if (te('operator.states.' + value)) return t('operator.states.' + value);
    if (te('workbench.options.' + value)) return t('workbench.options.' + value);
  }
  return value;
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
