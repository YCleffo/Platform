import { flushPromises, mount } from '@vue/test-utils';
import { computed, defineComponent, ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { useBillingCommand } from './useBillingCommand';

function fixture() {
  const account = ref('a');
  const load = vi.fn(async () => {});
  const toast = vi.fn();
  let command!: ReturnType<typeof useBillingCommand>;
  const wrapper = mount(
    defineComponent({
      setup() {
        command = useBillingCommand({
          accountId: computed(() => account.value),
          load,
          showToast: toast,
        });
        return () => null;
      },
    }),
  );
  return { account, command, load, toast, wrapper };
}

describe('billing command decisions', () => {
  it('distinguishes enrollment, domain errors and uncertain network requests', async () => {
    const { command, load, wrapper } = fixture();
    for (const [error, kind] of [
      [new ApiError(403, 'mfa_enrollment_required', 'enroll'), 'enrollment'],
      [new ApiError(409, 'operation_rejected', 'conflict'), 'domain'],
      [new NetworkError(), 'network'],
    ] as const) {
      await command.perform(async () => {
        throw error;
      });
      expect(command.actionFailure.value).toBe(kind);
      expect(command.reauthOpen.value).toBe(false);
    }
    const charge = vi.fn(async () => {});
    await command.perform(charge);
    expect(charge).not.toHaveBeenCalled();
    expect(load).not.toHaveBeenCalled();
    command.clearFailure();
    await command.perform(charge);
    expect(charge).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('uses the same confirmed operation once after recent auth even with double confirmation', async () => {
    const { command, load, toast, wrapper } = fixture();
    const action = vi
      .fn(async () => {})
      .mockRejectedValueOnce(new ApiError(403, 'recent_authentication_required', 'step up'));
    command.askConfirm('Cancel', 'Subscription ends', 'Continue', action, 'Done');
    const finishing = command.confirm();
    await command.confirm();
    await flushPromises();
    expect(command.reauthOpen.value).toBe(true);
    expect(command.actionBusy.value).toBe(true);
    expect(action).toHaveBeenCalledTimes(1);
    await command.onReauthenticated();
    await finishing;
    expect(action).toHaveBeenCalledTimes(2);
    expect(load).toHaveBeenCalledTimes(1);
    expect(toast).toHaveBeenCalledWith('Done');
    wrapper.unmount();
  });

  it('drops both confirmations and pending authentication intents on account changes', async () => {
    const { account, command, wrapper } = fixture();
    const first = vi.fn(async () => {});
    command.askConfirm('Cancel', 'Terms', 'Continue', first);
    account.value = 'b';
    await command.confirm();
    expect(first).not.toHaveBeenCalled();

    const second = vi.fn().mockRejectedValue(new ApiError(403, 'recent_mfa_required', 'step up'));
    const inFlight = command.perform(second);
    await flushPromises();
    expect(command.reauthOpen.value).toBe(true);
    account.value = 'c';
    await command.onReauthenticated();
    await inFlight;
    expect(second).toHaveBeenCalledTimes(1);
    expect(command.actionBusy.value).toBe(false);
    expect(command.actionError.value).toBeNull();
    wrapper.unmount();
  });
});
