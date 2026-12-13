<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatCalendarDate } from '@/shared/formatting/calendar';
import AppDropdown from './AppDropdown.vue';

const props = defineProps<{ month: string; firstMonth: string; lastMonth: string }>();
const emit = defineEmits<{ 'update:month': [value: string] }>();
const { t, locale } = useI18n();
const year = computed(() => Number(props.month.slice(0, 4)));
const months = computed(() =>
  Array.from({ length: 12 }, (_, index) => ({
    value: String(index + 1),
    label: formatCalendarDate(
      `${props.month.slice(0, 4)}-${String(index + 1).padStart(2, '0')}-01`,
      locale.value,
      {
        month: 'short',
      },
    ),
  })).filter(({ value }) => {
    const key = `${props.month.slice(0, 4)}-${value.padStart(2, '0')}`;
    return key >= props.firstMonth && key <= props.lastMonth;
  }),
);
const years = computed(() => {
  const first = Math.max(Number(props.firstMonth.slice(0, 4)), Math.min(1900, year.value - 10));
  const last = Math.min(Number(props.lastMonth.slice(0, 4)), Math.max(2126, year.value + 10));
  return Array.from({ length: last - first + 1 }, (_, index) => ({
    value: String(first + index),
    label: String(first + index),
  }));
});
const monthValue = computed({
  get: () => String(Number(props.month.slice(5))),
  set: (value: string) => {
    emit('update:month', `${props.month.slice(0, 4)}-${value.padStart(2, '0')}`);
  },
});
const yearValue = computed({
  get: () => String(year.value),
  set: (value: string) => {
    emit('update:month', `${value.padStart(4, '0')}-${props.month.slice(5)}`);
  },
});
</script>
<template>
  <div class="app-month-year">
    <AppDropdown
      v-model="monthValue"
      :options="months"
      :label="t('picker.month')"
      size="s"
    />
    <AppDropdown
      v-model="yearValue"
      :options="years"
      :label="t('picker.year')"
      searchable
      size="s"
    />
  </div>
</template>
<style scoped>
.app-month-year {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-8);
}
</style>
