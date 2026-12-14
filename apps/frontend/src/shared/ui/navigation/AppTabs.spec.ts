import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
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
  it('waits for navigation guards before capturing the outgoing tab', async () => {
    const component = { template: '<div />' };
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component },
        { path: '/other', component },
      ],
    });
    await router.push('/');
    const decisions: ((allow: boolean) => void)[] = [];
    router.beforeEach(() => new Promise<boolean>((resolve) => decisions.push(resolve)));
    const original = Object.getOwnPropertyDescriptor(document, 'startViewTransition');
    const capture = vi.fn((update: () => Promise<void>) => ({ ready: update() }));
    Object.defineProperty(document, 'startViewTransition', { configurable: true, value: capture });
    const wrapper = mount(AppTabs, {
      props: {
        label: 'Profile',
        modelValue: 'current',
        items: [
          { label: 'Current', value: 'current', to: '/' },
          { label: 'Other', value: 'other', to: '/other' },
        ],
      },
      global: { plugins: [router] },
    });
    try {
      const next = wrapper.get('a[href="/other"]');
      await next.trigger('click');
      await flushPromises();
      expect(capture).not.toHaveBeenCalled();
      decisions.shift()!(false);
      await flushPromises();
      expect(router.currentRoute.value.path).toBe('/');
      await next.trigger('click');
      await flushPromises();
      expect(capture).not.toHaveBeenCalled();
      decisions.shift()!(true);
      await flushPromises();
      expect(capture).toHaveBeenCalledTimes(1);
      expect(router.currentRoute.value.path).toBe('/other');
    } finally {
      wrapper.unmount();
      if (original) Object.defineProperty(document, 'startViewTransition', original);
      else Reflect.deleteProperty(document, 'startViewTransition');
    }
  });
  it('only applies the latest choice if the previous snapshot is still pending', async () => {
    const original = Object.getOwnPropertyDescriptor(document, 'startViewTransition');
    const updates: (() => Promise<void>)[] = [];
    Object.defineProperty(document, 'startViewTransition', {
      configurable: true,
      value: (update: () => Promise<void>) => {
        updates.push(update);
        return { ready: Promise.resolve() };
      },
    });
    const wrapper = mountTabs();
    try {
      const tabs = wrapper.findAll('[role="tab"]');
      await tabs[1]!.trigger('click');
      await tabs[0]!.trigger('click');
      await updates[0]!();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      await tabs[1]!.trigger('click');
      await tabs[3]!.trigger('click');
      await updates[1]!();
      await updates[2]!();
      expect(wrapper.emitted('update:modelValue')).toEqual([['groups']]);
    } finally {
      wrapper.unmount();
      if (original) Object.defineProperty(document, 'startViewTransition', original);
      else Reflect.deleteProperty(document, 'startViewTransition');
    }
  });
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

  it('snaps to and selects enabled local tabs while dragging', async () => {
    const wrapper = mountTabs();
    const track = wrapper.get<HTMLElement>('.app-tabs__track');
    const scroll = wrapper.get<HTMLElement>('.app-tabs__scroll');
    const tabs = wrapper.findAll<HTMLElement>('[role="tab"]');
    const bounds = new DOMRect(0, 0, 400, 40);
    vi.spyOn(track.element, 'getBoundingClientRect').mockReturnValue(bounds);
    vi.spyOn(scroll.element, 'getBoundingClientRect').mockReturnValue(bounds);
    tabs.forEach(({ element }, index) => {
      vi.spyOn(element, 'getBoundingClientRect').mockReturnValue(
        new DOMRect(index * 100, 0, 100, 40),
      );
    });
    const pointer = { pointerId: 1, pointerType: 'mouse', isPrimary: true, clientY: 20 };
    try {
      await tabs[0]!.trigger('pointerdown', { ...pointer, clientX: 50 });
      await track.trigger('pointermove', { ...pointer, clientX: 142 });
      expect(wrapper.get('.app-tabs__indicator').attributes('style')).toContain('--tab-x: 100px');
      expect(wrapper.emitted('update:modelValue')).toEqual([['unread']]);
      await wrapper.setProps({ modelValue: 'unread' });
      await tabs[0]!.trigger('lostpointercapture', pointer);
      await track.trigger('pointermove', { ...pointer, clientX: 165 });
      await track.trigger('pointermove', { ...pointer, clientX: 250 });
      expect(wrapper.emitted('update:modelValue')).toEqual([['unread']]);
      await track.trigger('pointermove', { ...pointer, clientX: 330 });
      expect(wrapper.get('.app-tabs__indicator').attributes('style')).toContain('--tab-x: 300px');
      expect(wrapper.emitted('update:modelValue')).toEqual([['unread'], ['groups']]);
      await wrapper.setProps({ modelValue: 'groups' });
      await track.trigger('pointerup', { ...pointer, clientX: 350 });
      expect(wrapper.emitted('update:modelValue')).toEqual([['unread'], ['groups']]);
      expect(document.activeElement).toBe(tabs[3]!.element);
    } finally {
      wrapper.unmount();
    }
  });

  it('moves selection with arrow, Home and End keys while skipping disabled tabs', async () => {
    const wrapper = mountTabs();
    const list = wrapper.get('[role="tablist"]');
    const tabs = list.findAll<HTMLButtonElement>('[role="tab"]');
    tabs[0]!.element.focus();

    await tabs[0]!.trigger('keydown', { key: 'ArrowRight' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['unread']);
    expect(document.activeElement).toBe(tabs[1]!.element);

    await tabs[1]!.trigger('keydown', { key: 'ArrowRight' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['groups']);

    await wrapper.setProps({ modelValue: 'groups' });
    await tabs[3]!.trigger('keydown', { key: 'Home' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['all']);
    expect(document.activeElement).toBe(tabs[0]!.element);
    await wrapper.setProps({ modelValue: 'all' });
    await tabs[0]!.trigger('keydown', { key: 'End' });
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['groups']);
    expect(document.activeElement).toBe(tabs[3]!.element);
    wrapper.unmount();
  });

  it('reveals a keyboard-selected tab within the strip without scrolling the enclosing page', async () => {
    const wrapper = mountTabs();
    const scroll = wrapper.get<HTMLElement>('.app-tabs__scroll').element;
    const last = wrapper.get<HTMLButtonElement>('[data-tab-value="groups"]');
    Object.defineProperties(scroll, { scrollWidth: { value: 300 }, clientWidth: { value: 100 } });
    vi.spyOn(scroll, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 100, 40));
    vi.spyOn(last.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(200, 0, 100, 40));
    const focus = vi.spyOn(last.element, 'focus');
    try {
      await wrapper.get('[data-tab-value="all"]').trigger('keydown', { key: 'End' });
      expect(wrapper.emitted('update:modelValue')).toEqual([['groups']]);
      expect(focus).toHaveBeenCalledWith({ preventScroll: true });
      expect(scroll.scrollLeft).toBe(200);
    } finally {
      wrapper.unmount();
    }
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
          { value: 'locked', label: 'Locked', to: { name: 'plans' }, disabled: true },
        ],
      },
      global: { plugins: [router] },
    });
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
    expect(wrapper.get('nav').attributes('aria-label')).toBe('Sections');
    const links = wrapper.findAll('a');
    expect(links).toHaveLength(2);
    expect(wrapper.get('[role="link"][aria-disabled="true"]').attributes('href')).toBeUndefined();
    expect(links[0]!.attributes('aria-current')).toBe('page');
    expect(links[0]!.attributes('aria-selected')).toBeUndefined();
    const navigation = new Promise<void>((resolve) => {
      const remove = router.afterEach(() => {
        remove();
        resolve();
      });
    });
    await links[1]!.trigger('click');
    await navigation;
    expect(router.currentRoute.value.path).toBe('/plans');
    await wrapper.setProps({ modelValue: 'plans' });
    expect(links[1]!.attributes('aria-current')).toBe('page');
    expect(wrapper.emitted('update:modelValue')).toBeUndefined();
  });

  it('supports a single-row scrollable variant for narrow layouts', () => {
    const wrapper = mount(AppTabs, {
      props: { modelValue: 'all', items, label: 'Sections', scrollable: true },
    });
    expect(wrapper.get('[role="tablist"]').classes()).toContain('app-tabs--scrollable');
  });

  it('associates local panels and exposes only the selected content', async () => {
    const wrapper = mount(AppTabs, {
      props: { modelValue: 'all', items, label: 'Sections' },
      slots: { panel: ({ value }) => `${value} content` },
    });
    const all = wrapper.get('[role="tab"][aria-selected="true"]');
    expect(all.attributes('aria-current')).toBeUndefined();
    const panel = wrapper.get(`[id="${all.attributes('aria-controls')}"]`);
    expect(panel.attributes('role')).toBe('tabpanel');
    expect(panel.attributes('aria-labelledby')).toBe(all.attributes('id'));
    expect(panel.text()).toBe('all content');
    await wrapper.setProps({ modelValue: 'unread' });
    expect(panel.attributes('hidden')).toBeDefined();
    expect(wrapper.get('[role="tabpanel"]:not([hidden])').text()).toBe('unread content');
  });
});
