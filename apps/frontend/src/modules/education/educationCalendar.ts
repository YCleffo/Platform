import { isoToZonedDateTime, zonedDateTimeToIso } from '@/shared/formatting/calendar';
import type { LocationQuery } from 'vue-router';
import { validDate } from '@/shared/formatting/temporal';
import {
  calendarMaxEnd,
  calendarModes,
  type AppCalendarPeriod,
  type AppCalendarItem,
} from '@/shared/ui/calendar/calendarModel';
import type { CalendarEvent, Lesson, Schedule } from './educationTypes';

export function calendarPeriod(query: LocationQuery, today: string): AppCalendarPeriod {
  const date = typeof query.date === 'string' && validDate(query.date) ? query.date : today;
  const end = query.end;
  if (typeof end === 'string' && validDate(end) && end > date && end <= calendarMaxEnd(date))
    return { date, end, mode: 'agenda' };
  const mode = calendarModes.find((value) => value === query.view) ?? 'week';
  return { date, mode };
}
export function calendarQuery({ date, mode, end }: AppCalendarPeriod) {
  return { date, view: mode, end };
}
export function eventLocation(period: AppCalendarPeriod, date: string, id: string) {
  const next =
    period.end && date >= period.date && date <= period.end
      ? period
      : { date, mode: period.mode === 'year' ? ('day' as const) : period.mode };
  return { path: '/calendar', query: calendarQuery(next), hash: '#event-' + id };
}

export function noteStart(day: string, minute = 9 * 60): string {
  const hour = String(Math.floor(minute / 60)).padStart(2, '0');
  const minutes = String(minute % 60).padStart(2, '0');
  return `${day}T${hour}:${minutes}`;
}

export function droppedNoteStart(
  item: AppCalendarItem,
  timezone: string,
  day: string,
  minute?: number,
): string {
  const local =
    minute === undefined
      ? day + isoToZonedDateTime(item.startsAt, timezone).slice(10)
      : noteStart(day, minute);
  return zonedDateTimeToIso(local, timezone);
}

export type CalendarFilter = 'all' | 'lesson' | 'event' | 'note';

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
      category: event.kind === 'note' ? ('note' as const) : ('event' as const),
      movable: event.kind === 'note',
      detail: event.noteText,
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
  note: number;
} {
  return items.reduce(
    (counts, item) => {
      counts.all++;
      counts[item.category]++;
      return counts;
    },
    { all: 0, lesson: 0, event: 0, note: 0 },
  );
}
