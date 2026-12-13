<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from './status';
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import {
  formatCalendarDate,
  formatZonedTimeRange,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { useEducationI18n } from './i18n';
import type { PortalLesson } from './educationTypes';
import { resultStatusKey } from './journal';

const props = defineProps<{
  items: readonly PortalLesson[];
  timezone: string;
  label: string;
  showResults?: boolean;
  toLesson?: (id: string) => RouteLocationRaw;
}>();
const { t, locale } = useEducationI18n();
const columns = computed<AppDataTableColumn<PortalLesson>[]>(() => [
  { key: 'title', label: t('education.lesson'), mobile: 'primary' },
  { key: 'status', label: t('workbench.fields.status') },
  ...(props.showResults ? [{ key: 'result', label: t('education.results') }] : []),
]);
function when(lesson: PortalLesson): string {
  const date = isoToZonedDateTime(lesson.startsAt, props.timezone).slice(0, 10);
  const day = formatCalendarDate(date, locale.value, { dateStyle: 'medium' });
  return `${day} · ${formatZonedTimeRange(lesson, locale.value, props.timezone)}`;
}
</script>
<template>
  <AppDataTable
    :columns="columns"
    :rows="items"
    row-key="id"
    :label="label"
    :empty="t('education.noLessons')"
    mobile-layout="list"
  >
    <template #cell-title="{ row }">
      <div class="education-lesson-content">
        <RouterLink
          v-if="toLesson"
          :to="toLesson(row.id)"
          class="app-compact-link"
        >
          {{ row.title }}
        </RouterLink>
        <strong v-else>{{ row.title }}</strong>
        <p class="app-secondary-text">{{ when(row) }} · {{ row.groupName }}</p>
        <p
          v-if="row.location"
          class="app-secondary-text"
        >
          {{ row.location }}
        </p>
        <p v-if="showResults && row.topic">{{ row.topic }}</p>
        <p v-if="showResults && row.summary">{{ row.summary }}</p>
      </div>
    </template>
    <template #cell-status="{ row }">
      <AppBadge
        size="s"
        :variant="educationStatusVariant(row.status)"
      >
        {{ t(`education.${row.status}`) }}
      </AppBadge>
    </template>
    <template #cell-result="{ row }">
      <div class="education-lesson-content">
        <div
          v-if="row.attendance || row.resultStatus"
          class="education-lesson-statuses"
        >
          <AppBadge
            size="s"
            v-if="row.attendance"
            :variant="educationStatusVariant(row.attendance)"
          >
            {{ t(`education.${row.attendance === 'absent' ? 'absentStatus' : row.attendance}`) }}
          </AppBadge>
          <AppBadge
            size="s"
            v-if="row.resultStatus"
            :variant="educationStatusVariant(row.resultStatus)"
          >
            {{ t(`education.${resultStatusKey(row.resultStatus)}`) }}
          </AppBadge>
        </div>
        <p v-if="row.resultComment">{{ row.resultComment }}</p>
      </div>
    </template>
  </AppDataTable>
</template>

<style scoped>
.education-lesson-content {
  display: grid;
  gap: var(--space-4);
  overflow-wrap: anywhere;
}

.education-lesson-statuses {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}
</style>
