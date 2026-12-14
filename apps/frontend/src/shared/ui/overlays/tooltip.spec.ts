import { mount } from '@vue/test-utils';
import { nextTick, h, withDirectives } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { vTooltip } from './tooltip';

describe('shared tooltip', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    document.documentElement.style.setProperty('--tooltip-open-delay', '100ms');
    document.documentElement.style.setProperty('--tooltip-long-open-delay', '500ms');
  });

  afterEach(() => {
    document.documentElement.style.removeProperty('--tooltip-open-delay');
    document.documentElement.style.removeProperty('--tooltip-long-open-delay');
    vi.useRealTimers();
  });

  it('measures the nested label for overflow on hover, keyboard focus and resize', async () => {
    const boxes = vi
      .spyOn(HTMLElement.prototype, 'getBoundingClientRect')
      .mockReturnValue(new DOMRect(8, 80, 200, 44));
    const name = 'A lengthy destination';
    const wrapper = mount(
      {
        render: () =>
          withDirectives(
            h('a', { 'aria-label': name, href: '/test' }, [
              h('span', { 'data-tooltip-label': '' }, name),
            ]),
            [[vTooltip, true, undefined, { right: true, overflow: true }]],
          ),
      },
      { attachTo: document.body },
    );
    const link = wrapper.get('a').element;
    const label = wrapper.get('span').element;
    const matches = link.matches.bind(link);
    vi.spyOn(link, 'matches').mockImplementation(
      (selector) => selector === ':focus-visible' || matches(selector),
    );
    let width = 160;
    Object.defineProperties(label, {
      clientWidth: { get: () => width },
      scrollWidth: { value: 160 },
    });
    const tooltip = () => document.querySelector('[role="tooltip"]');
    try {
      await wrapper.trigger('pointerenter');
      await vi.advanceTimersByTimeAsync(100);
      expect(tooltip()).toBeNull();
      await wrapper.trigger('pointerleave');
      width = 110;
      await wrapper.trigger('pointerenter');
      await vi.advanceTimersByTimeAsync(100);
      expect(tooltip()?.textContent).toBe(name);
      width = 160;
      window.dispatchEvent(new Event('resize'));
      await new Promise(requestAnimationFrame);
      expect(tooltip()).toBeNull();
      await wrapper.trigger('pointerleave');
      width = 0;
      link.focus();
      expect(tooltip()?.textContent).toBe(name);
      expect(link.hasAttribute('aria-describedby')).toBe(false);
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      expect(tooltip()).toBeNull();
      expect(document.activeElement).toBe(link);
    } finally {
      wrapper.unmount();
      boxes.mockRestore();
    }
  });

  it('places a tooltip beyond sticky navigation and dismisses it when the pointer leaves the trigger', async () => {
    const header = document.createElement('header');
    header.dataset.overlayOccluder = '';
    header.style.position = 'sticky';
    document.body.append(header);
    vi.spyOn(header, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 800, 54));
    const boxes = vi
      .spyOn(HTMLElement.prototype, 'getBoundingClientRect')
      .mockImplementation(function (this: HTMLElement) {
        return this.matches('[role="tooltip"]')
          ? new DOMRect(parseFloat(this.style.left) || 0, parseFloat(this.style.top) || 0, 180, 34)
          : new DOMRect(110, 66, 42, 42);
      });
    const wrapper = mount(
      {
        render: () => withDirectives(h('button', 'Color'), [[vTooltip, 'Change accent color']]),
      },
      { attachTo: document.body },
    );
    try {
      await wrapper.trigger('pointerenter');
      await vi.advanceTimersByTimeAsync(99);
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
      await vi.advanceTimersByTimeAsync(1);
      const tooltip = document.querySelector<HTMLElement>('[role="tooltip"]');
      expect(tooltip?.style.top).toBe('116px');
      await wrapper.trigger('pointerleave', { clientX: 115, clientY: 112, pointerType: 'mouse' });
      document.dispatchEvent(
        new PointerEvent('pointermove', { clientX: 120, clientY: 133, pointerType: 'mouse' }),
      );
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
      await wrapper.trigger('pointerenter');
      await vi.advanceTimersByTimeAsync(100);
      expect(document.querySelector('[role="tooltip"]')).not.toBeNull();
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      await nextTick();
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
    } finally {
      boxes.mockRestore();
      wrapper.unmount();
      header.remove();
    }
  });

  it('exposes keyboard descriptions without removing other described-by references', async () => {
    const boxes = vi
      .spyOn(HTMLElement.prototype, 'getBoundingClientRect')
      .mockReturnValue(new DOMRect(40, 52, 80, 40));
    const wrapper = mount(
      {
        render: () =>
          withDirectives(h('button', { 'aria-describedby': 'existing-hint' }, 'Label'), [
            [vTooltip, 'A different description'],
          ]),
      },
      { attachTo: document.body },
    );
    const button = wrapper.get('button').element;
    const matches = button.matches.bind(button);
    vi.spyOn(button, 'matches').mockImplementation(
      (selector) => selector === ':focus-visible' || matches(selector),
    );
    try {
      button.focus();
      const tooltip = document.querySelector('[role="tooltip"]');
      expect(tooltip?.textContent).toBe('A different description');
      expect(button.getAttribute('aria-describedby')).toBe(`existing-hint ${tooltip?.id}`);
      await wrapper.trigger('pointerleave');
      expect(document.querySelector('[role="tooltip"]')).toBe(tooltip);
      button.blur();
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
      expect(button.getAttribute('aria-describedby')).toBe('existing-hint');
    } finally {
      wrapper.unmount();
      boxes.mockRestore();
    }
  });

  it('cancels a delayed tooltip on Escape before it appears', async () => {
    const wrapper = mount(
      {
        render: () =>
          withDirectives(h('button', 'Label'), [
            [vTooltip, 'Description', undefined, { delayed: true }],
          ]),
      },
      { attachTo: document.body },
    );
    try {
      await wrapper.trigger('pointerenter');
      expect(vi.getTimerCount()).toBeGreaterThan(0);
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      expect(vi.getTimerCount()).toBe(0);
      await vi.runAllTimersAsync();
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });
});
