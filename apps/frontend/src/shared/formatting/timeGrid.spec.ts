import { describe, expect, it } from 'vitest';
import {
  buildTimeGrid,
  eventIntersectsDay,
  eventSegmentsForDay,
  type TimeGridSource,
} from './timeGrid';

interface Event extends TimeGridSource {
  title: string;
}

function event(
  id: string,
  startsAt: string,
  endsAt: string,
  title = id,
): Event {
  return { id, startsAt, endsAt, title };
}

describe('calendar time grid', () => {
  it('splits an overnight event into half-open day segments', () => {
    const item = event('night', '2026-11-04T23:00:00Z', '2026-11-05T01:00:00Z');
    const first = eventSegmentsForDay(item, '2026-11-04', 'UTC');
    const second = eventSegmentsForDay(item, '2026-11-05', 'UTC');
    expect(first).toMatchObject({ start: 1380, end: 1440, endsAfter: true });
    expect(second).toMatchObject({ start: 0, end: 60, startsBefore: true });
    expect(eventIntersectsDay(item, '2026-11-06', 'UTC')).toBe(false);
  });

  it('treats midnight as exclusive and keeps adjacent events in one lane', () => {
    const first = event('a', '2026-11-04T10:00:00Z', '2026-11-04T11:00:00Z');
    const second = event('b', '2026-11-04T11:00:00Z', '2026-11-04T12:00:00Z');
    const midnight = event('c', '2026-11-04T22:00:00Z', '2026-11-05T00:00:00Z');
    expect(eventIntersectsDay(midnight, '2026-11-05', 'UTC')).toBe(false);
    const layout = buildTimeGrid(
      [{ day: '2026-11-04', items: [first, second] }],
      'UTC',
    );
    expect(layout.columns[0]!.segments.map((segment) => segment.lane)).toEqual([0, 0]);
    expect(layout.columns[0]!.segments.map((segment) => segment.lanes)).toEqual([1, 1]);
  });

  it('assigns deterministic lanes to overlapping and short events', () => {
    const long = event('long', '2026-11-04T10:00:00Z', '2026-11-04T12:00:00Z');
    const overlap = event('overlap', '2026-11-04T10:30:00Z', '2026-11-04T11:30:00Z');
    const short = event('short', '2026-11-04T10:05:00Z', '2026-11-04T10:15:00Z');
    const layout = buildTimeGrid(
      [{ day: '2026-11-04', items: [overlap, short, long] }],
      'UTC',
    );
    const segments = layout.columns[0]!.segments;
    expect(segments.map((segment) => segment.item.id)).toEqual(['long', 'short', 'overlap']);
    expect(segments.map((segment) => segment.lane)).toEqual([0, 1, 1]);
    expect(segments.every((segment) => segment.lanes === 2)).toBe(true);
    expect(segments.find((segment) => segment.item.id === 'short')).toMatchObject({
      start: 605,
      end: 615,
      duration: 10,
      visualEnd: 629,
      short: true,
    });
  });

  it('expands the range for early, late and week-boundary events', () => {
    const sunday = event('sunday', '2026-11-01T20:00:00Z', '2026-11-02T01:00:00Z');
    const layout = buildTimeGrid(
      [
        { day: '2026-11-01', items: [sunday] },
        { day: '2026-11-02', items: [sunday] },
      ],
      'UTC',
    );
    expect(layout.startHour).toBe(0);
    expect(layout.endHour).toBe(24);
    expect(layout.columns[1]!.segments[0]).toMatchObject({ start: 0, end: 60 });
  });

  it('keeps real duration through DST gaps and repeats', () => {
    const berlin = event('spring', '2026-03-29T00:30:00Z', '2026-03-29T01:30:00Z');
    const spring = eventSegmentsForDay(berlin, '2026-03-29', 'Europe/Berlin');
    expect(spring).toMatchObject({ start: 90, end: 210, duration: 120 });

    const chicago = event('fall', '2026-11-01T06:30:00Z', '2026-11-01T07:30:00Z');
    const fall = eventSegmentsForDay(chicago, '2026-11-01', 'America/Chicago');
    expect(fall).toMatchObject({ start: 90, end: 150, duration: 60 });
  });

  it('sorts events without losing equal starts', () => {
    const a = event('b', '2026-11-04T10:00:00Z', '2026-11-04T10:30:00Z');
    const b = event('a', '2026-11-04T10:00:00Z', '2026-11-04T10:30:00Z');
    const layout = buildTimeGrid([{ day: '2026-11-04', items: [a, b] }], 'UTC');
    expect(layout.columns[0]!.segments.map((segment) => segment.item.id)).toEqual(['a', 'b']);
    expect(layout.columns[0]!.segments.map((segment) => segment.lane)).toEqual([0, 1]);
  });
});
