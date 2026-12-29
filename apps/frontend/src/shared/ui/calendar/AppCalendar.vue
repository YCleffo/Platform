<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import {
  dateInMonth,
  formatCalendarDate,
  formatUtcOffset,
  formatZonedTimeRange,
  monthKey,
  zonedDay,
} from '@/shared/formatting/calendar';
import { validDate } from '@/shared/formatting/temporal';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppCalendarAgenda from './AppCalendarAgenda.vue';
import AppCalendarMonth from './AppCalendarMonth.vue';
import AppCalendarPeriodPicker from './AppCalendarPeriodPicker.vue';
import AppCalendarTimeGrid from './AppCalendarTimeGrid.vue';
import {
  calendarDays,
  calendarItemsByDay,
  calendarIncludesToday,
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
    contained?: boolean;
    canCreate?: boolean;
  }>(),
  { modes: () => calendarModes },
);
const period = defineModel<AppCalendarPeriod>({ required: true });
const emit = defineEmits<{
  retry: [];
  create: [day: string, minute: number];
  move: [item: AppCalendarItem, day: string, minute?: number];
  open: [item: AppCalendarItem];
}>();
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
  () => !usesTimeGrid.value && !isMonth.value && !isYear.value && !agendaItems.value.length,
);
const yearMonths = computed(() =>
  Array.from(
    { length: 12 },
    (_, index) => `${period.value.date.slice(0, 4)}-${String(index + 1).padStart(2, '0')}-01`,
  ),
);
const timezoneLabel = computed(() =>
  formatUtcOffset(props.now ?? new Date().toISOString(), props.timezone),
);
const selected = ref<AppCalendarItem | null>(null);
const detailOpen = ref(false);
watch(
  () => props.items,
  () => {
    if (selected.value && !props.items.includes(selected.value)) {
      detailOpen.value = false;
      selected.value = null;
    }
  },
);
function openItem(item: AppCalendarItem): void {
  if (item.movable) {
    emit('open', item);
    return;
  }
  selected.value = item;
  detailOpen.value = true;
}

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
  <div
    class="app-calendar"
    :class="{
      'app-calendar--contained': contained,
      'app-calendar--gutter': contained || usesTimeGrid,
    }"
  >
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
            :show-today="!calendarIncludesToday(period, today)"
            :label="title"
            :compact-label="calendarPeriodLabel(period, locale, true)"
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
        <AppButton
          v-if="!calendarIncludesToday(period, today)"
          class="app-calendar__today"
          variant="secondary"
          @click="goToday"
        >
          {{ t('picker.today') }}
        </AppButton>
      </div>
      <AppTabs
        v-if="modeTabs.length > 1"
        class="app-calendar__modes"
        :model-value="period.mode"
        :items="modeTabs"
        :label="t('calendar.title')"
        scrollable
        size="s"
        @update:model-value="setMode"
      />
      <slot name="filters" />
    </div>
    <span
      v-if="refreshing"
      role="status"
      class="visually-hidden"
    >
      {{ t('calendar.refreshing') }}
    </span>
    <AppContentState
      :loading="loading && !isYear"
      :error="isYear ? null : error"
      :error-kind="isYear ? undefined : errorKind"
      :empty="noItems ? (empty ?? t('calendar.emptyPeriod')) : null"
      compact
      retry
      @retry="emit('retry')"
    >
      <AppCalendarTimeGrid
        v-if="usesTimeGrid"
        :columns="columns"
        :contained="contained"
        :timezone="timezone"
        :timezone-label="timezoneLabel"
        :can-create="canCreate"
        @create="(day, minute) => emit('create', day, minute)"
        @move="(item, day, minute) => emit('move', item, day, minute)"
        @open="openItem"
        :today="today"
        :now="now"
        :day-view="period.mode === 'day'"
      />
      <AppScrollArea
        v-else
        v-slot="{ viewport }"
        :rail="contained"
        :class="{ 'app-calendar__scroll': contained }"
        rail-in-gutter
        :label="t('calendar.title')"
      >
        <div
          v-bind="viewport"
          class="app-calendar__content"
        >
          <span
            class="app-calendar__offset"
            :title="timezone"
          >
            {{ timezoneLabel }}
          </span>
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
              @open="openItem"
              @move="(item, day) => emit('move', item, day)"
              @update:month="selectMonth"
            />
            <AppCalendarAgenda
              v-if="selectedDayItems.length"
              :items="selectedDayItems"
              @open="openItem"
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
          <AppCalendarAgenda
            v-else
            :items="agendaItems"
            @open="openItem"
            :date="period.mode === 'day' && !period.end ? period.date : undefined"
            :selectable="period.mode !== 'day' && modes.includes('day')"
            :timezone="timezone"
            :today="today"
            @select="selectDay($event, 'day')"
          />
        </div>
      </AppScrollArea>
    </AppContentState>
    <AppDialog
      v-if="selected"
      v-model="detailOpen"
      :title="selected.title"
      size="s"
    >
      <div class="app-calendar__details">
        <time :datetime="selected.startsAt">
          {{
            formatCalendarDate(zonedDay(selected.startsAt, timezone), locale, { dateStyle: 'long' })
          }}
          · {{ formatZonedTimeRange(selected, locale, timezone) }}
        </time>
        <span v-if="selected.label">{{ selected.label }}</span>
        <span v-if="selected.detail">{{ selected.detail }}</span>
        <span v-if="selected.location">{{ selected.location }}</span>
      </div>
    </AppDialog>
  </div>
</template>

<style scoped>
.app-calendar {
  display: flex;
  flex-direction: column;
  gap: var(--gap-m);
  min-inline-size: 0;
  min-block-size: 0;
}
.app-calendar--contained {
  flex: 1 1 0;
}
.app-calendar--gutter {
  padding-inline-end: var(--space-12);
}
.app-calendar__scroll {
  flex: 1 1 0;
}
.app-calendar__toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--gap-s);
  align-items: center;
  min-inline-size: 0;
}
.app-calendar__nav {
  container-type: inline-size;
  display: flex;
  align-items: center;
  gap: var(--gap-s);
  flex: 1 1 21rem;
  min-inline-size: 0;
}
@container (max-width: 24em) {
  /* The picker also offers Today when it falls outside the current period. */
  .app-calendar__today {
    display: none;
  }
}
.app-calendar__picker {
  container-type: inline-size;
  flex: 1 1 0;
  min-inline-size: 0;
}
.app-calendar__modes {
  flex: 1 1 24rem;
  min-inline-size: 0;
}
.app-calendar__content,
.app-calendar__details {
  display: grid;
  gap: var(--gap-m);
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  min-inline-size: 0;
}
.app-calendar__details {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.app-calendar__offset {
  color: var(--text-2);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  font-size: var(--type-body-caption-size);
}
.app-calendar__year {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  gap: var(--gap-s);
}
</style>
