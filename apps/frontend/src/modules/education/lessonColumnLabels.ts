import { formatCalendarDate, formatZonedTime, zonedDay } from '@/shared/formatting/calendar';

/** Use the school's day, including when lessons fall on opposite sides of midnight in UTC. */
export function lessonColumnLabels(
  lessons: readonly { id: string; startsAt: string }[],
  locale: string,
  timezone: string,
): Map<string, string> {
  const days = lessons.map(({ startsAt }) => zonedDay(startsAt, timezone));
  const counts = new Map<string, number>();
  for (const day of days) counts.set(day, (counts.get(day) ?? 0) + 1);
  return new Map(
    lessons.map(({ id, startsAt }, index) => {
      const day = days[index]!;
      const date = formatCalendarDate(day, locale, { month: 'short', day: 'numeric' });
      return [
        id,
        counts.get(day)! > 1 ? `${date} · ${formatZonedTime(startsAt, locale, timezone)}` : date,
      ];
    }),
  );
}
