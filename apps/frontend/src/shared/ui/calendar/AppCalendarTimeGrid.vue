<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  formatCalendarDate,
  formatZonedTimeRange,
  zonedMinute,
} from '@/shared/formatting/calendar';
import {
  buildTimeGrid,
  type TimeGridColumn,
  type TimeGridSegment,
} from '@/shared/formatting/timeGrid';
import type { AppCalendarItem } from './calendarModel';

const props = defineProps<{
  columns: TimeGridColumn<AppCalendarItem>[];
  timezone: string;
  today: string;
  now?: string;
  dayView?: boolean;
}>();
const { t, locale } = useI18n();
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
const liveNow = ref(props.now ?? new Date().toISOString());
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

function eventStyle(entry: TimeGridSegment<AppCalendarItem>, open: boolean) {
  const duration = Math.max(entry.duration, MIN_VISUAL_MINUTES);
  return {
    top: `${((entry.start - startHour.value * 60) * HOUR_HEIGHT) / 60}px`,
    height: open ? 'auto' : `${Math.max(30, (duration * HOUR_HEIGHT) / 60 - 2)}px`,
    left: `calc(${(entry.lane * 100) / entry.lanes}% + 2px)`,
    width: `calc(${100 / entry.lanes}% - 4px)`,
    zIndex: open ? 8 : undefined,
  };
}
function eventKey(entry: TimeGridSegment<AppCalendarItem>): string {
  return `${entry.item.id}-${entry.day}`;
}
function toggleEvent(entry: TimeGridSegment<AppCalendarItem>, event: Event): void {
  const details = event.currentTarget as HTMLDetailsElement;
  const key = eventKey(entry);
  const next = new Set(openEvents.value);
  if (details.open) next.add(key);
  else next.delete(key);
  openEvents.value = next;
}
function eventId(entry: TimeGridSegment<AppCalendarItem>): string | undefined {
  return entry.startsBefore ? undefined : `event-${entry.item.id}`;
}

