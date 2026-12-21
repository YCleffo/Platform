import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import {
  coreAdminAuth,
  type CoreAdminLoginResult,
  type CoreAdminIdentity,
} from '@/shared/api/core/adminAuth';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminSession } from './session';
import { useAdminAuthStore } from './adminAuthStore';
import { ApiError, SupersededOperationError } from '@/shared/api/errors';
import { authenticatePasskey } from '@/shared/webauthn';

vi.mock('@/shared/api/core/adminAuth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/shared/api/core/adminAuth')>()),
  coreAdminAuth: {
    login: vi.fn(),
    me: vi.fn(),
    restoreBrowserSession: vi.fn(),
    verifyMfa: vi.fn(),
    completeRequiredPasswordChange: vi.fn(),
    logout: vi.fn(),
    startPasskeyAuthentication: vi.fn(),
    completePasskeyAuthentication: vi.fn(),
  },
}));
vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { get: vi.fn(), patch: vi.fn() } }));
vi.mock('@/shared/webauthn', () => ({ authenticatePasskey: vi.fn() }));
const tokens = (id: string): CoreAdminLoginResult => ({
  status: 'authenticated',
  accessToken: `access-${id}`,
  refreshToken: `refresh-${id}`,
  accessExpiresAt: '2099-01-01',
  sessionExpiresAt: '2099-01-01',
  sessionId: `session-${id}`,
});
const me = (id: string, personId: string | null = null): CoreAdminIdentity => ({
  account: { id, personId },
  roles: [],
  permissions: [],
  locale: 'en',
  timezone: 'UTC',
  sessionId: `session-${id}`,
});
const profile = (personId: string, givenName: string) => ({
  person: {
    id: personId,
    givenName,
    familyName: 'Fixture',
    middleName: null,
    displayName: null,
    birthDate: null,
    jobTitle: null,
  },
  avatarBase64: null,
});
function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (error: unknown) => void;
  const promise = new Promise<T>((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return { promise, resolve, reject };
}
beforeEach(() => {
  setActivePinia(createPinia());
  coreAdminSession.clear();
  sessionStorage.clear();
  vi.resetAllMocks();
});

describe('Core sign-in lifecycle', () => {
  it('uses the available profile name without inventing personal details', () => {
    const store = useAdminAuthStore();
    const empty = { ...profile('member', '').person, familyName: '' };
    store.profile = { person: empty, avatarBase64: null };
    expect(store.displayName).toBeNull();
    store.profile.person.givenName = 'Alex';
    expect(store.displayName).toBe('Alex');
    store.profile.person.familyName = 'Member';
    expect(store.displayName).toBe('Alex Member');
    store.profile.person.displayName = 'Sam';
    expect(store.displayName).toBe('Sam');
  });

  it('updates roles once on refocus and ignores late grants after changing accounts', async () => {
    const store = useAdminAuthStore();
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue({ ...me('a'), roles: ['core.superadmin'] });
    await store.login('a', 'test');
    const revoked = deferred<CoreAdminIdentity>();
    vi.mocked(coreAdminHttp.get).mockReturnValueOnce(revoked.promise);
    const refresh = Promise.all([store.refreshAccess(), store.refreshAccess()]);
    expect(coreAdminHttp.get).toHaveBeenCalledTimes(1);
    expect(store.can('accounts.read')).toBe(true);
    revoked.resolve({ ...me('a'), permissions: ['chat.use'] });
    await refresh;
    expect(store.can('accounts.read')).toBe(false);
    expect(store.can('chat.use')).toBe(true);

    const previous = deferred<CoreAdminIdentity>();
    vi.mocked(coreAdminHttp.get).mockReturnValueOnce(previous.promise);
    const pending = store.refreshAccess();
    const signal = vi.mocked(coreAdminHttp.get).mock.calls.at(-1)?.[1];
    await store.logout();
    expect(signal?.aborted).toBe(true);
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('b'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('b'));
    await store.login('b', 'test');
    previous.resolve({ ...me('a'), roles: ['core.superadmin'] });
    await pending;
    expect(store.identity?.account.id).toBe('b');
    expect(store.can('accounts.read')).toBe(false);
  });

  it('discards an in-flight permission read that predates an invitation', async () => {
    const store = useAdminAuthStore();
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a'));
    await store.login('a', 'test');
    const stale = deferred<CoreAdminIdentity>();
    vi.mocked(coreAdminHttp.get)
      .mockReturnValueOnce(stale.promise)
      .mockResolvedValueOnce({ ...me('a'), permissions: ['chat.use', 'notifications.use'] });
    const first = store.refreshAccess();
    const signal = vi.mocked(coreAdminHttp.get).mock.calls.at(-1)?.[1];
    await store.refreshAccess({ afterChange: true });
    expect(signal?.aborted).toBe(true);
    stale.resolve(me('a'));
    await first;
    expect(store.can('notifications.use')).toBe(true);
    expect(store.can('chat.use')).toBe(true);
  });

  it('drops the session if an access response belongs to a different person', async () => {
    const store = useAdminAuthStore();
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a', 'person-a'));
    await store.login('a', 'test');
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce(me('a', 'person-b'));
    await expect(store.refreshAccess()).rejects.toBeInstanceOf(SupersededOperationError);
    expect(store.identity).toBeNull();
    expect(coreAdminSession.accessToken()).toBeNull();
  });

  it('accepts account preferences in the current identity and prevents a second save while pending', async () => {
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a'));
    const response = deferred<{ locale: string; timezone: null; roles: string[] }>();
    vi.mocked(coreAdminHttp.patch).mockReturnValue(response.promise);
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'fixture');

    const saving = auth.savePreferences({ timezone: null });
    expect(auth.preferencesSaving).toBe(true);
    await expect(auth.savePreferences({ locale: 'ru-RU' })).rejects.toBeInstanceOf(
      SupersededOperationError,
    );
    expect(coreAdminHttp.patch).toHaveBeenCalledExactlyOnceWith(
      '/auth/me/preferences',
      { timezone: null },
      expect.any(AbortSignal),
    );
    response.resolve({ locale: 'en', timezone: null, roles: ['core.superadmin'] });
    expect(await saving).toEqual({ locale: 'en', timezone: null });
    expect(auth.identity).toEqual({ ...me('a'), timezone: null });
    expect(auth.preferencesSaving).toBe(false);
    expect(coreAdminAuth.me).toHaveBeenCalledOnce();
  });

  it('aborts a pending preference save on account change and ignores a late reply', async () => {
    vi.mocked(coreAdminAuth.login)
      .mockResolvedValueOnce(tokens('a'))
      .mockResolvedValueOnce(tokens('b'));
    vi.mocked(coreAdminAuth.me).mockResolvedValueOnce(me('a')).mockResolvedValueOnce(me('b'));
    const response = deferred<{ locale: string; timezone: string }>();
    vi.mocked(coreAdminHttp.patch).mockReturnValue(response.promise);
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'fixture');
    const saving = auth.savePreferences({ locale: 'ru-RU' });
    const signal = vi.mocked(coreAdminHttp.patch).mock.calls[0]?.[2];

    await auth.login('b@example.test', 'fixture');
    expect(signal?.aborted).toBe(true);
    response.resolve({ locale: 'ru-RU', timezone: 'Asia/Yekaterinburg' });
    await expect(saving).rejects.toBeInstanceOf(SupersededOperationError);
    expect(auth.identity).toEqual(me('b'));
    expect(auth.preferencesSaving).toBe(false);
  });

  it('shares browser recovery and restores the verified identity without another request', async () => {
    sessionStorage.setItem('platform.core.browser-tab', '11111111-1111-4111-8111-111111111111');
    const restored = { ...tokens('a'), identity: me('a') } as Awaited<
      ReturnType<typeof coreAdminAuth.restoreBrowserSession>
    >;
    vi.mocked(coreAdminAuth.restoreBrowserSession).mockResolvedValue(restored);
    const store = useAdminAuthStore();
    await Promise.all([store.restoreBrowserSession(), store.restoreBrowserSession()]);
    expect(store.isAuthenticated).toBe(true);
    expect(store.identity?.account.id).toBe('a');
    expect(coreAdminAuth.restoreBrowserSession).toHaveBeenCalledOnce();
    expect(coreAdminAuth.me).not.toHaveBeenCalled();
    expect(coreAdminAuth.login).not.toHaveBeenCalled();
    expect(coreAdminAuth.verifyMfa).not.toHaveBeenCalled();
  });

  it('keeps the browser marker after a transient fault but drops it for an expired session', async () => {
    const key = 'platform.core.browser-tab';
    const marker = '11111111-1111-4111-8111-111111111111';
    sessionStorage.setItem(key, marker);
    vi.mocked(coreAdminAuth.restoreBrowserSession)
      .mockRejectedValueOnce(new ApiError(503, 'http.service_unavailable', ''))
      .mockRejectedValueOnce(new ApiError(401, 'auth.refresh.invalid', ''));
    const store = useAdminAuthStore();
    await store.restoreBrowserSession();
    expect(store.restoreUnavailable).toBe(true);
    expect(sessionStorage.getItem(key)).toBe(marker);
    await store.restoreBrowserSession(true);
    expect(store.restoreUnavailable).toBe(false);
    expect(sessionStorage.getItem(key)).toBeNull();
    expect(store.isAuthenticated).toBe(false);
  });

  it('clears a stale tab marker when Core reports no active session and does not retry', async () => {
    const key = 'platform.core.browser-tab';
    sessionStorage.setItem(key, '11111111-1111-4111-8111-111111111111');
    vi.mocked(coreAdminAuth.restoreBrowserSession).mockResolvedValue(null);
    const store = useAdminAuthStore();
    await store.restoreBrowserSession();
    await store.restoreBrowserSession();

    expect(store.isAuthenticated).toBe(false);
    expect(store.restoreUnavailable).toBe(false);
    expect(coreAdminSession.accessToken()).toBeNull();
    expect(sessionStorage.getItem(key)).toBeNull();
    expect(coreAdminAuth.restoreBrowserSession).toHaveBeenCalledOnce();
  });

  it('keeps passkey MFA continuation in the same authentication state machine', async () => {
    vi.mocked(coreAdminAuth.startPasskeyAuthentication).mockResolvedValue({
      challenge: 'AQID',
      rpId: 'localhost',
      timeout: 300000,
      userVerification: 'required',
    });
    vi.mocked(authenticatePasskey).mockResolvedValue({ type: 'public-key' });
    vi.mocked(coreAdminAuth.completePasskeyAuthentication).mockResolvedValue({
      status: 'mfa_required',
      challengeToken: 'passkey-mfa',
    });
    const auth = useAdminAuthStore();
    await auth.loginWithPasskey();
    expect(auth.status).toBe('mfa_required');
    expect(auth.challengeToken).toBe('passkey-mfa');
    expect(coreAdminSession.accessToken()).toBeNull();
    expect(coreAdminAuth.me).not.toHaveBeenCalled();
    vi.mocked(coreAdminAuth.verifyMfa).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a'));
    await auth.verifyMfa('123456', null);
    expect(auth.isAuthenticated).toBe(true);
  });
  it('aborts a native passkey prompt on cancellation and ignores a late credential', async () => {
    const native = deferred<Record<string, unknown>>();
    vi.mocked(coreAdminAuth.startPasskeyAuthentication).mockResolvedValue({
      challenge: 'AQID',
      rpId: 'localhost',
      timeout: 300000,
      userVerification: 'required',
    });
    vi.mocked(authenticatePasskey).mockReturnValue(native.promise);
    const auth = useAdminAuthStore();
    const done = auth.loginWithPasskey().catch((error) => error);
    await vi.waitFor(() => expect(authenticatePasskey).toHaveBeenCalled());
    const signal = vi.mocked(authenticatePasskey).mock.calls[0]![1];
    auth.cancelPendingAuthentication();
    expect(signal.aborted).toBe(true);
    native.resolve({ type: 'public-key' });
    expect(await done).toBeInstanceOf(SupersededOperationError);
    expect(coreAdminAuth.completePasskeyAuthentication).not.toHaveBeenCalled();
    expect(auth.isAuthenticated).toBe(false);
  });
  it('retains the password-change challenge without creating a session', async () => {
    vi.mocked(coreAdminAuth.login).mockResolvedValue({
      status: 'password_change_required',
      challengeToken: 'change',
    });
    const auth = useAdminAuthStore();
    await auth.login(' a@example.test ', 'old password');
    expect(auth.status).toBe('password_change_required');
    expect(auth.challengeToken).toBe('change');
    expect(coreAdminSession.accessToken()).toBeNull();
    expect(coreAdminAuth.me).not.toHaveBeenCalled();
  });

  it('continues required password change through MFA before establishing a session', async () => {
    vi.mocked(coreAdminAuth.login).mockResolvedValue({
      status: 'password_change_required',
      challengeToken: 'change',
    });
    vi.mocked(coreAdminAuth.completeRequiredPasswordChange).mockResolvedValue({
      status: 'mfa_required',
      challengeToken: 'mfa',
    });
    vi.mocked(coreAdminAuth.verifyMfa).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a'));
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'old password');
    await auth.completeRequiredPasswordChange('old password', 'new password');
    expect(auth.status).toBe('mfa_required');
    expect(coreAdminSession.accessToken()).toBeNull();
    await auth.verifyMfa('123456', null);
    expect(auth.isAuthenticated).toBe(true);
    expect(auth.challengeToken).toBeNull();
    expect(coreAdminAuth.verifyMfa).toHaveBeenCalledWith(
      'mfa',
      '123456',
      null,
      expect.any(AbortSignal),
    );
  });

  it('keeps the required-change form and challenge on a rejected current password', async () => {
    vi.mocked(coreAdminAuth.login).mockResolvedValue({
      status: 'password_change_required',
      challengeToken: 'change',
    });
    vi.mocked(coreAdminAuth.completeRequiredPasswordChange).mockRejectedValue(
      new ApiError(422, 'auth.invalid_credentials', 'rejected'),
    );
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'old password');
    await expect(
      auth.completeRequiredPasswordChange('wrong', 'new password'),
    ).rejects.toBeInstanceOf(ApiError);
    expect(auth.status).toBe('password_change_required');
    expect(auth.challengeToken).toBe('change');
    expect(auth.isAuthenticated).toBe(false);
  });

  it.each(['logout', 'cancel', 'unauthorized'] as const)(
    'ignores a late login after %s',
    async (reason) => {
      const login = deferred<CoreAdminLoginResult>();
      vi.mocked(coreAdminAuth.login).mockReturnValue(login.promise);
      const auth = useAdminAuthStore();
      const pending = auth.login('a@example.test', 'password');
      if (reason === 'logout') await auth.logout();
      else if (reason === 'cancel') auth.cancelPendingAuthentication();
      else coreAdminSession.notifyUnauthorized();
      login.resolve(tokens('a'));
      await expect(pending).rejects.toBeInstanceOf(SupersededOperationError);
      expect(auth.status).toBe('anonymous');
      expect(coreAdminSession.accessToken()).toBeNull();
      expect(coreAdminAuth.me).not.toHaveBeenCalled();
    },
  );

  it('does not let an old failure clear a newer successful login', async () => {
    const old = deferred<CoreAdminLoginResult>();
    vi.mocked(coreAdminAuth.login)
      .mockReturnValueOnce(old.promise)
      .mockResolvedValueOnce(tokens('b'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('b'));
    const auth = useAdminAuthStore();
    const first = auth.login('a@example.test', 'password');
    await auth.login('b@example.test', 'password');
    old.reject(new Error('old failure'));
    await expect(first).rejects.toThrow('old failure');
    expect(auth.identity?.account.id).toBe('b');
    expect(coreAdminSession.accessToken()).toBe('access-b');
  });

  it.each(['mfa_required', 'password_change_required'] as const)(
    'ignores a late %s completion after navigation',
    async (status) => {
      vi.mocked(coreAdminAuth.login).mockResolvedValue({ status, challengeToken: 'challenge' });
      const completion = deferred<CoreAdminLoginResult>();
      vi.mocked(coreAdminAuth.verifyMfa).mockReturnValue(completion.promise);
      vi.mocked(coreAdminAuth.completeRequiredPasswordChange).mockReturnValue(completion.promise);
      const auth = useAdminAuthStore();
      await auth.login('a@example.test', 'password');
      const pending =
        status === 'mfa_required'
          ? auth.verifyMfa('123456', null)
          : auth.completeRequiredPasswordChange('old password', 'new password');
      auth.cancelPendingAuthentication();
      completion.resolve(tokens('a'));
      await expect(pending).rejects.toBeInstanceOf(SupersededOperationError);
      expect(auth.status).toBe('anonymous');
      expect(auth.identity).toBeNull();
      expect(coreAdminSession.accessToken()).toBeNull();
      expect(coreAdminAuth.me).not.toHaveBeenCalled();
    },
  );

  it('ignores a me response arriving after logout', async () => {
    const identity = deferred<CoreAdminIdentity>();
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockReturnValue(identity.promise);
    const auth = useAdminAuthStore();
    const login = auth.login('a@example.test', 'password');
    await Promise.resolve();
    await Promise.resolve();
    await auth.logout();
    identity.resolve(me('a'));
    await expect(login).rejects.toBeInstanceOf(SupersededOperationError);
    expect(auth.identity).toBeNull();
    expect(coreAdminSession.accessToken()).toBeNull();
  });

  it('ignores a late profile after signing back in as the same person', async () => {
    const person = deferred<ReturnType<typeof profile>>();
    vi.mocked(coreAdminHttp.get)
      .mockReturnValueOnce(person.promise)
      .mockResolvedValueOnce(profile('person-a', 'Current'));
    vi.mocked(coreAdminAuth.login)
      .mockResolvedValueOnce(tokens('a'))
      .mockResolvedValueOnce(tokens('b'));
    vi.mocked(coreAdminAuth.me)
      .mockResolvedValueOnce(me('a', 'person-a'))
      .mockResolvedValueOnce(me('b', 'person-a'));
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'password');
    const previous = auth.loadProfile();
    await auth.logout();
    await auth.login('b@example.test', 'password');
    await auth.loadProfile();
    person.resolve(profile('person-a', 'Previous'));
    await expect(previous).rejects.toMatchObject({ name: 'AbortError' });
    expect(coreAdminHttp.get).toHaveBeenCalledTimes(2);
    expect(auth.identity?.account.id).toBe('b');
    expect(auth.profile?.person.givenName).toBe('Current');
  });

  it('does not request the global Person API for an Education teacher without directory permission', async () => {
    vi.mocked(coreAdminHttp.get).mockResolvedValue(profile('teacher-person', 'Teacher'));
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('teacher'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue({
      ...me('teacher', 'teacher-person'),
      roles: ['education.teacher'],
    });
    const auth = useAdminAuthStore();
    await auth.login('teacher@example.test', 'password');
    await auth.loadProfile();
    expect(auth.isAuthenticated).toBe(true);
    expect(coreAdminHttp.get).toHaveBeenCalledExactlyOnceWith(
      '/auth/me/profile',
      expect.any(AbortSignal),
    );
    expect(auth.profile?.person.givenName).toBe('Teacher');
  });

  it('does not remove an established session when its login view unmounts', async () => {
    vi.mocked(coreAdminAuth.login).mockResolvedValue(tokens('a'));
    vi.mocked(coreAdminAuth.me).mockResolvedValue(me('a'));
    const auth = useAdminAuthStore();
    await auth.login('a@example.test', 'password');
    auth.cancelPendingAuthentication();
    expect(auth.isAuthenticated).toBe(true);
    expect(coreAdminSession.accessToken()).toBe('access-a');
  });
});
