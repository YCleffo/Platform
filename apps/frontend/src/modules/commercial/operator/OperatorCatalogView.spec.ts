import { createPinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import messages from '@/shared/i18n/messages/en';
import { operatorEn } from '@/shared/i18n/operator';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import OperatorCatalogView from './OperatorCatalogView.vue';

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('./session', async () => {
  const { ref } = await import('vue');
  return {
    operatorHttp: {
      get: (path: string, ...args: unknown[]) =>
        path === '/me/interface-preferences'
          ? Promise.resolve({ preferences: {} })
          : get(path, ...args),
      post,
    },
    operatorIdentity: ref({ catalog: true }),
    operatorEpoch: ref(1),
  };
});

function mountCatalog() {
  const wrapper = mount(OperatorCatalogView, {
    global: {
      plugins: [
        createPinia(),
        createI18n({
          legacy: false,
          locale: 'en',
          messages: { en: { ...messages, operator: operatorEn } },
        }),
      ],
      stubs: { RouterLink: true, Teleport: true },
    },
  });
  const button = (label: string) =>
    wrapper
      .findAll('button')
      .find(
        (candidate) => candidate.text() === label || candidate.attributes('aria-label') === label,
      )!;
  return { wrapper, button };
}

describe('Operator catalog feedback', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ plans: [] });
    post.mockReset();
  });

  it('retries only the failed list and preserves the independent draft and amount validation', async () => {
    get.mockRejectedValueOnce(new Error('List failed'));
    const { wrapper, button } = mountCatalog();
    try {
      await flushPromises();
      await button('New plan').trigger('click');
      await wrapper.get('input#catalog-code').setValue('plus');
      expect(wrapper.getComponent(AppDialog).props('confirmClose')).toBe(true);
      await button('Try again').trigger('click');
      await flushPromises();
      expect(get).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).toContain(operatorEn.catalogEditor.empty);
      expect((wrapper.get('input#catalog-code').element as HTMLInputElement).value).toBe('plus');

      const form = wrapper.get('form');
      expect(button('Save draft').attributes('form')).toBe(form.attributes('id'));
      await form.trigger('submit');
      expect(wrapper.text()).toContain(operatorEn.catalogEditor.invalidAmount);
      expect(post).not.toHaveBeenCalled();

      await wrapper.get('input#catalog-name').setValue('Plus');
      await wrapper.get('input#catalog-amount-0').setValue('12500');
      post.mockRejectedValueOnce(new Error('Write failed'));
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(wrapper.text()).not.toContain(operatorEn.catalogEditor.invalidAmount);
      expect(post).toHaveBeenCalledExactlyOnceWith(
        '/operator/catalog/plans',
        {
          code: 'plus',
          name: 'Plus',
          prices: [{ currency: 'RUB', amount_minor: 12500, billing_period: 'month' }],
          features: {},
        },
        { retryTransient: false },
      );
      expect(wrapper.find('[role="alert"]').exists()).toBe(true);
      expect((wrapper.get('input#catalog-amount-0').element as HTMLInputElement).value).toBe(
        '12500',
      );
      expect(wrapper.text()).toContain(operatorEn.catalogEditor.empty);
    } finally {
      wrapper.unmount();
    }
  });

  it('requires explicit confirmation in the common dialog before publishing', async () => {
    const plan = {
      id: 'draft',
      code: 'plus',
      name: 'Plus',
      version: 1,
      status: 'draft',
      prices: [],
      features: {},
    };
    get.mockResolvedValue({ plans: [plan] });
    post.mockResolvedValue({ plan: { ...plan, status: 'published' } });
    const { wrapper, button } = mountCatalog();
    try {
      await flushPromises();
      await button('Edit draft').trigger('click');
      expect(wrapper.getComponent(AppDialog).props('modelValue')).toBe(true);
      expect(wrapper.get('table').text()).toContain('Plus');
      await button('Publish').trigger('click');
      const dialog = wrapper.getComponent(AppConfirmDialog);
      expect(dialog.props('modelValue')).toBe(true);
      expect(post).not.toHaveBeenCalled();
      dialog.vm.$emit('confirm');
      await flushPromises();
      expect(post).toHaveBeenCalledExactlyOnceWith(
        '/operator/catalog/plans/draft/publish',
        {},
        { retryTransient: false },
      );
      expect(dialog.props('modelValue')).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
