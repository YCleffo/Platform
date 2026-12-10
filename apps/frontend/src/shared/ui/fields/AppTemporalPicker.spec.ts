import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { i18n } from '@/shared/i18n';
import AppDropdown from './AppDropdown.vue';
import AppTemporalPicker from './AppTemporalPicker.vue';

async function openPicker(wrapper: ReturnType<typeof mount>): Promise<HTMLElement> {
  await wrapper.get('.temporal-trigger').trigger('click');
  await nextTick();
  await nextTick();
  const panel = document.querySelector<HTMLElement>('.app-temporal');
  expect(panel).not.toBeNull();
  return panel!;
}

describe('AppTemporalPicker', () => {
  it('selects a day in date mode and returns focus to its trigger', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: { mode: 'date', input: null, modelValue: '2026-11-05' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      await openPicker(wrapper);
      const day = document.querySelector<HTMLButtonElement>('[data-day="2026-11-06"]');
      expect(day).not.toBeNull();
      day!.click();
      await nextTick();
      expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['2026-11-06']);
      expect(wrapper.get('.temporal-trigger').attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('cancels with Escape without changing the value', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: { mode: 'date', input: null, modelValue: '2026-11-05' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      const panel = await openPicker(wrapper);
      panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      await nextTick();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      expect(wrapper.get('.temporal-trigger').attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('moves focus with arrow keys and keeps bounded days disabled', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: {
        mode: 'date',
        input: null,
        modelValue: '2026-11-05',
        min: '2026-11-04',
        max: '2026-11-06',
      },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      await openPicker(wrapper);
      expect(document.querySelector<HTMLButtonElement>('[data-day="2026-11-03"]')?.disabled).toBe(
        true,
      );
      expect(document.querySelector<HTMLButtonElement>('[data-day="2026-11-04"]')?.disabled).toBe(
        false,
      );
      const selected = document.querySelector<HTMLButtonElement>('[data-day="2026-11-05"]');
      selected!.focus();
      selected!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
      await nextTick();
      expect(document.activeElement?.getAttribute('data-day')).toBe('2026-11-06');
    } finally {
      wrapper.unmount();
    }
  });

  it('starts the week on Sunday for the English locale', async () => {
    i18n.global.locale.value = 'en';
    const wrapper = mount(AppTemporalPicker, {
      props: { mode: 'date', input: null, modelValue: '2026-11-05' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      const panel = await openPicker(wrapper);
      const weekday = panel.querySelector('.app-calendar-grid__weekday')?.textContent?.trim();
      expect(weekday).toBe('Sun');
      expect(panel.textContent).toContain('Nov');
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = 'ru';
    }
  });

  it('only offers months and years within the allowed period', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: {
        mode: 'date',
        input: null,
        modelValue: '2026-11-05',
        min: '2026-11-04',
        max: '2027-02-06',
      },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      const panel = await openPicker(wrapper);
      panel
        .querySelector<HTMLButtonElement>('.app-temporal__navigation button[aria-expanded]')!
        .click();
      await nextTick();
      await vi.dynamicImportSettled();
      const [month, year] = wrapper.findAllComponents(AppDropdown);
      const dropdownProps = (dropdown: typeof month) =>
        dropdown?.props() as { options: { value: string }[]; modelValue: string } | undefined;
      expect(dropdownProps(month)?.options.map((option) => option.value)).toEqual(['11', '12']);
      expect(dropdownProps(year)?.options.map((option) => option.value)).toEqual(['2026', '2027']);
      year!.vm.$emit('update:modelValue', '2027');
      await nextTick();
      expect(dropdownProps(month)?.options.map((option) => option.value)).toEqual(['1', '2']);
      expect(dropdownProps(month)?.modelValue).toBe('2');
    } finally {
      wrapper.unmount();
    }
  });

  it('explains why a wheel selection cannot be confirmed and accepts the next valid value', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: {
        mode: 'time',
        input: null,
        modelValue: '10:00',
        min: '10:00',
        max: '10:15',
        step: 900,
      },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      const panel = await openPicker(wrapper);
      const minutes = panel.querySelectorAll('[role="listbox"]')[1]!;
      const choose = (value: string) =>
        Array.from(minutes.querySelectorAll<HTMLElement>('[role="option"]'))
          .find((day) => day.textContent?.trim() === value)!
          .click();
      choose('14');
      await nextTick();
      const apply = panel.querySelector<HTMLButtonElement>('.app-button')!;
      const issue = panel.querySelector('[role="status"]')!;
      expect(issue.textContent?.trim()).toBe(i18n.global.t('common.timeStep'));
      expect(apply.disabled).toBe(true);
      expect(apply.getAttribute('aria-describedby')).toBe(issue.id);
      choose('15');
      await nextTick();
      expect(apply.disabled).toBe(false);
      apply.click();
      expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['10:15']);
    } finally {
      wrapper.unmount();
    }
  });

  it('reopens cleanly after a rapid close during the leave transition', async () => {
    const wrapper = mount(AppTemporalPicker, {
      props: { mode: 'date', input: null, modelValue: '2026-11-05' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      await openPicker(wrapper);
      await wrapper.get('.temporal-trigger').trigger('click');
      await wrapper.get('.temporal-trigger').trigger('click');
      await nextTick();
      await nextTick();
      const panel = document.querySelector<HTMLElement>('.app-temporal');
      expect(panel).not.toBeNull();
      expect(panel?.hasAttribute('inert')).toBe(false);
      expect(panel?.getAttribute('aria-hidden')).toBeNull();
      expect(wrapper.get('.temporal-trigger').attributes('aria-expanded')).toBe('true');
    } finally {
      wrapper.unmount();
    }
  });
});
