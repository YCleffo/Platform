<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import {
  addCalendarMonths,
  calendarMonthWeeks,
  calendarWeekFrom,
  firstWeekday as localeFirstWeekday,
  monthKey as monthOf,
} from '@/shared/formatting/calendar';
import { isoDay, shiftDay, validDate } from '@/shared/formatting/temporal';

interface CalendarCell {
  day: string;
  date: number;
  inMonth: boolean;
}

const props = withDefaults(
  defineProps<{
    month: string;
    /** Render only the week containing this date instead of the month. */
    weekOf?: string;
    selected?: string | null;
    min?: string;
    max?: string;
    /** 0 Sunday, 1 Monday. */
    firstDay?: number;
    today?: string;
    locale?: string;
    label?: string;
    compact?: boolean;
    markedDates?: readonly string[];
    rangeStart?: string | null;
    rangeEnd?: string | null;
    showOutside?: boolean;
    isDisabled?: (day: string) => boolean;
  }>(),
  {
    selected: null,
    weekOf: undefined,
    min: undefined,
    max: undefined,
    firstDay: 1,
    today: undefined,
    locale: 'en',
    label: undefined,
    compact: false,
    markedDates: () => [],
    rangeStart: null,
    rangeEnd: null,
    showOutside: true,
    isDisabled: undefined,
  },
);
const emit = defineEmits<{
  select: [day: string];
  'update:month': [month: string];
}>();

