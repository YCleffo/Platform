<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { formatCalendarDate, formatZonedTime, zonedMinute } from '@/shared/formatting/calendar';
import { buildTimeGrid, type TimeGridSegment } from '@/shared/formatting/timeGrid';
import { useEducationI18n } from './i18n';
import type { CalendarItem } from './calendarModel';

const props = defineProps<{
  columns: { day: string; items: CalendarItem[] }[];
  timezone: string;
  today: string;
  now: string;
  dayView: boolean;
}>();
const { t, locale } = useEducationI18n();
const HOUR_HEIGHT = 84;
const MIN_VISUAL_MINUTES = 24;
const grid = computed(() =>
  buildTimeGrid(props.columns, props.timezone, {
    minVisualMinutes: MIN_VISUAL_MINUTES,
    defaultStartHour: 8,
    defaultEndHour: 20,
  }),
);
const startHour = computed(() => grid.value.startHour);
const endHour = computed(() => grid.value.endHour);
const hours = computed(() =>
  Array.from(
    { length: Math.max(0, endHour.value - startHour.value) },
    (_, index) => startHour.value + index,
  ),
);
const height = computed(() => hours.value.length * HOUR_HEIGHT);
const scroll = ref<HTMLElement | null>(null);
const openEvents = ref(new Set<string>());
const liveNow = ref(props.now);
let timer: ReturnType<typeof setInterval> | undefined;
const nowMinute = computed(() => zonedMinute(liveNow.value, props.timezone));
const nowVisible = computed(
  () =>
    props.columns.some((column) => column.day === props.today) &&
    nowMinute.value >= startHour.value * 60 &&
    nowMinute.value <= endHour.value * 60,
);
const nowTop = computed(() => ((nowMinute.value - startHour.value * 60) * HOUR_HEIGHT) / 60);

function scrollToNow(): void {
  if (!scroll.value) return;
  const hasToday = props.columns.some((column) => column.day === props.today);
  const target =
    hasToday && nowMinute.value >= startHour.value * 60 && nowMinute.value <= endHour.value * 60
      ? nowMinute.value
      : startHour.value * 60;
  scroll.value.scrollTop = Math.max(0, ((target - startHour.value * 60) * HOUR_HEIGHT) / 60 - 120);
}
function time(instant: string): string {
  return formatZonedTime(instant, locale.value, props.timezone);
}
function eventStyle(entry: TimeGridSegment<CalendarItem>, open: boolean) {
  const duration = Math.max(entry.duration, MIN_VISUAL_MINUTES);
  return {
    top: `${((entry.start - startHour.value * 60) * HOUR_HEIGHT) / 60}px`,
    height: open ? 'auto' : `${Math.max(30, (duration * HOUR_HEIGHT) / 60 - 2)}px`,
    left: `calc(${(entry.lane * 100) / entry.lanes}% + 2px)`,
    width: `calc(${100 / entry.lanes}% - 4px)`,
    zIndex: open ? 8 : undefined,
  };
}
function eventKey(entry: TimeGridSegment<CalendarItem>): string {
  return `${entry.item.id}-${entry.day}`;
}
function toggleEvent(entry: TimeGridSegment<CalendarItem>, event: Event): void {
  const details = event.currentTarget as HTMLDetailsElement;
  const key = eventKey(entry);
  const next = new Set(openEvents.value);
  if (details.open) next.add(key);
  else next.delete(key);
  openEvents.value = next;
}
function eventId(entry: TimeGridSegment<CalendarItem>): string | undefined {
  return entry.startsBefore ? undefined : `event-${entry.item.id}`;
}
function status(entry: TimeGridSegment<CalendarItem>): string {
  if (entry.item.kind !== 'lesson') return t(`education.${entry.item.kind}`);
  const value = entry.item.status ?? 'scheduled';
  if (value !== 'scheduled') return t(`education.${value}`);
  const moment = Date.parse(props.now);
  return Date.parse(entry.item.startsAt) <= moment && Date.parse(entry.item.endsAt) > moment
    ? t('education.inProgress')
    : t('education.scheduled');
}

