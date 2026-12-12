<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { dateInMonth, formatCalendarDate, monthKey } from '@/shared/formatting/calendar';
import { validDate } from '@/shared/formatting/temporal';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppCalendarAgenda from './AppCalendarAgenda.vue';
import AppCalendarMonth from './AppCalendarMonth.vue';
import AppCalendarPeriodPicker from './AppCalendarPeriodPicker.vue';
import AppCalendarTimeGrid from './AppCalendarTimeGrid.vue';
import {
  calendarDays,
  calendarItemsByDay,
  calendarMaxEnd,
  calendarModes,
  calendarPeriodLabel,
  shiftCalendarPeriod,
  type AppCalendarItem,
  type AppCalendarMode,
  type AppCalendarPeriod,
} from './calendarModel';

const props = withDefaults(
  defineProps<{
    items: readonly AppCalendarItem[];
    timezone: string;
    today: string;
    now?: string;
    modes?: readonly AppCalendarMode[];
    maxRangeDays?: number;
    loading?: boolean;
    refreshing?: boolean;
    error?: string | null;
    errorKind?: AppErrorKind;
    empty?: string | null;
  }>(),
  { modes: () => calendarModes },
);
const period = defineModel<AppCalendarPeriod>({ required: true });
const emit = defineEmits<{ retry: [] }>();
const { t, locale } = useI18n();
const narrow = useMediaQuery('(max-width: 767px)');
const days = computed(() => calendarDays(period.value));
const isMonth = computed(() => period.value.mode === 'month' && !period.value.end);
const isYear = computed(() => period.value.mode === 'year' && !period.value.end);
const usesTimeGrid = computed(
  () => !narrow.value && !period.value.end && ['day', 'week'].includes(period.value.mode),
);
const title = computed(() => calendarPeriodLabel(period.value, locale.value));
const modeTabs = computed(() =>
  props.modes.map((value) => ({ value, label: t(`calendar.${value}`) })),
);
const columns = computed(() => {
  const grouped = calendarItemsByDay(props.items, props.timezone, days.value);
  return days.value.map((day) => ({ day, items: grouped.get(day) ?? [] }));
});
const selectedDayItems = computed(
  () =>
    calendarItemsByDay(props.items, props.timezone, [period.value.date]).get(period.value.date) ??
    [],
);
const agendaItems = computed(() =>
  period.value.mode === 'day' && !period.value.end ? selectedDayItems.value : props.items,
);
const noItems = computed(
  () =>
    !isMonth.value &&
    !isYear.value &&
    (usesTimeGrid.value
      ? columns.value.every(({ items }) => !items.length)
      : !agendaItems.value.length),
);
const yearMonths = computed(() =>
  Array.from(
    { length: 12 },
    (_, index) => `${period.value.date.slice(0, 4)}-${String(index + 1).padStart(2, '0')}-01`,
  ),
);
const timezoneLabel = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: props.timezone,
      timeZoneName: 'longOffset',
    })
      .formatToParts(props.now ? new Date(props.now) : new Date())
      .find(({ type }) => type === 'timeZoneName')?.value ?? props.timezone,
);

function setMode(value: string): void {
  if (props.modes.includes(value as AppCalendarMode)) {
    period.value = { date: period.value.date, mode: value as AppCalendarMode };
  }
}

function setPeriod(from: string, to: string): void {
  if (
    !validDate(from) ||
    !validDate(to) ||
    to < from ||
    to > calendarMaxEnd(from, props.maxRangeDays)
  )
    return;
  const mode = period.value.mode;
  if (from !== to) {
    period.value = { date: from, end: to, mode: props.modes.includes('agenda') ? 'agenda' : mode };
  } else {
    period.value = {
      date: from,
      mode: mode === 'year' ? (props.modes.find((value) => value !== 'year') ?? mode) : mode,
    };
  }
}

function selectMonth(month: string): void {
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) return;
  period.value = { date: dateInMonth(period.value.date, month), mode: 'month' };
}

function selectDay(day: string, mode = period.value.mode): void {
  if (validDate(day)) period.value = { date: day, mode };
}

function openMonth(month: string): void {
  const mode = props.modes.includes('month')
    ? 'month'
    : props.modes.find((value) => value !== 'year');
  if (mode) period.value = { date: month, mode };
}

