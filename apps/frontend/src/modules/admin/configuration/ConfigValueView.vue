<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { ConfigValue } from '@/shared/api/core/configuration';
import AppStructuredData from '@/shared/ui/surfaces/AppStructuredData.vue';

defineProps<{ value: ConfigValue }>();
const { t } = useI18n();

function display(value: unknown): unknown {
  if (value === null) return t('configuration.type_null');
  if (typeof value === 'boolean') return t(value ? 'configuration.yes' : 'configuration.no');
  if (Array.isArray(value)) return t('configuration.emptyArray');
  if (typeof value === 'object') return t('configuration.emptyObject');
  if (value === '') return t('configuration.emptyText');
  return value;
}
</script>

<template>
  <AppStructuredData
    :data="value"
    :format-value="display"
  />
</template>
