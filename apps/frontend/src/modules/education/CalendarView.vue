<script setup lang="ts">
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { validDate } from '@/shared/formatting/temporal';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCalendar from '@/shared/ui/calendar/AppCalendar.vue';
import {
  calendarFetchRange,
  calendarMaxEnd,
  calendarModes,
  type AppCalendarPeriod,
} from '@/shared/ui/calendar/calendarModel';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { educationApi } from './api';
import {
  calendarItemCounts,
  filterCalendarItems,
  scheduleItems,
  type CalendarFilter,
} from './educationCalendar';
import { useEducationI18n } from './i18n';
import { useEducationFeedback, useEducationResource } from './resources';
import { lessonDisplayStatus } from './status';
import { useEducationWorkspace } from './workspace';

const workspace = useEducationWorkspace();
const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const initialHeader = workspace.header!;
const header = computed(() => workspace.header ?? initialHeader);
const period = computed<AppCalendarPeriod>({
  get: (): AppCalendarPeriod => {
    const rawDate = route.query.date;
    const date = typeof rawDate === 'string' && validDate(rawDate) ? rawDate : header.value.date;
    const end = route.query.end;
    if (typeof end === 'string' && validDate(end) && end > date && end <= calendarMaxEnd(date))
      return { date, end, mode: 'agenda' };
    const mode = calendarModes.find((value) => value === route.query.view) ?? 'week';
    return { date, mode };
  },
  set: ({ date, mode, end }: AppCalendarPeriod) => {
    void router.replace({
      query: {
        ...route.query,
        date,
        end,
        view: mode,
      },
    });
  },
});

const filter = ref<CalendarFilter>('all');
const fetched = computed(() => calendarFetchRange(period.value));
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.schedule(org, fetched.value.from, fetched.value.to, signal),
  [() => fetched.value.from, () => fetched.value.to],
  () => period.value.mode !== 'year',
);
const schedule = computed(() =>
  data.value?.from === fetched.value.from && data.value.to === fetched.value.to ? data.value : null,
);
const items = computed(() =>
  scheduleItems(schedule.value, {
    lesson: (lesson) => {
      const status = lessonDisplayStatus(lesson, header.value.now);
      return t(`education.${status === 'now' ? 'inProgress' : status}`);
    },
    event: (event) => t(`education.${event.kind}`),
  }),
);
const counts = computed(() => calendarItemCounts(items.value));
const visibleItems = computed(() => filterCalendarItems(items.value, filter.value));
const filterTabs = computed<AppTabItem[]>(() => [
  { value: 'all', label: t('common.all'), count: counts.value.all },
  ...(counts.value.lesson
    ? [{ value: 'lesson', label: t('education.filterLessons'), count: counts.value.lesson }]
    : []),
  ...(counts.value.event
    ? [{ value: 'event', label: t('education.filterEvents'), count: counts.value.event }]
    : []),
]);
watch(counts, (value) => {
  if (filter.value !== 'all' && value[filter.value] === 0) filter.value = 'all';
});
watch([schedule, () => route.hash], async ([value, hash]) => {
  if (value && hash.startsWith('#event-')) {
    await nextTick();
    document.getElementById(hash.slice(1))?.scrollIntoView({ block: 'center' });
  }
});
</script>

<template>
  <AppPage width="full">
    <template #header>
      <AppPageHeader :title="t('calendar.title')">
        <template #actions>
          <AppButton
            leading-icon="plus"
            :to="`/lessons/new?date=${period.date}`"
            variant="primary"
          >
            {{ t('education.createLesson') }}
          </AppButton>
          <AppButton
            :to="`/calendar/new?date=${period.date}`"
            variant="secondary"
          >
            {{ t('education.createEvent') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <AppCalendar
      v-model="period"
      :items="visibleItems"
      :timezone="header.timezone"
      :today="header.date"
      :now="header.now"
      :loading="loading && !schedule"
      :refreshing="loading && Boolean(schedule)"
      :error="error ? issue(error) : null"
      :error-kind="resolvePageErrorKind(error)"
      :empty="filter === 'all' ? null : t('education.noCategoryItems')"
      @retry="refresh"
    >
      <template #filters>
        <AppTabs
          v-if="counts.all"
          :model-value="filter"
          :items="filterTabs"
          :label="t('education.calendarFilters')"
          size="s"
          @update:model-value="(value) => (filter = value as CalendarFilter)"
        />
      </template>
    </AppCalendar>
  </AppPage>
</template>
