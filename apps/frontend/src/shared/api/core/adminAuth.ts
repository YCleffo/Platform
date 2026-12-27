import { coreData } from '@/shared/api/core/envelope';
import { ApiResponseError } from '@/shared/api/errors';
import { createSessionlessClient, type RequestOptions } from '@/shared/api/http';
import type { CoreAdminTokens } from '@/core/admin/session';
import { coreClientHeaders } from '@/core/admin/clientInstance';
import { browserTab } from '@/core/admin/browserSession';
import { i18n } from '@/shared/i18n';
import { isRequestOptions, type RequestOptionsJson } from '@/shared/webauthn';

export interface CoreAdminIdentity {
  account: { id: string; personId: string | null; platformUserId?: string };
  roles: string[];
  permissions: string[];
  locale: string | null;
  timezone: string | null;
  sessionId: string;
}

export interface CoreAdminLoginResult extends Partial<CoreAdminTokens> {
  status: 'authenticated' | 'mfa_required' | 'password_change_required';
  challengeToken?: string;
  allowedFactors?: string[];
}
export interface CoreBrowserSession extends CoreAdminTokens {
  identity: CoreAdminIdentity;
}

export type CoreMfaRecoveryResult =
  | { status: 'completed' | 'additional_recovery_required' }
  | {
      status: 'external_reauth_required';
      recoveryToken: string;
      providers: string[];
      expiresAt: string;
    };

export type CoreExternalProvider = 'google' | 'telegram';
export interface CoreExternalStart {
  authorizationUrl: string;
  expiresAt: string;
}

function object(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}

function expectData<T>(value: unknown, valid: (data: unknown) => boolean, path: string): T {
  if (!valid(value)) throw new ApiResponseError(path);
  return value as T;
}

function authentication(value: unknown): CoreAdminLoginResult {
  return expectData(
    value,
    (data) => {
      if (!object(data)) return false;
      if (data.status === 'mfa_required' || data.status === 'password_change_required') {
        return typeof data.challengeToken === 'string' && data.challengeToken !== '';
      }
      return data.status === 'authenticated' && validTokens(data);
    },
    '/auth',
  );
}

function validTokens(data: unknown): boolean {
  return (
    object(data) &&
    ['accessToken', 'refreshToken', 'accessExpiresAt', 'sessionExpiresAt', 'sessionId'].every(
      (key) => typeof data[key] === 'string' && data[key] !== '',
    )
  );
}
function validIdentity(value: unknown): value is CoreAdminIdentity {
  return (
    object(value) &&
    object(value.account) &&
    typeof value.account.id === 'string' &&
    (value.account.personId === null || typeof value.account.personId === 'string') &&
    (value.account.platformUserId === undefined ||
      (typeof value.account.platformUserId === 'string' && value.account.platformUserId !== '')) &&
    Array.isArray(value.roles) &&
    value.roles.every((role) => typeof role === 'string') &&
    Array.isArray(value.permissions) &&
    value.permissions.every((permission) => typeof permission === 'string') &&
    typeof value.sessionId === 'string'
  );
}

export function readCoreIdentity(data: unknown): CoreAdminIdentity {
  return expectData(data, validIdentity, '/auth/me');
}

// Signing in, renewing and ending a session must not start another renewal on their own 401.
const client = createSessionlessClient({ baseUrl: '/api', getClientHeaders: coreClientHeaders });

async function request<T>(
  path: string,
  options: RequestOptions = {},
  browserId?: string | null,
): Promise<T> {
  const tab = browserId === undefined ? await browserTab() : browserId;
  const payload = await client.request<unknown>(path, {
    ...options,
    headers: { ...options.headers, ...(tab ? { 'X-Platform-Browser-Tab': tab } : {}) },
    // One-time codes and callbacks must not be sent twice.
    retryTransient: false,
  });
  const data = coreData<T | undefined>(payload, path);
  // Only an empty response means "nothing"; an envelope without data is malformed.
  if (payload !== undefined && data === undefined) throw new ApiResponseError(path);
  return data as T;
}

