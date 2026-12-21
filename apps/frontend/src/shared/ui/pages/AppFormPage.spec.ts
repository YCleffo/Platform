import { describe, expect, it } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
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

  it('protects dirty drafts on both local cancellation and route navigation', async () => {
    const dirty = ref(true);
    let cancelled = 0;
    const editor = defineComponent(
      () => () =>
        h(AppFormPage, {
          title: 'Edit record',
          unsaved: dirty.value,
          guardUnsaved: true,
          onCancel: () => {
            cancelled++;
            dirty.value = false;
          },
        }),
    );
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/edit', component: editor },
        { path: '/list', component: defineComponent(() => () => h('main')) },
      ],
    });
    await router.push('/edit');
    const wrapper = mount(RouterView, {
      attachTo: document.body,
      global: { plugins: [router, i18n] },
    });
    const action = (label: string) => {
      const buttons = [...document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')];
      const button = buttons.find((item) => item.textContent?.trim() === label);
      expect(button).toBeDefined();
      button!.click();
    };
    try {
      await wrapper.get('form button[type="button"]').trigger('click');
      await flushPromises();
      expect(cancelled).toBe(0);
      action(i18n.global.t('common.keepEditing'));
      await flushPromises();
      expect(cancelled).toBe(0);
      const navigation = router.push('/list');
      await flushPromises();
      expect(router.currentRoute.value.path).toBe('/edit');
      action(i18n.global.t('common.keepEditing'));
      await navigation;
      expect(router.currentRoute.value.path).toBe('/edit');
      await wrapper.get('form button[type="button"]').trigger('click');
      await flushPromises();
      action(i18n.global.t('common.discardChanges'));
      await flushPromises();
      expect(cancelled).toBe(1);
      await router.push('/list');
      expect(router.currentRoute.value.path).toBe('/list');
    } finally {
      wrapper.unmount();
    }
  });
});