watch(
  () => props.now,
  (value) => {
    liveNow.value = value ?? new Date().toISOString();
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
  <AppScrollArea
    v-model:element="scroll"
    v-slot="{ viewport }"
    overlay
    horizontal
    :label="t('calendar.title')"
  >
    <div
      v-bind="viewport"
      class="app-calendar-time-scroll"
      role="region"
      tabindex="0"
      :aria-label="t('calendar.title')"
    >
      <div
        class="app-calendar-time-grid"
        :class="{ 'app-calendar-time-grid--day': dayView }"
        :style="{ '--app-calendar-day-count': columns.length }"
      >
        <div class="app-calendar-time-hours">
          <div
            class="app-calendar-time-heading"
            aria-hidden="true"
          ></div>
          <div
            class="app-calendar-time-track"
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
          class="app-calendar-time-day"
        >
          <h2
            class="app-calendar-time-heading"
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
            class="app-calendar-time-track"
            :style="{ height: `${height}px` }"
          >
            <span
              v-for="hour in hours"
              :key="hour"
              class="app-calendar-time-line"
              :style="{ top: `${(hour - startHour) * HOUR_HEIGHT}px` }"
              aria-hidden="true"
            ></span>
            <span
              v-if="column.day === today && nowVisible"
              class="app-calendar-time-now"
              :style="{ top: `${nowTop}px` }"
              aria-hidden="true"
            >
              <span class="app-calendar-time-now__dot"></span>
            </span>
            <p
              v-if="!column.segments.length"
              class="app-calendar-time-empty"
            >
              {{ t('calendar.emptyDay') }}
            </p>
            <template
              v-for="entry in column.segments"
              :key="`${entry.item.id}-${entry.day}-${entry.lane}`"
            >
              <RouterLink
                v-if="entry.item.to"
                :id="eventId(entry)"
                :to="entry.item.to"
                class="app-calendar-time-event"
                :data-calendar-tone="entry.item.tone"
                :class="[
                  {
                    'app-calendar-time-event--short': entry.short,
                    'app-calendar-time-event--tiny': entry.duration < 60,
                    'app-calendar-time-event--tight': entry.duration < 90,
                    'app-calendar-time-event--overlap': entry.lanes > 1,
                    'app-calendar-time-event--continued': entry.startsBefore,
                  },
                ]"
                :style="eventStyle(entry, false)"
                :title="entry.item.title"
              >
                <time :datetime="entry.item.startsAt">
                  {{ formatZonedTimeRange(entry.item, locale, timezone) }}
                </time>
                <strong>{{ entry.item.title }}</strong>
                <small v-if="entry.item.detail || entry.item.location">
                  {{ entry.item.detail }}
                  <template v-if="entry.item.detail && entry.item.location">·</template>
                  {{ entry.item.location }}
                </small>
                <span v-if="entry.item.label">{{ entry.item.label }}</span>
              </RouterLink>
              <details
                v-else
                :id="eventId(entry)"
                class="app-calendar-time-event"
                :data-calendar-tone="entry.item.tone"
                :class="[
                  {
                    'app-calendar-time-event--short': entry.short,
                    'app-calendar-time-event--tiny': entry.duration < 60,
                    'app-calendar-time-event--tight': entry.duration < 90,
                    'app-calendar-time-event--overlap': entry.lanes > 1,
                    'app-calendar-time-event--continued': entry.startsBefore,
                    'app-calendar-time-event--open': openEvents.has(eventKey(entry)),
                  },
                ]"
                :open="openEvents.has(eventKey(entry))"
                :style="eventStyle(entry, openEvents.has(eventKey(entry)))"
                @toggle="toggleEvent(entry, $event)"
              >
                <summary :title="entry.item.title">
                  <time :datetime="entry.item.startsAt">
                    {{ formatZonedTimeRange(entry.item, locale, timezone) }}
                  </time>
                  <strong>{{ entry.item.title }}</strong>
                </summary>
                <small v-if="entry.item.label">{{ entry.item.label }}</small>
                <p v-if="entry.item.detail">{{ entry.item.detail }}</p>
                <p v-if="entry.item.location">{{ entry.item.location }}</p>
              </details>
            </template>
          </div>
        </section>
      </div>
    </div>
  </AppScrollArea>
