import { beforeEach, describe, expect, it, vi } from 'vitest';

const { revokePushSubscription } = vi.hoisted(() => ({
  revokePushSubscription: vi.fn(),
}));

vi.mock('@/shared/api/notificationsApi', () => ({
  notificationsApi: { revokePushSubscription },
}));

import { revokePushRegistrationsForLogout } from './pushSession';

describe('revokePushRegistrationsForLogout', () => {
  beforeEach(() => {
    revokePushSubscription.mockReset();
    revokePushSubscription.mockResolvedValue(undefined);
  });

  it('revokes every stored browser registration before removing local keys', async () => {
    localStorage.setItem('platform.webPush:org-a:person-a', 'sub-a');
    localStorage.setItem('platform.webPush:org-b:person-a', 'sub-b');
    localStorage.setItem('platform.webPushIntent', '1');

    await revokePushRegistrationsForLogout();

    expect(revokePushSubscription).toHaveBeenCalledTimes(2);
    expect(revokePushSubscription).toHaveBeenCalledWith('org-a', 'sub-a', expect.any(AbortSignal));
    expect(revokePushSubscription).toHaveBeenCalledWith('org-b', 'sub-b', expect.any(AbortSignal));
    expect(localStorage.getItem('platform.webPush:org-a:person-a')).toBeNull();
    expect(localStorage.getItem('platform.webPush:org-b:person-a')).toBeNull();
    expect(localStorage.getItem('platform.webPushIntent')).toBeNull();
  });

  it('removes keys even when server revocation fails', async () => {
    revokePushSubscription.mockRejectedValueOnce(new Error('offline'));
    localStorage.setItem('platform.webPush:org-a:person-a', 'sub-a');

    await revokePushRegistrationsForLogout();

    expect(localStorage.getItem('platform.webPush:org-a:person-a')).toBeNull();
  });

  it('does not call the API when this browser has no registrations', async () => {
    await revokePushRegistrationsForLogout();
    expect(revokePushSubscription).not.toHaveBeenCalled();
  });
});
