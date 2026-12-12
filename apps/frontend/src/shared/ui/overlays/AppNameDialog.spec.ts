import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppNameDialog from './AppNameDialog.vue';

const global = { plugins: [i18n] };
let dispose = () => {};

function render() {
  const trigger = document.createElement('button');
  document.body.appendChild(trigger);
  trigger.focus();
  const wrapper = mount(AppNameDialog, {
    props: { open: true, modelValue: 'Report', title: 'Rename', label: 'New name', maxlength: 500 },
    attachTo: document.body,
    global,
  });
  dispose = () => {
    wrapper.unmount();
    trigger.remove();
  };
  const field = () => document.querySelector<HTMLInputElement>('[role="dialog"] input')!;
  const form = () => field().form!;
  const submit = () => document.querySelector<HTMLButtonElement>('[role="dialog"] [type=submit]')!;
  const send = () => form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  return { wrapper, field, trigger, submit, send };
}

afterEach(() => dispose());

describe('AppNameDialog', () => {
  it('focuses the name, applies its limit, submits the trimmed value and rejects blanks', async () => {
    const { wrapper, field, submit, send } = render();
    await flushPromises();
    expect(field()).toBe(document.activeElement);
    expect(field().maxLength).toBe(500);
    expect(submit().form).toBe(field().form);
    await wrapper.setProps({ modelValue: '  School/Report.pdf  ' });
    send();
    expect(wrapper.emitted('submit')).toEqual([['School/Report.pdf']]);
    await wrapper.setProps({ modelValue: '   ' });
    expect(submit().disabled).toBe(true);
    send();
    expect(wrapper.emitted('submit')).toHaveLength(1);
  });

  it('prevents another submit or dismissal while busy and restores focus after closing', async () => {
    const { wrapper, field, trigger, submit, send } = render();
    await flushPromises();
    await wrapper.setProps({ busy: true });
    expect(field().readOnly).toBe(true);
    expect(submit().disabled).toBe(true);
    send();
    expect(wrapper.emitted('submit')).toBeUndefined();
    const escape = () =>
      field().dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    escape();
    expect(wrapper.emitted('update:open')).toBeUndefined();
    await wrapper.setProps({ busy: false });
    escape();
    expect(wrapper.emitted('update:open')).toEqual([[false]]);
    await wrapper.setProps({ open: false });
    await flushPromises();
    expect(document.activeElement).toBe(trigger);
  });

  it('submits an empty path for a destination that allows the root folder', async () => {
    const { wrapper, field, submit, send } = render();
    await wrapper.setProps({ allowEmpty: true, modelValue: '   ' });
    expect(field().required).toBe(false);
    expect(submit().disabled).toBe(false);
    send();
    expect(wrapper.emitted('submit')).toEqual([['']]);
  });
});
