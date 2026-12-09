import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import EmailRequestView from './EmailRequestView.vue';

const auth = vi.hoisted(() => ({ resendVerification: vi.fn(), requestPasswordReset: vi.fn() }));
vi.mock('@/core/auth/authStore', () => ({ useAuthStore: () => auth }));

function mountRequest(purpose: 'verification' | 'password') {
  return mount(EmailRequestView, {
    props: { purpose },
    global: { plugins: [i18n], stubs: ['RouterLink'] },
  });
}

describe('Commercial email requests', () => {
  beforeEach(() => vi.resetAllMocks());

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
