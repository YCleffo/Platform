import type { HttpClient } from '../http';
import type { SupportedLocale } from '@/shared/i18n';
import { ApiError } from '../errors';
import {
  isCreationOptions,
  isPasskey,
  isRequestOptions,
  type Passkey,
  type PasskeyApi,
  type RequestOptionsJson,
} from '@/shared/webauthn';
import {
  isAcceptedStatus,
  isControlSessionList,
  isMfaStatus,
  isPasswordChangedStatus,
  isRecoveryCodesResult,
  isRegisterResult,
  isRecord,
  isNumber,
  isTotpSetup,
  isVerifiedStatus,
} from '../guards';
import type {
  ControlSessionList,
  MfaStatus,
  ReauthenticateInput,
  RecoveryCodesResult,
  RegisterResult,
  StatusResult,
  TotpSetup,
} from '@/shared/types';

export interface MfaVerificationInput {
  code?: string;
  recoveryCode?: string;
}

export const commercialSessionHeaders = { 'X-Platform-Commercial-Session': '1' };
export const commercialUserContextHeader = 'X-Platform-Expected-Control-User';
type BrowserAuthenticated = { status: 'authenticated' };
export type CommercialBrowserChallenge = { status: 'mfa_required'; expires_in: number };
export type CommercialBrowserLogin = BrowserAuthenticated | CommercialBrowserChallenge;

function isBrowserAuthenticated(value: unknown): value is BrowserAuthenticated {
  return isRecord(value) && value.status === 'authenticated' && Object.keys(value).length === 1;
}

function isBrowserChallenge(value: unknown): value is CommercialBrowserChallenge {
  return (
    isRecord(value) &&
    value.status === 'mfa_required' &&
    isNumber(value.expires_in) &&
    Object.keys(value).length === 2
  );
}

export function isCommercialUnauthorized(error: unknown): boolean {
  return (
    error instanceof ApiError &&
    error.status === 401 &&
    (error.code === 'authentication_required' || error.code === 'invalid_access_token')
  );
}

function browserSessionChange<T>(action: () => Promise<T>, signal?: AbortSignal): Promise<T> {
  // Cookie changes must finish in order when sign-in and sign-out overlap across tabs.
  return globalThis.navigator?.locks
    ? navigator.locks.request('platform.commercial.session', { signal }, action)
    : action();
}

export interface CommercialAuthApi extends PasskeyApi {
  authenticationOptions(signal: AbortSignal): Promise<RequestOptionsJson>;
  authenticate(
    credential: Record<string, unknown>,
    signal: AbortSignal,
  ): Promise<CommercialBrowserLogin>;
  register(email: string, locale: SupportedLocale): Promise<RegisterResult>;
  resendVerification(email: string): Promise<StatusResult>;
  verifyEmail(token: string, password: string, signal?: AbortSignal): Promise<StatusResult>;
  requestPasswordReset(email: string): Promise<StatusResult>;
  confirmPasswordReset(token: string, password: string, signal?: AbortSignal): Promise<StatusResult>;
  changePassword(currentPassword: string, password: string): Promise<StatusResult>;
  regenerateRecoveryCodes(): Promise<RecoveryCodesResult>;
  disableMfa(): Promise<void>;
  revokeSession(sessionId: string): Promise<void>;
  revokeOtherSessions(): Promise<void>;
  login(email: string, password: string, signal?: AbortSignal): Promise<CommercialBrowserLogin>;
  verifyMfaLogin(input: MfaVerificationInput, signal?: AbortSignal): Promise<BrowserAuthenticated>;
  issueWorkspaceLogin(tab: string, signal: AbortSignal): Promise<void>;
  operatorAccess(signal: AbortSignal): Promise<{ access_token: string }>;
  logout(expectedUser: string | null): Promise<void>;
  mfaStatus(signal?: AbortSignal): Promise<MfaStatus>;
  beginTotpSetup(): Promise<TotpSetup>;
  confirmTotpSetup(factorId: string, code: string): Promise<RecoveryCodesResult>;
  reauthenticate(input: ReauthenticateInput): Promise<void>;
  sessions(signal?: AbortSignal): Promise<ControlSessionList>;
}

