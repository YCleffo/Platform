<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCalendarGrid from '@/shared/ui/fields/AppCalendarGrid.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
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
  zonedDay,
} from '@/shared/formatting/calendar';
import { eventIntersectsDay } from '@/shared/formatting/timeGrid';
import { validDate } from '@/shared/formatting/temporal';
import { educationApi } from './api';
import CalendarAgendaView from './CalendarAgendaView.vue';
import CalendarMonthView from './CalendarMonthView.vue';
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
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

type CalendarViewMode = 'day' | 'week' | 'month' | 'agenda';
const modes: { value: CalendarViewMode; label: string }[] = [
  { value: 'day', label: 'education.dayView' },
  { value: 'week', label: 'education.weekView' },
  { value: 'month', label: 'education.monthView' },
  { value: 'agenda', label: 'education.agendaView' },
];

const workspace = useEducationWorkspace();
const route = useRoute();
const router = useRouter();
const { t, locale } = useEducationI18n();
const selected = ref(
  typeof route.query.date === 'string' && validDate(route.query.date)
    ? route.query.date
    : workspace.header!.date,
);
const view = ref<CalendarViewMode>(
  ['week', 'month', 'agenda'].includes(String(route.query.view))
    ? (route.query.view as CalendarViewMode)
    : 'day',
);
const filter = ref<CalendarFilter>('all');
const narrow = ref(false);
let media: MediaQueryList | undefined;
function syncNarrow(): void {
  narrow.value = media?.matches ?? false;
}
onMounted(() => {
  if (typeof window === 'undefined' || !window.matchMedia) return;
  media = window.matchMedia('(max-width: 720px)');
  syncNarrow();
  media.addEventListener('change', syncNarrow);
});
onUnmounted(() => media?.removeEventListener('change', syncNarrow));
const dayAgendaItems = computed(() =>
  visibleItems.value.filter((item) => eventIntersectsDay(item, selected.value, timezone.value)),
);
const timezone = computed(() => workspace.header!.timezone);
const today = computed(() => workspace.header!.date);
const now = computed(() => workspace.header!.now);
const days = computed(() =>
  view.value === 'week' ? calendarWeek(selected.value) : [selected.value],
);
const fetched = computed(() => {
  if (view.value === 'day') return { from: selected.value, to: selected.value };
  if (view.value === 'week') return { from: days.value[0]!, to: days.value.at(-1)! };
  const month = monthKey(selected.value);
  if (view.value === 'agenda') return calendarMonthRange(selected.value);
  return calendarMonthGridRange(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 1);
});
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.schedule(org, fetched.value.from, fetched.value.to, signal),
  [() => fetched.value.from, () => fetched.value.to],
);
const items = computed(() => scheduleItems(data.value));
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
  if (modes.some((mode) => mode.value === value)) view.value = value as CalendarViewMode;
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
const markedDates = computed(() => [
  ...new Set(visibleItems.value.map((item) => zonedDay(item.startsAt, timezone.value))),
]);
const miniMonth = ref(monthKey(selected.value));
watch(selected, (value) => {
  miniMonth.value = monthKey(value);
});
watch(
  () => route.query.date,
  (date) => {
    if (typeof date === 'string' && validDate(date) && date !== selected.value)
      selected.value = date;
  },
);
watch(
  () => route.query.view,
  (mode) => {
    if (
      typeof mode === 'string' &&
      modes.some((item) => item.value === mode) &&
      mode !== view.value
    )
      view.value = mode as CalendarViewMode;
  },
);
watch([selected, view], ([date, mode]) => {
  if (!validDate(date)) return;
  if (route.query.date === date && route.query.view === mode) return;
  void router.replace({ query: { ...route.query, date, view: mode } });
});
watch(counts, (value) => {
  if (filter.value !== 'all' && value[filter.value] === 0) filter.value = 'all';
});
const periodLabel = computed(() => {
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
const miniLabel = computed(() =>
  formatCalendarDate(`${miniMonth.value}-01`, locale.value, {
    month: 'long',
    year: 'numeric',
  }),
);
const emptyText = computed(() =>
  filter.value === 'all' ? t('education.noCalendarItems') : t('education.noCategoryItems'),
);
function navigate(direction: number): void {
  if (view.value === 'day') selected.value = addCalendarDays(selected.value, direction);
  else if (view.value === 'week') selected.value = addCalendarDays(selected.value, direction * 7);
  else selected.value = addCalendarMonths(selected.value, direction);
}
function stepLabel(direction: number): string {
  if (view.value === 'day' || view.value === 'week')
    return formatCalendarDate(
      addCalendarDays(selected.value, direction * (view.value === 'week' ? 7 : 1)),
      locale.value,
      { dateStyle: 'full' },
    );
  const target = addCalendarMonths(selected.value, direction);
  return formatCalendarDate(`${monthKey(target)}-01`, locale.value, {
    month: 'long',
    year: 'numeric',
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
  selected.value = today.value;
}
watch(data, async (value) => {
  if (value && route.hash.startsWith('#event-')) {
    await nextTick();
    document.getElementById(route.hash.slice(1))?.scrollIntoView({ block: 'center' });
  }
});
</script>
<template>
  <AppPage
    class="edu-calendar-page"
    width="full"
  >
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.calendar')"
      >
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
            variant="soft"
          >
            {{ t('education.createEvent') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <AppToolbar class="edu-calendar-toolbar">
      <template #start>
        <div
          class="edu-calendar-nav"
          role="group"
          :aria-label="t('education.period')"
        >
          <AppIconButton
            :label="stepLabel(-1)"
            variant="secondary"
            size="m"
            @click="navigate(-1)"
          >
            <ChevronLeft
              :size="20"
              aria-hidden="true"
            />
          </AppIconButton>
          <p
            class="edu-calendar-period"
            aria-live="polite"
          >
            {{ periodLabel }}
          </p>
          <AppIconButton
            :label="stepLabel(1)"
            variant="secondary"
            size="m"
            @click="navigate(1)"
          >
            <ChevronRight
              :size="20"
              aria-hidden="true"
            />
          </AppIconButton>
        </div>
        <AppButton
          type="button"
          variant="soft"
          @click="goToday"
        >
          {{ t('education.today') }}
        </AppButton>
      </template>
      <template #filters>
        <AppInput
          id="education-calendar-date"
          v-model="selected"
          class="edu-calendar-date"
          type="date"
          :label="t('education.calendar')"
          hide-label
        />
        <AppTabs
          :model-value="view"
          :items="modeTabs"
          :label="t('education.calendar')"
          size="s"
          scrollable
          @update:model-value="onViewMode"
        />
      </template>
    </AppToolbar>
    <div class="edu-calendar-meta">
      <p class="edu-subtle">
        {{ timezone }}
        <span
          v-if="loading && data"
          role="status"
        >
          · {{ t('education.refreshing') }}
        </span>
      </p>
      <AppTabs
        v-if="counts.all"
        class="edu-calendar-filters"
        :model-value="filter"
        :items="filterTabs"
        :label="t('education.calendarFilters')"
        size="s"
        scrollable
        @update:model-value="onFilter"
      />
    </div>
    <div class="edu-calendar-layout">
      <aside
        class="edu-calendar-side"
        :aria-label="t('education.miniCalendar')"
      >
        <p class="edu-calendar-side__title">
          {{ miniLabel }}
        </p>
        <AppCalendarGrid
          :month="miniMonth"
          :selected="selected"
          :today="today"
          :locale="locale"
          :first-day="1"
          :marked-dates="markedDates"
          compact
          @select="selectDay"
          @update:month="selectMonth"
        />
      </aside>
      <div class="edu-calendar-main">
        <EducationState
          :loading="loading && !data"
          :error="error"
          @retry="refresh"
        />
        <template v-if="data">
          <EducationState
            v-if="!visibleItems.length"
            :empty="emptyText"
          />
          <CalendarTimeGrid
            v-else-if="view === 'week' || (view === 'day' && !narrow)"
            :columns="timeColumns"
            :timezone="timezone"
            :today="today"
            :now="now"
            :day-view="view === 'day'"
          />
          <CalendarMonthView
            v-else-if="view === 'month'"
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
            :items="view === 'day' ? dayAgendaItems : visibleItems"
            :timezone="timezone"
            :locale="locale"
            :today="today"
          />
        </template>
      </div>
    </div>
  </AppPage>
</template>
<style scoped>
.edu-calendar-page {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}
.edu-calendar-toolbar {
  margin: 0;
}
.edu-calendar-nav {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}
.edu-calendar-period {
  margin: 0;
  min-width: 0;
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  overflow-wrap: anywhere;
}
.edu-calendar-date {
  flex: 0 1 11rem;
  min-width: 0;
}
.edu-calendar-meta {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}
.edu-calendar-filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
  min-width: 0;
}
.edu-calendar-layout {
  display: grid;
  gap: var(--space-16);
  align-items: start;
  min-width: 0;
}
.edu-calendar-main {
  min-width: 0;
}
.edu-calendar-side {
  display: none;
  min-width: 0;
}
.edu-calendar-side__title {
  margin: 0 0 var(--space-6);
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
@media (min-width: 1080px) {
  .edu-calendar-layout {
    grid-template-columns: 16rem minmax(0, 1fr);
  }
  .edu-calendar-side {
    display: grid;
    align-content: start;
    gap: var(--space-4);
    padding: var(--space-8);
    border: 1px solid var(--border);
    border-radius: var(--radius-card-m);
    background: var(--surface);
  }
}
@media (max-width: 640px) {
  .edu-calendar-date {
    flex: 1 1 100%;
  }
  .edu-calendar-period {
    flex: 1 1 8rem;
  }
}
</style>
