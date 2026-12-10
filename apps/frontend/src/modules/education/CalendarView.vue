<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, nextTick, ref, watch } from 'vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { useRoute, useRouter } from 'vue-router';
import { ChevronLeft, ChevronRight } from '@/shared/ui/icons';
import {
  addCalendarDays,
  addCalendarMonths,
  calendarMonthGridRange,
  calendarMonthRange,
  calendarWeek,
  dateInMonth,
  formatCalendarDate,
  monthKey,
} from '@/shared/formatting/calendar';
import { eventIntersectsDay } from '@/shared/formatting/timeGrid';
import { validDate } from '@/shared/formatting/temporal';
import { educationApi } from './api';
import CalendarAgendaView from './CalendarAgendaView.vue';
import CalendarMonthView from './CalendarMonthView.vue';
import CalendarPeriodPicker from './CalendarPeriodPicker.vue';
import CalendarTimeGrid from './CalendarTimeGrid.vue';
import {
  calendarItemCounts,
  filterCalendarItems,
  scheduleItems,
  type CalendarFilter,
} from './calendarModel';
import { useEducationWorkspace } from './workspace';
import { useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

type CalendarViewMode = 'day' | 'week' | 'month' | 'year' | 'agenda';
const modes: { value: CalendarViewMode; label: string }[] = [
  { value: 'day', label: 'education.dayView' },
  { value: 'week', label: 'education.weekView' },
  { value: 'month', label: 'education.monthView' },
  { value: 'year', label: 'education.yearView' },
  { value: 'agenda', label: 'education.agendaView' },
];

const workspace = useEducationWorkspace();
const route = useRoute();
const router = useRouter();
const { t, locale } = useEducationI18n();
const initialHeader = workspace.header!;
const timezone = computed(() => (workspace.header ?? initialHeader).timezone);
const today = computed(() => (workspace.header ?? initialHeader).date);
const now = computed(() => (workspace.header ?? initialHeader).now);
const selected = computed({
  get: () => {
    const date = route.query.date;
    return typeof date === 'string' && validDate(date) ? date : today.value;
  },
  set: (date: string) => {
    if (date && !validDate(date)) return;
    void router.replace({ query: { ...route.query, date: date || undefined, end: undefined } });
  },
});
const rangeEnd = computed(() => {
  const end = route.query.end;
  return typeof end === 'string' &&
    validDate(end) &&
    end > selected.value &&
    end <= addCalendarMonths(selected.value, 3)
    ? end
    : undefined;
});
const view = computed(() =>
  rangeEnd.value
    ? 'agenda'
    : (modes.find((mode) => mode.value === route.query.view)?.value ?? 'week'),
);
const filter = ref<CalendarFilter>('all');
const narrow = useMediaQuery('(max-width: 767px)');
const dayAgendaItems = computed(() =>
  visibleItems.value.filter((item) => eventIntersectsDay(item, selected.value, timezone.value)),
);
const agendaItems = computed(() =>
  view.value === 'day' ? dayAgendaItems.value : visibleItems.value,
);
const days = computed(() =>
  view.value === 'week' ? calendarWeek(selected.value) : [selected.value],
);
const fetched = computed(() => {
  if (rangeEnd.value) return { from: selected.value, to: rangeEnd.value };
  if (view.value === 'day') return { from: selected.value, to: selected.value };
  if (view.value === 'week') return { from: days.value[0]!, to: days.value.at(-1)! };
  const month = monthKey(selected.value);
  if (view.value === 'agenda') return calendarMonthRange(selected.value);
  return calendarMonthGridRange(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 1);
});
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.schedule(org, fetched.value.from, fetched.value.to, signal),
  [() => fetched.value.from, () => fetched.value.to],
  () => view.value !== 'year',
);
const schedule = computed(() =>
  data.value?.from === fetched.value.from && data.value.to === fetched.value.to ? data.value : null,
);
const items = computed(() => scheduleItems(schedule.value));
const counts = computed(() => calendarItemCounts(items.value));
const visibleItems = computed(() => filterCalendarItems(items.value, filter.value));
const filterOptions = computed(() => [
  { value: 'all' as const, label: t('education.all'), count: counts.value.all },
  ...(counts.value.lesson
    ? [
        {
          value: 'lesson' as const,
          label: t('education.filterLessons'),
          count: counts.value.lesson,
        },
      ]
    : []),
  ...(counts.value.event
    ? [{ value: 'event' as const, label: t('education.filterEvents'), count: counts.value.event }]
    : []),
]);
const modeTabs = computed<AppTabItem[]>(() =>
  modes.map((mode) => ({ value: mode.value, label: t(mode.label) })),
);
const filterTabs = computed<AppTabItem[]>(() =>
  filterOptions.value.map((option) => ({
    value: option.value,
    label: option.label,
    count: option.count,
  })),
);
function onViewMode(value: string): void {
  if (modes.some((mode) => mode.value === value))
    void router.replace({ query: { ...route.query, view: value, end: undefined } });
}
function onFilter(value: string): void {
  filter.value = value as CalendarFilter;
}
const timeColumns = computed(() =>
  days.value.map((day) => ({
    day,
    items: visibleItems.value.filter((item) => eventIntersectsDay(item, day, timezone.value)),
  })),
);
watch(counts, (value) => {
  if (filter.value !== 'all' && value[filter.value] === 0) filter.value = 'all';
});
const periodLabel = computed(() => {
  if (rangeEnd.value)
    return `${formatCalendarDate(selected.value, locale.value, { dateStyle: 'medium' })} – ${formatCalendarDate(rangeEnd.value, locale.value, { dateStyle: 'medium' })}`;
  if (view.value === 'year')
    return formatCalendarDate(selected.value, locale.value, { year: 'numeric' });
  if (view.value === 'day')
    return formatCalendarDate(selected.value, locale.value, { dateStyle: 'full' });
  if (view.value === 'week') {
    const start = days.value[0]!;
    const end = days.value.at(-1)!;
    return `${formatCalendarDate(start, locale.value, { day: 'numeric', month: 'short' })} – ${formatCalendarDate(end, locale.value, { day: 'numeric', month: 'short', year: 'numeric' })}`;
  }
  return formatCalendarDate(`${monthKey(selected.value)}-01`, locale.value, {
    month: 'long',
    year: 'numeric',
  });
});
const yearMonths = computed(() =>
  Array.from(
    { length: 12 },
    (_, index) => `${selected.value.slice(0, 4)}-${String(index + 1).padStart(2, '0')}-01`,
  ),
);
const timezoneLabel = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: timezone.value,
      timeZoneName: 'longOffset',
    })
      .formatToParts(new Date(now.value))
      .find(({ type }) => type === 'timeZoneName')?.value ?? timezone.value,
);
const emptyText = computed(() =>
  filter.value === 'all' ? t('education.noCalendarItems') : t('education.noCategoryItems'),
);
function navigate(direction: number): void {
  if (rangeEnd.value) {
    const from = selected.value;
    const to = rangeEnd.value;
    const span = Math.round((Date.parse(to) - Date.parse(from)) / 86_400_000);
    const date = addCalendarDays(from, direction * (span + 1));
    const end = addCalendarDays(date, span);
    const max = addCalendarMonths(date, 3);
    setPeriod(date, end <= max ? end : max);
  } else if (view.value === 'day') selected.value = addCalendarDays(selected.value, direction);
  else if (view.value === 'week') selected.value = addCalendarDays(selected.value, direction * 7);
  else if (view.value === 'year')
    selected.value = addCalendarMonths(selected.value, direction * 12);
  else selected.value = addCalendarMonths(selected.value, direction);
}
function setPeriod(from: string, to: string): void {
  if (!validDate(from) || !validDate(to) || to < from || to > addCalendarMonths(from, 3)) return;
  void router.replace({
    query: {
      ...route.query,
      date: from,
      end: from === to ? undefined : to,
      view: from === to ? (view.value === 'year' ? 'day' : view.value) : 'agenda',
    },
  });
}
function selectMonth(month: string): void {
  if (!/^\d{4}-\d{2}$/.test(month)) return;
  selected.value = dateInMonth(selected.value, month);
}
function selectDay(day: string): void {
  if (validDate(day)) selected.value = day;
}
function goToday(): void {
  if (rangeEnd.value) {
    void router.replace({
      query: { ...route.query, date: undefined, end: undefined, view: undefined },
    });
  } else {
    selected.value = today.value;
  }
}
watch(schedule, async (value) => {
  if (value && route.hash.startsWith('#event-')) {
    await nextTick();
    document.getElementById(route.hash.slice(1))?.scrollIntoView({ block: 'center' });
  }
});
</script>
<template>
  <AppPage width="full">
    <template #header>
      <AppPageHeader :title="t('education.calendar')">
        <template #actions>
          <AppButton
            leading-icon="plus"
            :to="`/lessons/new?date=${selected}`"
            variant="primary"
          >
            {{ t('education.createLesson') }}
          </AppButton>
          <AppButton
            :to="`/calendar/new?date=${selected}`"
            variant="secondary"
          >
            {{ t('education.createEvent') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <template #toolbar>
      <div
        class="edu-calendar-toolbar"
        role="group"
        :aria-label="t('education.period')"
      >
        <div class="edu-calendar-nav">
          <AppIconButton
            :label="t('education.calendarPrevious')"
            variant="secondary"
            @click="navigate(-1)"
          >
            <ChevronLeft
              :size="20"
              aria-hidden="true"
            />
          </AppIconButton>
          <div class="edu-calendar-picker">
            <CalendarPeriodPicker
              :date="selected"
              :end="rangeEnd"
              :today="today"
              :label="periodLabel"
              @apply="setPeriod"
            />
          </div>
          <AppIconButton
            :label="t('education.calendarNext')"
            variant="secondary"
            @click="navigate(1)"
          >
            <ChevronRight
              :size="20"
              aria-hidden="true"
            />
          </AppIconButton>
        </div>
        <AppTabs
          class="edu-calendar-modes"
          :model-value="view"
          :items="modeTabs"
          :label="t('education.calendar')"
          size="s"
          @update:model-value="onViewMode"
        />
      </div>
    </template>
    <div class="edu-calendar-meta">
      <p class="edu-subtle">
        {{ t('education.calendarTimezone') }} · {{ timezoneLabel }}
        <template v-if="timezoneLabel !== timezone">{{ ' · ' + timezone }}</template>
        <span
          v-if="loading && schedule"
          role="status"
        >
          · {{ t('education.refreshing') }}
        </span>
      </p>
      <AppButton
        type="button"
        size="s"
        variant="ghost"
        @click="goToday"
      >
        {{ t('education.today') }}
      </AppButton>
      <AppTabs
        v-if="counts.all"
        :model-value="filter"
        :items="filterTabs"
        :label="t('education.calendarFilters')"
        size="s"
        @update:model-value="onFilter"
      />
    </div>
    <div
      v-if="view === 'year'"
      class="edu-calendar-year"
    >
      <AppButton
        v-for="month in yearMonths"
        :key="month"
        :variant="monthKey(month) === monthKey(today) ? 'soft' : 'secondary'"
        block
        @click="router.replace({ query: { ...route.query, date: month, view: 'month' } })"
      >
        {{ formatCalendarDate(month, locale, { month: 'long' }) }}
      </AppButton>
    </div>
    <div
      v-else
      class="edu-calendar-main"
    >
      <EducationState
        :loading="loading && !schedule"
        :error="error"
        @retry="refresh"
      />
      <template v-if="schedule">
        <EducationState
          v-if="!agendaItems.length"
          :empty="emptyText"
          compact
        />
        <CalendarTimeGrid
          v-else-if="!narrow && (view === 'week' || view === 'day')"
          :columns="timeColumns"
          :timezone="timezone"
          :today="today"
          :now="now"
          :day-view="view === 'day'"
        />
        <CalendarMonthView
          v-else-if="!narrow && view === 'month'"
          :month="monthKey(selected)"
          :items="visibleItems"
          :selected="selected"
          :today="today"
          :locale="locale"
          :timezone="timezone"
          @select="selectDay"
          @update:month="selectMonth"
        />
        <CalendarAgendaView
          v-else
          :items="agendaItems"
          :timezone="timezone"
          :locale="locale"
          :today="today"
        />
      </template>
    </div>
  </AppPage>
</template>
<style scoped>
.edu-calendar-toolbar {
  display: grid;
  gap: var(--gap-m);
  min-inline-size: 0;
}

.edu-calendar-nav {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--gap-s);
}

.edu-calendar-picker,
.edu-calendar-modes {
  justify-self: center;
  inline-size: min(100%, 32rem);
  min-inline-size: 0;
}

.edu-calendar-meta {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}
.edu-calendar-main {
  min-width: 0;
}
.edu-calendar-year {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  gap: var(--gap-s);
}
</style>
