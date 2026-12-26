<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatCalendarDate, formatZonedTimeRange } from '@/shared/formatting/calendar';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { calendarItemsByDay, type AppCalendarItem } from './calendarModel';

const props = defineProps<{
  items: readonly AppCalendarItem[];
  timezone: string;
  locale?: string;
  today: string;
  date?: string;
  selectable?: boolean;
}>();
const emit = defineEmits<{ select: [day: string]; open: [item: AppCalendarItem] }>();
const { locale: applicationLocale } = useI18n();
const locale = computed(() => props.locale ?? applicationLocale.value);
const groups = computed(() =>
  [...calendarItemsByDay(props.items, props.timezone, props.date ? [props.date] : undefined)].sort(
    ([a], [b]) => a.localeCompare(b),
  ),
);
const dayLabel = (day: string) =>
  formatCalendarDate(day, locale.value, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });
</script>
<template>
  <div class="app-calendar-agenda">
    <section
      v-for="[day, entries] in groups"
      :key="day"
      class="app-calendar-agenda__day"
      :aria-current="day === today ? 'date' : undefined"
    >
      <h2 class="app-calendar-agenda__heading">
        <AppButton
          v-if="selectable"
          variant="ghost"
          size="s"
          @click="emit('select', day)"
        >
          {{ dayLabel(day) }}
        </AppButton>
        <template v-else>{{ dayLabel(day) }}</template>
      </h2>
      <ol class="app-calendar-agenda__list">
        <li
          v-for="item in entries"
          :key="item.id"
          class="app-calendar-agenda__item"
          :data-calendar-tone="item.tone"
        >
          <time
            class="app-calendar-agenda__time"
            :datetime="item.startsAt"
          >
            {{ formatZonedTimeRange(item, locale, timezone) }}
          </time>
          <div class="app-calendar-agenda__body">
            <component
              :is="item.to ? 'RouterLink' : 'button'"
              :type="item.to ? undefined : 'button'"
              @click="!item.to && emit('open', item)"
              :id="`event-${item.id}`"
              :to="item.to"
              class="app-calendar-agenda__title"
            >
              {{ item.title }}
            </component>
            <p
              v-if="item.label || item.detail || item.location"
              class="app-calendar-agenda__meta"
            >
              <span v-if="item.label">{{ item.label }}</span>
              <span v-if="item.detail && !item.movable">{{ item.detail }}</span>
              <span v-if="item.location">{{ item.location }}</span>
            </p>
          </div>
        </li>
      </ol>
    </section>
  </div>
</template>
<style scoped>
.app-calendar-agenda {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}
.app-calendar-agenda__day {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
}
.app-calendar-agenda__heading {
  margin: 0;
  padding-bottom: var(--space-6);
  border-bottom: var(--control-stroke) solid var(--border);
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}
.app-calendar-agenda__day[aria-current='date'] .app-calendar-agenda__heading {
  color: var(--accent-text);
}
.app-calendar-agenda__list {
  display: grid;
  gap: var(--space-6);
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-calendar-agenda__item {
  display: grid;
  grid-template-columns: minmax(6.5rem, auto) minmax(0, 1fr);
  gap: var(--space-10);
  align-items: start;
  padding: var(--space-10);
  border: var(--control-stroke) solid var(--border);
  border-left: var(--selection-indicator-width) solid var(--accent);
  border-radius: var(--radius-control-m);
  background: var(--accent-soft);
  min-width: 0;
}
.app-calendar-agenda__time {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  font-variant-numeric: tabular-nums;
}
.app-calendar-agenda__body {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}
.app-calendar-agenda__title {
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: var(--type-body-small-tracking);
  text-decoration: none;
  overflow-wrap: anywhere;
}
button.app-calendar-agenda__title {
  padding: 0;
  background: transparent;
  border: 0;
  cursor: pointer;
  text-align: start;
  justify-self: start;
}
.app-calendar-agenda__title:hover {
  text-decoration: underline;
}
.app-calendar-agenda__item[data-calendar-tone='neutral'] {
  border-left-color: var(--border-strong);
  background: var(--surface-2);
}
.app-calendar-agenda__item[data-calendar-tone='success'] {
  border-left-color: var(--success);
  background: var(--success-soft);
}
.app-calendar-agenda__item[data-calendar-tone='muted'] {
  border-left-color: var(--text-3);
  background: var(--surface-2);
}
.app-calendar-agenda__meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.app-calendar-agenda__meta > span + span::before {
  content: '·';
  margin-inline-end: var(--space-4);
}
@media (max-width: 640px) {
  .app-calendar-agenda__item {
    grid-template-columns: minmax(0, 1fr);
    gap: var(--space-4);
  }
}
</style>
