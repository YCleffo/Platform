import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clearToasts, useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import AppToast from './AppToast.vue';

beforeEach(() => {
  clearToasts();
});
afterEach(() => {
  clearToasts();
  vi.useRealTimers();
});

describe('AppToast', () => {
  it('renders a toast and dismisses it manually', async () => {
    const { show } = useToast();
    show('Saved', 'success', 0);

    const wrapper = mount(AppToast, { attachTo: document.body, global: { plugins: [i18n] } });
    try {
      await nextTick();
      expect(document.body.textContent).toContain('Saved');

      const dismiss = document.querySelector<HTMLButtonElement>(
        'button[aria-label="Dismiss notification"]',
      );
      expect(dismiss).not.toBeNull();
      dismiss?.click();
      await nextTick();
      expect(document.body.textContent).not.toContain('Saved');
    } finally {
      wrapper.unmount();
    }
  });

  it('caps the queue and clears on demand', () => {
    const { show, toasts } = useToast();
    for (let index = 0; index < 6; index += 1) {
      show(`Toast ${index}`, 'info', 0);
    }
    expect(toasts.value.length).toBeLessThanOrEqual(4);
    clearToasts();
    expect(toasts.value).toHaveLength(0);
  });

  it('updates an existing notification without resetting its timeout', () => {
    vi.useFakeTimers();
    const { show, update, toasts } = useToast();
    const id = show('Recording', 'accent', 1000);
    vi.advanceTimersByTime(600);
    expect(update(id, { message: 'Already assigned', kind: 'error' })).toBe(true);
    expect(toasts.value).toEqual([{ id, message: 'Already assigned', kind: 'error' }]);
    vi.advanceTimersByTime(400);
    expect(toasts.value).toHaveLength(0);
    expect(update(id, { message: 'Late update', kind: 'info' })).toBe(false);
  });

  it('keeps undo separate from dismiss and consumes it only once', async () => {
    const { show, takeAction } = useToast();
    const undo = vi.fn();
    const wrapper = mount(AppToast, { global: { plugins: [i18n], stubs: { Teleport: true } } });
    show('Moved to Trash', 'success', 10_000, { label: 'Undo', run: undo });
    await nextTick();
    const buttons = wrapper.findAll('button');
    expect(buttons).toHaveLength(2);
    expect(buttons[0]?.text()).toBe('Undo');
    await buttons[1]?.trigger('click');
    expect(wrapper.find('button').exists()).toBe(false);
    expect(undo).not.toHaveBeenCalled();

    const id = show('Moved to Trash', 'success', 10_000, { label: 'Undo', run: undo });
    await nextTick();
    await wrapper.get('button').trigger('click');
    await takeAction(id);
    expect(undo).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('expires after ten seconds without invoking the action', async () => {
    vi.useFakeTimers();
    const { show, takeAction, toasts } = useToast();
    const undo = vi.fn();
    const id = show('Moved to Trash', 'success', 10_000, { label: 'Undo', run: undo });
    vi.advanceTimersByTime(9_999);
    expect(toasts.value).toHaveLength(1);
    vi.advanceTimersByTime(1);
    expect(toasts.value).toHaveLength(0);
    await takeAction(id);
    expect(undo).not.toHaveBeenCalled();
  });
});