watch(
  () => props.now,
  (value) => {
    liveNow.value = value;
  },
);
onMounted(() => {
  void nextTick(() => scrollToNow());
  timer = setInterval(() => {
    liveNow.value = new Date().toISOString();
  }, 60_000);
});
onBeforeUnmount(() => {
  if (timer) clearInterval(timer);
});
watch([startHour, endHour], async ([nextStart], [previousStart]) => {
  const element = scroll.value;
  if (!element) return;
  const top = element.scrollTop;
  await nextTick();
  element.scrollTop = Math.max(0, top + (previousStart - nextStart) * HOUR_HEIGHT);
});
</script>
<template>
  <div
    ref="scroll"
    class="edu-time-scroll"
    tabindex="0"
    :aria-label="t('education.calendar')"
  >
    <div
      class="edu-time-grid"
      :class="{ 'edu-time-grid--day': dayView }"
      :style="{ '--edu-day-count': columns.length }"
    >
      <div class="edu-time-hours">
        <div
          class="edu-time-heading"
          aria-hidden="true"
        ></div>
        <div
          class="edu-time-track"
          :style="{ height: `${height}px` }"
        >
          <span
            v-for="hour in hours"
            :key="hour"
            :style="{ top: `${(hour - startHour) * HOUR_HEIGHT}px` }"
          >
            {{ String(hour).padStart(2, '0') }}:00
          </span>
        </div>
      </div>
      <section
        v-for="column in grid.columns"
        :key="column.day"
        class="edu-time-day"
      >
        <h2
          class="edu-time-heading"
          :aria-current="column.day === today ? 'date' : undefined"
        >
          {{
            formatCalendarDate(column.day, locale, {
              weekday: 'short',
              day: 'numeric',
              month: 'short',
            })
          }}
        </h2>
        <div
          class="edu-time-track"
          :style="{ height: `${height}px` }"
        >
          <span
            v-for="hour in hours"
            :key="hour"
            class="edu-time-line"
            :style="{ top: `${(hour - startHour) * HOUR_HEIGHT}px` }"
            aria-hidden="true"
          ></span>
          <span
            v-if="column.day === today && nowVisible"
            class="edu-time-now"
            :style="{ top: `${nowTop}px` }"
            aria-hidden="true"
          >
            <span class="edu-time-now__dot"></span>
          </span>
          <p
            v-if="!column.segments.length"
            class="edu-time-empty edu-subtle"
          >
            {{ t('education.emptyDay') }}
          </p>
          <template
            v-for="entry in column.segments"
            :key="`${entry.item.id}-${entry.day}-${entry.lane}`"
          >
            <RouterLink
              v-if="entry.item.kind === 'lesson'"
              :id="eventId(entry)"
              :to="`/lessons/${entry.item.id}`"
              class="edu-time-event"
              :class="[
                `edu-time-event--${entry.item.status}`,
                {
                  'edu-time-event--short': entry.short,
                  'edu-time-event--tiny': entry.duration < 60,
                  'edu-time-event--tight': entry.duration < 90,
                  'edu-time-event--overlap': entry.lanes > 1,
                  'edu-time-event--continued': entry.startsBefore,
                },
              ]"
              :style="eventStyle(entry, false)"
              :title="entry.item.title"
            >
              <time :datetime="entry.item.startsAt">
                {{ time(entry.item.startsAt) }}–{{ time(entry.item.endsAt) }}
              </time>
              <strong>{{ entry.item.title }}</strong>
              <small>
                {{ entry.item.groupName }}
                <template v-if="entry.item.location">· {{ entry.item.location }}</template>
              </small>
              <span>{{ status(entry) }}</span>
            </RouterLink>
            <details
              v-else
              :id="eventId(entry)"
              class="edu-time-event"
              :class="[
                `edu-time-event--${entry.item.kind}`,
                {
                  'edu-time-event--short': entry.short,
                  'edu-time-event--tiny': entry.duration < 60,
                  'edu-time-event--tight': entry.duration < 90,
                  'edu-time-event--overlap': entry.lanes > 1,
                  'edu-time-event--continued': entry.startsBefore,
                  'edu-time-event--open': openEvents.has(eventKey(entry)),
                },
              ]"
              :open="openEvents.has(eventKey(entry))"
              :style="eventStyle(entry, openEvents.has(eventKey(entry)))"
              @toggle="toggleEvent(entry, $event)"
            >
              <summary :title="entry.item.title">
                <time :datetime="entry.item.startsAt">
                  {{ time(entry.item.startsAt) }}–{{ time(entry.item.endsAt) }}
                </time>
                <strong>{{ entry.item.title }}</strong>
              </summary>
              <small>{{ status(entry) }}</small>
              <p v-if="entry.item.location">{{ entry.item.location }}</p>
            </details>
          </template>
        </div>
      </section>
    </div>
  </div>