</template>
<style scoped>
.app-calendar-time-scroll {
  max-height: 75dvh;
  border: var(--control-stroke) solid var(--border);
  overscroll-behavior-inline: contain;
  scroll-behavior: smooth;
}
.app-calendar-time-grid {
  --app-calendar-day-count: 1;
  display: grid;
  --calendar-hours-width: max(6ch, calc(var(--control-size-l) + var(--space-8)));
  grid-template-columns: var(--calendar-hours-width) repeat(
      var(--app-calendar-day-count),
      minmax(9rem, 1fr)
    );
  min-width: calc(var(--calendar-hours-width) + var(--app-calendar-day-count) * 9rem);
  background: var(--surface);
}
.app-calendar-time-grid--day {
  min-width: 0;
  grid-template-columns: var(--calendar-hours-width) minmax(0, 1fr);
}
.app-calendar-time-heading {
  display: grid;
  align-content: center;
  min-height: var(--space-64);
  padding: var(--space-12) var(--space-8);
  position: sticky;
  top: 0;
  z-index: 4;
  background: var(--surface-2);
  border-bottom: var(--control-stroke) solid var(--border);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  margin: 0;
}
.app-calendar-time-heading[aria-current='date'] {
  color: var(--accent-text);
  background: var(--accent-soft);
}
.app-calendar-time-day {
  min-width: 0;
  border-left: var(--control-stroke) solid var(--border);
}
.app-calendar-time-track {
  position: relative;
}
.app-calendar-time-hours {
  position: sticky;
  left: 0;
  z-index: 5;
  background: var(--surface);
}
.app-calendar-time-hours .app-calendar-time-track > span {
  position: absolute;
  left: var(--space-4);
  padding: var(--space-4) 0;
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}
.app-calendar-time-line {
  position: absolute;
  width: 100%;
  height: var(--control-stroke);
  background: var(--border);
}
.app-calendar-time-now {
  position: absolute;
  left: 0;
  right: 0;
  height: var(--space-2);
  background: var(--danger);
  z-index: 3;
  pointer-events: none;
}
.app-calendar-time-now__dot {
  position: absolute;
  left: 0;
  top: 50%;
  transform: translate(-50%, -50%);
  width: var(--space-6);
  height: var(--space-6);
  border-radius: var(--radius-circle);
  background: var(--danger);
}
.app-calendar-time-event {
  position: absolute;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  overflow: hidden;
  padding: var(--space-6);
  background: var(--accent-soft);
  border: var(--control-stroke) solid var(--border);
  border-left: var(--selection-indicator-width) solid var(--accent);
  border-radius: var(--radius-control-s);
  color: var(--text-1);
  text-decoration: none;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  overflow-wrap: anywhere;
}
.app-calendar-time-event--open {
  height: auto;
  overflow: visible;
}
.app-calendar-time-event strong {
  overflow: hidden;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  overflow-wrap: anywhere;
}
.app-calendar-time-event :is(time, small) {
  color: var(--text-2);
}
.app-calendar-time-event > time {
  flex: 0 0 auto;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.app-calendar-time-event > strong {
  flex: 0 0 auto;
}
.app-calendar-time-event--tight > :is(small, p, span) {
  display: none;
}
.app-calendar-time-event--tight {
  gap: var(--space-2);
  padding: var(--space-4);
}
.app-calendar-time-event--tight strong {
  -webkit-line-clamp: 2;
}
.app-calendar-time-event--tiny strong {
  -webkit-line-clamp: 1;
}
.app-calendar-time-event--continued > :is(small, p, span) {
  display: none;
}
.app-calendar-time-event--overlap > time,
.app-calendar-time-event--overlap summary > time {
  white-space: normal;
}
.app-calendar-time-event--overlap > :is(small, p, span) {
  display: none;
}
.app-calendar-time-event:is(:hover, :focus-visible) {
  border-color: var(--border-strong);
}
.app-calendar-time-event:focus-visible {
  outline: var(--focus-outline);
  outline-offset: 0;
}
.app-calendar-time-event[data-calendar-tone='success'] {
  background: var(--success-soft);
  border-left-color: var(--success);
}
.app-calendar-time-event[data-calendar-tone='muted'] {
  background: var(--surface-2);
  border-left-color: var(--text-3);
}
.app-calendar-time-event[data-calendar-tone='neutral'] {
  border-left-color: var(--border-strong);
}
.app-calendar-time-event--open {
  background: var(--overlay-surface);
  box-shadow: var(--shadow-popover);
}
.app-calendar-time-event--short {
  flex-direction: row;
  align-items: center;
  gap: var(--space-4);
  padding: var(--space-2) var(--space-4);
}
.app-calendar-time-event--short > :is(small, span, p) {
  display: none;
}
.app-calendar-time-event--short summary {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
}
.app-calendar-time-event--short strong,
.app-calendar-time-event--short summary > time {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.app-calendar-time-event--open {
  flex-direction: column;
  align-items: stretch;
}
.app-calendar-time-event--open > :is(small, p, span) {
  display: block;
}
.app-calendar-time-event--open strong {
  -webkit-line-clamp: unset;
}
.app-calendar-time-event summary {
  display: block;
  cursor: pointer;
}
.app-calendar-time-event summary::marker {
  color: var(--text-2);
}
.app-calendar-time-event p {
  margin: 0;
  color: var(--text-2);
  white-space: pre-wrap;
}
.app-calendar-time-empty {
  position: absolute;
  top: var(--space-20);
  padding: var(--space-10);
  color: var(--text-2);
}
@media (prefers-reduced-motion: reduce) {
  .app-calendar-time-scroll {
    scroll-behavior: auto;
  }
}
</style>