const root = ref<HTMLElement | null>(null);
const fallbackToday = isoDay(new Date());
const today = computed(() => props.today ?? fallbackToday);
const firstDay = computed(() => {
  const value = Number(props.firstDay ?? localeFirstWeekday(props.locale));
  return Number.isInteger(value) && value >= 0 && value <= 6 ? value : 1;
});
const monthParts = computed(() => {
  const match = /^(\d{4})-(\d{2})$/.exec(props.month);
  if (match && Number(match[1]) >= 1 && Number(match[2]) >= 1 && Number(match[2]) <= 12)
    return { year: Number(match[1]), month: Number(match[2]) };
  const now = new Date();
  return { year: now.getFullYear(), month: now.getMonth() + 1 };
});
const currentMonth = computed(() => props.month || monthOf(fallbackToday));
const weekAnchor = computed(() => (props.weekOf && validDate(props.weekOf) ? props.weekOf : null));
const weeks = computed<CalendarCell[][]>(() => {
  const ranges = weekAnchor.value
    ? [calendarWeekFrom(weekAnchor.value, firstDay.value)]
    : calendarMonthWeeks(monthParts.value.year, monthParts.value.month, firstDay.value);
  return ranges.map((week) =>
    week.map((day) => ({
      day,
      date: Number(day.slice(8)),
      inMonth: !!weekAnchor.value || day.slice(0, 7) === currentMonth.value,
    })),
  );
});
const days = computed(() => weeks.value.flat());
const marked = computed(() => new Set(props.markedDates));
const range = computed(() => {
  if (!props.rangeStart || !props.rangeEnd || props.rangeStart > props.rangeEnd) return null;
  return { from: props.rangeStart, to: props.rangeEnd };
});
const weekdays = computed(() =>
  Array.from({ length: 7 }, (_, index) =>
    new Intl.DateTimeFormat(props.locale, { weekday: 'short', timeZone: 'UTC' }).format(
      new Date(Date.UTC(2026, 10, 1 + ((index + firstDay.value) % 7))),
    ),
  ),
);
const monthLabel = computed(() =>
  new Intl.DateTimeFormat(props.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(
    new Date(Date.UTC(monthParts.value.year, monthParts.value.month - 1, 1, 12)),
  ),
);
const gridLabel = computed(() => props.label ?? monthLabel.value);

function normalize(value?: string | null): string | undefined {
  return typeof value === 'string' && value.length >= 10 ? value.slice(0, 10) : undefined;
}
function allowed(day: string): boolean {
  if (!validDate(day)) return false;
  if (props.isDisabled?.(day)) return false;
  const min = normalize(props.min);
  const max = normalize(props.max);
  if (min && day < min) return false;
  if (max && day > max) return false;
  return true;
}
function firstAllowedIn(month: string): string | undefined {
  const matched = /^(\d{4})-(\d{2})$/.exec(month);
  if (!matched) return undefined;
  const grid = calendarMonthWeeks(Number(matched[1]), Number(matched[2]), firstDay.value).flat();
  return (
    grid.find((day) => day.slice(0, 7) === month && allowed(day)) ??
    grid.find((day) => allowed(day))
  );
}
function initialFocus(): string {
  const selected = normalize(props.selected);
  if (weekAnchor.value) {
    if (selected && days.value.some((cell) => cell.day === selected) && allowed(selected))
      return selected;
    return days.value.find((cell) => allowed(cell.day))?.day ?? days.value[0]!.day;
  }
  if (selected && selected.slice(0, 7) === currentMonth.value && allowed(selected)) return selected;
  return (
    firstAllowedIn(currentMonth.value) ??
    (selected && allowed(selected) ? selected : undefined) ??
    (allowed(today.value) ? today.value : days.value[0]!.day)
  );
}
const focused = ref(initialFocus());
let pendingFocus: string | null = null;
function focusElement(day: string): void {
  void nextTick(() => {
    const element = root.value?.querySelector<HTMLButtonElement>(`[data-day="${day}"]`);
    element?.focus({ preventScroll: true });
    if (element && pendingFocus === day) pendingFocus = null;
  });
}
function focus(day?: string): void {
  const target = day ? normalize(day) : undefined;
  focused.value =
    target &&
    allowed(target) &&
    (!weekAnchor.value || days.value.some((cell) => cell.day === target))
      ? target
      : initialFocus();
  focusElement(focused.value);
}
defineExpose({ focus });

function nearestAllowed(from: string, direction: number): string | undefined {
  let value = from;
  for (let step = 0; step < 400; step++) {
    if (weekAnchor.value && !days.value.some((cell) => cell.day === value)) return undefined;
    if (allowed(value)) return value;
    value = shiftDay(value, direction);
  }
  return undefined;
}
function activate(day: string, direction = 0): void {
  if (weekAnchor.value && !days.value.some((cell) => cell.day === day)) return;
  const target = allowed(day) ? day : nearestAllowed(day, direction);
  if (!target) return;
  focused.value = target;
  if (!weekAnchor.value && target.slice(0, 7) !== currentMonth.value) {
    pendingFocus = target;
    emit('update:month', target.slice(0, 7));
  }
  focusElement(target);
}
function select(day: string): void {
  if (!allowed(day)) return;
  focused.value = day;
  emit('select', day);
}
function keydown(event: KeyboardEvent): void {
  if (event.altKey || event.ctrlKey || event.metaKey) return;
  const delta: Record<string, number> = {
    ArrowLeft: -1,
    ArrowRight: 1,
    ArrowUp: -7,
    ArrowDown: 7,
  };
  if (event.key in delta) {
    if (weekAnchor.value && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) return;
    event.preventDefault();
    activate(shiftDay(focused.value, delta[event.key]!), delta[event.key]! < 0 ? -1 : 1);
    return;
  }
  if (event.key === 'Home' || event.key === 'End') {
    event.preventDefault();
    const week = calendarWeekFrom(focused.value, firstDay.value);
    const target = event.key === 'Home' ? week[0]! : week[6]!;
    activate(target, event.key === 'Home' ? 1 : -1);
    return;
  }
  if (event.key === 'PageUp' || event.key === 'PageDown') {
    if (weekAnchor.value) return;
    event.preventDefault();
    const months = event.shiftKey ? 12 : 1;
    const target = addCalendarMonths(focused.value, event.key === 'PageUp' ? -months : months);
    const month = target.slice(0, 7);
    emit('update:month', month);
    const next = allowed(target) ? target : firstAllowedIn(month);
    if (next) activate(next);
  }
}
watch([() => props.month, weekAnchor], () => {
  if (weekAnchor.value) {
    if (!days.value.some((cell) => cell.day === focused.value && allowed(cell.day)))
      focused.value = initialFocus();
    return;
  }
  if (!days.value.some((cell) => cell.day === focused.value && allowed(cell.day))) {
    const selected = normalize(props.selected);
    focused.value =
      (selected && selected.slice(0, 7) === currentMonth.value && allowed(selected)
        ? selected
        : undefined) ??
      firstAllowedIn(currentMonth.value) ??
      days.value[0]!.day;
  }
  if (pendingFocus && days.value.some((cell) => cell.day === pendingFocus && allowed(cell.day))) {
    focused.value = pendingFocus;
    focusElement(pendingFocus);
  }
});
watch(
  () => props.selected,
  (selected) => {
    const value = normalize(selected);
    if (value && days.value.some((cell) => cell.day === value) && allowed(value))
      focused.value = value;
  },
);
watch([() => props.min, () => props.max, () => props.isDisabled], () => {
  if (!allowed(focused.value)) focused.value = initialFocus();
});
function dayLabel(day: string, visibleWeekday?: string): string {
  const fullDate = new Intl.DateTimeFormat(props.locale, {
    dateStyle: 'full',
    timeZone: 'UTC',
  }).format(new Date(`${day}T12:00:00Z`));
  // Voice control matches the text actually shown. Keep the full date available as context.
  return visibleWeekday === undefined
    ? fullDate
    : `${visibleWeekday} ${Number(day.slice(8))}, ${fullDate}`;
}
function inRange(day: string): boolean {
  return !!range.value && day >= range.value.from && day <= range.value.to;
}
function isEdge(day: string): boolean {
  return day === range.value?.from || day === range.value?.to;
}
</script>
<template>
  <div
    ref="root"
    class="app-calendar-grid"
    :class="{ 'app-calendar-grid--compact': compact, 'app-calendar-grid--week': weekAnchor }"
    role="grid"
    :aria-label="gridLabel"
    @keydown="keydown"
  >
    <div
      v-if="!weekAnchor"
      class="app-calendar-grid__row app-calendar-grid__weekdays"
      role="row"
    >
      <span
        v-for="day in weekdays"
        :key="day"
        class="app-calendar-grid__weekday"
        role="columnheader"
      >
        {{ day }}
      </span>
    </div>
    <div
      v-for="(week, index) in weeks"
      :key="index"
      class="app-calendar-grid__row"
      role="row"
    >
      <div
        v-for="(cell, column) in week"
        :key="cell.day"
        class="app-calendar-grid__cell"
        :class="{ 'app-calendar-grid__cell--outside': !cell.inMonth }"
        role="gridcell"
        :aria-selected="cell.day === selected"
      >
        <button
          type="button"
          class="app-calendar-grid__day"
          :class="{
            'app-calendar-grid__day--outside': !cell.inMonth && showOutside,
            'app-calendar-grid__day--hidden': !cell.inMonth && !showOutside,
            'app-calendar-grid__day--selected': cell.day === selected,
            'app-calendar-grid__day--today': cell.day === today,
            'app-calendar-grid__day--marked': marked.has(cell.day),
            'app-calendar-grid__day--range': inRange(cell.day),
            'app-calendar-grid__day--edge': isEdge(cell.day),
            'app-calendar-grid__day--disabled': !allowed(cell.day),
          }"
          :data-day="cell.day"
          :aria-label="dayLabel(cell.day, weekAnchor ? weekdays[column] : undefined)"
          :aria-current="cell.day === today ? 'date' : undefined"
          :tabindex="cell.day === focused ? 0 : -1"
          :disabled="!allowed(cell.day)"
          @click="select(cell.day)"
          @focus="focused = cell.day"
        >
          <span
            v-if="weekAnchor"
            class="app-calendar-grid__weekday app-calendar-grid__weekday--inline"
            aria-hidden="true"
          >
            {{ weekdays[column] }}
          </span>
          {{ cell.date }}
        </button>
        <slot
          name="day"
          :day="cell.day"
        />
      </div>
    </div>
  </div>
