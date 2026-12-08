import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import AppTabs, { type AppTabItem } from './AppTabs.vue';

const items: AppTabItem[] = [
  { value: 'all', label: 'All' },
  { value: 'unread', label: 'Unread' },
  { value: 'archived', label: 'Archived', disabled: true },
  { value: 'groups', label: 'Groups' },
];

function mountTabs(modelValue = 'all') {
  return mount(AppTabs, {
    props: { modelValue, items, label: 'Sections' },
    attachTo: document.body,
  });
}

describe('AppTabs', () => {
  it('renders a labelled tablist with roving tabindex and selected state', () => {
    const list = mountTabs().get('[role="tablist"]');
    expect(list.attributes('aria-label')).toBe('Sections');
    const tabs = list.findAll('[role="tab"]');
    expect(tabs.map((tab) => tab.attributes('aria-selected'))).toEqual([
      'true',
      'false',
      'false',
      'false',
    ]);
    expect(tabs.map((tab) => tab.attributes('tabindex'))).toEqual(['0', '-1', '-1', '-1']);
  });

  it('emits the clicked value and ignores selection of the active tab', async () => {
    const wrapper = mountTabs();
    const list = wrapper.get('[role="tablist"]');
    await list.findAll('[role="tab"]')[1]!.trigger('click');
    expect(wrapper.emitted('update:modelValue')).toEqual([['unread']]);
    await list.findAll('[role="tab"]')[0]!.trigger('click');
    expect(wrapper.emitted('update:modelValue')).toHaveLength(1);
  });

  it('moves selection with arrow, Home and End keys while skipping disabled tabs', async () => {
    const wrapper = mountTabs();
    const list = wrapper.get('[role="tablist"]');
    const tabs = list.findAll<HTMLButtonElement>('[role="tab"]');
    tabs[0]!.element.focus();

    await list.trigger('keydown', { key: 'ArrowRight' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['unread']);

    await list.trigger('keydown', { key: 'End' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['groups']);

    await list.trigger('keydown', { key: 'Home' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['all']);
  });

  it('renders route destinations as labelled navigation links without a parallel value', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'home', component: { template: '<div />' } },
        { path: '/plans', name: 'plans', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();
    const wrapper = mount(AppTabs, {
      props: {
        modelValue: 'home',
        label: 'Sections',
        items: [
          { value: 'home', label: 'Home', to: { name: 'home' } },
          { value: 'plans', label: 'Plans', to: { name: 'plans' } },
        ],
      },
      global: { plugins: [router] },
    });
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
    expect(wrapper.element.tagName).toBe('NAV');
    expect(wrapper.attributes('aria-label')).toBe('Sections');
    const links = wrapper.findAll('a');
    expect(links).toHaveLength(2);
    expect(links[0]!.attributes('aria-current')).toBe('page');
    expect(links[0]!.attributes('aria-selected')).toBeUndefined();
    await links[1]!.trigger('click');
    expect(wrapper.emitted('update:modelValue')).toBeUndefined();
  });

  it('supports a single-row scrollable variant for narrow layouts', () => {
    const wrapper = mount(AppTabs, {
      props: { modelValue: 'all', items, label: 'Sections', scrollable: true },
    });
    expect(wrapper.classes()).toContain('app-tabs--scrollable');
  });
});
