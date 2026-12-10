import { afterEach, describe, expect, it } from 'vitest';
import { registerOverlay } from '@/shared/ui/overlays/overlayStack';
import { lockScroll, resetScrollLock, unlockScroll } from './useScrollLock';

describe('dialog scroll lock', () => {
  afterEach(() => {
    resetScrollLock();
    document.querySelector('[data-app-scroll]')?.remove();
  });

  it('keeps both scrollports fixed until the last overlay closes', () => {
    const viewport = document.createElement('main');
    const panel = document.createElement('section');
    viewport.dataset.appScroll = '';
    panel.dataset.appScrollPanel = '';
    viewport.append(panel);
    document.body.append(viewport);
    for (const element of [viewport, panel]) {
      Object.defineProperties(element, {
        clientHeight: { value: 200 },
        scrollHeight: { value: 700 },
      });
      element.scrollTop = 100;
    }

    lockScroll();
    lockScroll();
    unlockScroll();
    for (const element of [viewport, panel]) {
      expect(element.hasAttribute('data-app-scroll-locked')).toBe(true);
      element.scrollTop = 130;
      element.dispatchEvent(new Event('scroll'));
      expect(element.scrollTop).toBe(100);
    }

    unlockScroll();
    for (const element of [viewport, panel]) {
      expect(element.hasAttribute('data-app-scroll-locked')).toBe(false);
      element.scrollTop = 130;
      element.dispatchEvent(new Event('scroll'));
      expect(element.scrollTop).toBe(130);
    }
  });

  it('cancels wheel input on the backdrop without blocking the dialog', () => {
    const backdrop = document.createElement('div');
    const dialog = document.createElement('section');
    backdrop.append(dialog);
    document.body.append(backdrop);
    const release = registerOverlay({
      kind: 'modal',
      content: () => dialog,
      outside: () => {},
      escape: () => {},
    });
    const canScroll = (target: HTMLElement) =>
      target.dispatchEvent(new WheelEvent('wheel', { bubbles: true, cancelable: true }));
    try {
      lockScroll();
      expect(canScroll(backdrop)).toBe(false);
      expect(canScroll(dialog)).toBe(true);
      unlockScroll();
      expect(canScroll(backdrop)).toBe(true);
    } finally {
      release();
      backdrop.remove();
    }
  });
});
