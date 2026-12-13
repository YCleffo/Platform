import type { AppCalendarItem } from '@/shared/ui/calendar/calendarModel';
import type { CalendarEvent, Lesson, Schedule } from './educationTypes';

export type CalendarFilter = 'all' | 'lesson' | 'event';

export interface EducationCalendarItem extends AppCalendarItem {
  category: Exclude<CalendarFilter, 'all'>;
}

export function scheduleItems(
  schedule: Schedule | null,
  label: { lesson: (lesson: Lesson) => string; event: (event: CalendarEvent) => string },
): EducationCalendarItem[] {
  if (!schedule) return [];
  return [
    ...schedule.lessons.map((lesson) => ({
      id: lesson.id,
      title: lesson.title,
      startsAt: lesson.startsAt,
      endsAt: lesson.endsAt,
      location: lesson.location,
      category: 'lesson' as const,
      detail: lesson.groupName,
      label: label.lesson(lesson),
      tone:
        lesson.status === 'completed'
          ? ('success' as const)
          : lesson.status === 'cancelled'
            ? ('muted' as const)
            : ('accent' as const),
      to: `/lessons/${lesson.id}`,
    })),
    ...schedule.events.map((event) => ({
      id: event.id,
      title: event.title,
      startsAt: event.startsAt,
      endsAt: event.endsAt,
      location: event.location,
      category: 'event' as const,
      tone: 'neutral' as const,
      label: label.event(event),
    })),
  ].sort((a, b) => a.startsAt.localeCompare(b.startsAt) || a.id.localeCompare(b.id));
}

export function filterCalendarItems(
  items: EducationCalendarItem[],
  filter: CalendarFilter,
): EducationCalendarItem[] {
  return filter === 'all' ? items : items.filter((item) => item.category === filter);
}

export function calendarItemCounts(items: EducationCalendarItem[]): {
  all: number;
  lesson: number;
  event: number;
} {
  return items.reduce(
    (counts, item) => {
      counts.all++;
      counts[item.category]++;
      return counts;
    },
    { all: 0, lesson: 0, event: 0 },
  );
}
