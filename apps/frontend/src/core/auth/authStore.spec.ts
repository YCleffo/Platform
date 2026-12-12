import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { commercialAccount, commercialAuth } from '@/core/api';
import { endSession, getSessionPrincipal } from './session';
import { MfaChallengeMissingError, useAuthStore } from './authStore';
import { ApiError, NetworkError } from '@/shared/api/errors';
import type { CurrentUser } from '@/shared/types';

vi.mock('@/core/api', () => ({
  commercialAuth: {
    login: vi.fn(),
    register: vi.fn(),
    resendVerification: vi.fn(),
    verifyEmail: vi.fn(),
    verifyMfaLogin: vi.fn(),
    logout: vi.fn(),
  },
  commercialAccount: {
    me: vi.fn(),
    listAccounts: vi.fn(),
    getAccount: vi.fn(),
    createAccount: vi.fn(),
  },
  commercialCatalog: { listPlans: vi.fn() },
}));

const user = (id: string): CurrentUser => ({
  id,
  email: `${id}@example.test`,
  status: 'active',
  email_verified_at: '2026-01-01T00:00:00Z',
  last_login_at: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
});

const authenticated = { status: 'authenticated' } as const;

const mfaChallenge = {
  status: 'mfa_required',
  expires_in: 300,
} as const;

