import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import EmailRequestView from './EmailRequestView.vue';

const auth = vi.hoisted(() => ({
  register: vi.fn(),
  resendVerification: vi.fn(),
  requestPasswordReset: vi.fn(),
}));
const show = vi.hoisted(() => vi.fn());
vi.mock('@/core/auth/authStore', () => ({ useAuthStore: () => auth }));
vi.mock('@/shared/composables/useToast', () => ({ useToast: () => ({ show }) }));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: {} }),
}));

function mountRequest(purpose: 'registration' | 'verification' | 'password') {
  return mount(EmailRequestView, {
    props: { purpose },
    global: { plugins: [i18n], stubs: ['RouterLink'] },
  });
}

describe('Commercial email requests', () => {
  beforeEach(() => vi.resetAllMocks());

  it.each(['ru', 'en'] as const)(
    'does not promise delivery or disclose an existing address in %s',
    async (locale) => {
      const previous = i18n.global.locale.value;
      i18n.global.locale.value = locale;
      const wrapper = mountRequest('registration');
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
      }
    },
  );

  it.each([
    ['verification', 'resendVerification', 'resendPageSuccess', 'resend-email'],
    ['password', 'requestPasswordReset', 'resetRequestSuccess', 'reset-request-email'],
  ] as const)(
    'uses the same accessible result with the dedicated %s action',
    async (purpose, action, acknowledgement, id) => {
      let finish!: () => void;
      auth[action].mockReturnValueOnce(
        new Promise<void>((resolve) => {
          finish = resolve;
        }),
      );
      const wrapper = mountRequest(purpose);
      const form = wrapper.get('form');
      await wrapper.get(`#${id}`).setValue('fixture@example.test');

      await form.trigger('submit');
      await form.trigger('submit');

      expect(auth[action]).toHaveBeenCalledExactlyOnceWith('fixture@example.test');
      const other = action === 'resendVerification' ? 'requestPasswordReset' : 'resendVerification';
      expect(auth[other]).not.toHaveBeenCalled();
      expect(wrapper.find('p[role="status"]').exists()).toBe(false);

      finish();
      await flushPromises();
      expect(wrapper.get('h1').text()).toBe(i18n.global.t('auth.checkEmail'));
      expect(wrapper.get('p[role="status"]').text()).toBe(i18n.global.t(`auth.${acknowledgement}`));
      expect(wrapper.text()).not.toContain('fixture@example.test');
      wrapper.unmount();
    },
  );

  it('does not call either endpoint for invalid input', async () => {
    const wrapper = mountRequest('verification');
    await wrapper.get('#resend-email').setValue('invalid');
    await wrapper.get('form').trigger('submit');

    expect(auth.resendVerification).not.toHaveBeenCalled();
    expect(auth.requestPasswordReset).not.toHaveBeenCalled();
    expect(wrapper.get('#resend-email').attributes('aria-invalid')).toBe('true');
    wrapper.unmount();
  });
});
