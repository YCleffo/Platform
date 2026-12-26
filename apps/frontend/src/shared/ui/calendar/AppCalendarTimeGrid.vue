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
  canCreate?: boolean;
  contained?: boolean;
  timezoneLabel: string;
}>();
const emit = defineEmits<{
  open: [item: AppCalendarItem];
  create: [day: string, minute: number];
  move: [item: AppCalendarItem, day: string, minute: number];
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
const dragging = ref<{ item: AppCalendarItem; offset: number } | null>(null);
const dropTarget = ref<{ day: string; minute: number } | null>(null);

function trackMinute(event: MouseEvent): number {
  const track = event.currentTarget as HTMLElement;
  const position = event.clientY - track.getBoundingClientRect().top;
  return startHour.value * 60 + (position * 60) / HOUR_HEIGHT;
}

function slotMinute(event: MouseEvent): number {
  const minute = trackMinute(event) - (dragging.value?.offset ?? 0);
  return Math.max(
    startHour.value * 60,
    Math.min(endHour.value * 60 - 15, Math.round(minute / 15) * 15),
  );
}

function startDrag(event: DragEvent, entry: TimeGridSegment<AppCalendarItem>): void {
  if (!entry.item.movable || entry.startsBefore || !event.dataTransfer) return;
  const card = event.currentTarget as HTMLElement;
  dragging.value = {
    item: entry.item,
    offset: ((event.clientY - card.getBoundingClientRect().top) * 60) / HOUR_HEIGHT,
  };
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', entry.item.id);
}

function preview(event: DragEvent, day: string): void {
  if (!dragging.value) return;
  event.preventDefault();
  dropTarget.value = { day, minute: slotMinute(event) };
}

function endDrag(): void {
  dragging.value = null;
  dropTarget.value = null;
}

function drop(event: DragEvent, day: string): void {
  if (!dragging.value) return;
  event.preventDefault();
  emit('move', dragging.value.item, day, slotMinute(event));
  endDrag();
}

function create(event: MouseEvent, day: string): void {
  if (props.canCreate && !(event.target as Element).closest('.app-calendar-time-event')) {
    emit('create', day, slotMinute(event));
  }
}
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

function eventStyle(entry: TimeGridSegment<AppCalendarItem>) {
  const duration = Math.max(entry.duration, MIN_VISUAL_MINUTES);
  return {
    top: `${((entry.start - startHour.value * 60) * HOUR_HEIGHT) / 60}px`,
    height: `${Math.max(30, (duration * HOUR_HEIGHT) / 60 - 2)}px`,
    left: `calc(${(entry.lane * 100) / entry.lanes}% + 2px)`,
    width: `calc(${100 / entry.lanes}% - 4px)`,
  };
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
    :class="{ 'app-calendar-time-area--contained': contained }"
    rail-in-gutter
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
            :title="timezone"
          >
            {{ timezoneLabel }}
          </div>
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
            :class="{ 'app-calendar-time-track--create': canCreate }"
            @click="create($event, column.day)"
            @dragover="preview($event, column.day)"
            @drop="drop($event, column.day)"
          >
            <span
              v-for="hour in hours.slice(1)"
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
            <span
              v-if="dropTarget?.day === column.day"
              class="app-calendar-time-target"
              :style="{ top: `${(dropTarget.minute / 60 - startHour) * HOUR_HEIGHT}px` }"
              aria-hidden="true"
            />
            <template
              v-for="entry in column.segments"
              :key="`${entry.item.id}-${entry.day}-${entry.lane}`"
            >
              <component
                :is="entry.item.to ? 'RouterLink' : 'button'"
                :type="entry.item.to ? undefined : 'button'"
                :id="eventId(entry)"
                :to="entry.item.to"
                :draggable="Boolean(entry.item.movable && !entry.startsBefore)"
                @dragstart="startDrag($event, entry)"
                @dragend="endDrag"
                @click="!entry.item.to && emit('open', entry.item)"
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
                :style="eventStyle(entry)"
                :title="entry.item.title"
              >
                <time :datetime="entry.item.startsAt">
                  {{ formatZonedTimeRange(entry.item, locale, timezone) }}
                </time>
                <strong>{{ entry.item.title }}</strong>
                <small v-if="!entry.item.movable && (entry.item.detail || entry.item.location)">
                  {{ entry.item.detail }}
                  <template v-if="entry.item.detail && entry.item.location">·</template>
                  {{ entry.item.location }}
                </small>
                <span v-if="entry.item.label">{{ entry.item.label }}</span>
              </component>
            </template>
          </div>
        </section>
      </div>
    </div>
  </AppScrollArea>
</template>
<style scoped>
.app-calendar-time-area--contained {
  flex: 1 1 0;
}
.app-calendar-time-area--contained .app-calendar-time-scroll {
  max-block-size: none;
}
.app-calendar-time-scroll {
  max-block-size: var(--app-layout-content-block-size, 75dvh);
  border-radius: var(--radius-card-m);
  border: var(--control-stroke) solid var(--border);
  overscroll-behavior-inline: contain;
}
.app-calendar-time-grid {
  --app-calendar-day-count: 1;
  display: grid;
  --calendar-hours-width: max(6ch, calc(var(--control-size-l) + var(--space-8)));
  grid-template-rows: auto 1fr;
  grid-template-columns: var(--calendar-hours-width) repeat(
      var(--app-calendar-day-count),
      minmax(6.5rem, 1fr)
    );
  min-width: calc(var(--calendar-hours-width) + var(--app-calendar-day-count) * 6.5rem);
  background: var(--surface);
}
.app-calendar-time-grid--day {
  min-width: 0;
  grid-template-columns: var(--calendar-hours-width) minmax(0, 1fr);
}
.app-calendar-time-heading {
  display: grid;
  align-content: center;
  min-height: var(--space-48);
  overflow-wrap: anywhere;
  padding: var(--space-8) var(--space-4);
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
.app-calendar-time-hours,
.app-calendar-time-day {
  display: grid;
  grid-row: span 2;
  grid-template-rows: subgrid;
  min-width: 0;
}
.app-calendar-time-day {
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
.app-calendar-time-hours .app-calendar-time-heading {
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  font-size: var(--type-body-caption-size);
  color: var(--text-2);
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
.app-calendar-time-track--create {
  cursor: crosshair;
}
.app-calendar-time-target {
  position: absolute;
  inline-size: 100%;
  block-size: var(--control-stroke-strong);
  background: var(--accent);
  pointer-events: none;
  z-index: 3;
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
  text-align: start;
  cursor: pointer;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  overflow-wrap: anywhere;
}
.app-calendar-time-event[draggable='true'] {
  cursor: grab;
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
.app-calendar-time-event--overlap > time {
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
.app-calendar-time-event--short {
  flex-direction: row;
  align-items: center;
  gap: var(--space-4);
  padding: var(--space-2) var(--space-4);
}
.app-calendar-time-event--short > :is(small, span, p) {
  display: none;
}
.app-calendar-time-event--short strong {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
</style>
