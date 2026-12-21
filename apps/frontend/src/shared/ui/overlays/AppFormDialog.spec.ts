import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppFormDialog from './AppFormDialog.vue';

describe('AppFormDialog', () => {
  it('associates the sticky submit control with the form and keeps failed or busy operations open', async () => {
    const wrapper = mount(AppFormDialog, {
      attachTo: document.body,
      props: { modelValue: true, title: 'Edit record', actionError: 'Save failed' },
      slots: { default: '<input aria-label="Name" required value="Record" />' },
      global: { plugins: [i18n] },
    });
    try {
      await flushPromises();
      const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!;
      const form = dialog.querySelector('form')!;
      const submit = dialog.querySelector<HTMLButtonElement>('button[type="submit"]')!;
      expect(submit.form).toBe(form);
      expect(form.contains(submit)).toBe(false);
      expect(dialog.querySelector('[role="alert"]')?.textContent).toContain('Save failed');
      const send = () =>
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
      send();
      send();
      expect(wrapper.emitted('submit')).toHaveLength(1);
      await wrapper.setProps({ submitting: true });
      expect(submit.disabled).toBe(true);
      expect(form.getAttribute('aria-busy')).toBe('true');
      send();
      dialog.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Escape' }));
      expect(wrapper.emitted('submit')).toHaveLength(1);
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      await wrapper.setProps({
        submitting: false,
        submitDisabled: true,
        uncertain: 'Check the saved state',
      });
      expect(submit.disabled).toBe(true);
      send();
      expect(wrapper.emitted('submit')).toHaveLength(1);
      expect(dialog.textContent).toContain('Check the saved state');
    } finally {
      wrapper.unmount();
    }
  });
});
