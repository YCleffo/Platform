import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AppCheckbox from './AppCheckbox.vue';

describe('AppCheckbox', () => {
  it('keeps the label and update event in compact rows', async () => {
    const wrapper = mount(AppCheckbox, { props: { id: 'teacher', label: 'Teacher', size: 's' } });
    expect(wrapper.classes()).toContain('app-checkbox--s');
    expect(wrapper.attributes('for')).toBe('teacher');
    expect(wrapper.text()).toBe('Teacher');
    await wrapper.get('input').setValue(true);
    expect(wrapper.emitted('update:modelValue')).toEqual([[true]]);
  });

  it('keeps an accessible name when the visible label is hidden for table cells', () => {
    const wrapper = mount(AppCheckbox, {
      props: {
        id: 'select-file',
        label: 'Annual report.pdf',
        hideLabel: true,
        modelValue: true,
      },
    });

    const input = wrapper.get('input[type="checkbox"]');
    expect(input.attributes('aria-labelledby')).toBe('select-file-label');
    expect(wrapper.get('.app-checkbox__copy').classes()).toContain('visually-hidden');
    expect(wrapper.classes()).toContain('app-checkbox--icon-only');
    expect(wrapper.text()).toContain('Annual report.pdf');
  });
});
