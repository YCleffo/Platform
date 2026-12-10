import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import AppDialog from './AppDialog.vue';
import { i18n } from '@/shared/i18n';

const global = { plugins: [i18n] };

async function flush(): Promise<void> {
  await nextTick();
  await new Promise((resolve) => setTimeout(resolve, 0));
}

function pressEscape(): void {
  document.activeElement!.dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
  );
}

describe('AppDialog', () => {
  it('locks scroll, traps focus, closes on Escape and restores focus', async () => {
    const trigger = document.createElement('button');
    trigger.textContent = 'open';
    document.body.appendChild(trigger);
    trigger.focus();

    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Dialog' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const dialog = document.querySelector('[role="dialog"]');
      expect(dialog).not.toBeNull();
      expect(dialog?.getAttribute('aria-modal')).toBe('true');
      expect(dialog?.contains(document.activeElement)).toBe(true);
      expect(document.body.style.overflow).toBe('hidden');

      const focused = document.activeElement!;
      focused.addEventListener('keydown', (event) => event.preventDefault(), { once: true });
      pressEscape();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      pressEscape();
      await flush();
      expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([false]);

      await wrapper.setProps({ modelValue: false });
      await flush();
      expect(document.body.style.overflow).toBe('');
      expect(document.activeElement).toBe(trigger);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not dismiss or block a scripted download started by a dialog action', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Download' },
      attachTo: document.body,
      global,
    });
    const link = document.createElement('a');
    link.download = 'response.json';
    document.body.appendChild(link);
    try {
      await flush();
      const click = new MouseEvent('click', { bubbles: true, cancelable: true });
      link.dispatchEvent(click);
      expect(click.defaultPrevented).toBe(false);
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    } finally {
      link.remove();
      wrapper.unmount();
    }
  });

  it('ignores Escape and backdrop when persistent', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Busy', persistent: true },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      pressEscape();
      await flush();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('handles Escape only in the topmost dialog and restores the underlying focus', async () => {
    const outer = mount(AppDialog, {
      props: { modelValue: true, title: 'Outer' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const previousFocus = document.activeElement;
      const inner = mount(AppDialog, {
        props: { modelValue: true, title: 'Inner' },
        attachTo: document.body,
        global,
      });
      try {
        await flush();
        pressEscape();
        await flush();
        expect(inner.emitted('update:modelValue')).toEqual([[false]]);
        expect(outer.emitted('update:modelValue')).toBeUndefined();
        await inner.setProps({ modelValue: false });
        await flush();
        expect(document.activeElement).toBe(previousFocus);
      } finally {
        inner.unmount();
      }
    } finally {
      outer.unmount();
    }
  });

  it('asks before discarding an important editor and keeps the draft when the top layer is dismissed', async () => {
    const wrapper = mount(
      defineComponent({
        setup() {
          const open = ref(true);
          const text = ref('');
          return () =>
            h(
              AppDialog,
              {
                modelValue: open.value,
                'onUpdate:modelValue': (next: boolean) => {
                  open.value = next;
                },
                title: 'Editor',
                confirmClose: Boolean(text.value),
              },
              {
                default: () =>
                  h('input', {
                    id: 'draft',
                    value: text.value,
                    onInput: (event: Event) => {
                      text.value = (event.target as HTMLInputElement).value;
                    },
                  }),
              },
            );
        },
      }),
      { attachTo: document.body, global },
    );
    const clickOutside = () =>
      document
        .querySelector('.app-dialog')
        ?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    const liveDialogs = () => document.querySelectorAll('.app-dialog:not([inert])');
    try {
      await flush();
      const draft = document.querySelector<HTMLInputElement>('#draft')!;
      draft.value = 'Keep this draft';
      draft.dispatchEvent(new Event('input', { bubbles: true }));
      await nextTick();
      clickOutside();
      await vi.dynamicImportSettled();
      await flushPromises();
      await flush();
      expect(liveDialogs()).toHaveLength(2);
      clickOutside();
      await flush();
      expect(liveDialogs()).toHaveLength(1);
      expect(draft.value).toBe('Keep this draft');

      pressEscape();
      await vi.dynamicImportSettled();
      await flushPromises();
      await flush();
      const discard = Array.from(liveDialogs()[1]!.querySelectorAll('button')).find(
        (button) => button.textContent?.trim() === 'Discard changes',
      );
      expect(discard).toBeDefined();
      discard!.click();
      await flush();
      expect(liveDialogs()).toHaveLength(0);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps keyboard focus inside a persistent dialog with no controls', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Saving', persistent: true },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const dialog = document.querySelector('[role="dialog"]');
      expect(document.activeElement).toBe(dialog);
      for (const shiftKey of [false, true]) {
        const tab = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, cancelable: true });
        document.dispatchEvent(tab);
        expect(tab.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(dialog);
      }
    } finally {
      wrapper.unmount();
    }
  });

  it('generates unique labelled ids per instance', async () => {
    const Parent = defineComponent({
      setup() {
        return () =>
          h('div', [
            h(AppDialog, { modelValue: true, title: 'A' }),
            h(AppDialog, { modelValue: true, title: 'B' }),
          ]);
      },
    });
    const wrapper = mount(Parent, { attachTo: document.body, global });
    try {
      await flush();
      const ids = Array.from(document.querySelectorAll('[role="dialog"]')).map((el) =>
        el.getAttribute('aria-labelledby'),
      );
      expect(ids).toHaveLength(2);
      expect(ids[0]).not.toBe(ids[1]);
    } finally {
      wrapper.unmount();
    }
  });

  it('prefers an autofocus field and closes on a backdrop press', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Form' },
      slots: { default: '<input id="first-field" autofocus />' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      expect(document.activeElement?.id).toBe('first-field');
      document
        .querySelector('.app-dialog')
        ?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      await flush();
      expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([false]);
    } finally {
      wrapper.unmount();
    }
  });

  it('returns to a clean open state after a rapid close and reopen', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Rapid' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      await wrapper.setProps({ modelValue: false });
      await wrapper.setProps({ modelValue: true });
      await flush();
      const overlay = document.querySelector('.app-dialog');
      expect(overlay).not.toBeNull();
      expect(overlay?.hasAttribute('inert')).toBe(false);
      expect(overlay?.getAttribute('aria-hidden')).toBeNull();
      expect(document.body.style.overflow).toBe('hidden');
      expect(document.querySelector('[role="dialog"]')?.contains(document.activeElement)).toBe(
        true,
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('unlocks scroll when unmounted while open', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Unmount' },
      attachTo: document.body,
      global,
    });
    await flush();
    expect(document.body.style.overflow).toBe('hidden');
    wrapper.unmount();
    expect(document.body.style.overflow).toBe('');
  });

  it('compensates for the disappearing scrollbar without losing existing padding', async () => {
    const innerWidth = Object.getOwnPropertyDescriptor(window, 'innerWidth');
    const clientWidth = Object.getOwnPropertyDescriptor(document.documentElement, 'clientWidth');
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 1200 });
    Object.defineProperty(document.documentElement, 'clientWidth', {
      configurable: true,
      value: 1185,
    });
    document.body.style.paddingRight = '5px';
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Scrollbar' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      expect(document.body.style.paddingRight).toBe('20px');
      await wrapper.setProps({ modelValue: false });
      await flush();
      expect(document.body.style.paddingRight).toBe('5px');
    } finally {
      wrapper.unmount();
      document.body.style.paddingRight = '';
      if (innerWidth) Object.defineProperty(window, 'innerWidth', innerWidth);
      if (clientWidth) Object.defineProperty(document.documentElement, 'clientWidth', clientWidth);
    }
  });
});