function post<T>(
  path: string,
  body: unknown,
  signal?: AbortSignal,
  options: { headers?: Record<string, string>; tab?: string | null } = {},
): Promise<T> {
  const locale = i18n.global.locale.value === 'ru' ? 'ru-RU' : 'en-US';
  return request<T>(
    path,
    {
      method: 'POST',
      body,
      signal,
      headers: { 'X-Client-Locale': locale, ...options.headers },
    },
    options.tab,
  );
}

export const coreAdminAuth = {
  async startPasskeyAuthentication(signal?: AbortSignal): Promise<RequestOptionsJson> {
    const path = '/auth/passkeys/authentication/start';
    return expectData(await post(path, {}, signal), isRequestOptions, path);
  },
  completePasskeyAuthentication(
    credential: Record<string, unknown>,
    signal?: AbortSignal,
  ): Promise<CoreAdminLoginResult> {
    return post('/auth/passkeys/authentication/complete', { credential }, signal).then(
      authentication,
    );
  },
  async providers(signal?: AbortSignal): Promise<CoreExternalProvider[]> {
    const path = '/auth/providers';
    const data = expectData<{ items: Array<{ code: string; loginEnabled: boolean }> }>(
      await request(path, { signal }),
      (value) =>
        object(value) &&
        Array.isArray(value.items) &&
        value.items.every(
          (item) =>
            object(item) && typeof item.code === 'string' && typeof item.loginEnabled === 'boolean',
        ),
      path,
    );
    return data.items
      .filter((item) => item.loginEnabled)
      .map((item) => item.code)
      .filter((code): code is CoreExternalProvider => code === 'google' || code === 'telegram');
  },
  async startExternalLogin(
    provider: CoreExternalProvider,
    signal?: AbortSignal,
  ): Promise<CoreExternalStart> {
    const path = `/auth/external/${provider}/start`;
    return expectData(
      await post(path, {}, signal),
      (value) =>
        object(value) &&
        typeof value.authorizationUrl === 'string' &&
        typeof value.expiresAt === 'string',
      path,
    );
  },
  completeExternalLogin(
    provider: CoreExternalProvider,
    state: string,
    code: string,
    signal?: AbortSignal,
  ): Promise<CoreAdminLoginResult> {
    return request(`/auth/external/${provider}/callback?${new URLSearchParams({ state, code })}`, {
      signal,
    }).then(authentication);
  },
  workspaceLogin(
    platformUser: string,
    tab: string,
    signal: AbortSignal,
  ): Promise<CoreAdminLoginResult> {
    return post('/auth/workspace-login', {}, signal, {
      headers: { 'X-Platform-Expected-Control-User': platformUser },
      tab,
    }).then(authentication);
  },
  login(identifier: string, password: string, signal?: AbortSignal): Promise<CoreAdminLoginResult> {
    return post('/auth/login', { identifierType: 'email', identifier, password }, signal).then(
      authentication,
    );
  },
  verifyMfa(
    challengeToken: string,
    code: string | null,
    recoveryCode: string | null,
    signal?: AbortSignal,
  ): Promise<CoreAdminLoginResult> {
    return post('/auth/mfa/verify', { challengeToken, totpCode: code, recoveryCode }, signal).then(
      authentication,
    );
  },
  completeRequiredPasswordChange(
    challengeToken: string,
    currentPassword: string,
    newPassword: string,
    signal?: AbortSignal,
  ): Promise<CoreAdminLoginResult> {
    return post(
      '/auth/password/change-required',
      { challengeToken, currentPassword, newPassword },
      signal,
    ).then(authentication);
  },
  async activate(token: string, password: string, signal?: AbortSignal): Promise<void> {
    const path = '/auth/activate';
    expectData(
      await post(path, { token, password }, signal),
      (data) => object(data) && data.activated === true,
      path,
    );
  },
  async requestPasswordReset(email: string, signal?: AbortSignal): Promise<void> {
    const path = '/auth/password-reset/request';
    expectData(
      await post(path, { email }, signal),
      (data) => object(data) && data.accepted === true,
      path,
    );
  },
  async confirmPasswordReset(token: string, password: string, signal?: AbortSignal): Promise<void> {
    const path = '/auth/password-reset/confirm';
    expectData(
      await post(path, { token, password }, signal),
      (data) => object(data) && data.completed === true,
      path,
    );
  },
  async requestMfaRecovery(email: string, signal?: AbortSignal): Promise<void> {
    const path = '/auth/mfa/recovery/request';
    expectData(
      await post(path, { email }, signal),
      (data) => object(data) && data.status === 'accepted',
      path,
    );
  },
  async confirmMfaRecovery(
    token: string,
    password: string | null,
    signal?: AbortSignal,
  ): Promise<CoreMfaRecoveryResult> {
    const path = '/auth/mfa/recovery/confirm';
    return expectData(
      await post(path, { token, password }, signal),
      (data) =>
        object(data) &&
        (data.status === 'completed' ||
          data.status === 'additional_recovery_required' ||
          (data.status === 'external_reauth_required' &&
            typeof data.recoveryToken === 'string' &&
            data.recoveryToken !== '' &&
            Array.isArray(data.providers) &&
            data.providers.length > 0 &&
            data.providers.every((provider) => typeof provider === 'string') &&
            typeof data.expiresAt === 'string')),
      path,
    );
  },
  async startExternalMfaRecovery(
    provider: CoreExternalProvider,
    recoveryToken: string,
    signal?: AbortSignal,
  ): Promise<CoreExternalStart> {
    const path = `/auth/mfa/recovery/external/${provider}/start`;
    return expectData(
      await post(path, { recoveryToken }, signal),
      (data) =>
        object(data) &&
        typeof data.authorizationUrl === 'string' &&
        typeof data.expiresAt === 'string',
      path,
    );
  },
  async completeExternalMfaRecovery(
    provider: CoreExternalProvider,
    state: string,
    code: string,
    signal?: AbortSignal,
  ): Promise<void> {
    const query = new URLSearchParams({ state, code });
    const path = `/auth/mfa/recovery/external/${provider}/callback`;
    expectData(
      await request(`${path}?${query}`, { signal }),
      (data) => object(data) && data.status === 'completed',
      path,
    );
  },
  me(accessToken: string, signal?: AbortSignal): Promise<CoreAdminIdentity> {
    return request('/auth/me', {
      headers: { Authorization: `Bearer ${accessToken}` },
      signal,
    }).then(readCoreIdentity);
  },
  refresh(refreshToken: string): Promise<CoreAdminTokens> {
    return post('/auth/refresh', { refreshToken }).then((data) =>
      expectData(data, validTokens, '/auth/refresh'),
    );
  },
  async restoreBrowserSession(signal?: AbortSignal): Promise<CoreBrowserSession | null> {
    const tab = await browserTab(false);
    if (!tab || signal?.aborted) return null;
    const tokens = await post<unknown>(
      '/auth/refresh',
      { browserSession: true, allowMissingSession: true },
      signal,
      { tab },
    );
    if (tokens === undefined) return null;
    return expectData(
      tokens,
      (data) =>
        object(data) &&
        validTokens(data) &&
        validIdentity(data.identity) &&
        data.identity.sessionId === data.sessionId,
      '/auth/refresh',
    );
  },
  logout(accessToken: string, tab: string | null = null): Promise<void> {
    return request<void>(
      '/auth/logout',
      { method: 'POST', headers: { Authorization: `Bearer ${accessToken}` } },
      tab,
    );
  },
};
