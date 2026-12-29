import { mockContentWidth } from '@/test/contentWidth';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import AppInput from './AppInput.vue';
import AppPasswordInput from './AppPasswordInput.vue';
import AppSearchField from './AppSearchField.vue';

const flushReset = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('AppInput', () => {
  it('focuses an available first field once and preserves the next keyboard selection', async () => {
    const next = document.createElement('button');
    document.body.append(next);
    const wrapper = mount(AppInput, {
      attachTo: document.body,
      props: { id: 'login', type: 'email', autofocus: true, disabled: true },
      global: { plugins: [i18n] },
    });
    try {
      const field = wrapper.get('input').element;
      await nextTick();
      expect(document.activeElement).not.toBe(field);
      await wrapper.setProps({ disabled: false });
      expect(document.activeElement).toBe(field);
      next.focus();
      await wrapper.setProps({ disabled: true });
      await wrapper.setProps({ disabled: false });
      expect(document.activeElement).toBe(next);
    } finally {
      wrapper.unmount();
      next.remove();
    }
  });

  it('does not take focus from a user who moved on while a form was loading', async () => {
    const next = document.createElement('button');
    document.body.append(next);
    const wrapper = mount(AppPasswordInput, {
      attachTo: document.body,
      attrs: { autofocus: true },
      props: { id: 'password', disabled: true },
      global: { plugins: [i18n] },
    });
    try {
      next.focus();
      await wrapper.setProps({ disabled: false });
      expect(document.activeElement).toBe(next);
    } finally {
      wrapper.unmount();
      next.remove();
    }
  });

  it('uses the shared default size for password and search fields', () => {
    const global = { plugins: [i18n] };
    const input = mount(AppInput, { props: { id: 'regular' } });
    const password = mount(AppPasswordInput, { props: { id: 'password' }, global });
    const search = mount(AppSearchField, {
      props: { id: 'search', label: 'Search', modelValue: '' },
      global,
    });
    try {
      for (const field of [password, search]) {
        expect(field.get('.app-input__control').classes()).toEqual(
          input.get('.app-input__control').classes(),
        );
      }
    } finally {
      input.unmount();
      password.unmount();
      search.unmount();
    }
  });

  it('returns focus to the search input when its clear action disappears', async () => {
    const search = mount(AppSearchField, {
      props: { id: 'filter', label: 'Filter', modelValue: 'example' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      const clear = search.get('button');
      clear.element.focus();
      await clear.trigger('click');
      expect(search.emitted('update:modelValue')).toEqual([['']]);
      expect(search.emitted('clear')).toHaveLength(1);
      await search.setProps({ modelValue: '' });
      expect(search.find('button').exists()).toBe(false);
      expect(document.activeElement).toBe(search.get('input').element);
    } finally {
      search.unmount();
    }
  });

  it('applies layout class/style to the field while keeping native attributes on the input', () => {
    const wrapper = mount(AppInput, {
      props: { id: 'search', modelValue: '' },
      attrs: {
        class: 'search-width',
        style: 'max-width: 30rem',
        name: 'search',
        inputmode: 'text',
      },
    });
    expect(wrapper.get('.app-input').classes()).toContain('search-width');
    expect(wrapper.get('.app-input').attributes('style')).toContain('max-width: 30rem');
    expect(wrapper.get('input').classes()).not.toContain('search-width');
    expect(wrapper.get('input').attributes('name')).toBe('search');
    expect(wrapper.get('input').attributes('inputmode')).toBe('text');
  });
  it('associates the label and error with the control', () => {
    const wrapper = mount(AppInput, {
      props: { id: 'email', label: 'Email', error: 'Required', modelValue: '' },
    });

    const input = wrapper.get('input');
    expect(wrapper.get('label').attributes('for')).toBe('email');
    expect(input.attributes('id')).toBe('email');
    expect(input.attributes('aria-invalid')).toBe('true');
    expect(input.attributes('aria-describedby')).toBe('email-error');
    expect(wrapper.text()).toContain('Required');
  });

  it('describes the hint when there is no error', () => {
    const wrapper = mount(AppInput, {
      props: { id: 'code', label: 'Code', hint: 'Lowercase only', modelValue: '' },
    });

    const input = wrapper.get('input');
    expect(input.attributes('aria-invalid')).toBe('false');
    expect(input.attributes('aria-describedby')).toBe('code-hint');
    expect(wrapper.text()).toContain('Lowercase only');
  });

  it('emits model updates when typing', async () => {
    const wrapper = mount(AppInput, { props: { id: 'name', modelValue: '' } });
    await wrapper.get('input').setValue('hello');
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['hello']);
  });

  it('steps a native number while keeping bounds, form data and change events', async () => {
    const Host = defineComponent({
      components: { AppInput },
      data: () => ({ value: 0.25, changes: 0 }),
      template: `
        <form>
          <AppInput id="quantity" v-model="value" label="Quantity" type="number"
            name="quantity" min="0" max="0.5" step="0.25" stepper @change="changes++" />
        </form>`,
    });
    const wrapper = mount(Host, { global: { plugins: [i18n] }, attachTo: document.body });
    try {
      const up = wrapper.get<HTMLButtonElement>('[aria-label="Increase Quantity"]');
      const down = wrapper.get<HTMLButtonElement>('[aria-label="Decrease Quantity"]');
      const input = wrapper.get('input');
      up.element.focus();
      await up.trigger('click');
      expect(wrapper.vm.value).toBe(0.5);
      expect(wrapper.vm.changes).toBe(1);
      expect(document.activeElement).toBe(input.element);
      expect(up.element.disabled).toBe(true);
      expect(new FormData(wrapper.get('form').element).get('quantity')).toBe('0.5');
      await down.trigger('click');
      await down.trigger('click');
      expect(wrapper.vm.value).toBe(0);
      expect(down.element.disabled).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not expose steps for unbounded decimal entry and blocks editing when read-only', async () => {
    const wrapper = mount(AppInput, {
      props: { id: 'value', type: 'number', label: 'Value', stepper: true, step: 'any' },
      global: { plugins: [i18n] },
    });
    try {
      expect(wrapper.findAll('button')).toHaveLength(0);
      await wrapper.setProps({ step: 0.5, readonly: true });
      expect(wrapper.get('input').element.readOnly).toBe(true);
      expect(wrapper.findAll('button').map((button) => button.element.disabled)).toEqual([
        true,
        true,
      ]);
      await wrapper.setProps({ readonly: false, disabled: true });
      expect(wrapper.findAll('button').map((button) => button.element.disabled)).toEqual([
        true,
        true,
      ]);
    } finally {
      wrapper.unmount();
    }
  });

  it('marks the control invalid and disabled', () => {
    const wrapper = mount(AppInput, {
      props: { id: 'x', modelValue: '', error: 'Bad', disabled: true },
    });
    expect(wrapper.get('input').attributes('disabled')).toBeDefined();
    expect(wrapper.get('.app-input__control').classes()).toContain('app-input__control--error');
  });

  it('focuses the native input when the control is clicked', async () => {
    const wrapper = mount(AppInput, {
      props: { id: 'focusable', modelValue: '' },
      attachTo: document.body,
    });
    try {
      await wrapper.get('.app-input__control').trigger('click');
      expect(document.activeElement).toBe(wrapper.get('input').element);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps native form attributes on the input and synchronizes a native reset', async () => {
    const Host = defineComponent({
      components: { AppInput },
      data: () => ({ value: 'Changed' }),
      template: '<form><AppInput id="username" v-model="value" name="username" /></form>',
    });
    const wrapper = mount(Host);
    try {
      const input = wrapper.get('input');
      const form = wrapper.get('form').element as HTMLFormElement;
      expect(input.attributes('name')).toBe('username');
      expect(new FormData(form).get('username')).toBe('Changed');

      form.reset();
      await nextTick();
      await flushReset();

      expect(wrapper.vm.value).toBe('');
      expect(input.element.value).toBe('');
      expect(new FormData(form).get('username')).toBe('');
    } finally {
      wrapper.unmount();
    }
  });

  it('does not sync a canceled native reset', async () => {
    const Host = defineComponent({
      components: { AppInput },
      data: () => ({ value: 'Initial' }),
      template:
        '<form @reset.prevent><AppInput id="username" v-model="value" name="username" /></form>',
    });
    const wrapper = mount(Host);
    try {
      const input = wrapper.get('input');
      const form = wrapper.get('form').element as HTMLFormElement;

      const reset = new Event('reset', { bubbles: true, cancelable: true });
      form.dispatchEvent(reset);
      expect(reset.defaultPrevented).toBe(true);
      await nextTick();
      await flushReset();

      expect(wrapper.vm.value).toBe('Initial');
      expect(input.element.value).toBe('Initial');
      expect(new FormData(form).get('username')).toBe('Initial');
    } finally {
      wrapper.unmount();
    }
  });

  it('renders a labelled native textarea and keeps native form attributes', async () => {
    const wrapper = mount(AppInput, {
      props: {
        id: 'notes',
        label: 'Notes',
        modelValue: 'Draft',
        multiline: true,
        rows: 5,
        maxlength: 2000,
        name: 'notes',
      },
    });
    const textarea = wrapper.get('textarea');
    expect(wrapper.get('label').attributes('for')).toBe('notes');
    expect(textarea.attributes('id')).toBe('notes');
    expect(textarea.attributes('rows')).toBe('5');
    expect(textarea.attributes('maxlength')).toBe('2000');
    expect(textarea.attributes('name')).toBe('notes');
    expect(textarea.element.value).toBe('Draft');
    await textarea.setValue('Updated');
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['Updated']);
  });

  it('grows a multiline field only up to its configured row limit', async () => {
    const wrapper = mount(AppInput, {
      props: {
        id: 'composer',
        label: 'Message',
        hideLabel: true,
        modelValue: '',
        multiline: true,
        autoGrow: true,
        maxRows: 2,
        rows: 1,
      },
    });
    const textarea = wrapper.get('textarea');
    const style = getComputedStyle(textarea.element);
    const lineHeight = Number.parseFloat(style.lineHeight) || 20;
    const padding =
      (Number.parseFloat(style.paddingTop) || 0) + (Number.parseFloat(style.paddingBottom) || 0);
    const maxHeight = lineHeight * 2 + padding;

    Object.defineProperty(textarea.element, 'scrollHeight', {
      configurable: true,
      value: 320,
    });
    await textarea.trigger('input');
    expect(Number.parseFloat((textarea.element as HTMLTextAreaElement).style.height)).toBe(
      maxHeight,
    );
    expect((textarea.element as HTMLTextAreaElement).style.overflowY).toBe('auto');

    Object.defineProperty(textarea.element, 'scrollHeight', {
      configurable: true,
      value: 32,
    });
    await textarea.trigger('input');
    expect((textarea.element as HTMLTextAreaElement).style.height).toBe('32px');
    expect((textarea.element as HTMLTextAreaElement).style.overflowY).toBe('hidden');
  });

  it('reflows a saved draft on resize without another input event', async () => {
    const resize = mockContentWidth('#responsive-draft', 240);
    const wrapper = mount(AppInput, {
      attachTo: document.body,
      props: {
        id: 'responsive-draft',
        label: 'Draft',
        multiline: true,
        autoGrow: true,
        rows: 1,
        maxRows: 6,
        modelValue: 'A draft that wraps at the previous width',
      },
    });
    const field = wrapper.get('textarea').element;
    let height = 96;
    Object.defineProperty(field, 'scrollHeight', { get: () => height });
    try {
      field.focus();
      field.setSelectionRange(3, 5);
      await vi.waitFor(() => expect(field.style.height).toBe('96px'));
      height = 44;
      await resize(480);
      await vi.waitFor(() => expect(field.style.height).toBe('44px'));
      expect([field.selectionStart, field.selectionEnd]).toEqual([3, 5]);
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    } finally {
      wrapper.unmount();
      vi.unstubAllGlobals();
    }
  });

  it('waits for the seventh line before scrolling a six-row field with a fractional line height', async () => {
    const wrapper = mount(AppInput, {
      attachTo: document.body,
      props: { id: 'draft', label: 'Draft', multiline: true, autoGrow: true, rows: 1, maxRows: 6 },
    });
    const field = wrapper.get('textarea');
    const input = field.element;
    input.style.lineHeight = '18.125px';
    input.style.padding = '0';
    let rows = 1;
    Object.defineProperty(input, 'scrollHeight', { get: () => Math.round(rows * 18.125) });
    try {
      for (rows of [1, 2, 3, 4, 5, 6, 7, 1]) {
        await field.trigger('input');
        expect(input.style.overflowY).toBe(rows > 6 ? 'auto' : 'hidden');
        expect(Math.round(Number.parseFloat(input.style.height))).toBe(
          Math.round(Math.min(rows, 6) * 18.125),
        );
      }
    } finally {
      wrapper.unmount();
    }
  });

  it('can hide a label visually while keeping the accessible name', () => {
    const wrapper = mount(AppInput, {
      props: { id: 'points', label: 'Points', modelValue: 5, hideLabel: true },
    });
    const label = wrapper.get('label');
    expect(label.classes()).toContain('visually-hidden');
    expect(label.attributes('for')).toBe('points');
  });

  it('applies the number modifier for component v-model', async () => {
    const wrapper = mount(AppInput, {
      props: {
        id: 'amount',
        label: 'Amount',
        modelValue: '1',
        modelModifiers: { number: true },
      },
    });
    await wrapper.get('input').setValue('2.5');
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([2.5]);
  });

  it('supports size variations s, m, and l', () => {
    const wrapperM = mount(AppInput, { props: { id: 'm', modelValue: '', size: 'm' } });
    expect(wrapperM.get('.app-input__control').classes()).toContain('app-input__control--m');

    const wrapperS = mount(AppInput, { props: { id: 's', modelValue: '', size: 's' } });
    expect(wrapperS.get('.app-input__control').classes()).toContain('app-input__control--s');

    const wrapperL = mount(AppInput, { props: { id: 'l', modelValue: '', size: 'l' } });
    expect(wrapperL.get('.app-input__control').classes()).toContain('app-input__control--l');
  });
});
