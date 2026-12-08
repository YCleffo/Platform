import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppPage from './AppPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountPage(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppPage, {
    props,
    slots,
    global: { plugins: [i18n] },
  });
}

describe('AppPage', () => {
  it('renders header, default content and footer slots', () => {
    const wrapper = mountPage(
      { width: 'narrow' },
      {
        header: '<h1>Page</h1>',
        default: '<p>Body</p>',
        footer: '<p>Footer</p>',
      },
    );
    expect(wrapper.classes()).toContain('app-page--narrow');
    expect(wrapper.get('h1').text()).toBe('Page');
    expect(wrapper.text()).toContain('Body');
    expect(wrapper.text()).toContain('Footer');
  });

  it('replaces content with a labelled loading state', () => {
    const wrapper = mountPage({ loading: true }, { default: '<p>Body</p>' });
    expect(wrapper.text()).not.toContain('Body');
    expect(wrapper.get('[role="status"]').attributes('aria-label')).toBe('Loading…');
  });

  it('renders the error state and emits retry from the canonical action', async () => {
    const wrapper = mountPage({ error: 'Request failed' });
    expect(wrapper.text()).toContain('Request failed');
    await wrapper.get('button').trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(1);
  });

  it('renders a custom empty slot instead of the default empty state', () => {
    const wrapper = mountPage({ empty: 'Nothing' }, { empty: '<p>Custom empty</p>' });
    expect(wrapper.text()).toContain('Custom empty');
    expect(wrapper.text()).not.toContain('Nothing');
  });
});
