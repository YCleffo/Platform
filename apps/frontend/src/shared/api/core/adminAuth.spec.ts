import { afterEach, describe, expect, it, vi } from 'vitest';
import { coreAdminAuth } from './adminAuth';
import { ApiError, ApiResponseError, NetworkError, RequestAbortedError } from '@/shared/api/errors';
import { setLocale } from '@/shared/i18n';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from './adminHttp';
import * as browserSession from '@/core/admin/browserSession';

const reply = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ status: 'success', data }), { status });
const tokens = {
  accessToken: 'access-A',
  refreshToken: 'refresh-A',
  accessExpiresAt: '2099',
  sessionExpiresAt: '2099',
  sessionId: 'A',
};
afterEach(() => {
  vi.unstubAllGlobals();
  coreAdminSession.clear();
});

describe('Core authentication contracts', () => {
  it('requests optional browser recovery and interprets 204 only as absence of a session', async () => {
    const tab = '11111111-1111-4111-8111-111111111111';
    const claim = vi.spyOn(browserSession, 'browserTab').mockResolvedValue(tab);
    const fetch = vi.fn().mockResolvedValue(new Response(null, { status: 204 }));
    vi.stubGlobal('fetch', fetch);
    try {
      await expect(coreAdminAuth.restoreBrowserSession()).resolves.toBeNull();
      expect(claim).toHaveBeenCalledWith(false);
      expect(fetch).toHaveBeenCalledOnce();
      const [path, request] = fetch.mock.calls[0]!;
      expect(new URL(path).origin).toBe(window.location.origin);
      expect(new URL(path).pathname).toBe('/api/auth/refresh');
      expect(request.credentials).toBe('same-origin');
      expect(request.headers.get('X-Platform-Browser-Tab')).toBe(tab);
      expect(JSON.parse(request.body)).toEqual({ browserSession: true, allowMissingSession: true });
      await expect(coreAdminAuth.refresh('fixture-token')).rejects.toBeInstanceOf(ApiResponseError);
    } finally {
      claim.mockRestore();
    }
  });

  it('rejects a recovery answer whose envelope carries no session data', async () => {
    const claim = vi
      .spyOn(browserSession, 'browserTab')
      .mockResolvedValue('11111111-1111-4111-8111-111111111111');
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(new Response(JSON.stringify({ status: 'success' }), { status: 200 })),
    );
    try {
      await expect(coreAdminAuth.restoreBrowserSession()).rejects.toBeInstanceOf(ApiResponseError);
    } finally {
      claim.mockRestore();
    }
  });

  it('ends the session after one rejected renewal without renewing the renewal', async () => {
    coreAdminSession.set(tokens);
    const fetch = vi.fn().mockImplementation(() =>
      Promise.resolve(
        new Response(JSON.stringify({ error: { code: 'auth.refresh.invalid', message: 'gone' } }), {
          status: 401,
        }),
      ),
    );
    vi.stubGlobal('fetch', fetch);

    await expect(coreAdminHttp.get('/persons')).rejects.toBeDefined();

    expect(fetch.mock.calls.map((call) => new URL(call[0]).pathname)).toEqual([
      '/api/persons',
      '/api/auth/refresh',
    ]);
    expect(coreAdminSession.accessToken()).toBeNull();
  });

  it.each([401, 403])(
    'keeps the session when a proxy answers the renewal with a %s page',
    async (status) => {
      coreAdminSession.set(tokens);
      vi.stubGlobal(
        'fetch',
        vi
          .fn()
          .mockImplementation((url: string) =>
            Promise.resolve(
              new URL(url, window.location.origin).pathname === '/api/auth/refresh'
                ? new Response('<html>denied</html>', { status })
                : new Response(
                    JSON.stringify({ error: { code: 'auth.required', message: 'expired' } }),
                    { status: 401 },
                  ),
            ),
          ),
      );

      await expect(coreAdminHttp.get('/persons')).rejects.toBeDefined();

      expect(coreAdminSession.accessToken()).toBe('access-A');
    },
  );

  it('uses Core endpoints, Core field names, current locale and cancellation for email flows', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValueOnce(reply({ activated: true }))
      .mockResolvedValueOnce(reply({ accepted: true }, 202))
      .mockResolvedValueOnce(reply({ completed: true }))
      .mockResolvedValueOnce(reply({ status: 'accepted' }, 202))
      .mockResolvedValueOnce(reply({ status: 'completed' }));
    vi.stubGlobal('fetch', fetch);
    setLocale('ru');
    const signal = new AbortController().signal;
    await coreAdminAuth.activate('core-token', 'a secure password', signal);
    await coreAdminAuth.requestPasswordReset('user@example.test', signal);
    await coreAdminAuth.confirmPasswordReset('core-token', 'new secure password', signal);
    setLocale('en');
    await coreAdminAuth.requestMfaRecovery('user@example.test', signal);
    expect(await coreAdminAuth.confirmMfaRecovery('core-token', null, signal)).toEqual({
      status: 'completed',
    });
    expect(fetch.mock.calls.map((call) => new URL(call[0]).pathname)).toEqual([
      '/api/auth/activate',
      '/api/auth/password-reset/request',
      '/api/auth/password-reset/confirm',
      '/api/auth/mfa/recovery/request',
      '/api/auth/mfa/recovery/confirm',
    ]);
    expect(JSON.parse(fetch.mock.calls[0]![1].body)).toEqual({
      token: 'core-token',
      password: 'a secure password',
    });
    expect(JSON.parse(fetch.mock.calls[4]![1].body)).toEqual({
      token: 'core-token',
      password: null,
    });
    expect(fetch.mock.calls[0]![1].headers.get('X-Client-Locale')).toBe('ru-RU');
    expect(fetch.mock.calls[3]![1].headers.get('X-Client-Locale')).toBe('en-US');
    expect(fetch.mock.calls.every((call) => call[1].signal === signal)).toBe(true);
  });

  it.each([{}, { activated: false }, { status: 'completed' }])(
    'rejects malformed activation success %j',
    async (data) => {
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(data)));
      await expect(coreAdminAuth.activate('token', 'password')).rejects.toBeInstanceOf(
        ApiResponseError,
      );
    },
  );

  it.each([
    {},
    { status: 'password_change_required' },
    { status: 'mfa_required', challengeToken: '' },
    { status: 'authenticated', accessToken: 'incomplete' },
    { status: 'unknown' },
  ])('rejects incomplete login %j', async (data) => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(data)));
    await expect(coreAdminAuth.login('x@example.test', 'password')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });

  it('accepts a password-change challenge without requiring or fabricating tokens', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(
          reply({ status: 'password_change_required', challengeToken: 'challenge' }),
        ),
    );
    expect(await coreAdminAuth.login('x@example.test', 'password')).toEqual({
      status: 'password_change_required',
      challengeToken: 'challenge',
    });
  });

  it('preserves the MFA step returned after required password change', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValue(reply({ status: 'mfa_required', challengeToken: 'mfa' }));
    vi.stubGlobal('fetch', fetch);
    expect(
      (
        await coreAdminAuth.completeRequiredPasswordChange(
          'challenge',
          'old password',
          'new password',
        )
      ).status,
    ).toBe('mfa_required');
    expect(JSON.parse(fetch.mock.calls[0]![1].body)).toEqual({
      challengeToken: 'challenge',
      currentPassword: 'old password',
      newPassword: 'new password',
    });
  });

  it('does not interpret external or additional MFA recovery as completed', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValueOnce(reply({ status: 'additional_recovery_required' }))
        .mockResolvedValueOnce(
          reply({
            status: 'external_reauth_required',
            recoveryToken: 'proof',
            providers: ['google'],
            expiresAt: '2099-01-01',
          }),
        ),
    );
    expect((await coreAdminAuth.confirmMfaRecovery('token', null)).status).toBe(
      'additional_recovery_required',
    );
    expect((await coreAdminAuth.confirmMfaRecovery('token', null)).status).toBe(
      'external_reauth_required',
    );
  });

  it('preserves invalid token codes for safe localization', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(
          JSON.stringify({
            status: 'error',
            error: { code: 'auth.password.reset_invalid', message: 'private details' },
          }),
          { status: 400 },
        ),
      ),
    );
    await expect(coreAdminAuth.confirmPasswordReset('token', 'password')).rejects.toMatchObject({
      status: 400,
      code: 'auth.password.reset_invalid',
    } satisfies Partial<ApiError>);
  });

  it('keeps the retry delay and the details of a rejected sign-in', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(
        new Response(
          JSON.stringify({
            status: 'error',
            error: { code: 'auth.rate_limited', message: 'private', meta: { scope: 'login' } },
          }),
          { status: 429, headers: { 'Retry-After': '30' } },
        ),
      ),
    );
    await expect(coreAdminAuth.login('x@example.test', 'password')).rejects.toMatchObject({
      status: 429,
      code: 'auth.rate_limited',
      retryAfterSeconds: 30,
      meta: { scope: 'login' },
    } satisfies Partial<ApiError>);
  });

  it('never repeats a one-time callback', async () => {
    const fetch = vi.fn().mockResolvedValue(new Response('', { status: 503 }));
    vi.stubGlobal('fetch', fetch);
    await expect(
      coreAdminAuth.completeExternalLogin('google', 'state', 'code'),
    ).rejects.toMatchObject({ status: 503 });
    expect(fetch).toHaveBeenCalledOnce();
  });

  it('distinguishes aborted and offline requests', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('fetch failed')));
    await expect(coreAdminAuth.requestPasswordReset('x@example.test')).rejects.toBeInstanceOf(
      NetworkError,
    );
    const controller = new AbortController();
    controller.abort();
    await expect(
      coreAdminAuth.requestPasswordReset('x@example.test', controller.signal),
    ).rejects.toBeInstanceOf(RequestAbortedError);
  });
});
