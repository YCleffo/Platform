<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppCalendarGrid from '@/shared/ui/fields/AppCalendarGrid.vue';
import {
  calendarMonthWeeks,
  formatCalendarMonth,
  formatZonedTime,
} from '@/shared/formatting/calendar';
import { calendarItemsByDay, type AppCalendarItem } from './calendarModel';

const props = defineProps<{
  month: string;
  items: readonly AppCalendarItem[];
  selected: string;
  today: string;
  locale?: string;
  timezone: string;
}>();
const emit = defineEmits<{
  select: [day: string];
  open: [item: AppCalendarItem];
  move: [item: AppCalendarItem, day: string];
  'update:month': [month: string];
}>();
const { t, locale: applicationLocale } = useI18n();
const locale = computed(() => props.locale ?? applicationLocale.value);
const days = computed(() =>
  calendarMonthWeeks(Number(props.month.slice(0, 4)), Number(props.month.slice(5, 7))).flat(),
);
const byDay = computed(() => calendarItemsByDay(props.items, props.timezone, days.value));
const label = computed(() => formatCalendarMonth(props.month, locale.value));
const dragging = ref<AppCalendarItem | null>(null);
function startDrag(event: DragEvent, item: AppCalendarItem) {
  if (!item.movable || !event.dataTransfer) return;
  dragging.value = item;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', item.id);
}
function drop(event: DragEvent) {
  const day = (event.target as Element)
    .closest('[role="gridcell"]')
    ?.querySelector<HTMLElement>('[data-day]')?.dataset.day;
  if (!day || !dragging.value) return;
  event.preventDefault();
  emit('move', dragging.value, day);
  dragging.value = null;
}
const entries = (day: string) => byDay.value.get(day) ?? [];
</script>
<template>
  <div
    class="app-calendar-month"
    role="region"
    :aria-label="label"
  >
    <AppCalendarGrid
      class="app-calendar-month__grid"
      :month="month"
      :selected="selected"
      :today="today"
      :locale="locale"
      :label="label"
      @dragover="dragging && $event.preventDefault()"
      @drop="drop"
      @select="emit('select', $event)"
      @update:month="emit('update:month', $event)"
    >
      <template #day="{ day }">
        <ul
          v-if="entries(day).length"
          class="app-calendar-month__items"
        >
          <li
            v-for="entry in entries(day).slice(0, 2)"
            :key="entry.id"
            class="app-calendar-month__item"
          >
            <component
              :is="entry.to ? 'RouterLink' : 'button'"
              :type="entry.to ? undefined : 'button'"
              :draggable="Boolean(entry.movable)"
              @dragstart="startDrag($event, entry)"
              @dragend="dragging = null"
              @click="!entry.to && emit('open', entry)"
              :to="entry.to"
              class="app-calendar-month__chip"
              :data-calendar-tone="entry.tone"
              :title="entry.title"
            >
              <time :datetime="entry.startsAt">
                {{ formatZonedTime(entry.startsAt, locale, timezone) }}
              </time>
              <span class="app-calendar-month__chip-title">{{ entry.title }}</span>
            </component>
          </li>
          <li
            v-if="entries(day).length > 2"
            class="app-calendar-month__more"
          >
            {{ t('calendar.eventCount', { count: entries(day).length - 2 }) }}
          </li>
        </ul>
        <span
          v-if="entries(day).length"
          class="app-calendar-month__count"
          :aria-label="t('calendar.eventCount', { count: entries(day).length })"
        >
          {{ entries(day).length }}
        </span>
      </template>
    </AppCalendarGrid>
  </div>
</template>
<style scoped>
.app-calendar-month {
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  padding: var(--space-8);
  min-width: 0;
}
.app-calendar-month__grid {
  --app-calendar-cell-height: 6.5rem;
}
.app-calendar-month__items {
  display: grid;
  gap: var(--space-2);
  margin: 0;
  padding: 0;
  list-style: none;
  min-width: 0;
}
.app-calendar-month__item {
  min-width: 0;
}
.app-calendar-month__chip {
  transition: var(--theme-transition);
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
  padding: var(--space-2) var(--space-4);
  border-left: var(--control-stroke-strong) solid var(--accent);
  border-radius: var(--radius-control-s);
  background: var(--accent-soft);
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  text-decoration: none;
}
button.app-calendar-month__chip {
  cursor: pointer;
  text-align: start;
  inline-size: 100%;
}
.app-calendar-month__chip[draggable='true'] {
  cursor: grab;
}
.app-calendar-month__chip:hover {
  background: var(--surface-hover);
}
.app-calendar-month__chip[data-calendar-tone='neutral'] {
  border-left-color: var(--border-strong);
  background: var(--surface-2);
}
.app-calendar-month__chip[data-calendar-tone='success'] {
  border-left-color: var(--success);
  background: var(--success-soft);
}
.app-calendar-month__chip[data-calendar-tone='muted'] {
  border-left-color: var(--text-3);
  background: var(--surface-2);
  color: var(--text-2);
}
.app-calendar-month__chip time {
  flex: 0 0 auto;
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.app-calendar-month__chip-title {
  overflow: hidden;
  min-width: 0;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.app-calendar-month__more {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
.app-calendar-month__count {
  display: none;
  place-items: center;
  width: 1.25rem;
  height: 1.25rem;
  border-radius: var(--radius-circle);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
@media (max-width: 640px) {
  .app-calendar-month {
    padding: 0;
    border: 0;
    background: transparent;
  }
  .app-calendar-month__grid {
    --app-calendar-cell-height: 2.5rem;
  }
  .app-calendar-month__items {
    display: none;
  }
  .app-calendar-month__count {
    display: grid;
  }
}
</style>
