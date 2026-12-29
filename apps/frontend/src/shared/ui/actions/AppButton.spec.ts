import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import AppButton from './AppButton.vue';

describe('AppButton', () => {
  it('expands the same icon action with its translated accessible name', async () => {
    const wrapper = mount(AppButton, { props: { icon: 'restart', label: 'Refresh' } });
    expect(wrapper.classes()).toContain('app-button--icon');
    expect(wrapper.attributes('aria-label')).toBe('Refresh');
    expect(wrapper.text()).toBe('');
    await wrapper.setProps({ showLabel: true });
    expect(wrapper.classes()).not.toContain('app-button--icon');
    expect(wrapper.find('.app-button__leading').exists()).toBe(true);
    expect(wrapper.attributes('aria-label')).toBe('Refresh');
    expect(wrapper.text()).toBe('Refresh');
  });

  it('exposes a loading state that disables the control', () => {
    const wrapper = mount(AppButton, {
      props: { loading: true },
      slots: { default: 'Save' },
    });

    const button = wrapper.get('button');
    expect(button.attributes('disabled')).toBeDefined();
    expect(button.attributes('aria-busy')).toBe('true');
    expect(wrapper.text()).toContain('Save');
  });

  it('is clickable when idle', async () => {
    const onClick = vi.fn();
    const wrapper = mount(AppButton, {
      attrs: { onClick },
      slots: { default: 'Save' },
    });
    const button = wrapper.get('button');
    expect(button.attributes('disabled')).toBeUndefined();
    expect(button.attributes('aria-busy')).toBeUndefined();

    await button.trigger('click');
    expect(onClick).toHaveBeenCalledTimes(1);
  });

  it('accepts a native click in the same millisecond that a retry button appears', () => {
    const clock = vi.spyOn(Date, 'now').mockReturnValue(Date.now());
    try {
      const onClick = vi.fn();
      const wrapper = mount(AppButton, { attrs: { onClick }, slots: { default: 'Retry' } });
      wrapper.get('button').element.click();
      expect(onClick).toHaveBeenCalledTimes(1);
      wrapper.unmount();
    } finally {
      clock.mockRestore();
    }
  });

  it('renders the selected variant and size classes', () => {
    const wrapper = mount(AppButton, { props: { variant: 'danger', size: 'l' } });
    const classes = wrapper.get('button').classes();
    expect(classes).toContain('app-button--danger');
    expect(classes).toContain('app-button--l');
  });

  it('keeps reduced touch spacing opt-in for small buttons', async () => {
    const wrapper = mount(AppButton, { props: { size: 's' } });
    expect(wrapper.classes()).not.toContain('app-button--compact-touch');
    await wrapper.setProps({ touchTarget: 'compact' });
    expect(wrapper.classes()).toContain('app-button--compact-touch');
  });

  it('renders a link with the shared button appearance and preserves its href', () => {
    const wrapper = mount(AppButton, {
      props: { href: '/catalog', variant: 'soft', size: 'xs' },
      slots: { default: 'Catalog' },
    });
    const link = wrapper.get('a');
    expect(link.attributes('href')).toBe('/catalog');
    expect(link.classes()).toContain('app-button');
    expect(link.classes()).toContain('app-button--soft');
    expect(link.classes()).toContain('app-button--xs');
    expect(link.attributes('type')).toBeUndefined();
  });

  it('blocks a disabled link without native disabled attributes', async () => {
    const onClick = vi.fn();
    const wrapper = mount(AppButton, {
      props: { href: '/catalog', disabled: true },
      attrs: { onClick },
    });
    const link = wrapper.get('a');
    expect(link.attributes('aria-disabled')).toBe('true');
    expect(link.attributes('tabindex')).toBe('-1');
    expect(link.attributes('disabled')).toBeUndefined();
    expect(link.attributes('role')).toBe('link');
    expect(link.attributes('href')).toBeUndefined();
    await link.trigger('click');
    const auxiliary = new MouseEvent('auxclick', { bubbles: true, cancelable: true, button: 1 });
    link.element.dispatchEvent(auxiliary);
    expect(auxiliary.defaultPrevented).toBe(true);
    expect(onClick).not.toHaveBeenCalled();
  });

  it('renders a router link for typed in-app navigation', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'home', component: { template: '<div />' } },
        { path: '/plans', name: 'plans', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();
    const wrapper = mount(AppButton, {
      props: { to: { name: 'plans' } },
      slots: { default: 'Plans' },
      global: { plugins: [router] },
    });
    const link = wrapper.get('a');
    expect(link.attributes('href')).toBe('/plans');
    expect(link.classes()).toContain('app-button--primary');
    await wrapper.setProps({ loading: true });
    expect(wrapper.get('a').attributes('href')).toBeUndefined();
    expect(wrapper.get('a').attributes('aria-disabled')).toBe('true');
    await wrapper.setProps({ loading: false });
    expect(wrapper.get('a').attributes('href')).toBe('/plans');
  });

  it('keeps an accessible name when rendering a compact action', () => {
    const wrapper = mount(AppButton, {
      props: { icon: 'download', label: 'Download', loading: true },
    });
    const button = wrapper.get('button');
    expect(button.attributes('aria-label')).toBe('Download');
    expect(button.attributes('aria-busy')).toBe('true');
    expect(button.get('.app-button__content svg').attributes('aria-hidden')).toBe('true');
    expect(button.text()).toBe('');
  });
});
