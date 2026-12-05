<script setup lang="ts">
import { computed } from 'vue';
import { formatCalendarDate, formatZonedTime } from '@/shared/formatting/calendar';
import { calendarItemLink, calendarItemsByDay, type CalendarItem } from './calendarModel';
import { useEducationI18n } from './i18n';

const props = defineProps<{
  items: CalendarItem[];
  timezone: string;
  locale: string;
  today: string;
}>();
const { t } = useEducationI18n();
const groups = computed(() =>
  [...calendarItemsByDay(props.items, props.timezone).entries()].sort(([a], [b]) =>
    a.localeCompare(b),
  ),
);
function label(item: CalendarItem): string {
  return item.kind === 'lesson'
    ? t(`education.${item.status ?? 'scheduled'}`)
    : t(`education.${item.kind}`);
}
</script>
<template>
  <div class="edu-agenda">
    <section
      v-for="[day, entries] in groups"
      :key="day"
      class="edu-agenda__day"
      :aria-current="day === today ? 'date' : undefined"
    >
      <h2 class="edu-agenda__heading">
        {{
          formatCalendarDate(day, locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
          })
        }}
      </h2>
      <ol class="edu-agenda__list">
        <li
          v-for="item in entries"
          :key="item.id"
          class="edu-agenda__item"
        >
          <time
            class="edu-agenda__time"
            :datetime="item.startsAt"
          >
            {{ formatZonedTime(item.startsAt, locale, timezone) }}–{{
              formatZonedTime(item.endsAt, locale, timezone)
            }}
          </time>
          <div class="edu-agenda__body">
            <component
              :is="calendarItemLink(item) ? 'RouterLink' : 'span'"
              :id="`event-${item.id}`"
              :to="calendarItemLink(item) ?? undefined"
              class="edu-agenda__title"
              :class="[
                `edu-agenda__title--${item.kind}`,
                item.status ? `edu-agenda__title--${item.status}` : '',
              ]"
            >
              {{ item.title }}
            </component>
            <p class="edu-agenda__meta">
              <span>{{ label(item) }}</span>
              <template v-if="item.groupName">
                <span aria-hidden="true">·</span>
                <span>{{ item.groupName }}</span>
              </template>
              <template v-if="item.location">
                <span aria-hidden="true">·</span>
                <span>{{ item.location }}</span>
              </template>
            </p>
          </div>
        </li>
      </ol>
    </section>
  </div>
</template>
<style scoped>
.edu-agenda {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}
.edu-agenda__day {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
}
.edu-agenda__heading {
  margin: 0;
  padding-bottom: var(--space-6);
  border-bottom: 1px solid var(--border);
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}
.edu-agenda__day[aria-current='date'] .edu-agenda__heading {
  color: var(--accent-text);
}
.edu-agenda__list {
  display: grid;
  gap: var(--space-6);
  margin: 0;
  padding: 0;
  list-style: none;
}
.edu-agenda__item {
  display: grid;
  grid-template-columns: minmax(6.5rem, auto) minmax(0, 1fr);
  gap: var(--space-10);
  align-items: start;
  padding: var(--space-10);
  border: 1px solid var(--border);
  border-left: 3px solid var(--accent);
  border-radius: var(--radius-control-m);
  background: var(--accent-soft);
  min-width: 0;
}
.edu-agenda__time {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  font-variant-numeric: tabular-nums;
}
.edu-agenda__body {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}
.edu-agenda__title {
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: var(--type-body-small-tracking);
  text-decoration: none;
  overflow-wrap: anywhere;
}
a.edu-agenda__title:hover {
  text-decoration: underline;
}
.edu-agenda__title--meeting,
.edu-agenda__title--birthday,
.edu-agenda__title--other {
  color: var(--text-1);
}
.edu-agenda__item:has(.edu-agenda__title--meeting),
.edu-agenda__item:has(.edu-agenda__title--birthday),
.edu-agenda__item:has(.edu-agenda__title--other) {
  border-left-color: var(--border-strong);
  background: var(--surface-2);
}
.edu-agenda__item:has(.edu-agenda__title--completed) {
  border-left-color: var(--success);
  background: var(--success-soft);
}
.edu-agenda__item:has(.edu-agenda__title--cancelled) {
  border-left-color: var(--text-3);
  background: var(--surface-2);
}
.edu-agenda__meta {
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
}
@media (max-width: 640px) {
  .edu-agenda__item {
    grid-template-columns: minmax(0, 1fr);
    gap: var(--space-4);
  }
}
</style>
