import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AppNavRail from './AppNavRail.vue';

function fixture(orientation: 'vertical' | 'horizontal') {
  const wrapper = mount(AppNavRail, {
    props: { label: 'Navigation', activeKey: 'first', orientation },
    slots: {
      default: '<a href="/first" aria-current="page">First</a><a href="/second">Second</a>',
    },
  });
  const first = wrapper.get('a[href="/first"]');
  const second = wrapper.get('a[href="/second"]');
  for (const [link, top, left] of [
    [first, 0, 0],
    [second, 48, 96],
  ] as const) {
    Object.defineProperties(link.element, {
      offsetTop: { value: top },
      offsetLeft: { value: left },
      offsetHeight: { value: 40 },
      offsetWidth: { value: 100 },
    });
  }
  const marker = wrapper.get<HTMLElement>('.app-nav-rail__marker');
  return { wrapper, first, second, marker };
}

describe('AppNavRail', () => {
  it('hides the marker when only one link is left, including after a slot update', async () => {
    const { wrapper, first, second, marker } = fixture('horizontal');
    await second.trigger('pointerover');
    expect(marker.attributes('hidden')).toBeUndefined();
    second.element.remove();
    await flushPromises();
    await first.trigger('pointerover');
    expect(marker.attributes('hidden')).toBeDefined();
    expect(first.attributes('aria-current')).toBe('page');
    wrapper.unmount();
  });

  it('previews the hovered row and returns to the current route', async () => {
    const { wrapper, second, marker } = fixture('vertical');
    await second.trigger('pointerover');
    expect(marker.classes()).toContain('app-nav-rail__marker--preview');
    expect(parseFloat(marker.element.style.getPropertyValue('--nav-marker-y'))).toBeCloseTo(55.2);
    await wrapper.trigger('pointerleave');
    expect(marker.classes()).not.toContain('app-nav-rail__marker--preview');
    expect(parseFloat(marker.element.style.getPropertyValue('--nav-marker-y'))).toBeCloseTo(7.2);
    wrapper.unmount();
  });

  it('tracks a horizontal route change even when the link is on the next line', async () => {
    const { wrapper, first, second, marker } = fixture('horizontal');
    first.element.removeAttribute('aria-current');
    second.element.setAttribute('aria-current', 'page');
    await wrapper.setProps({ activeKey: 'second' });
    expect(marker.element.style.getPropertyValue('--nav-marker-x')).toBe('114px');
    expect(marker.element.style.getPropertyValue('--nav-marker-y')).toBe('88px');
    expect(marker.element.style.getPropertyValue('--nav-marker-length')).toBe('64px');
    wrapper.unmount();
  });
});
