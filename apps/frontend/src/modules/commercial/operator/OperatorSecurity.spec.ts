import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { operatorEn } from '@/shared/i18n/operator';
import OperatorSecurity from './OperatorSecurity.vue';

const { beginTotpSetup, confirmTotpSetup, reauthenticate, passkeys } = vi.hoisted(() => ({
  beginTotpSetup: vi.fn(),
  confirmTotpSetup: vi.fn(),
  reauthenticate: vi.fn(),
  passkeys: vi.fn(),
}));

vi.mock('@/shared/api/commercial/auth', () => ({
  createCommercialAuthApi: () => ({ beginTotpSetup, confirmTotpSetup, reauthenticate, passkeys }),
}));
vi.mock('./session', async () => {
  const { ref } = await import('vue');
  return { operatorHttp: {}, operatorEpoch: ref(0) };
});

it('only requests credentials when opening security on the main operator page', async () => {
  passkeys.mockResolvedValue([]);
  const wrapper = mount(OperatorSecurity, {
    props: { managePasskeys: true },
    global: { plugins: [i18n] },
  });
  try {
    expect(passkeys).not.toHaveBeenCalled();
    expect(wrapper.find('input[type="password"]').exists()).toBe(false);
    await wrapper.get('button[aria-expanded]').trigger('click');
    await flushPromises();
    const confirmation = wrapper.get('input[id$="operator-reauth-password"]').element;
    expect(passkeys).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).toContain(i18n.global.t('coreCredentials.add'));
    await wrapper.setProps({ managePasskeys: false });
    expect(wrapper.text()).not.toContain(i18n.global.t('coreCredentials.add'));
    await wrapper.get('button[aria-expanded]').trigger('click');
    expect(wrapper.get('[role="region"]').attributes('inert')).toBeDefined();
    await wrapper.get('button[aria-expanded]').trigger('click');
    expect(wrapper.get('input[id$="operator-reauth-password"]').element).toBe(confirmation);
  } finally {
    wrapper.unmount();
  }
});

it('submits the code from each operator security form independently', async () => {
  beginTotpSetup.mockResolvedValue({
    factor_id: 'fixture-factor',
    secret: 'FIXTUREONLY',
    otpauth_uri: 'otpauth://totp/Platform:fixture?secret=FIXTUREONLY',
  });
  confirmTotpSetup.mockResolvedValue({ recovery_codes: [] });
  reauthenticate.mockResolvedValue(undefined);
  const wrapper = mount(OperatorSecurity, { global: { plugins: [i18n] } });
  try {
    await wrapper.get('button[aria-expanded]').trigger('click');
    const enroll = wrapper.findAll('button').find((button) => button.text() === operatorEn.enroll);
    expect(enroll).toBeDefined();
    await enroll!.trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="authenticator-setup-secret"]').text()).toBe('FIXTUREONLY');

    await wrapper.get('input[id$="operator-reauth-password"]').setValue('Fixture password');
    await wrapper.get('input[id$="operator-reauth-code"]').setValue('111111');
    await wrapper.get('input[id$="operator-setup-code"]').setValue('222222');
    const [reauthForm, setupForm] = wrapper.findAll('form');

    await reauthForm!.trigger('submit');
    await flushPromises();
    expect(reauthenticate).toHaveBeenCalledExactlyOnceWith({
      password: 'Fixture password',
      code: '111111',
    });
    await setupForm!.trigger('submit');
    await flushPromises();
    expect(confirmTotpSetup).toHaveBeenCalledExactlyOnceWith('fixture-factor', '222222');
    expect(wrapper.find('[data-testid="authenticator-setup-secret"]').exists()).toBe(false);

    await wrapper.get('input[id$="operator-reauth-password"]').setValue('Fixture password');
    await wrapper.get('input[id$="operator-reauth-code"]').setValue('333333');
    const recoveryMode = reauthForm!
      .findAll('button[type=button]')
      .find((button) => button.text() === i18n.global.t('auth.mfaUseRecovery'));
    expect(recoveryMode).toBeDefined();
    await recoveryMode!.trigger('click');
    await wrapper.get('input[id$="operator-reauth-recovery"]').setValue('fixture-backup');
    expect(reauthenticate).toHaveBeenCalledTimes(1);
    await reauthForm!.trigger('submit');
    await flushPromises();
    expect(reauthenticate).toHaveBeenLastCalledWith({
      password: 'Fixture password',
      recoveryCode: 'fixture-backup',
    });
  } finally {
    wrapper.unmount();
  }
});
