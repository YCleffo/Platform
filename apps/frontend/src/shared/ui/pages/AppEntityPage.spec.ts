import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppEntityPage from './AppEntityPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppEntityPage', () => {
  it('keeps the route heading and toolbar in place when the selected view changes', async () => {
    const wrapper = mount(AppEntityPage, {
      props: {
        title: 'Language group',
        tabs: [{ value: 'people', label: 'People' }, { value: 'history', label: 'History' }],
        activeTab: 'people',
      },
      slots: { toolbar: '<button>Search people</button>', default: '<p>Group data</p>' },
      global: { plugins: [i18n] },
    });
    const heading = wrapper.get('h1').element;
    const toolbar = wrapper.get('.app-page__toolbar').element;
    await wrapper.get('[data-tab-value="history"]').trigger('click');
    expect(wrapper.emitted('update:active-tab')).toEqual([['history']]);
    await wrapper.setProps({ activeTab: 'history' });
    expect(wrapper.get('h1').element).toBe(heading);
    expect(wrapper.get('.app-page__toolbar').element).toBe(toolbar);
    expect(wrapper.get('[data-tab-value="history"]').attributes('aria-selected')).toBe('true');
    await wrapper.setProps({ accessDenied: true });
    expect(wrapper.find('.app-page__toolbar').exists()).toBe(false);
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Group data');
  });
});
