import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppSettingsRow from './AppSettingsRow.vue';
import AppSettingsPage from './AppSettingsPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppSettingsRow', () => {
  it('associates the label, description, error and control', () => {
    const wrapper = mount(AppSettingsRow, {
      props: {
        label: 'Theme',
        description: 'Controls the interface theme',
        labelFor: 'theme',
        error: 'Could not save',
      },
      slots: { default: '<input id="theme" />' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('label').attributes('for')).toBe('theme');
    expect(wrapper.get('input').attributes('id')).toBe('theme');
    expect(wrapper.get('[role="alert"]').text()).toBe('Could not save');
    expect(wrapper.text()).toContain('Controls the interface theme');
  });

  it('reflects disabled and saving states', () => {
    const wrapper = mount(AppSettingsRow, {
      props: { label: 'MFA', disabled: true, saving: true },
      global: { plugins: [i18n] },
    });
    expect(wrapper.classes()).toContain('app-settings-row--disabled');
    expect(wrapper.text()).toContain('Saving…');
  });
});

describe('AppSettingsPage', () => {
  it('renders the canonical header, navigation and active tab state', async () => {
    const wrapper = mount(AppSettingsPage, {
      props: {
        title: 'Settings',
        label: 'Settings',
        active: 'appearance',
        items: [
          { value: 'appearance', label: 'Appearance' },
          { value: 'security', label: 'Security' },
        ],
      },
      slots: { default: '<p>Content</p>' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('h1').text()).toBe('Settings');
    expect(wrapper.find('[role="tablist"]').exists()).toBe(true);
    const tabs = wrapper.findAll('[role="tab"]');
    expect(tabs[0]!.attributes('aria-selected')).toBe('true');
    await tabs[1]!.trigger('click');
    expect(wrapper.emitted('update:active')).toEqual([['security']]);
    expect(wrapper.text()).toContain('Content');
  });

  it('announces save state and load errors', () => {
    const saved = mount(AppSettingsPage, {
      props: {
        title: 'Settings',
        label: 'Settings',
        active: 'appearance',
        items: [{ value: 'appearance', label: 'Appearance' }],
        saveState: 'saved',
      },
      global: { plugins: [i18n] },
    });
    expect(saved.get('[role="status"]').text()).toContain('Saved.');
  });

  it('omits a lone active tab that repeats the heading and keeps the save announcement', async () => {
    const wrapper = mount(AppSettingsPage, {
      props: {
        title: 'Appearance',
        label: 'Settings',
        active: 'appearance',
        items: [{ value: 'appearance', label: 'Appearance' }],
        saveState: 'saved',
      },
      slots: { default: '<p>Presentation preferences</p>' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('h1').text()).toBe('Appearance');
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
    expect(wrapper.get('[role="status"]').text()).toBe('Saved.');
    expect(wrapper.text()).toContain('Presentation preferences');

    await wrapper.setProps({ title: 'Settings' });
    expect(wrapper.get('[role="tab"]').text()).toBe('Appearance');
    await wrapper.setProps({ title: 'Appearance', active: 'other' });
    await wrapper.get('[role="tab"]').trigger('click');
    expect(wrapper.emitted('update:active')).toEqual([['appearance']]);
  });
});
