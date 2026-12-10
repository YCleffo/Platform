<script setup lang="ts">
import { computed } from 'vue';
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import {
  formatCalendarDate,
  formatZonedTime,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { useEducationI18n } from '../i18n';
import type { ParentLesson } from './api';
const props = defineProps<{ items: ParentLesson[]; timezone: string; diary?: boolean }>();
const { t, locale } = useEducationI18n();
const columns = computed<AppDataTableColumn<ParentLesson>[]>(() => [
  { key: 'title', label: t('education.lesson'), mobile: 'primary' },
  { key: 'status', label: t('workbench.fields.status') },
  ...(props.diary ? [{ key: 'result', label: t('education.results') }] : []),
]);
function when(value: string): string {
  const date = isoToZonedDateTime(value, props.timezone).slice(0, 10);
  return `${formatCalendarDate(date, locale.value, { dateStyle: 'medium' })} · ${formatZonedTime(value, locale.value, props.timezone)}`;
}
const resultLabel = (value: string) =>
  t(
    `education.${value === 'pending' ? 'notAssessed' : value === 'needs_support' ? 'needsSupport' : value}`,
  );
</script>
<template>
  <AppDataTable
    :columns="columns"
    :rows="items"
    row-key="id"
    :label="t(diary ? 'education.parentdiary' : 'education.parentschedule')"
    :empty="t('education.noLessons')"
    mobile-layout="list"
    compact
  >
    <template #cell-title="{ row }">
      <div class="parent-lesson-content">
        <strong>{{ row.title }}</strong>
        <p class="edu-subtle">{{ when(row.startsAt) }} · {{ row.groupName }}</p>
        <p
          v-if="row.location"
          class="edu-subtle"
        >
          {{ row.location }}
        </p>
        <p v-if="diary && row.topic">{{ row.topic }}</p>
        <p v-if="diary && row.summary">{{ row.summary }}</p>
      </div>
    </template>
    <template #cell-status="{ row }">
      <EducationStatusBadge :status="row.status">
        {{ t(`education.${row.status}`) }}
      </EducationStatusBadge>
    </template>
    <template #cell-result="{ row }">
      <div class="parent-lesson-content">
        <div
          v-if="row.attendance || row.resultStatus"
          class="parent-lesson-statuses"
        >
          <EducationStatusBadge
            v-if="row.attendance"
            :status="row.attendance"
          >
            {{ t(`education.${row.attendance === 'absent' ? 'absentStatus' : row.attendance}`) }}
          </EducationStatusBadge>
          <EducationStatusBadge
            v-if="row.resultStatus"
            :status="row.resultStatus"
          >
            {{ resultLabel(row.resultStatus) }}
          </EducationStatusBadge>
        </div>
        <p v-if="row.resultComment">{{ row.resultComment }}</p>
      </div>
    </template>
  </AppDataTable>
</template>

<style scoped>
.parent-lesson-content {
  display: grid;
  gap: var(--space-4);
  overflow-wrap: anywhere;
}

.parent-lesson-statuses {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}
</style>
