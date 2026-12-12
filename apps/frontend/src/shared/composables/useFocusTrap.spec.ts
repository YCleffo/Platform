import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { useFocusTrap } from './useFocusTrap';

function tab(shiftKey = false): KeyboardEvent {
  const event = new KeyboardEvent('keydown', {
    key: 'Tab',
    shiftKey,
    bubbles: true,
    cancelable: true,
  });
  document.activeElement?.dispatchEvent(event);
  return event;
}

describe('useFocusTrap', () => {
  it('cycles through available controls when both edges contain inactive header actions', () => {
    const wrapper = mount(
      defineComponent({
        setup() {
          const scope = ref<HTMLElement | null>(null);
          const { activate } = useFocusTrap(scope);
          return () =>
            h('div', [
              h('button', { id: 'trigger', onClick: activate }),
              h('div', { ref: scope, tabindex: -1 }, [
                h('div', { inert: '' }, [h('button', { autofocus: true })]),
                h('button', { id: 'first' }),
                h('button', { id: 'last' }),
                h('button', { disabled: true }),
                h('div', { hidden: true }, [h('button')]),
                h('div', { inert: '' }, [h('button')]),
              ]),
            ]);
        },
      }),
      { attachTo: document.body },
    );

    try {
      const trigger = wrapper.get<HTMLButtonElement>('#trigger');
      trigger.element.focus();
      trigger.element.click();
      expect(document.activeElement).toBe(wrapper.get('#first').element);

      expect(tab(true).defaultPrevented).toBe(true);
      expect(document.activeElement).toBe(wrapper.get('#last').element);
      expect(tab().defaultPrevented).toBe(true);
      expect(document.activeElement).toBe(wrapper.get('#first').element);
    } finally {
      wrapper.unmount();
      wrapper.element.remove();
    }
  });
});
