import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import AppCalendarGrid from './AppCalendarGrid.vue';

describe('AppCalendarGrid', () => {
  it('renders a fixed six-week grid with outside days and marked dates', () => {
    const wrapper = mount(AppCalendarGrid, {
      props: {
        month: '2024-02',
        selected: '2024-02-10',
        today: '2024-02-11',
        firstDay: 1,
        markedDates: ['2024-02-10'],
      },
    });
    expect(wrapper.findAll('[data-day]')).toHaveLength(42);
    expect(wrapper.get('[data-day="2024-01-29"]').classes()).toContain(
      'app-calendar-grid__day--outside',
    );
    expect(wrapper.get('[data-day="2024-02-10"]').classes()).toContain(
      'app-calendar-grid__day--selected',
    );
    expect(wrapper.get('[data-day="2024-02-11"]').attributes('aria-current')).toBe('date');
    expect(wrapper.get('[data-day="2024-02-10"]').classes()).toContain(
      'app-calendar-grid__day--marked',
    );
  });

  it('disables bounded days and requests a new month from the keyboard', async () => {
    const wrapper = mount(AppCalendarGrid, {
      props: {
        month: '2026-11',
        selected: '2026-11-05',
        min: '2026-11-04',
        max: '2026-12-31',
      },
      attachTo: document.body,
    });
    try {
      expect(wrapper.get('[data-day="2026-11-03"]').attributes('disabled')).toBeDefined();
      expect(wrapper.get('[data-day="2026-11-04"]').attributes('disabled')).toBeUndefined();
      const selected = wrapper.get<HTMLButtonElement>('[data-day="2026-11-05"]');
      selected.element.focus();
      await selected.trigger('keydown', { key: 'PageDown' });
      expect(wrapper.emitted('update:month')?.at(-1)).toEqual(['2026-12']);
      await wrapper.setProps({ month: '2026-12' });
      await nextTick();
      expect(wrapper.get('[data-day="2026-12-05"]').attributes('tabindex')).toBe('0');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps one keyboard stop and skips disabled days when arrowing', async () => {
    const wrapper = mount(AppCalendarGrid, {
      props: {
        month: '2026-11',
        selected: '2026-11-05',
        min: '2026-11-05',
        max: '2026-11-05',
      },
      attachTo: document.body,
    });
    try {
      expect(wrapper.findAll('[tabindex="0"]')).toHaveLength(1);
      const selected = wrapper.get<HTMLButtonElement>('[data-day="2026-11-05"]');
      selected.element.focus();
      await selected.trigger('keydown', { key: 'ArrowRight' });
      expect(document.activeElement?.getAttribute('data-day')).toBe('2026-11-05');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps a cross-month week in one keyboard row and selects dates without navigating months', async () => {
    const wrapper = mount(AppCalendarGrid, {
      props: {
        month: '2026-12',
        weekOf: '2026-12-31',
        selected: '2026-12-31',
        today: '2026-12-30',
      },
      attachTo: document.body,
    });
    try {
      expect(wrapper.findAll('[data-day]').map((day) => day.attributes('data-day'))).toEqual([
        '2026-12-28',
        '2026-12-29',
        '2026-12-30',
        '2026-12-31',
        '2027-01-01',
        '2027-01-02',
        '2027-01-03',
      ]);
      const selected = wrapper.get<HTMLButtonElement>('[data-day="2026-12-31"]');
      selected.element.focus();
      await selected.trigger('keydown', { key: 'ArrowRight' });
      await nextTick();
      expect(document.activeElement?.getAttribute('data-day')).toBe('2027-01-01');
      const friday = wrapper.get('[data-day="2027-01-01"]');
      await friday.trigger('click');
      expect(wrapper.emitted('select')).toEqual([['2027-01-01']]);
      await friday.trigger('keydown', { key: 'End' });
      await nextTick();
      await wrapper.get('[data-day="2027-01-03"]').trigger('keydown', { key: 'ArrowRight' });
      expect(document.activeElement?.getAttribute('data-day')).toBe('2027-01-03');
      expect(wrapper.emitted('update:month')).toBeUndefined();
      expect(wrapper.findAll('[tabindex="0"]')).toHaveLength(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the visible weekday and number first in the weekly button name', () => {
    const wrapper = mount(AppCalendarGrid, {
      props: { month: '2026-12', weekOf: '2026-12-07', locale: 'ru-RU' },
    });
    const day = wrapper.get('[data-day="2026-12-07"]');
    const visible = day.text().replace(/\s+/g, ' ');
    expect(day.attributes('aria-label')).toContain(`${visible}, `);
    expect(day.attributes('aria-label')).toContain('2026');
    wrapper.unmount();
  });
});
