import { mount } from '@vue/test-utils';
import { h } from 'vue';
import { describe, expect, it } from 'vitest';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppEntityPage from './AppEntityPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppEntityPage', () => {
  it('uses the same back control for a locally opened record and hides its data on terminal errors', async () => {
    const wrapper = mount(AppEntityPage, {
      props: {
        title: 'Module details',
        backAction: true,
        backLabel: 'All modules',
        metadata: [{ label: 'Module code', value: 'education' }],
      },
      slots: { default: '<p>Record content</p>' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('[data-page-back]').text()).toBe('All modules');
    await wrapper.get('[data-page-back]').trigger('click');
    expect(wrapper.emitted('back')).toEqual([[]]);
    await wrapper.setProps({ backDisabled: true });
    expect(wrapper.get('[data-page-back]').attributes('disabled')).toBeDefined();
    await wrapper.setProps({ backDisabled: false, accessDenied: true });
    expect(wrapper.text()).not.toContain('Record content');
    expect(wrapper.text()).not.toContain('education');
    expect(wrapper.find('[data-page-back]').exists()).toBe(true);
  });

  it('renders embedded entity details with semantic sections and custom metadata values', () => {
    const wrapper = mount(AppEntityPage, {
      props: {
        title: 'Workstation',
        headingLevel: 3,
        metadataTitle: 'Properties',
        metadata: [{ key: 'state', label: 'State', value: 'Ready' }],
      },
      slots: { 'metadata-value': ({ value }: { value: unknown }) => h('strong', String(value)) },
      global: { plugins: [i18n] },
    });
    expect(wrapper.classes()).toContain('app-page-content');
    expect(wrapper.get('h3').text()).toBe('Workstation');
    expect(wrapper.get('h4').text()).toBe('Properties');
    expect(wrapper.get('dd strong').text()).toBe('Ready');
  });

  it('keeps the route heading and toolbar in place when the selected view changes', async () => {
    const wrapper = mount(AppEntityPage, {
      props: {
        title: 'Language group',
        tabs: [
          { value: 'people', label: 'People' },
          { value: 'history', label: 'History' },
        ],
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
