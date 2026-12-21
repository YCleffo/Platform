import { describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import AppDialog from './AppDialog.vue';
import AppInput from '../fields/AppInput.vue';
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
  it('labels the dialog without introducing page header or footer landmarks', async () => {
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Settings' },
      slots: { footer: '<button type="button">Reset</button>' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const panel = document.querySelector('[role="dialog"]')!;
      const title = document.getElementById(panel.getAttribute('aria-labelledby')!);
      expect(title?.textContent).toBe('Settings');
      expect(
        panel.querySelector('header, footer, [role="banner"], [role="contentinfo"]'),
      ).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('anchors to the visible viewport, flips above a low trigger and restores focus on dismiss', async () => {
    const trigger = document.createElement('button');
    document.body.appendChild(trigger);
    const rect = vi.spyOn(trigger, 'getBoundingClientRect');
    rect.mockReturnValue(new DOMRect(0, 32, 40, 40));
    trigger.focus();
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Inbox', anchor: trigger, anchorAlign: 'end' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const layer = document.querySelector<HTMLElement>('.app-dialog--anchored')!;
      const panel = layer.querySelector<HTMLElement>('[role="dialog"]')!;
      const box = panel.parentElement!;
      Object.defineProperties(panel, { offsetWidth: { value: 400 }, offsetHeight: { value: 250 } });
      window.dispatchEvent(new Event('resize'));
      await flush();
      expect(box.style.left).toBe('12px');
      expect(box.style.top).toBe('78px');
      expect(document.activeElement).toBe(panel);
      rect.mockReturnValue(new DOMRect(530, window.innerHeight - 70, 40, 40));
      document.dispatchEvent(new Event('scroll'));
      await flush();
      expect(box.style.left).toBe('170px');
      expect(box.style.bottom).toBe('76px');
      panel.click();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      const dismiss = new MouseEvent('click', { bubbles: true, cancelable: true });
      layer.dispatchEvent(dismiss);
      expect(dismiss.defaultPrevented).toBe(true);
      expect(wrapper.emitted('update:modelValue')).toEqual([[false]]);
      await wrapper.setProps({ modelValue: false });
      expect(document.activeElement).toBe(trigger);
      rect.mockClear();
      document.dispatchEvent(new Event('scroll'));
      expect(rect).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
      trigger.remove();
    }
  });

  it('uses the space above the trigger when late content fills the available height below it', async () => {
    const trigger = document.createElement('button');
    document.body.appendChild(trigger);
    vi.spyOn(trigger, 'getBoundingClientRect').mockReturnValue(
      new DOMRect(250, window.innerHeight - 180, 40, 40),
    );
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Inbox', anchor: trigger },
      slots: { default: '<ul><li>Item</li></ul>' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const panel = document.querySelector<HTMLElement>('.app-dialog__panel')!;
      const body = panel.querySelector<HTMLElement>('.app-dialog__body')!;
      const presentation = panel.parentElement!;
      Object.defineProperty(panel, 'offsetHeight', { value: 122 });
      Object.defineProperty(body, 'clientHeight', { value: 60 });
      const content = vi.spyOn(body, 'scrollHeight', 'get').mockReturnValue(60);
      window.dispatchEvent(new Event('resize'));
      await flush();
      expect(presentation.style.maxHeight).toBe('122px');
      expect(presentation.style.bottom).toBe('auto');

      content.mockReturnValue(240);
      window.dispatchEvent(new Event('resize'));
      await flush();
      expect(presentation.style.bottom).toBe('186px');
      expect(parseFloat(presentation.style.maxHeight)).toBeGreaterThan(122);
      trigger.remove();
      body.dispatchEvent(new Event('scroll'));
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      document.dispatchEvent(new Event('scroll'));
      expect(wrapper.emitted('update:modelValue')).toEqual([[false]]);
    } finally {
      wrapper.unmount();
      trigger.remove();
    }
  });

  it('removes a stale preview and isolates the copied controls from the original form', async () => {
    const source = document.createElement('div');
    source.innerHTML =
      '<label for="user">Name</label><input id="user" name="user" form="edit" autofocus><video></video>';
    document.body.appendChild(source);
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Actions', previewSource: source },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const preview = document.querySelector<HTMLElement>('.app-dialog__preview')!;
      expect(preview.textContent).toBe('Name');
      expect(preview.querySelector('input')).not.toBeNull();
      expect(preview.querySelector('[id], [name], [for], [form], [autofocus], video')).toBeNull();
      expect(source.querySelector('#user')?.getAttribute('form')).toBe('edit');
      await wrapper.setProps({ previewSource: document.createElement('div') });
      expect(preview.childElementCount).toBe(0);
    } finally {
      wrapper.unmount();
      source.remove();
    }
  });

  it('cancels a swipe when the grip is removed, then accepts a new gesture', async () => {
    const viewport = Object.assign(new EventTarget(), {
      offsetLeft: 0,
      offsetTop: 0,
      width: 320,
      height: 640,
    });
    vi.stubGlobal('visualViewport', viewport);
    const wrapper = mount(AppDialog, {
      props: { modelValue: true, title: 'Sheet' },
      attachTo: document.body,
      global,
    });
    try {
      await flush();
      const layer = document.querySelector<HTMLElement>('.app-dialog')!;
      const panel = layer.querySelector<HTMLElement>('.app-dialog__panel')!;
      Object.defineProperty(panel, 'offsetHeight', { value: 250 });
      const grip = () => {
        const handle = panel.querySelector<HTMLElement>('.app-dialog__grip')!;
        Object.defineProperty(handle, 'setPointerCapture', { value: vi.fn() });
        return handle;
      };
      const pointer = (type: string, clientY: number, pointerId = 1) =>
        new PointerEvent(type, { button: 0, pointerId, clientY, isPrimary: true });
      const first = grip();
      first.dispatchEvent(pointer('pointerdown', 20));
      first.dispatchEvent(pointer('pointermove', 120));
      await nextTick();
      expect(layer.style.getPropertyValue('--app-dialog-drag-offset')).toBe('100px');
      expect(layer.style.getPropertyValue('--app-dialog-backdrop-strength')).toBe('0.6');
      await wrapper.setProps({ persistent: true });
      expect(layer.classList.contains('app-dialog--dragging')).toBe(false);
      expect(layer.style.getPropertyValue('--app-dialog-drag-offset')).toBe('');
      expect(panel.querySelector('.app-dialog__grip')).toBeNull();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      await wrapper.setProps({ persistent: false });
      const second = grip();
      second.dispatchEvent(pointer('pointerdown', 10, 2));
      second.dispatchEvent(pointer('pointerup', 140, 2));
      expect(wrapper.emitted('update:modelValue')).toEqual([[false]]);
    } finally {
      wrapper.unmount();
      vi.unstubAllGlobals();
    }
  });

  it('restores the trigger even when a field focuses itself before the dialog finishes mounting', async () => {
    const trigger = document.createElement('button');
    document.body.appendChild(trigger);
    trigger.focus();
    const wrapper = mount(AppDialog, {
      props: { modelValue: false, title: 'Jump to page' },
      slots: { default: () => h(AppInput, { id: 'target-page', label: 'Page', modelValue: '', autofocus: true }) },
      attachTo: document.body,
      global,
    });
    try {
      await wrapper.setProps({ modelValue: true });
      await flush();
      expect(document.activeElement?.id).toBe('target-page');
      pressEscape();
      await wrapper.setProps({ modelValue: false });
      await flush();
      expect(document.activeElement).toBe(trigger);
    } finally {
      wrapper.unmount();
      trigger.remove();
    }
  });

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
