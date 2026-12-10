<script setup lang="ts">
import { computed } from 'vue';
import AppCalendarGrid from '@/shared/ui/fields/AppCalendarGrid.vue';
import { formatZonedTime } from '@/shared/formatting/calendar';
import { calendarItemLink, calendarItemsByDay, type CalendarItem } from './calendarModel';
import { useEducationI18n } from './i18n';

const props = defineProps<{
  month: string;
  items: CalendarItem[];
  selected: string;
  today: string;
  locale: string;
  timezone: string;
}>();
const emit = defineEmits<{
  select: [day: string];
  'update:month': [month: string];
}>();
const { t } = useEducationI18n();
const byDay = computed(() => calendarItemsByDay(props.items, props.timezone));
const label = computed(() =>
  new Intl.DateTimeFormat(props.locale, {
    month: 'long',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(new Date(`${props.month}-01T12:00:00Z`)),
);
type Entry = { item: CalendarItem; link: string | null };
function entries(day: string): Entry[] {
  return (byDay.value.get(day) ?? []).map((item) => ({
    item,
    link: calendarItemLink(item),
  }));
}
</script>
<template>
  <div
    class="edu-month"
    role="region"
    :aria-label="label"
  >
    <AppCalendarGrid
      class="edu-month__grid"
      :month="month"
      :selected="selected"
      :today="today"
      :locale="locale"
      :label="label"
      @select="emit('select', $event)"
      @update:month="emit('update:month', $event)"
    >
      <template #day="{ day }">
        <ul
          v-if="entries(day).length"
          class="edu-month__items"
        >
          <li
            v-for="entry in entries(day).slice(0, 2)"
            :key="entry.item.id"
            class="edu-month__item"
          >
            <component
              :is="entry.link ? 'RouterLink' : 'span'"
              :to="entry.link ?? undefined"
              class="edu-month__chip"
              :class="[
                `edu-month__chip--${entry.item.kind}`,
                entry.item.status ? `edu-month__chip--${entry.item.status}` : '',
              ]"
              :title="entry.item.title"
            >
              <time :datetime="entry.item.startsAt">
                {{ formatZonedTime(entry.item.startsAt, locale, timezone) }}
              </time>
              <span class="edu-month__chip-title">{{ entry.item.title }}</span>
            </component>
          </li>
          <li
            v-if="entries(day).length > 2"
            class="edu-month__more"
          >
            {{ t('education.eventCount', { count: entries(day).length - 2 }) }}
          </li>
        </ul>
        <span
          v-if="entries(day).length"
          class="edu-month__count"
          :aria-label="t('education.eventCount', { count: entries(day).length })"
        >
          {{ entries(day).length }}
        </span>
      </template>
    </AppCalendarGrid>
  </div>
</template>
<style scoped>
.edu-month {
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  padding: var(--space-8);
  min-width: 0;
}
.edu-month__grid {
  --app-calendar-cell-height: 6.5rem;
}
.edu-month__items {
  display: grid;
  gap: var(--space-2);
  margin: 0;
  padding: 0;
  list-style: none;
  min-width: 0;
}
.edu-month__item {
  min-width: 0;
}
.edu-month__chip {
  transition: var(--theme-transition);
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
  padding: var(--space-2) var(--space-4);
  border-left: 2px solid var(--accent);
  border-radius: var(--radius-control-s);
  background: var(--accent-soft);
  color: var(--text-1);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
  text-decoration: none;
}
.edu-month__chip:hover {
  background: var(--surface-hover);
}
.edu-month__chip--meeting,
.edu-month__chip--birthday,
.edu-month__chip--other {
  border-left-color: var(--border-strong);
  background: var(--surface-2);
}
.edu-month__chip--completed {
  border-left-color: var(--success);
  background: var(--success-soft);
}
.edu-month__chip--cancelled {
  border-left-color: var(--text-3);
  background: var(--surface-2);
  color: var(--text-2);
}
.edu-month__chip time {
  flex: 0 0 auto;
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.edu-month__chip-title {
  overflow: hidden;
  min-width: 0;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.edu-month__more {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  letter-spacing: var(--type-body-caption-tracking);
}
.edu-month__count {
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
  .edu-month {
    padding: 0;
    border: 0;
    background: transparent;
  }
  .edu-month__grid {
    --app-calendar-cell-height: 2.5rem;
  }
  .edu-month__items {
    display: none;
  }
  .edu-month__count {
    display: grid;
  }
}
</style>
