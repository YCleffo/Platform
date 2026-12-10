import { mount } from '@vue/test-utils';
import { nextTick, h, withDirectives } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { vTooltip } from './tooltip';

describe('shared tooltip', () => {
  it('places a tooltip below its trigger without covering the sticky navigation', async () => {
    const header = document.createElement('header');
    header.dataset.overlayOccluder = '';
    header.style.position = 'sticky';
    document.body.append(header);
    vi.spyOn(header, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 800, 54));
    const boxes = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(
      function (this: HTMLElement) {
        return this.matches('[role="tooltip"]')
          ? new DOMRect(0, 0, 180, 34)
          : new DOMRect(110, 66, 42, 42);
      },
    );
    const wrapper = mount({
      render: () => withDirectives(h('button', 'Color'), [[vTooltip, 'Change accent color']]),
    }, { attachTo: document.body });
    try {
      await wrapper.trigger('pointerenter');
      const tooltip = document.querySelector<HTMLElement>('[role="tooltip"]');
      expect(tooltip?.style.top).toBe('116px');
      expect(tooltip?.dataset.below).toBe('true');
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      await nextTick();
      expect(document.querySelector('[role="tooltip"]')).toBeNull();
    } finally {
      boxes.mockRestore();
      wrapper.unmount();
      header.remove();
    }
  });
});