export function createCommercialAuthApi(http: HttpClient): CommercialAuthApi {
  const browserAuth = { auth: false, headers: commercialSessionHeaders } as const;
  const startSession = (path: string, body: unknown, signal?: AbortSignal) =>
    browserSessionChange(
      () =>
        http.post<CommercialBrowserLogin>(path, body, {
          ...browserAuth,
          validate: (value) => isBrowserAuthenticated(value) || isBrowserChallenge(value),
          signal,
        }),
      signal,
    );

  return {
    register: (email, locale) =>
      http.post<RegisterResult>(
        '/auth/register',
        { email, locale },
        { auth: false, validate: isRegisterResult },
      ),
    resendVerification: (email) =>
      http.post<StatusResult>(
        '/auth/verification/resend',
        { email },
        { auth: false, validate: isAcceptedStatus },
      ),
    verifyEmail: (token, password, signal) =>
      http.post<StatusResult>(
        '/auth/verify',
        { token, password },
        { auth: false, signal, validate: isVerifiedStatus },
      ),
    requestPasswordReset: (email) =>
      http.post<StatusResult>(
        '/auth/password/reset/request',
        { email },
        { auth: false, validate: isAcceptedStatus },
      ),
    confirmPasswordReset: (token, password, signal) =>
      http.post<StatusResult>(
        '/auth/password/reset/confirm',
        { token, password },
        { auth: false, signal, validate: isPasswordChangedStatus },
      ),
    changePassword: (currentPassword, password) =>
      http.post<StatusResult>(
        '/auth/password/change',
        { current_password: currentPassword, password },
        { validate: isPasswordChangedStatus },
      ),
    regenerateRecoveryCodes: () =>
      http.post<RecoveryCodesResult>(
        '/auth/mfa/recovery-codes/regenerate',
        {},
        { validate: isRecoveryCodesResult },
      ),
    disableMfa: () => http.post<void>('/auth/mfa/disable', {}),
    revokeSession: (sessionId) =>
      http.delete<void>(`/auth/sessions/${encodeURIComponent(sessionId)}`),
    revokeOtherSessions: () => http.post<void>('/auth/sessions/revoke-others', {}),
    login: (email, password, signal) =>
      startSession('/auth/browser/login', { email, password }, signal),
    authenticationOptions: (signal) =>
      http.post(
        '/auth/browser/passkeys/authentication/start',
        {},
        {
          ...browserAuth,
          signal,
          validate: isRequestOptions,
        },
      ),
    authenticate: (credential, signal) =>
      startSession('/auth/browser/passkeys/authentication/complete', { credential }, signal),
    passkeys: async () => {
      const response = await http.get<{ items: Passkey[] }>('/auth/passkeys', {
        validate: (value) =>
          isRecord(value) && Array.isArray(value.items) && value.items.every(isPasskey),
      });
      return response.items;
    },
    registrationOptions: () =>
      http.post('/auth/passkeys/registration/start', {}, { validate: isCreationOptions }),
    registerPasskey: async (credential, label) => {
      await http.post(
        '/auth/passkeys/registration/complete',
        { credential, label },
        { validate: isPasskey },
      );
    },
    renamePasskey: (id, label) =>
      http.patch(`/auth/passkeys/${encodeURIComponent(id)}`, { label }, { validate: isPasskey }),
    revokePasskey: (id) => http.delete(`/auth/passkeys/${encodeURIComponent(id)}`),
    verifyMfaLogin: (input, signal) =>
      browserSessionChange(
        () =>
          http.post<BrowserAuthenticated>(
            '/auth/browser/mfa/login/verify',
            {
              code: input.code ?? null,
              recovery_code: input.recoveryCode ?? null,
            },
            { ...browserAuth, validate: isBrowserAuthenticated, signal },
          ),
        signal,
      ),
    operatorAccess: (signal) =>
      http.post<{ access_token: string }>(
        '/me/operator-access',
        {},
        {
          signal,
          validate: (value) =>
            isRecord(value) &&
            typeof value.access_token === 'string' &&
            value.access_token.length > 0 &&
            value.access_token.length <= 200 &&
            Object.keys(value).length === 1,
        },
      ),
    async issueWorkspaceLogin(tab, signal) {
      await http.post(
        '/me/workspace-login',
        {},
        {
          headers: { 'X-Platform-Browser-Tab': tab },
          validate: (value) =>
            isRecord(value) && value.status === 'issued' && Object.keys(value).length === 1,
          signal,
        },
      );
    },
    logout: (expectedUser) =>
      browserSessionChange(() =>
        http.post<void>('/auth/browser/logout', undefined, {
          ...browserAuth,
          headers: {
            ...commercialSessionHeaders,
            [commercialUserContextHeader]: expectedUser ?? '',
          },
        }),
      ),
    mfaStatus: (signal) =>
      http.get<MfaStatus>('/auth/mfa/status', { validate: isMfaStatus, signal }),
    beginTotpSetup: () =>
      http.post<TotpSetup>('/auth/mfa/totp/setup', {}, { validate: isTotpSetup }),
    confirmTotpSetup: (factorId, code) =>
      http.post<RecoveryCodesResult>(
        '/auth/mfa/totp/confirm',
        { factor_id: factorId, code },
        { validate: isRecoveryCodesResult },
      ),
    reauthenticate: (input) =>
      http.post<void>('/auth/reauthenticate', {
        password: input.password,
        code: input.code ?? null,
        recovery_code: input.recoveryCode ?? null,
      }),
    sessions: (signal) =>
      http.get<ControlSessionList>('/auth/sessions', { validate: isControlSessionList, signal }),
  };
}
