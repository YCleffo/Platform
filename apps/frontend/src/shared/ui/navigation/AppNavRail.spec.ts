import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AppNavRail from './AppNavRail.vue';

function fixture(orientation: 'vertical' | 'horizontal', hoverPreview = false) {
  const wrapper = mount(AppNavRail, {
    props: { label: 'Navigation', activeKey: 'first', orientation, hoverPreview },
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
      offsetWidth: { value: 100, configurable: true },
    });
  }
  const marker = wrapper.get<HTMLElement>('.app-nav-rail__marker');
  return { wrapper, first, second, marker };
}

describe('AppNavRail', () => {
  it('repositions the marker when an individual destination resizes inside a fixed rail', async () => {
    const observe = vi.fn();
    const unobserve = vi.fn();
    const disconnect = vi.fn();
    let resized!: ResizeObserverCallback;
    vi.stubGlobal(
      'ResizeObserver',
      class {
        observe = observe;
        unobserve = unobserve;
        disconnect = disconnect;

        constructor(callback: ResizeObserverCallback) {
          resized = callback;
        }
      },
    );
    const { wrapper, first, second, marker } = fixture('horizontal');
    try {
      expect(observe.mock.calls.map(([target]) => target)).toEqual([
        wrapper.element,
        first.element,
        second.element,
      ]);
      await second.trigger('pointerover');
      expect(marker.element.style.getPropertyValue('--nav-marker-length')).toBe('64px');
      Object.defineProperty(second.element, 'offsetWidth', { value: 150 });
      resized([], {} as ResizeObserver);
      await flushPromises();
      expect(marker.element.style.getPropertyValue('--nav-marker-length')).toBe('96px');
      second.element.remove();
      await flushPromises();
      expect(unobserve).toHaveBeenCalledWith(second.element);
    } finally {
      wrapper.unmount();
      vi.unstubAllGlobals();
    }
    expect(disconnect).toHaveBeenCalledOnce();
  });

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

  it('keeps the vertical marker on the current route while previewing other links', async () => {
    const { wrapper, first, second, marker } = fixture('vertical');
    await second.trigger('pointerover');
    await second.trigger('focusin');
    await second.trigger('pointerdown', { button: 0 });
    expect(marker.classes()).not.toContain('app-nav-rail__marker--preview');
    expect(marker.classes()).not.toContain('app-nav-rail__marker--pressed');
    expect(parseFloat(marker.element.style.getPropertyValue('--nav-marker-y'))).toBeCloseTo(7.2);
    first.element.removeAttribute('aria-current');
    second.element.setAttribute('aria-current', 'page');
    await wrapper.setProps({ activeKey: 'second' });
    expect(parseFloat(marker.element.style.getPropertyValue('--nav-marker-y'))).toBeCloseTo(55.2);
    wrapper.unmount();
  });

  it('centers the slim marker and starts following the pointer within four milliseconds', async () => {
    const { wrapper, second, marker } = fixture('vertical', true);
    vi.useFakeTimers();
    try {
      await wrapper.setProps({ markerSize: 's' });
      expect(marker.classes()).toContain('app-nav-rail__marker--thin');
      expect(marker.element.style.getPropertyValue('--nav-marker-length')).toBe('20px');
      expect(marker.element.style.getPropertyValue('--nav-marker-y')).toBe('10px');
      await second.trigger('pointerover', { pointerType: 'mouse' });
      await vi.advanceTimersByTimeAsync(4);
      expect(marker.element.style.getPropertyValue('--nav-marker-y')).toBe('58px');
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('ignores brief hover, anchors the preview after a pause and returns on leave', async () => {
    const { wrapper, first, second, marker } = fixture('vertical', true);
    const nav = wrapper.get('nav');
    const y = () => parseFloat(marker.element.style.getPropertyValue('--nav-marker-y'));
    const rootStyle = document.documentElement.style;
    const previousScale = rootStyle.getPropertyValue('--ui-motion-scale');
    vi.useFakeTimers();
    try {
      await wrapper.setProps({ activeKey: 'first-rendered' });
      await second.trigger('pointerover', { clientY: 48, pointerType: 'mouse' });
      expect(y()).toBeCloseTo(7.2);
      await nav.trigger('pointerover', { clientY: 44, pointerType: 'mouse' });
      await vi.advanceTimersByTimeAsync(120);
      expect(y()).toBeCloseTo(7.2);

      await second.trigger('pointerover', { clientY: 82, pointerType: 'mouse' });
      await vi.advanceTimersToNextTimerAsync();
      expect(y()).toBeCloseTo(55.2);
      await nav.trigger('pointerover', { clientY: 44, pointerType: 'mouse' });
      expect(y()).toBeCloseTo(55.2);
      await nav.trigger('pointerleave');
      expect(y()).toBeCloseTo(7.2);

      rootStyle.setProperty('--ui-motion-scale', '0');
      await second.trigger('pointerover', { pointerType: 'touch' });
      expect(y()).toBeCloseTo(7.2);
      await second.trigger('pointerover', { pointerType: 'mouse' });
      expect(y()).toBeCloseTo(55.2);
      expect(first.attributes('aria-current')).toBe('page');
    } finally {
      rootStyle.setProperty('--ui-motion-scale', previousScale);
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('uses the mouse speed for the next glide and responds to hover and press', async () => {
    const { wrapper, first, second, marker } = fixture('vertical', true);
    const pointer = (link: typeof first, y: number, timeStamp: number) => {
      const event = new PointerEvent('pointermove', {
        bubbles: true,
        clientY: y,
        pointerType: 'mouse',
      });
      Object.defineProperty(event, 'timeStamp', { value: timeStamp });
      link.element.dispatchEvent(event);
    };
    const speed = () => parseFloat(marker.element.style.getPropertyValue('--nav-marker-speed'));
    vi.useFakeTimers();
    try {
      pointer(first, 20, 10);
      pointer(second, 62, 20);
      await second.trigger('pointerover', { pointerType: 'mouse' });
      expect(marker.classes()).toContain('app-nav-rail__marker--preview');
      await vi.advanceTimersToNextTimerAsync();
      expect(speed()).toBeGreaterThan(0.4);

      const glideSpeed = speed();
      pointer(second, 64, 32);
      expect(speed()).toBe(glideSpeed);
      await second.trigger('pointerdown', { button: 0, pointerType: 'mouse' });
      expect(marker.classes()).toContain('app-nav-rail__marker--pressed');
      await second.trigger('pointerup', { button: 0, pointerType: 'mouse' });
      expect(marker.classes()).not.toContain('app-nav-rail__marker--pressed');
      expect(marker.classes()).toContain('app-nav-rail__marker--preview');

      pointer(second, 62, 200);
      pointer(first, 43, 250);
      await first.trigger('pointerover', { pointerType: 'mouse' });
      await vi.advanceTimersToNextTimerAsync();
      expect(speed()).toBeGreaterThan(0);
      expect(speed()).toBeLessThan(glideSpeed);
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('previews the hovered link in horizontal navigation and returns to the current route', async () => {
    const { wrapper, second, marker } = fixture('horizontal');
    await second.trigger('pointerover');
    expect(marker.classes()).toContain('app-nav-rail__marker--preview');
    expect(marker.element.style.getPropertyValue('--nav-marker-x')).toBe('114px');
    await wrapper.trigger('pointerleave');
    expect(marker.classes()).not.toContain('app-nav-rail__marker--preview');
    expect(marker.element.style.getPropertyValue('--nav-marker-x')).toBe('18px');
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
