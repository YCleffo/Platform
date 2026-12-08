import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { createMemoryHistory, createRouter } from 'vue-router';
import en from '@/shared/i18n/messages/en';
import AppPageHeader from './AppPageHeader.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });
const router = createRouter({
  history: createMemoryHistory(),
  routes: [{ path: '/', name: 'home', component: { template: '<div />' } }],
});

function mountHeader(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppPageHeader, {
    props: { title: 'Students', ...props },
    slots,
    global: { plugins: [i18n, router] },
  });
}

describe('AppPageHeader', () => {
  it('renders the page title, description and slots', () => {
    const wrapper = mountHeader(
      { description: 'All students' },
      {
        status: '<span>Active</span>',
        meta: '<span>42 people</span>',
        actions: '<button>Create</button>',
      },
    );
    expect(wrapper.get('h1').text()).toBe('Students');
    expect(wrapper.text()).toContain('All students');
    expect(wrapper.text()).toContain('Active');
    expect(wrapper.text()).toContain('42 people');
    expect(wrapper.get('button').text()).toBe('Create');
  });

  it('supports a secondary heading level and a title hook', () => {
    const wrapper = mountHeader({ headingLevel: 2, titleClass: 'page-title' });
    expect(wrapper.find('h1').exists()).toBe(false);
    expect(wrapper.get('h2').classes()).toContain('page-title');
  });
});
