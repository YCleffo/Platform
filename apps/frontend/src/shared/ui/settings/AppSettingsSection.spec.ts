import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { describe, expect, it } from 'vitest';
import en from '@/shared/i18n/messages/en';
import AppSettingsSection from './AppSettingsSection.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppSettingsSection', () => {
  it('uses the same accessible sections with or without a card surface', async () => {
    const wrapper = mount(AppSettingsSection, {
      props: { title: 'Security', titleVisuallyHidden: true },
      slots: {
        default: '<p>Settings rows</p>',
        actions: '<button>Refresh</button>',
        description: 'Manage credentials',
      },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('h2').classes()).toContain('visually-hidden');
    expect(wrapper.classes()).toContain('app-card');
    expect(wrapper.get('.app-settings-section__header').text()).toContain('Manage credentials');
    await wrapper.setProps({ surface: false, headingLevel: 3, titleVisuallyHidden: false });
    expect(wrapper.classes()).not.toContain('app-card');
    expect(wrapper.get('h3').text()).toBe('Security');
    expect(wrapper.text()).toContain('Settings rows');
    wrapper.unmount();
  });

  it('handles loading, recovery and access denial without exposing protected settings or actions', async () => {
    const wrapper = mount(AppSettingsSection, {
      props: { title: 'Security', retry: true, loading: true },
      slots: {
        default: '<p>Private credentials</p>',
        actions: '<button>Change</button>',
        feedback: '<p>Previous result</p>',
        footer: '<button>Save</button>',
      },
      global: { plugins: [i18n] },
    });
    expect(wrapper.text()).not.toContain('Private credentials');
    await wrapper.setProps({ loading: false, error: 'Request failed' });
    await wrapper.get('.app-error button').trigger('click');
    expect(wrapper.emitted('retry')).toEqual([[]]);
    await wrapper.setProps({ error: null });
    expect(wrapper.text()).toContain('Private credentials');
    await wrapper.setProps({ errorKind: 'access-denied', loading: true });
    expect(wrapper.text()).not.toContain('Private credentials');
    expect(wrapper.text()).not.toContain('Previous result');
    expect(wrapper.findAll('button')).toHaveLength(0);
    expect(wrapper.get('h2').text()).toBe('Security');
    wrapper.unmount();
  });
});
