import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { beginSession, endSession } from '@/core/auth/session';
import { useAuthStore } from '@/core/auth/authStore';
import { commercialAuth } from '@/core/api';
import { createAppRouter } from '@/app/router';
import { i18n } from '@/shared/i18n';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';

let pinia: ReturnType<typeof createPinia>;
beforeEach(() => {
  pinia = createPinia();
  setActivePinia(pinia);
  vi.spyOn(commercialAuth, 'operatorAccess').mockRejectedValue(
    new Error('unexpected operator request'),
  );
});
afterEach(() => {
  endSession();
  disposePinia(pinia);
  vi.restoreAllMocks();
});
async function openOperator() {
  const definition = createAppRouter(createMemoryHistory(), []);
  const router = createRouter({
    history: createMemoryHistory(),
    routes: definition.options.routes,
  });
  await router.push('/operator');
  const wrapper = mount(RouterView, { global: { plugins: [pinia, router, i18n] } });
  await flushPromises();
  return { router, wrapper };
}

describe('operator entry', () => {
  it('retains the independent operator sign-in form for a guest', async () => {
    const { wrapper } = await openOperator();
    try {
      expect(wrapper.findAllComponents(AppWorkspaceShell)).toHaveLength(1);
      expect(wrapper.find('#operator-email').exists()).toBe(true);
      expect(wrapper.find('#operator-password').exists()).toBe(true);
      expect(commercialAuth.operatorAccess).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('preserves the shared shell and shows denied access instead of a second login for a signed-in non-operator', async () => {
    beginSession('member');
    useAuthStore().status = 'authenticated';
    const { wrapper, router } = await openOperator();
    try {
      const header = wrapper.get('header').element;
      expect(wrapper.findAllComponents(AppWorkspaceShell)).toHaveLength(1);
      expect(wrapper.find('#operator-email').exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      await router.push('/admin/finance');
      await flushPromises();
      expect(router.currentRoute.value.fullPath).toBe('/operator?registry=compensations');
      expect(wrapper.get('header').element).toBe(header);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      await router.push('/operator/catalog');
      await flushPromises();
      expect(wrapper.get('header').element).toBe(header);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(commercialAuth.operatorAccess).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });
});
