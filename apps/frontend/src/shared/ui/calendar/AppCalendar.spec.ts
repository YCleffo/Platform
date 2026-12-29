import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppCalendar from './AppCalendar.vue';
import AppCalendarAgenda from './AppCalendarAgenda.vue';
import {
  calendarFetchRange,
  calendarIncludesToday,
  calendarItemsByDay,
  calendarMaxEnd,
  calendarPeriodLabel,
  shiftCalendarPeriod,
  type AppCalendarItem,
} from './calendarModel';

const lesson: AppCalendarItem = {
  id: 'student-lesson',
  title: 'Scheduled lesson',
  to: '/student/diary/example',
  startsAt: '2026-11-14T09:00:00Z',
  endsAt: '2026-11-14T10:00:00Z',
};
const note: AppCalendarItem = {
  id: 'personal-note',
  title: 'Teacher note',
  detail:
    'First line with student feedback.\nAn additional line to display without truncating the note.',
  startsAt: '2026-11-15T08:00:00Z',
  endsAt: '2026-11-15T09:00:00Z',
};

describe('shared calendar', () => {
  it('keeps dates unambiguous when the visible period is shortened', () => {
    const week = { date: '2026-11-04', mode: 'week' as const };
    for (const locale of ['ru', 'en']) {
      const full = calendarPeriodLabel(week, locale);
      const short = calendarPeriodLabel(week, locale, true);
      expect(full).toContain('2026');
      expect(short).toContain('2');
      expect(short).toContain('8');
      expect(short.length).toBeLessThan(full.length);
      const newYear = calendarPeriodLabel({ date: '2026-12-30', mode: 'week' }, locale, true);
      expect(newYear).toContain('26');
      expect(newYear).toContain('27');
    }
  });

  it('shows Today only outside the displayed period', () => {
    const date = '2026-11-14';
    expect(calendarIncludesToday({ date, mode: 'day' }, '2026-11-13')).toBe(false);
    expect(calendarIncludesToday({ date, mode: 'week' }, '2026-11-13')).toBe(true);
    expect(calendarIncludesToday({ date, mode: 'month' }, '2026-12-01')).toBe(false);
    expect(calendarIncludesToday({ date, mode: 'year' }, '2026-12-01')).toBe(true);
    expect(calendarIncludesToday({ date, mode: 'agenda', end: '2026-11-16' }, '2026-11-16')).toBe(
      true,
    );
  });

  it('keeps an empty week available for creation and lets only movable notes be dragged', async () => {
    const props = {
      modelValue: { date: '2026-11-14', mode: 'week' as const },
      items: [] as AppCalendarItem[],
      timezone: 'Asia/Yekaterinburg',
      today: '2026-11-14',
      now: '2026-11-14T05:00:00Z',
      canCreate: true,
    };
    const wrapper = mount(AppCalendar, {
      global: { plugins: [i18n], stubs: { RouterLink: { template: '<a><slot /></a>' } } },
      props,
    });
    try {
      expect(wrapper.get('.app-calendar-time-hours .app-calendar-time-heading').text()).toBe(
        'UTC+5',
      );
      const track = wrapper.findAll('.app-calendar-time-day .app-calendar-time-track')[0]!;
      await track.trigger('click', { clientY: 105 });
      expect(wrapper.emitted('create')).toEqual([['2026-11-09', 555]]);
      const movable = { ...note, movable: true };
      await wrapper.setProps({ items: [movable, lesson] });
      expect(wrapper.get('#event-student-lesson').attributes('draggable')).toBe('false');
      const card = wrapper.get('#event-personal-note');
      await card.trigger('click');
      expect(wrapper.emitted('open')).toEqual([[movable]]);
      await card.trigger('dragstart', { clientY: 21, dataTransfer: { setData() {} } });
      await track.trigger('drop', { clientY: 126 });
      expect(wrapper.emitted('move')).toEqual([[movable, '2026-11-09', 555]]);
    } finally {
      wrapper.unmount();
    }
  });

  it('uses a selected month day to show a complete agenda including records without routes', async () => {
    const wrapper = mount(AppCalendar, {
      global: { plugins: [i18n], stubs: { RouterLink: { template: '<a><slot /></a>' } } },
      props: {
        modelValue: { date: '2026-11-14', mode: 'month' },
        items: [
          lesson,
          note,
          { ...note, id: 'second-note', title: 'Another note' },
          { ...note, id: 'third-note', title: 'Yet another note' },
        ],
        timezone: 'UTC',
        today: '2026-11-14',
        now: '2026-11-14T08:00:00Z',
      },
    });
    try {
      const agenda = () => wrapper.getComponent(AppCalendarAgenda);
      expect(agenda().text()).toContain('Scheduled lesson');
      expect(agenda().findAll('a')).toHaveLength(1);
      await wrapper.get('[data-day="2026-11-15"]').trigger('click');
      expect(wrapper.emitted('update:modelValue')).toEqual([
        [{ date: '2026-11-15', mode: 'month' }],
      ]);
      await wrapper.setProps({ modelValue: { date: '2026-11-15', mode: 'month' } });
      expect(agenda().text()).toContain(note.detail);
      expect(agenda().findAll('li')).toHaveLength(3);
      expect(agenda().findAll('a')).toHaveLength(0);
    } finally {
      wrapper.unmount();
    }
  });

  it('shows a single time for an award or a homework deadline', () => {
    const wrapper = mount(AppCalendarAgenda, {
      global: { plugins: [i18n] },
      props: {
        items: [{ ...note, endsAt: note.startsAt }],
        timezone: 'UTC',
        locale: 'ru',
        today: '2026-11-15',
      },
    });
    try {
      expect(wrapper.get('time').text()).toBe('08:00');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses exclusive ends for midnight and shows multi-day items on each intersecting day', () => {
    const days = ['2026-11-14', '2026-11-15', '2026-11-16'];
    const overnight = { ...note, startsAt: '2026-11-14T23:30:00Z', endsAt: '2026-11-16T00:00:00Z' };
    expect([...calendarItemsByDay([overnight], 'UTC', days).keys()]).toEqual(days.slice(0, 2));
    expect([...calendarItemsByDay([overnight], 'UTC').keys()]).toEqual([days[0]]);
  });

  it('uses a complete month grid and advances fixed inclusive periods', () => {
    expect(calendarFetchRange({ date: '2026-11-14', mode: 'month' })).toEqual({
      from: '2026-10-26',
      to: '2026-12-06',
    });
    expect(calendarMaxEnd('2026-01-31', 31)).toBe('2026-03-02');
    expect(
      shiftCalendarPeriod({ date: '2026-11-14', end: '2026-11-16', mode: 'agenda' }, 1),
    ).toEqual({ date: '2026-11-17', end: '2026-11-19', mode: 'agenda' });
  });
});