function goToday(): void {
  const mode = period.value.end && props.modes.includes('week') ? 'week' : period.value.mode;
  period.value = { date: props.today, mode };
}
</script>

<template>
  <div class="app-calendar">
    <div
      class="app-calendar__toolbar"
      role="group"
      :aria-label="t('calendar.period')"
    >
      <div class="app-calendar__nav">
        <AppIconButton
          icon="chevron-left"
          :label="t('calendar.previous')"
          variant="secondary"
          @click="period = shiftCalendarPeriod(period, -1, maxRangeDays)"
        />
        <div class="app-calendar__picker">
          <AppCalendarPeriodPicker
            :date="period.date"
            :end="period.end"
            :today="today"
            :label="title"
            :max-range-days="maxRangeDays"
            @apply="setPeriod"
          />
        </div>
        <AppIconButton
          icon="chevron-right"
          :label="t('calendar.next')"
          variant="secondary"
          @click="period = shiftCalendarPeriod(period, 1, maxRangeDays)"
        />
      </div>
      <AppTabs
        v-if="modeTabs.length > 1"
        class="app-calendar__modes"
        :model-value="period.mode"
        :items="modeTabs"
        :label="t('calendar.title')"
        size="s"
        @update:model-value="setMode"
      />
    </div>
    <div class="app-calendar__meta">
      <p class="app-calendar__timezone">
        {{ t('calendar.timezone') }} · {{ timezoneLabel }}
        <template v-if="timezoneLabel !== timezone">{{ ' · ' + timezone }}</template>
        <span
          v-if="refreshing"
          role="status"
        >
          · {{ t('calendar.refreshing') }}
        </span>
      </p>
      <AppButton
        type="button"
        size="s"
        variant="ghost"
        @click="goToday"
      >
        {{ t('picker.today') }}
      </AppButton>
      <slot name="filters" />
    </div>
    <AppContentState
      :loading="loading && !isYear"
      :error="isYear ? null : error"
      :error-kind="isYear ? undefined : errorKind"
      :empty="noItems ? (empty ?? t('calendar.emptyPeriod')) : null"
      compact
      retry
      @retry="emit('retry')"
    >
      <div
        v-if="isYear"
        class="app-calendar__year"
      >
        <AppButton
          v-for="month in yearMonths"
          :key="month"
          :variant="monthKey(month) === monthKey(today) ? 'soft' : 'secondary'"
          block
          @click="openMonth(month)"
        >
          {{ formatCalendarDate(month, locale, { month: 'long' }) }}
        </AppButton>
      </div>
      <template v-else-if="isMonth">
        <AppCalendarMonth
          :month="monthKey(period.date)"
          :items="items"
          :selected="period.date"
          :today="today"
          :timezone="timezone"
          @select="selectDay($event)"
          @update:month="selectMonth"
        />
        <AppCalendarAgenda
          v-if="selectedDayItems.length"
          :items="selectedDayItems"
          :date="period.date"
          :timezone="timezone"
          :today="today"
        />
        <AppEmptyState
          v-else
          :title="items.length ? t('calendar.emptyDay') : (empty ?? t('calendar.emptyDay'))"
          compact
        />
      </template>
      <AppCalendarTimeGrid
        v-else-if="usesTimeGrid"
        :columns="columns"
        :timezone="timezone"
        :today="today"
        :now="now"
        :day-view="period.mode === 'day'"
      />
      <AppCalendarAgenda
        v-else
        :items="agendaItems"
        :date="period.mode === 'day' && !period.end ? period.date : undefined"
        :selectable="period.mode !== 'day' && modes.includes('day')"
        :timezone="timezone"
        :today="today"
        @select="selectDay($event, 'day')"
      />
    </AppContentState>
  </div>
</template>

<style scoped>
.app-calendar,
.app-calendar__toolbar {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-m);
  min-inline-size: 0;
}
.app-calendar__nav {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--gap-s);
}
.app-calendar__picker,
.app-calendar__modes {
  justify-self: center;
  inline-size: min(100%, 32rem);
  min-inline-size: 0;
}
.app-calendar__meta {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  min-inline-size: 0;
}
.app-calendar__timezone {
  margin: 0;
  color: var(--text-2);
  overflow-wrap: anywhere;
}
.app-calendar__year {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  gap: var(--gap-s);
}
</style>
