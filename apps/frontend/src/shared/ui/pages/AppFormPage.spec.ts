import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppFormPage from './AppFormPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountForm(props: Record<string, unknown> = {}) {
  return mount(AppFormPage, {
    props: { title: 'Create student', ...props },
    slots: { default: '<input aria-label="Name" />' },
    global: { plugins: [i18n] },
  });
}

describe('AppFormPage', () => {
  it('renders the form, actions and submits once', async () => {
    const wrapper = mountForm();
    expect(wrapper.get('h1').text()).toBe('Create student');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toHaveLength(1);
  });

  it('prevents duplicate submit while saving and announces action errors', async () => {
    const wrapper = mountForm({ submitting: true, actionError: 'Save failed', unsaved: true });
    const submit = wrapper.findAll('button').at(-1)!;
    expect(submit.attributes('disabled')).toBeDefined();
    expect(wrapper.get('[role="alert"]').text()).toBe('Save failed');
    expect(wrapper.get('[role="status"]').text()).toContain('unsaved changes');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
  });

  it('supports inline editing without a second page heading', async () => {
    const wrapper = mountForm({ title: undefined, submitDisabled: true });
    expect(wrapper.find('h1').exists()).toBe(false);
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
    await wrapper.get('button[type="button"]').trigger('click');
    expect(wrapper.emitted('cancel')).toHaveLength(1);
  });
});