</template>
<style scoped>
.app-calendar-grid {
  --app-calendar-cell-height: 2.75rem;
  --app-calendar-day-height: 2.75rem;
  display: grid;
  gap: var(--space-2);
  width: 100%;
  min-width: 0;
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-calendar-grid--compact {
  --app-calendar-cell-height: 2rem;
  --app-calendar-day-height: 2rem;
}
.app-calendar-grid__row {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: var(--space-2);
}
.app-calendar-grid__weekday {
  padding: var(--space-4) 0;
  color: var(--text-2);
  text-align: center;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
.app-calendar-grid__cell {
  display: grid;
  align-content: start;
  gap: var(--space-2);
  min-width: 0;
  min-height: var(--app-calendar-cell-height);
  padding: var(--space-2);
  border-radius: var(--radius-control-s);
}
.app-calendar-grid__cell--outside {
  color: var(--text-2);
}
.app-calendar-grid__day {
  transition: var(--theme-transition);
  position: relative;
  display: grid;
  place-items: center;
  width: 100%;
  min-height: var(--app-calendar-day-height);
  padding: var(--space-2);
  border: 1px solid transparent;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
}
.app-calendar-grid__day:hover:not(:disabled) {
  background: var(--surface-hover);
}
.app-calendar-grid__day--outside {
  color: var(--text-2);
}
.app-calendar-grid__day--hidden {
  visibility: hidden;
}
.app-calendar-grid__day--disabled {
  color: var(--disabled-text);
  cursor: default;
}
.app-calendar-grid__day--today:not(:disabled) {
  border-color: var(--selected-accent);
}
.app-calendar-grid__day--range {
  background: var(--accent-soft);
  border-radius: 0;
}
.app-calendar-grid__day--edge {
  border-radius: var(--radius-control-s);
}
.app-calendar-grid__day--selected,
.app-calendar-grid__day--selected:hover:not(:disabled) {
  border-color: var(--accent);
  background: var(--accent);
  color: var(--on-accent);
}
.app-calendar-grid__day--marked::after {
  content: '';
  position: absolute;
  bottom: var(--space-2);
  width: 4px;
  height: 4px;
  border-radius: var(--radius-circle);
  background: var(--accent);
}
.app-calendar-grid__day--selected::after {
  background: var(--on-accent);
}
.app-calendar-grid__day:focus-visible {
  outline: 2px solid var(--focus-border);
  outline-offset: 0;
}
.app-calendar-grid--compact .app-calendar-grid__cell,
.app-calendar-grid--compact .app-calendar-grid__day {
  min-height: var(--app-calendar-cell-height);
}
.app-calendar-grid--week .app-calendar-grid__cell {
  min-height: 0;
  padding: 0;
}
.app-calendar-grid--week .app-calendar-grid__day {
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  min-height: var(--action-touch-min);
  padding-inline: 0;
  border-radius: var(--radius-control-m);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  font-variant-numeric: tabular-nums;
}
.app-calendar-grid--week .app-calendar-grid__day:not(:hover, .app-calendar-grid__day--selected) {
  background: var(--surface-2);
}
.app-calendar-grid__weekday--inline {
  padding: 0;
  color: inherit;
}
.app-calendar-grid--compact .app-calendar-grid__day {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
</style>
