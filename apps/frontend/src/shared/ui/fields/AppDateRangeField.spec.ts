import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { i18n } from '@/shared/i18n';
import AppDateRangeField from './AppDateRangeField.vue';

describe('AppDateRangeField', () => {
  it('keeps stable from/to ids and labels', async () => {
    i18n.global.locale.value = 'ru';
    const wrapper = mount(AppDateRangeField, {
      props: { id: 'period', from: '2026-11-01', to: '2026-11-07' },
      global: { plugins: [i18n] },
    });
    await nextTick();
    expect(wrapper.get('#period-from').attributes('id')).toBe('period-from');
    expect(wrapper.get('#period-to').attributes('id')).toBe('period-to');
    expect(wrapper.findAll('.app-input__control--m')).toHaveLength(2);
    expect((wrapper.get('#period-from').element as HTMLInputElement).value).toBe('01.11.2026');
    expect((wrapper.get('#period-to').element as HTMLInputElement).value).toBe('07.11.2026');
  });

  it('reports a reversed range on both fields and emits the selected side', async () => {
    i18n.global.locale.value = 'ru';
    const wrapper = mount(AppDateRangeField, {
      props: { id: 'period', from: '2026-11-08', to: '2026-11-07' },
      global: { plugins: [i18n] },
    });
    await nextTick();
    expect(wrapper.get('#period-from').attributes('aria-invalid')).toBe('true');
    expect(wrapper.get('#period-to').attributes('aria-invalid')).toBe('true');
    expect(wrapper.get('[role="alert"]').text()).toContain('начала');
    await wrapper.get('#period-from').setValue('06.11.2026');
    expect(wrapper.emitted('update:from')?.at(-1)?.[0]).toBe('2026-11-06');
  });

  it('forwards min and max to both native controls', () => {
    const wrapper = mount(AppDateRangeField, {
      props: {
        id: 'period',
        from: '',
        to: '',
        min: '2026-11-03',
        max: '2026-11-20',
      },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('#period-from').attributes('min')).toBe('2026-11-03');
    expect(wrapper.get('#period-to').attributes('max')).toBe('2026-11-20');
  });
});
