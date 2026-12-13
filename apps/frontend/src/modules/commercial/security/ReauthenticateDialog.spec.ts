import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import { commercialAuth } from '@/core/api';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import ReauthenticateDialog from './ReauthenticateDialog.vue';

let unmount: () => void;
afterEach(() => {
  unmount();
  vi.restoreAllMocks();
});

async function render() {
  const wrapper = mount(ReauthenticateDialog, {
    props: { modelValue: true },
    attachTo: document.body,
    global: { plugins: [i18n], stubs: { RouterLink: true } },
  });
  unmount = () => wrapper.unmount();
  await flushPromises();
  const dialog = new DOMWrapper(document.querySelector<HTMLElement>('[role="dialog"]')!);
  const password = dialog.get<HTMLInputElement>('#reauth-password');
  expect(document.activeElement).toBe(password.element);
  await password.setValue('Fixture password');
  async function submit() {
    dialog.get<HTMLButtonElement>('button[type=submit]').element.focus();
    await dialog.get('form').trigger('submit');
    await flushPromises();
  }
  return { dialog, submit };
}

it('focuses the newly requested code after the status probe failed', async () => {
  vi.spyOn(commercialAuth, 'mfaStatus').mockRejectedValue(new NetworkError());
  vi.spyOn(commercialAuth, 'reauthenticate').mockRejectedValue(
    new ApiError(422, 'mfa_method_required', 'MFA required'),
  );
  const { dialog, submit } = await render();
  expect(dialog.find('#reauth-code').exists()).toBe(false);
  await submit();
  expect(document.activeElement).toBe(dialog.get('#reauth-code').element);
});

it('focuses empty or rejected codes in both authenticator and recovery modes', async () => {
  vi.spyOn(commercialAuth, 'mfaStatus').mockResolvedValue({
    enabled: true,
    factor_id: 'fixture-factor',
    recovery_codes_remaining: 2,
  });
  const verify = vi
    .spyOn(commercialAuth, 'reauthenticate')
    .mockRejectedValue(new ApiError(422, 'mfa_code_invalid', 'Invalid code'));
  const { dialog, submit } = await render();
  await submit();
  expect(verify).not.toHaveBeenCalled();
  const code = dialog.get('#reauth-code');
  expect(document.activeElement).toBe(code.element);
  await code.setValue('123456');
  await submit();
  expect(verify).toHaveBeenCalledTimes(1);
  expect(document.activeElement).toBe(code.element);
  await dialog
    .findAll('button')
    .find((button) => button.text() === i18n.global.t('auth.mfaUseRecovery'))!
    .trigger('click');
  const recovery = dialog.get('#reauth-recovery');
  await submit();
  expect(verify).toHaveBeenCalledTimes(1);
  expect(document.activeElement).toBe(recovery.element);
  await recovery.setValue('fixture-backup');
  await submit();
  expect(verify).toHaveBeenCalledTimes(2);
  expect(document.activeElement).toBe(recovery.element);
});
