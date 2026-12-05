import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { i18n } from '@/shared/i18n';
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
      expect(
        document.querySelector<HTMLButtonElement>('[data-day="2026-11-03"]')?.disabled,
      ).toBe(true);
      expect(
        document.querySelector<HTMLButtonElement>('[data-day="2026-11-04"]')?.disabled,
      ).toBe(false);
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
