import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import AppIconButton from './AppIconButton.vue';

describe('AppIconButton', () => {
  it('renders an accessible native button with the requested size', async () => {
    const onClick = vi.fn();
    const wrapper = mount(AppIconButton, {
      props: { label: 'Close', size: 's' },
      attrs: { onClick },
    });
    const button = wrapper.get('button');
    expect(button.attributes('aria-label')).toBe('Close');
    expect(button.classes()).toContain('app-icon-button--s');
    await button.trigger('click');
    expect(onClick).toHaveBeenCalledTimes(1);
  });

  it('renders an in-app link without native button attributes', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'home', component: { template: '<div />' } },
        { path: '/notifications', name: 'notifications', component: { template: '<div />' } },
      ],
    });
    await router.push('/');
    await router.isReady();
    const wrapper = mount(AppIconButton, {
      props: { label: 'Notifications', to: { name: 'notifications' }, variant: 'secondary' },
      slots: { default: '<svg aria-hidden="true" />' },
      global: { plugins: [router] },
    });
    const link = wrapper.get('a');
    expect(link.attributes('href')).toBe('/notifications');
    expect(link.attributes('aria-label')).toBe('Notifications');
    expect(link.classes()).toContain('app-icon-button--secondary');
    expect(link.attributes('type')).toBeUndefined();
  });

  it('blocks a disabled link and avoids emitting a click', async () => {
    const onClick = vi.fn();
    const wrapper = mount(AppIconButton, {
      props: { label: 'Calendar', href: '/calendar', disabled: true },
      attrs: { onClick },
      slots: { default: '<svg aria-hidden="true" />' },
    });
    const link = wrapper.get('a');
    expect(link.attributes('aria-disabled')).toBe('true');
    expect(link.attributes('tabindex')).toBe('-1');
    await link.trigger('click');
    expect(onClick).not.toHaveBeenCalled();
  });
});
