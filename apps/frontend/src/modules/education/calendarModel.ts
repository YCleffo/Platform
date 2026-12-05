import { zonedDay } from '@/shared/formatting/calendar';
import type { CalendarEvent, Lesson, Schedule } from './api';

export type CalendarFilter = 'all' | 'lesson' | 'event';

export interface CalendarItem {
  id: string;
  title: string;
  startsAt: string;
  endsAt: string;
  location: string;
  kind: 'lesson' | CalendarEvent['kind'];
  status?: Lesson['status'];
  groupName?: string;
}

export function scheduleItems(schedule: Schedule | null): CalendarItem[] {
  if (!schedule) return [];
  return [
    ...schedule.lessons.map((lesson) => ({
      id: lesson.id,
      title: lesson.title,
      startsAt: lesson.startsAt,
      endsAt: lesson.endsAt,
      location: lesson.location,
      kind: 'lesson' as const,
      status: lesson.status,
      groupName: lesson.groupName,
    })),
    ...schedule.events.map((event) => ({
      id: event.id,
      title: event.title,
      startsAt: event.startsAt,
      endsAt: event.endsAt,
      location: event.location,
      kind: event.kind,
    })),
  ].sort((a, b) => a.startsAt.localeCompare(b.startsAt) || a.id.localeCompare(b.id));
}

export function itemCategory(item: CalendarItem): Exclude<CalendarFilter, 'all'> {
  return item.kind === 'lesson' ? 'lesson' : 'event';
}

export function filterCalendarItems(
  items: CalendarItem[],
  filter: CalendarFilter,
): CalendarItem[] {
  return filter === 'all' ? items : items.filter((item) => itemCategory(item) === filter);
}

export function calendarItemCounts(items: CalendarItem[]): {
  all: number;
  lesson: number;
  event: number;
} {
  return items.reduce(
    (counts, item) => {
      counts.all++;
      counts[itemCategory(item)]++;
      return counts;
    },
    { all: 0, lesson: 0, event: 0 },
  );
}

export function calendarItemsByDay(
  items: CalendarItem[],
  timezone: string,
): Map<string, CalendarItem[]> {
  const groups = new Map<string, CalendarItem[]>();
  for (const item of items) {
    const day = zonedDay(item.startsAt, timezone);
    const group = groups.get(day);
    if (group) group.push(item);
    else groups.set(day, [item]);
  }
  return groups;
}

export function calendarItemLink(item: CalendarItem): string | null {
  return item.kind === 'lesson' ? `/lessons/${item.id}` : null;
}
