import { isoToZonedDateTime } from './calendar';

export interface TimeGridSource {
  id: string;
  startsAt: string;
  endsAt: string;
}

export interface TimeGridColumn<T extends TimeGridSource> {
  day: string;
  items: T[];
}

export interface TimeGridSegment<T extends TimeGridSource> {
  item: T;
  day: string;
  /** Wall-clock minutes from the start of `day`. */
  start: number;
  /** Wall-clock minutes at the end of this day's segment, exclusive. */
  end: number;
  /** Real, clamped visual duration that never collapses a DST-overlapped event. */
  duration: number;
  /** Footprint used for lanes and the minimum card height. */
  visualEnd: number;
  lane: number;
  lanes: number;
  short: boolean;
  startsBefore: boolean;
  endsAfter: boolean;
}

export interface TimeGridLayout<T extends TimeGridSource> {
  columns: { day: string; segments: TimeGridSegment<T>[] }[];
  startHour: number;
  endHour: number;
}

export interface TimeGridOptions {
  /** Cards shorter than this still get a readable footprint. */
  minVisualMinutes?: number;
  /** Events shorter than this lose their secondary rows. */
  shortMinutes?: number;
  defaultStartHour?: number;
  defaultEndHour?: number;
}

interface DayRange {
  start: number;
  end: number;
  startsBefore: boolean;
  endsAfter: boolean;
  duration?: number;
}

function wallMinute(value: string): number {
  return Number(value.slice(11, 13)) * 60 + Number(value.slice(14, 16));
}

function rangeForDay(
  item: TimeGridSource,
  day: string,
  timezone: string,
): DayRange | null {
  const startMs = Date.parse(item.startsAt);
  const endMs = Date.parse(item.endsAt);
  if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs < startMs) return null;
  const startLocal = isoToZonedDateTime(new Date(startMs).toISOString(), timezone);
  const endLocal = isoToZonedDateTime(new Date(endMs).toISOString(), timezone);
  const startDay = startLocal.slice(0, 10);
  const endDay = endLocal.slice(0, 10);
  if (startDay > day || endDay < day) return null;
  const startOfDay = wallMinute(startLocal);
  const endOfDay = wallMinute(endLocal);
  if (startDay === endDay && startDay === day && startMs === endMs) {
    return { start: startOfDay, end: Math.min(1440, startOfDay + 1), startsBefore: false, endsAfter: false };
  }
  const start = startDay < day ? 0 : startOfDay;
  let end = endDay > day ? 1440 : endOfDay;
  // An interval that ends exactly at midnight belongs to the previous civil day.
  if (endDay === day && endOfDay === 0) return null;
  if (startDay === day && startOfDay === 1440) return null;
  let duration: number | undefined;
  if (startDay === day && endDay === day) {
    const elapsed = Math.max(1, (endMs - startMs) / 60000);
    // On the repeated DST hour the wall clock can move backwards; keep the
    // real elapsed duration so the card does not collapse to one minute.
    end = Math.max(end, Math.min(1440, start + elapsed));
    duration = Math.max(end - start, elapsed);
  }
  end = Math.max(end, start + 1);
  if (start >= 1440 || end <= 0) return null;
  end = Math.min(1440, end);
  if (end <= start) return null;
  return {
    start,
    end,
    startsBefore: startDay < day,
    endsAfter: endDay > day,
    duration,
  };
}

export function eventIntersectsDay(
  item: TimeGridSource,
  day: string,
  timezone: string,
): boolean {
  return rangeForDay(item, day, timezone) !== null;
}

export function eventSegmentsForDay<T extends TimeGridSource>(
  item: T,
  day: string,
  timezone: string,
  options: TimeGridOptions = {},
): TimeGridSegment<T> | null {
  const range = rangeForDay(item, day, timezone);
  if (!range) return null;
  const duration = Math.max(1, range.duration ?? range.end - range.start);
  const visualEnd = Math.min(
    1440,
    Math.max(range.end, range.start + (options.minVisualMinutes ?? 24)),
  );
  return {
    item,
    day,
    start: range.start,
    end: range.end,
    duration,
    visualEnd,
    lane: 0,
    lanes: 1,
    short: duration < (options.shortMinutes ?? 30),
    startsBefore: range.startsBefore,
    endsAfter: range.endsAfter,
  };
}

/**
 * Lanes use half-open visual footprints: [start, visualEnd). Adjacent events
 * share a lane, while a short card still reserves enough room to stay legible.
 */
export function assignLanes<T extends TimeGridSource>(segments: TimeGridSegment<T>[]): void {
  const ordered = [...segments].sort(
    (a, b) =>
      a.start - b.start ||
      a.end - b.end ||
      String(a.item.id).localeCompare(String(b.item.id)),
  );
  segments.splice(0, segments.length, ...ordered);
  let cluster: TimeGridSegment<T>[] = [];
  let active: TimeGridSegment<T>[] = [];
  const finish = () => {
    const lanes = cluster.reduce((count, item) => Math.max(count, item.lane + 1), 1);
    for (const item of cluster) item.lanes = lanes;
    cluster = [];
    active = [];
  };
  for (const segment of ordered) {
    active = active.filter((other) => other.visualEnd > segment.start);
    if (active.length === 0) finish();
    let lane = 0;
    while (active.some((other) => other.lane === lane)) lane++;
    segment.lane = lane;
    segment.lanes = 1;
    active.push(segment);
    cluster.push(segment);
  }
  if (cluster.length > 0) finish();
}

export function buildTimeGrid<T extends TimeGridSource>(
  columns: TimeGridColumn<T>[],
  timezone: string,
  options: TimeGridOptions = {},
): TimeGridLayout<T> {
  const startHour = options.defaultStartHour ?? 8;
  const endHour = options.defaultEndHour ?? 20;
  const laidOut = columns.map((column) => {
    const segments = column.items
      .map((item) => eventSegmentsForDay(item, column.day, timezone, options))
      .filter((segment): segment is TimeGridSegment<T> => segment !== null);
    assignLanes(segments);
    return { day: column.day, segments };
  });
  const all = laidOut.flatMap((column) => column.segments);
  const first = all.reduce((value, segment) => Math.min(value, segment.start), 24 * 60);
  const last = all.reduce((value, segment) => Math.max(value, segment.end), 0);
  return {
    columns: laidOut,
    startHour:
      all.length === 0 ? startHour : Math.max(0, Math.min(startHour, Math.floor(first / 60))),
    endHour: all.length === 0 ? endHour : Math.min(24, Math.max(endHour, Math.ceil(last / 60))),
  };
}