describe('authStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    endSession();
    vi.resetAllMocks();
  });

  it('loads the existing server session once without reading a browser credential', async () => {
    vi.mocked(commercialAccount.me).mockResolvedValue(user('restored'));
    const store = useAuthStore();
    await Promise.all([store.restoreBrowserSession(), store.restoreBrowserSession()]);

    expect(commercialAccount.me).toHaveBeenCalledOnce();
    expect(store.currentUser).toEqual(user('restored'));
    expect(store.isAuthenticated).toBe(true);
    expect(commercialAuth.login).not.toHaveBeenCalled();
  });

  it('offers retry on network failure but requires sign-in after the server denies the session', async () => {
    vi.mocked(commercialAccount.me)
      .mockRejectedValueOnce(new NetworkError())
      .mockRejectedValueOnce(new ApiError(401, 'authentication_required', ''));
    const store = useAuthStore();
    await store.restoreBrowserSession();
    expect(store.restoreUnavailable).toBe(true);
    expect(store.isAuthenticated).toBe(false);
    await store.restoreBrowserSession();
    expect(commercialAccount.me).toHaveBeenCalledTimes(1);

    await store.restoreBrowserSession(true);
    expect(store.restoreUnavailable).toBe(false);
    expect(store.isAuthenticated).toBe(false);
    expect(commercialAccount.me).toHaveBeenCalledTimes(2);
  });

  it('discards a late session check after logout', async () => {
    let finish!: (value: CurrentUser) => void;
    vi.mocked(commercialAccount.me).mockReturnValue(
      new Promise<CurrentUser>((resolve) => {
        finish = resolve;
      }),
    );
    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);
    const store = useAuthStore();
    const pending = store.restoreBrowserSession();
    await store.logout();
    finish(user('previous'));
    await pending;

    expect(store.isAuthenticated).toBe(false);
    expect(getSessionPrincipal()).toBeNull();
    expect(store.currentUser).toBeNull();
  });

  it('authenticates after login and loads the user context', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');

    expect(store.status).toBe('authenticated');
    expect(store.isAuthenticated).toBe(true);
    expect(store.currentUser?.id).toBe('a');
    expect(getSessionPrincipal()).toBe('a');
  });

  it('enters mfa_required without establishing a session', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(mfaChallenge);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');

    expect(store.status).toBe('mfa_required');
    expect(store.mfaChallenge).toEqual({ status: 'mfa_required', expires_in: 300 });
    expect(store.isAuthenticated).toBe(false);
    expect(getSessionPrincipal()).toBeNull();
  });

  it('completes login after a successful MFA challenge', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(mfaChallenge);
    vi.mocked(commercialAuth.verifyMfaLogin).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    await store.verifyMfa('123456');

    expect(store.status).toBe('authenticated');
    expect(store.mfaChallenge).toBeNull();
    expect(getSessionPrincipal()).toBe('a');
  });

  it('does not activate the UI session when profile lookup fails', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockRejectedValue(new ApiError(500, 'server_error', 'boom'));

    const store = useAuthStore();
    await expect(store.login('a@example.test', 'password12345')).rejects.toBeInstanceOf(ApiError);

    expect(store.status).toBe('anonymous');
    expect(store.isAuthenticated).toBe(false);
    expect(getSessionPrincipal()).toBeNull();
  });

  it('clears all authentication state on logout', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    await store.logout();

    expect(store.status).toBe('anonymous');
    expect(store.currentUser).toBeNull();
    expect(getSessionPrincipal()).toBeNull();
  });

  it('never exposes the previous user after switching accounts', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me)
      .mockResolvedValueOnce(user('a'))
      .mockResolvedValueOnce(user('b'));
    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    expect(store.currentUser?.id).toBe('a');

    await store.logout();
    await store.login('b@example.test', 'password12345');
    expect(store.currentUser?.id).toBe('b');
  });

  it('rejects verifyMfa when no challenge is active', async () => {
    const store = useAuthStore();
    await expect(store.verifyMfa('123456')).rejects.toBeInstanceOf(MfaChallengeMissingError);
  });

  it('ignores a login that resolves after a newer login', async () => {
    let resolveFirst: (value: typeof authenticated) => void = () => {};
    let resolveSecond: (value: typeof authenticated) => void = () => {};
    const firstAttempt = new Promise<typeof authenticated>((resolve) => {
      resolveFirst = resolve;
    });
    const secondAttempt = new Promise<typeof authenticated>((resolve) => {
      resolveSecond = resolve;
    });
    vi.mocked(commercialAuth.login)
      .mockReturnValueOnce(firstAttempt)
      .mockReturnValueOnce(secondAttempt);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('b'));

    const store = useAuthStore();
    const first = store.login('a@example.test', 'password12345');
    const second = store.login('b@example.test', 'password12345');

    resolveSecond(authenticated);
    await second;
    resolveFirst(authenticated);
    await first.catch(() => undefined);

    expect(store.status).toBe('authenticated');
    expect(getSessionPrincipal()).toBe('b');
    expect(store.currentUser?.id).toBe('b');
  });

  it('ignores a login that finishes after logout', async () => {
    let resolveLogin: (value: typeof authenticated) => void = () => {};
    const pending = new Promise<typeof authenticated>((resolve) => {
      resolveLogin = resolve;
    });
    vi.mocked(commercialAuth.login).mockReturnValueOnce(pending);
    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);

    const store = useAuthStore();
    const login = store.login('a@example.test', 'password12345');
    await store.logout();
    resolveLogin(authenticated);
    await login.catch(() => undefined);

    expect(store.status).toBe('anonymous');
    expect(getSessionPrincipal()).toBeNull();
    expect(store.currentUser).toBeNull();
  });

  it('ignores an MFA result after the session was reset', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(mfaChallenge);
    let resolveVerify: (value: typeof authenticated) => void = () => {};
    const pending = new Promise<typeof authenticated>((resolve) => {
      resolveVerify = resolve;
    });
    vi.mocked(commercialAuth.verifyMfaLogin).mockReturnValueOnce(pending);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    expect(store.status).toBe('mfa_required');

    const verify = store.verifyMfa('123456');
    store.reset();
    resolveVerify(authenticated);
    await verify.catch(() => undefined);

    expect(store.status).toBe('anonymous');
    expect(getSessionPrincipal()).toBeNull();
  });

  it('clears local state only after the server confirms logout', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    let resolveLogout!: () => void;
    const pending = new Promise<void>((resolve) => {
      resolveLogout = resolve;
    });
    vi.mocked(commercialAuth.logout).mockReturnValueOnce(pending);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    const logout = store.logout();
    expect(store.status).toBe('signing_out');
    expect(commercialAuth.logout).toHaveBeenCalledWith('a');

    resolveLogout();
    await logout;
    expect(store.status).toBe('anonymous');
    expect(store.currentUser).toBeNull();
    expect(getSessionPrincipal()).toBeNull();
  });

  it('does not claim server logout succeeded during a network failure', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    vi.mocked(commercialAuth.logout).mockRejectedValueOnce(new NetworkError());

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    await expect(store.logout()).rejects.toBeInstanceOf(NetworkError);
    expect(store.status).toBe('authenticated');
    expect(getSessionPrincipal()).toBe('a');
  });

  it('allows a new login while the previous logout request is pending', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    let resolveLogout: () => void = () => {};
    const pendingLogout = new Promise<void>((resolve) => {
      resolveLogout = resolve;
    });
    vi.mocked(commercialAuth.logout).mockReturnValueOnce(pendingLogout);

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    const logout = store.logout();

    vi.mocked(commercialAuth.login).mockResolvedValueOnce(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValueOnce(user('b'));
    await store.login('b@example.test', 'password12345');
    expect(store.currentUser?.id).toBe('b');
    expect(getSessionPrincipal()).toBe('b');

    resolveLogout();
    await logout;
    expect(store.currentUser?.id).toBe('b');
    expect(getSessionPrincipal()).toBe('b');
  });

  it('ignores refreshUser after logout', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    let resolveMe: (value: CurrentUser) => void = () => {};
    const pendingMe = new Promise<CurrentUser>((resolve) => {
      resolveMe = resolve;
    });

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    vi.mocked(commercialAccount.me).mockReturnValueOnce(pendingMe);

    const refresh = store.refreshUser();
    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);
    await store.logout();
    resolveMe(user('stale'));
    await refresh;

    expect(store.status).toBe('anonymous');
    expect(store.currentUser).toBeNull();
  });

  it('ignores refreshUser after a different user logs in', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    let resolveMe: (value: CurrentUser) => void = () => {};
    const pendingMe = new Promise<CurrentUser>((resolve) => {
      resolveMe = resolve;
    });

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    vi.mocked(commercialAccount.me).mockReturnValueOnce(pendingMe);
    const refresh = store.refreshUser();

    vi.mocked(commercialAuth.logout).mockResolvedValue(undefined);
    await store.logout();
    vi.mocked(commercialAuth.login).mockResolvedValueOnce(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValueOnce(user('b'));
    await store.login('b@example.test', 'password12345');

    resolveMe(user('a-stale'));
    await refresh;

    expect(store.currentUser?.id).toBe('b');
    expect(getSessionPrincipal()).toBe('b');
  });

  it('applies only the newest concurrent refreshUser result', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));
    let resolveFirst: (value: CurrentUser) => void = () => {};
    let resolveSecond: (value: CurrentUser) => void = () => {};
    const first = new Promise<CurrentUser>((resolve) => {
      resolveFirst = resolve;
    });
    const second = new Promise<CurrentUser>((resolve) => {
      resolveSecond = resolve;
    });

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    vi.mocked(commercialAccount.me).mockReturnValueOnce(first).mockReturnValueOnce(second);

    const firstRun = store.refreshUser();
    const secondRun = store.refreshUser();
    resolveSecond(user('new'));
    await secondRun;
    resolveFirst(user('old'));
    await firstRun;

    expect(store.currentUser?.id).toBe('new');
  });

  it('rethrows a current refreshUser error without clearing the user', async () => {
    vi.mocked(commercialAuth.login).mockResolvedValue(authenticated);
    vi.mocked(commercialAccount.me).mockResolvedValue(user('a'));

    const store = useAuthStore();
    await store.login('a@example.test', 'password12345');
    vi.mocked(commercialAccount.me).mockRejectedValueOnce(
      new ApiError(500, 'server_error', 'boom'),
    );

    await expect(store.refreshUser()).rejects.toBeInstanceOf(ApiError);
    expect(store.currentUser?.id).toBe('a');
  });
});
