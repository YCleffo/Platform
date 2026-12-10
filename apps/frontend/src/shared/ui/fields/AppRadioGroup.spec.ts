import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import { describe, expect, it } from 'vitest';
import AppRadioGroup from './AppRadioGroup.vue';

describe('AppRadioGroup', () => {
  const options = [
    { value: 'light', label: 'Light' },
    { value: 'dark', label: 'Dark', icon: defineComponent(() => () => h('svg')) },
    { value: 'system', label: 'System', disabled: true },
  ];

  it('preserves the same native radio contract for cards and ordinary choices', async () => {
    const group = mount(AppRadioGroup, {
      props: { name: 'theme', label: 'Theme', modelValue: 'light', options },
    });

    const inputs = group.findAll('input');
    expect(inputs.map((input) => input.attributes('name'))).toEqual(['theme', 'theme', 'theme']);
    expect(inputs[0]?.element.checked).toBe(true);
    expect(inputs[2]?.element.disabled).toBe(true);
    expect(group.findAll('.app-radio__control')).toHaveLength(3);

    await group.setProps({ variant: 'cards' });
    expect(group.classes()).toContain('app-radio-group--cards');
    expect(group.find('legend').text()).toBe('Theme');
    expect(group.findAll('.app-radio__control')).toHaveLength(0);
    expect(group.find('svg').attributes('aria-hidden')).toBe('true');
    await group.get('input[value="dark"]').setValue();
    expect(group.emitted('update:modelValue')).toEqual([['dark']]);
  });

  it('keeps the choice label separate from the descriptive copy', () => {
    const group = mount(AppRadioGroup, {
      props: {
        name: 'theme',
        label: 'Theme',
        modelValue: 'subtle',
        variant: 'cards',
        options: [{ id: 'preset-subtle', value: 'subtle', label: 'Subtle', description: 'A quiet palette' }],
      },
    });
    const label = group.get('label#preset-subtle');
    const input = label.get('input');
    expect(label.get(`[id="${input.attributes('aria-labelledby')}"]`).text()).toBe('Subtle');
    expect(label.get(`[id="${input.attributes('aria-describedby')}"]`).text()).toBe('A quiet palette');
  });
});
