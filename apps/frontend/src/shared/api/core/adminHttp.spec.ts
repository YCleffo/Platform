import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminAuth } from './adminAuth';
import { coreAdminHttp } from './adminHttp';
import {
  ApiError,
  NetworkError,
  RequestAbortedError,
  SupersededOperationError,
} from '@/shared/api/errors';
vi.mock('./adminAuth', () => ({ coreAdminAuth: { refresh: vi.fn() } }));
const tokens = (id: string) => ({
  accessToken: `access-${id}`,
  refreshToken: `refresh-${id}`,
  accessExpiresAt: '2099',
  sessionExpiresAt: '2099',
  sessionId: id,
});
const expiry = (accessExpiresAt: string, id = 'A') => ({ ...tokens(id), accessExpiresAt });
const expired = () => expiry('2000-01-01T00:00:00Z');
const reply = (value: unknown, status = 200) =>
  new Response(
    JSON.stringify(
      status === 200 ? { status: 'success', data: value } : { error: { code: 'auth.required' } },
    ),
    { status },
  );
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
  vi.resetAllMocks();
  coreAdminSession.clear();
  coreAdminSession.set(tokens('A'));
});
afterEach(() => vi.unstubAllGlobals());

describe('Core HTTP session ownership', () => {
  it('rejects a late raw document after the owning session changes', async () => {
    const pending = deferred<Response>();
    vi.stubGlobal('fetch', vi.fn().mockReturnValue(pending.promise));
    const request = coreAdminHttp.document('/auth/me/privacy/requests/id/data');
    coreAdminSession.set(tokens('B'));
    pending.resolve(new Response('{"schemaVersion":"1","sections":[]}'));
    await expect(request).rejects.toBeInstanceOf(SupersededOperationError);
  });
  it('retains the MFA DELETE body through the authenticated transport', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply({ message: 'updated' })));
    await coreAdminHttp.delete('/auth/mfa/totp', { password: null, code: '123456' });
    const init = vi.mocked(fetch).mock.calls[0]?.[1];
    expect(init?.method).toBe('DELETE');
    expect(JSON.parse(String(init?.body))).toEqual({ password: null, code: '123456' });
  });
  it.each([200, 403, 500])('rejects a late A HTTP %s after B login', async (status) => {
    const response = deferred<Response>();
    vi.stubGlobal('fetch', vi.fn().mockReturnValue(response.promise));
    const request = coreAdminHttp.get('/persons');
    coreAdminSession.set(tokens('B'));
    response.resolve(reply(['A'], status));
    await expect(request).rejects.toBeInstanceOf(SupersededOperationError);
    expect(coreAdminSession.accessToken()).toBe('access-B');
  });
  it('rotates tokens without changing ownership and retries both concurrent 401 requests once', async () => {
    const fetch = vi
      .fn()
      .mockImplementation((_url, init) =>
        Promise.resolve(
          reply(['current'], init.headers.get('Authorization') === 'Bearer access-new' ? 200 : 401),
        ),
      );
    vi.stubGlobal('fetch', fetch);
    vi.mocked(coreAdminAuth.refresh).mockResolvedValue({
      ...tokens('A'),
      accessToken: 'access-new',
      refreshToken: 'refresh-new',
    });
    const epoch = coreAdminSession.epoch();
    expect(
      await Promise.all([coreAdminHttp.get('/persons'), coreAdminHttp.get('/accounts')]),
    ).toEqual([['current'], ['current']]);
    expect(coreAdminAuth.refresh).toHaveBeenCalledTimes(1);
    expect(coreAdminSession.epoch()).toBe(epoch);
    expect(fetch).toHaveBeenCalledTimes(4);
  });
  it.each(['', 'unrecognized', '0', '2000-02-30T00:00:00Z', '2099-01-01T00:00:00Z'])(
    'sends the current token for unspecified, malformed or future expiry %j',
    async (expiresAt) => {
      coreAdminSession.set(expiry(expiresAt));
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply({ ok: true })));

      await expect(coreAdminHttp.get('/persons')).resolves.toEqual({ ok: true });

      expect(coreAdminAuth.refresh).not.toHaveBeenCalled();
      expect(new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers).get('Authorization')).toBe(
        'Bearer access-A',
      );
    },
  );
  it('does not send a request waiting for the old session refresh after a session switch', async () => {
    coreAdminSession.set(expired());
    const pending = deferred<ReturnType<typeof tokens>>();
    vi.mocked(coreAdminAuth.refresh).mockReturnValue(pending.promise);
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(['B'])));
    const previous = coreAdminHttp.get('/persons');
    expect(coreAdminAuth.refresh).toHaveBeenCalledExactlyOnceWith('refresh-A');
    expect(fetch).not.toHaveBeenCalled();

    coreAdminSession.set(tokens('B'));
    await expect(coreAdminHttp.get('/accounts')).resolves.toEqual(['B']);
    pending.resolve({ ...tokens('A'), accessToken: 'late-access-A' });

    await expect(previous).rejects.toBeInstanceOf(SupersededOperationError);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(coreAdminSession.accessToken()).toBe('access-B');
  });
  it('cancels one request without cancelling another waiter on proactive refresh', async () => {
    coreAdminSession.set(expired());
    const pending = deferred<ReturnType<typeof tokens>>();
    vi.mocked(coreAdminAuth.refresh).mockReturnValue(pending.promise);
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply({ ok: true })));
    const controller = new AbortController();
    const cancelled = coreAdminHttp.get('/persons', controller.signal);
    const active = coreAdminHttp.get('/accounts');
    controller.abort();
    pending.resolve({ ...tokens('A'), accessToken: 'access-new' });

    await expect(cancelled).rejects.toBeInstanceOf(RequestAbortedError);
    await expect(active).resolves.toEqual({ ok: true });
    expect(coreAdminAuth.refresh).toHaveBeenCalledTimes(1);
    expect(fetch).toHaveBeenCalledTimes(1);
  });
  it('does not send an expired access token if the refresh is rejected', async () => {
    coreAdminSession.set(expired());
    vi.stubGlobal('fetch', vi.fn());
    vi.mocked(coreAdminAuth.refresh).mockRejectedValue(
      new ApiError(401, 'auth.refresh.invalid', 'expired'),
    );

    await expect(coreAdminHttp.get('/persons')).rejects.toBeInstanceOf(SupersededOperationError);

    expect(fetch).not.toHaveBeenCalled();
    expect(coreAdminAuth.refresh).toHaveBeenCalledTimes(1);
    expect(coreAdminSession.accessToken()).toBeNull();
  });
  it('keeps the session when proactive refresh is unavailable and allows a later request to retry', async () => {
    coreAdminSession.set(expired());
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply({ ok: true })));
    vi.mocked(coreAdminAuth.refresh)
      .mockRejectedValueOnce(new NetworkError())
      .mockResolvedValueOnce({ ...tokens('A'), accessToken: 'access-new' });

    await expect(coreAdminHttp.get('/persons')).rejects.toBeInstanceOf(NetworkError);
    expect(coreAdminSession.accessToken()).toBe('access-A');
    expect(fetch).not.toHaveBeenCalled();

    await expect(coreAdminHttp.get('/persons')).resolves.toEqual({ ok: true });
    expect(coreAdminAuth.refresh).toHaveBeenCalledTimes(2);
    expect(fetch).toHaveBeenCalledTimes(1);
  });
  it('does not run another refresh when the first request with a renewed token returns 401', async () => {
    coreAdminSession.set(expired());
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(null, 401)));
    vi.mocked(coreAdminAuth.refresh).mockResolvedValue({
      ...tokens('A'),
      accessToken: 'access-new',
    });

    await expect(coreAdminHttp.get('/persons')).rejects.toBeInstanceOf(SupersededOperationError);

    expect(coreAdminAuth.refresh).toHaveBeenCalledTimes(1);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(coreAdminSession.accessToken()).toBeNull();
  });
  it.each(['success', 'failure'] as const)(
    'does not let a late A refresh %s replace or log out B',
    async (kind) => {
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(null, 401)));
      const refresh = deferred<ReturnType<typeof tokens>>();
      vi.mocked(coreAdminAuth.refresh).mockReturnValue(refresh.promise);
      const request = coreAdminHttp.get('/persons');
      await vi.waitFor(() => expect(coreAdminAuth.refresh).toHaveBeenCalled());
      coreAdminSession.set(tokens('B'));
      if (kind === 'success') refresh.resolve(tokens('A'));
      else refresh.reject(new ApiError(401, 'auth.required', 'expired'));
      await expect(request).rejects.toBeInstanceOf(SupersededOperationError);
      expect(coreAdminSession.accessToken()).toBe('access-B');
    },
  );
  it('keeps the current session when refresh is temporarily unavailable', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(null, 401)));
    vi.mocked(coreAdminAuth.refresh).mockRejectedValue(new NetworkError());
    await expect(coreAdminHttp.get('/persons')).rejects.toBeInstanceOf(NetworkError);
    expect(coreAdminSession.accessToken()).toBe('access-A');
  });
});