</template>
<style scoped>
.edu-time-scroll {
  overflow: auto;
  max-height: 75dvh;
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  overscroll-behavior-inline: contain;
  scroll-behavior: smooth;
}
.edu-time-grid {
  --edu-day-count: 1;
  display: grid;
  grid-template-columns: 56px repeat(var(--edu-day-count), minmax(9rem, 1fr));
  min-width: calc(56px + var(--edu-day-count) * 9rem);
  background: var(--surface);
}
.edu-time-grid--day {
  min-width: 0;
  grid-template-columns: 56px minmax(0, 1fr);
}
.edu-time-heading {
  display: grid;
  align-content: center;
  min-height: 64px;
  padding: var(--space-12) var(--space-8);
  position: sticky;
  top: 0;
  z-index: 4;
  background: var(--surface-2);
  border-bottom: 1px solid var(--border);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  margin: 0;
}
.edu-time-heading[aria-current='date'] {
  color: var(--accent-text);
  background: var(--accent-soft);
}
.edu-time-day {
  min-width: 0;
  border-left: 1px solid var(--border);
}
.edu-time-track {
  position: relative;
}
.edu-time-hours {
  position: sticky;
  left: 0;
  z-index: 5;
  background: var(--surface);
}
.edu-time-hours .edu-time-track > span {
  position: absolute;
  left: 5px;
  padding: var(--space-4) 0;
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}
.edu-time-line {
  position: absolute;
  width: 100%;
  height: 1px;
  background: var(--border);
}
.edu-time-now {
  position: absolute;
  left: 0;
  right: 0;
  height: 2px;
  background: var(--danger);
  z-index: 3;
  pointer-events: none;
}
.edu-time-now__dot {
  position: absolute;
  left: -3px;
  top: -2px;
  width: 6px;
  height: 6px;
  border-radius: var(--radius-circle);
  background: var(--danger);
}
.edu-time-event {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  overflow: hidden;
  padding: var(--space-6);
  background: var(--accent-soft);
  border: 1px solid var(--border);
  border-left: 3px solid var(--accent);
  border-radius: var(--radius-control-s);
  color: var(--text-1);
  text-decoration: none;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  overflow-wrap: anywhere;
}
.edu-time-event--open {
  height: auto;
  overflow: visible;
}
.edu-time-event strong {
  overflow: hidden;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  overflow-wrap: anywhere;
}
.edu-time-event :is(time, small) {
  color: var(--text-2);
}
.edu-time-event > time {
  flex: 0 0 auto;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.edu-time-event > strong {
  flex: 0 0 auto;
}
.edu-time-event--tight > :is(small, p, span) {
  display: none;
}
.edu-time-event--tight {
  gap: var(--space-2);
  padding: var(--space-4);
}
.edu-time-event--tight strong {
  -webkit-line-clamp: 2;
}
.edu-time-event--tiny strong {
  -webkit-line-clamp: 1;
}
.edu-time-event--continued > :is(small, p, span) {
  display: none;
}
.edu-time-event--overlap > time,
.edu-time-event--overlap summary > time {
  white-space: normal;
}
.edu-time-event--overlap > :is(small, p, span) {
  display: none;
}
.edu-time-event:is(:hover, :focus-visible) {
  border-color: var(--border-strong);
}
.edu-time-event:focus-visible {
  outline: 2px solid var(--focus-border);
  outline-offset: 0;
}
.edu-time-event.edu-time-event--completed {
  background: var(--success-soft);
  border-left-color: var(--success);
}
.edu-time-event.edu-time-event--cancelled {
  background: var(--surface-2);
  border-left-color: var(--text-3);
}
.edu-time-event--meeting,
.edu-time-event--birthday,
.edu-time-event--other {
  border-left-color: var(--border-strong);
}
.edu-time-event--open {
  background: var(--overlay-surface);
  box-shadow: var(--shadow-popover);
}
.edu-time-event--short {
  flex-direction: row;
  align-items: center;
  gap: var(--space-4);
  padding: var(--space-2) var(--space-4);
}
.edu-time-event--short > :is(small, span, p) {
  display: none;
}
.edu-time-event--short summary {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
}
.edu-time-event--short strong,
.edu-time-event--short summary > time {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.edu-time-event--open {
  flex-direction: column;
  align-items: stretch;
}
.edu-time-event--open > :is(small, p, span) {
  display: block;
}
.edu-time-event--open strong {
  -webkit-line-clamp: unset;
}
.edu-time-event summary {
  display: block;
  cursor: pointer;
}
.edu-time-event summary::marker {
  color: var(--text-2);
}
.edu-time-event p {
  margin: 0;
  color: var(--text-2);
}
.edu-time-empty {
  position: absolute;
  top: 20px;
  padding: var(--space-10);
}
@media (prefers-reduced-motion: reduce) {
  .edu-time-scroll {
    scroll-behavior: auto;
  }
}
</style>
