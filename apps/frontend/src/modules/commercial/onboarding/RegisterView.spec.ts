import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import RegisterView from './RegisterView.vue';

const auth = vi.hoisted(() => ({ register: vi.fn(), resendVerification: vi.fn() }));
const show = vi.hoisted(() => vi.fn());
vi.mock('@/core/auth/authStore', () => ({ useAuthStore: () => auth }));
vi.mock('@/shared/composables/useToast', () => ({ useToast: () => ({ show }) }));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: {} }),
}));

describe('Commercial registration', () => {
  it.each(['ru', 'en'] as const)(
    'does not promise delivery or disclose an existing address in %s',
    async (locale) => {
      const previous = i18n.global.locale.value;
      i18n.global.locale.value = locale;
      const wrapper = mount(RegisterView, { global: { plugins: [i18n], stubs: ['RouterLink'] } });
      try {
        const email = 'fixture@example.test';
        auth.register.mockResolvedValueOnce({ status: 'verification_required', user_id: 'opaque' });
        await wrapper.get('#register-email').setValue(email);
        expect(wrapper.find('input[type="password"]').exists()).toBe(false);
        await wrapper.get('form').trigger('submit');
        await flushPromises();
        expect(auth.register).toHaveBeenCalledExactlyOnceWith(email, locale);
        const text = wrapper.get('p[role="status"]').text();
        expect(text).toBe(i18n.global.t('auth.registerSuccess'));
        expect(text).toMatch(locale === 'ru' ? /если.*войдите/i : /if.*sign in/i);
        expect(text).not.toMatch(/отправили|отправлено|we sent|has been sent/i);
        expect(wrapper.text()).not.toContain(email);
        expect(wrapper.text()).not.toContain('opaque');
        expect(auth.resendVerification).not.toHaveBeenCalled();
        await wrapper.get('.register__resend button').trigger('click');
        await flushPromises();
        expect(auth.resendVerification).toHaveBeenCalledExactlyOnceWith(email);
        expect(show).toHaveBeenCalledExactlyOnceWith(
          i18n.global.t('auth.resendPageSuccess'),
          'success',
        );
      } finally {
        wrapper.unmount();
        i18n.global.locale.value = previous;
        vi.clearAllMocks();
      }
    },
  );
});
