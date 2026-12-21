import { beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { beginSession, endSession } from '@/core/auth/session';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import MfaChallengeView from './MfaChallengeView.vue';

describe('MfaChallengeView', () => {
  let router: ReturnType<typeof createRouter>;

  beforeEach(async () => {
    setActivePinia(createPinia());
    endSession();
    router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/mfa', name: 'mfa', component: MfaChallengeView },
        { path: '/login', name: 'login', component: { template: '<div>login</div>' } },
        { path: '/cabinet', name: 'cabinet', component: { template: '<div>cabinet</div>' } },
      ],
    });
    await router.push({ name: 'mfa' });
  });

  it('redirects to login if there is no active MFA challenge', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = null;

    const wrapper = mount(MfaChallengeView, {
      global: {
        plugins: [router, i18n],
      },
    });
    onTestFinished(() => wrapper.unmount());

    await flushPromises();
    expect(router.currentRoute.value.name).toBe('login');
  });

  it('renders 6-cell code input by default and toggles to recovery mode and back', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = {
      status: 'mfa_required',
      expires_in: 300,
    };

    const wrapper = mount(MfaChallengeView, {
      attachTo: document.body,
      global: {
        plugins: [router, i18n],
      },
    });
    onTestFinished(() => wrapper.unmount());

    // 6-cell code input is present by default
    const codeInput = wrapper.find('#mfa-code');
    expect(codeInput.exists()).toBe(true);
    await wrapper.vm.$nextTick();
    expect(document.activeElement).toBe(codeInput.element);
    const cells = wrapper.findAll('.mfa-pin__cell');
    expect(cells.length).toBe(6);

    // Recovery input is not visible by default
    expect(wrapper.find('#mfa-recovery').exists()).toBe(false);

    // Type digits into the code input
    await codeInput.setValue('12345');
    await codeInput.trigger('input');

    const digits = wrapper.findAll('.mfa-pin__digit');
    expect(digits.map((d) => d.text())).toEqual(['1', '2', '3', '4', '5', '']);

    // Click link to switch to recovery mode
    const toggleRecovery = wrapper.find('#mfa-toggle-recovery');
    expect(toggleRecovery.exists()).toBe(true);
    await toggleRecovery.trigger('click');

    // Now recovery code input is visible, 6-cell input is gone
    expect(wrapper.find('#mfa-recovery').exists()).toBe(true);
    expect(wrapper.find('#mfa-code').exists()).toBe(false);
    expect(document.activeElement).toBe(wrapper.get('#mfa-recovery').element);

    // Click link to switch back to authenticator code
    const toggleCode = wrapper.find('#mfa-toggle-code');
    expect(toggleCode.exists()).toBe(true);
    await toggleCode.trigger('click');

    expect(wrapper.find('#mfa-code').exists()).toBe(true);
    expect(wrapper.find('#mfa-recovery').exists()).toBe(false);
    expect(document.activeElement).toBe(wrapper.get('#mfa-code').element);
  });

  it('validates and submits 6-digit code in code mode', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = {
      status: 'mfa_required',
      expires_in: 300,
    };
    const verifySpy = vi.spyOn(auth, 'verifyMfa').mockResolvedValue(undefined);

    const wrapper = mount(MfaChallengeView, {
      global: {
        plugins: [router, i18n],
      },
    });

    // Reject if less than 6 digits
    await wrapper.find('#mfa-code').setValue('123');
    await wrapper.find('form').trigger('submit');
    expect(verifySpy).not.toHaveBeenCalled();

    // Submit valid 6 digits
    await wrapper.find('#mfa-code').setValue('654321');
    expect(verifySpy).toHaveBeenCalledWith('654321', undefined, expect.any(AbortSignal));
  });

  it('automatically verifies when 6 digits are typed', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = {
      status: 'mfa_required',
      expires_in: 300,
    };
    const verifySpy = vi.spyOn(auth, 'verifyMfa').mockResolvedValue(undefined);

    const wrapper = mount(MfaChallengeView, {
      global: {
        plugins: [router, i18n],
      },
    });

    const codeInput = wrapper.find('#mfa-code');
    await codeInput.setValue('123456');

    expect(verifySpy).toHaveBeenCalledWith('123456', undefined, expect.any(AbortSignal));
  });

  it('submits a pasted code once and shows the rejection before accepting another code', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = { status: 'mfa_required', expires_in: 300 };
    let rejectCode!: (error: Error) => void;
    const pending = new Promise<void>((_resolve, reject) => {
      rejectCode = reject;
    });
    const verify = vi.spyOn(auth, 'verifyMfa').mockReturnValueOnce(pending);
    const wrapper = mount(MfaChallengeView, {
      attachTo: document.body,
      global: { plugins: [router, i18n] },
    });
    onTestFinished(() => wrapper.unmount());

    await wrapper.get('#mfa-code').setValue('123 456');
    await wrapper.get('form').trigger('submit');
    expect(verify).toHaveBeenCalledExactlyOnceWith('123456', undefined, expect.any(AbortSignal));
    expect(wrapper.find('.mfa-pin--success').exists()).toBe(false);
    rejectCode(new ApiError(400, 'mfa_code_invalid', ''));
    await flushPromises();
    expect(wrapper.get('#mfa-code').attributes('aria-invalid')).toBe('true');
    expect(wrapper.find('.mfa-pin--error').exists()).toBe(true);
    expect(document.activeElement).toBe(wrapper.get('#mfa-code').element);
    expect((wrapper.get('#mfa-code').element as HTMLInputElement).value).toBe('');

    await wrapper.get('#mfa-code').setValue('6');
    expect(wrapper.find('.mfa-pin--error').exists()).toBe(false);
    expect(verify).toHaveBeenCalledOnce();
  });

  it('shows verified feedback before leaving the code screen', async () => {
    await router.push('/mfa');
    const auth = useAuthStore();
    auth.mfaChallenge = { status: 'mfa_required', expires_in: 300 };
    vi.spyOn(auth, 'verifyMfa').mockImplementation(async () => {
      beginSession('fixture-user');
      auth.status = 'authenticated';
    });
    const wrapper = mount(MfaChallengeView, { global: { plugins: [router, i18n] } });
    let finish!: () => void;
    const animation = {
      finished: new Promise<void>((resolve) => {
        finish = resolve;
      }),
    };
    Object.defineProperty(wrapper.get('.mfa-pin__cells').element, 'getAnimations', {
      value: () => [animation],
    });

    await wrapper.get('#mfa-code').setValue('123456');
    await flushPromises();
    expect(wrapper.find('.mfa-pin--success').exists()).toBe(true);
    expect(wrapper.get('[role="status"]').text()).toBe(i18n.global.t('auth.mfaVerified'));
    expect(router.currentRoute.value.name).toBe('mfa');
    finish();
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('cabinet');
    wrapper.unmount();
  });

  it('validates and submits recovery code in recovery mode', async () => {
    const auth = useAuthStore();
    auth.mfaChallenge = {
      status: 'mfa_required',
      expires_in: 300,
    };
    const verifySpy = vi.spyOn(auth, 'verifyMfa').mockResolvedValue(undefined);

    const wrapper = mount(MfaChallengeView, {
      global: {
        plugins: [router, i18n],
      },
    });

    // Switch to recovery mode
    await wrapper.find('#mfa-toggle-recovery').trigger('click');

    // Reject if empty
    await wrapper.find('form').trigger('submit');
    expect(verifySpy).not.toHaveBeenCalled();

    // Submit valid recovery code
    await wrapper.find('#mfa-recovery').setValue('rec-code-1234');
    await wrapper.find('form').trigger('submit');
    expect(verifySpy).toHaveBeenCalledWith(undefined, 'rec-code-1234', expect.any(AbortSignal));
  });
});
