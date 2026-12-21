import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia, type Pinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { forgetBrowserSession } from '@/core/admin/browserSession';
import { commercialAccount, commercialAuth } from '@/core/api';
import { coreAdminAuth, type CoreBrowserSession } from '@/shared/api/core/adminAuth';
import { ApiError } from '@/shared/api/errors';
import { endSession } from './session';
import { useAuthStore } from './authStore';
import { hasPlatformSessionHint, platformSessionHint, usePlatformSession } from './platformSession';

const user = {
  id: 'personal',
  email: 'member@example.test',
  status: 'active' as const,
  email_verified_at: '2026-01-01T00:00:00Z',
  last_login_at: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
};

function restoreWorkspace(platformUserId?: string) {
  sessionStorage.setItem('platform.core.browser-tab', '11111111-1111-4111-8111-111111111111');
  const session: CoreBrowserSession = {
    accessToken: 'workspace-access',
    refreshToken: 'workspace-refresh',
    sessionExpiresAt: '2099-01-01',
    accessExpiresAt: '2099-01-01',
    sessionId: 'session',
    identity: {
      account: { id: 'workspace-member', personId: null, platformUserId },
      roles: ['core.member'],
      permissions: ['chat.use'],
      locale: null,
      timezone: null,
      sessionId: 'session',
    },
  };
  return vi.spyOn(coreAdminAuth, 'restoreBrowserSession').mockResolvedValue(session);
}

let pinia: Pinia;
beforeEach(() => {
  pinia = createPinia();
  setActivePinia(pinia);
  vi.spyOn(commercialAccount, 'me').mockResolvedValue(user);
  vi.spyOn(coreAdminAuth, 'logout').mockResolvedValue(undefined);
});
afterEach(() => {
  disposePinia(pinia);
  vi.restoreAllMocks();
  endSession();
  coreAdminSession.clear();
  forgetBrowserSession();
  localStorage.removeItem(platformSessionHint);
});

describe('Platform browser session', () => {
  it('keeps the existing workspace while a temporary account service failure is retried', async () => {
    const restore = restoreWorkspace(user.id);
    vi.mocked(commercialAccount.me).mockRejectedValueOnce(new ApiError(503, 'unavailable', ''));
    const session = usePlatformSession();
    await session.restore(true);
    expect(session.restoreBlocked).toBe(true);
    expect(session.linked).toBe(false);
    expect(coreAdminAuth.logout).not.toHaveBeenCalled();
    await session.restore(true, true);
    expect(restore).toHaveBeenCalledOnce();
    expect(session.restoreBlocked).toBe(false);
    expect(session.linked).toBe(true);
    expect(hasPlatformSessionHint()).toBe(true);
  });

  it('does not combine an organization session and an unrelated browser cookie', async () => {
    restoreWorkspace();
    localStorage.setItem(platformSessionHint, '1');
    const session = usePlatformSession();
    await session.restore(true);
    expect(commercialAccount.me).not.toHaveBeenCalled();
    expect(session.hasPersonalAccount).toBe(false);
    expect(useAdminAuthStore().isAuthenticated).toBe(true);
  });

  it('drops the previous workspace after the browser account changes', async () => {
    restoreWorkspace('previous');
    const session = usePlatformSession();
    await session.restore(true);
    expect(coreAdminAuth.logout).toHaveBeenCalledOnce();
    expect(session.linked).toBe(false);
    expect(session.workspaceUnavailable).toBe(true);
    expect(useAdminAuthStore().identity).toBeNull();
    expect(useAuthStore().currentUser?.id).toBe(user.id);
  });

  it('coalesces simultaneous visits and discards a pending sign-in on account change', async () => {
    const session = usePlatformSession();
    const core = useAdminAuthStore();
    const cancel = vi.spyOn(core, 'cancelPendingAuthentication');
    let reject!: (error: Error) => void;
    const pending = new Promise<void>((_, fail) => {
      reject = fail;
    });
    const login = vi.spyOn(core, 'loginWithWorkspace').mockImplementation(() => pending);
    const visits = Promise.all([session.restore(true), session.restore(true)]);
    await vi.waitFor(() => expect(login).toHaveBeenCalledOnce());
    useAuthStore().reset();
    reject(new Error('interrupted'));
    await visits;
    expect(cancel).toHaveBeenCalledOnce();
    expect(commercialAccount.me).toHaveBeenCalledOnce();
    expect(session.hasPersonalAccount).toBe(false);
    expect(session.workspaceUnavailable).toBe(false);
  });

  it('distinguishes workspace rate limiting and clears it on a new attempt', async () => {
    restoreWorkspace(user.id);
    const session = usePlatformSession();
    await session.restore(true);
    const login = vi
      .spyOn(useAdminAuthStore(), 'loginWithWorkspace')
      .mockRejectedValueOnce(new ApiError(429, 'auth.rate_limited', ''))
      .mockRejectedValueOnce(new ApiError(503, 'auth.login_unavailable', ''));
    coreAdminSession.notifyUnauthorized();
    await session.restore(true, true);
    expect(session.workspaceFailure).toBe('rate-limited');
    expect(session.hasPersonalAccount).toBe(true);
    await session.restore(true);
    expect(login).toHaveBeenCalledOnce();
    await session.restore(true, true);
    expect(login).toHaveBeenCalledTimes(2);
    expect(session.workspaceFailure).toBe('unavailable');
    endSession();
    expect(session.workspaceFailure).toBeNull();
  });

  it('does not recreate revoked access during navigation and allows explicit recovery', async () => {
    restoreWorkspace(user.id);
    const session = usePlatformSession();
    await session.restore(true);
    const login = vi
      .spyOn(useAdminAuthStore(), 'loginWithWorkspace')
      .mockRejectedValue(new Error('unavailable'));
    coreAdminSession.notifyUnauthorized();
    await session.restore(true);
    expect(session.workspaceUnavailable).toBe(true);
    expect(login).not.toHaveBeenCalled();
    await session.restore(true, true);
    expect(login).toHaveBeenCalledOnce();
    expect(session.hasPersonalAccount).toBe(true);
  });

  it('reports an interrupted logout and lets the user finish signing out', async () => {
    restoreWorkspace(user.id);
    const session = usePlatformSession();
    await session.restore(true);
    const logout = vi
      .spyOn(commercialAuth, 'logout')
      .mockRejectedValueOnce(new Error('interrupted'))
      .mockResolvedValue(undefined);
    await expect(session.logout()).rejects.toThrow('interrupted');
    expect(session.workspaceUnavailable).toBe(true);
    expect(session.hasPersonalAccount).toBe(true);
    await session.logout();
    expect(coreAdminAuth.logout).toHaveBeenCalledOnce();
    expect(logout).toHaveBeenCalledTimes(2);
    expect(session.hasPersonalAccount).toBe(false);
    expect(hasPlatformSessionHint()).toBe(false);
    expect(coreAdminSession.accessToken()).toBeNull();
  });
});
