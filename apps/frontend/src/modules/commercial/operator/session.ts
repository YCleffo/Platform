import { ref } from 'vue';
import { createHttpClient } from '@/shared/api/http';
import { ApiError, ApiResponseError, SupersededOperationError } from '@/shared/api/errors';
import type { SessionTokens } from '@/shared/types';
import { authenticatePasskey, isRequestOptions, type RequestOptionsJson } from '@/shared/webauthn';
export interface OperatorIdentity {
  user: { id: string; email: string };
  privacy: boolean;
  finance: boolean;
  catalog: boolean;
}
// An independent memory-only session. Never import customer/Core stores or their tokens here.
type ScopedAccess = { access_token: string };
type WorkspaceOperator = {
  userId: string;
  issue: () => Promise<ScopedAccess>;
};
let workspace: WorkspaceOperator | null = null;
const tokens = ref<SessionTokens | ScopedAccess | null>(null);
export const operatorIdentity = ref<OperatorIdentity | null>(null);
export const operatorEpoch = ref(0);
export const operatorChallenge = ref('');
function isTokens(value: unknown): value is SessionTokens {
  return (
    !!value &&
    typeof value === 'object' &&
    typeof (value as SessionTokens).access_token === 'string' &&
    typeof (value as SessionTokens).refresh_token === 'string'
  );
}
export function clearOperator(): void {
  operatorEpoch.value++;
  tokens.value = null;
  workspace = null;
  operatorIdentity.value = null;
  operatorChallenge.value = '';
}
async function auth(path: string, body: unknown, signal?: AbortSignal): Promise<unknown> {
  const response = await fetch('/api/control/auth' + path, {
    method: 'POST',
    credentials: 'omit',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
    signal,
  });
  let value: unknown;
  try {
    value = await response.json();
  } catch {
    throw new ApiResponseError(path);
  }
  if (!response.ok) {
    const record =
      typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : {};
    const error =
      typeof record.error === 'object' && record.error !== null
        ? (record.error as Record<string, unknown>)
        : record;
    throw new ApiError(
      response.status,
      typeof error.code === 'string' ? error.code : 'request_failed',
      typeof error.message === 'string' ? error.message : 'Operator authentication failed.',
    );
  }
  return value;
}
const rawOperatorHttp = createHttpClient({
  baseUrl: '/api/control',
  credentials: 'omit',
  getAccessToken: () => tokens.value?.access_token ?? null,
  getSessionEpoch: () => operatorEpoch.value,
  onUnauthorized: clearOperator,
  refreshTokens: async (expected) => {
    const source = workspace;
    const previous = tokens.value;
    if (!previous) return { status: 'expired' };
    try {
      if (source) {
        const grant = await source.issue();
        if (expected !== operatorEpoch.value || source !== workspace) return { status: 'stale' };
        tokens.value = grant;
        return { status: 'refreshed', tokens: grant };
      }
      if (!('refresh_token' in previous)) return { status: 'expired' };
      const value = await auth('/refresh', { refresh_token: previous.refresh_token });
      if (expected !== operatorEpoch.value || tokens.value !== previous) return { status: 'stale' };
      if (!isTokens(value)) throw new ApiResponseError('/auth/refresh');
      tokens.value = value;
      return { status: 'refreshed', tokens: value };
    } catch (error) {
      if (expected !== operatorEpoch.value) return { status: 'stale' };
      if (error instanceof ApiError && [401, 403].includes(error.status))
        return { status: 'expired' };
      return {
        status: 'unavailable',
        error: error instanceof Error ? error : new Error('refresh'),
      };
    }
  },
});
export const operatorHttp = new Proxy(rawOperatorHttp, {
  get(target, key: keyof typeof rawOperatorHttp) {
    const method = target[key];
    return async (...args: unknown[]) => {
      const epoch = operatorEpoch.value;
      try {
        const result = await Reflect.apply(method, target, args);
        if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
        return result;
      } catch (error) {
        if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
        if (key !== 'get' || args[0] !== '/operator/me') {
          if (
            error instanceof ApiError &&
            [403, 404].includes(error.status) &&
            ![
              'recent_authentication_required',
              'recent_mfa_required',
              'mfa_enrollment_required',
            ].includes(error.code)
          ) {
            try {
              const current = await rawOperatorHttp.get<OperatorIdentity>('/operator/me', {
                retryTransient: false,
              });
              const previous = operatorIdentity.value;
              if (
                epoch === operatorEpoch.value &&
                previous &&
                current.user?.id === previous.user.id &&
                typeof current.privacy === 'boolean' &&
                typeof current.finance === 'boolean' &&
                typeof current.catalog === 'boolean'
              ) {
                if (!current.privacy && !current.finance && !current.catalog) clearOperator();
                else if (
                  current.privacy !== previous.privacy ||
                  current.finance !== previous.finance ||
                  current.catalog !== previous.catalog
                )
                  operatorIdentity.value = current;
              }
            } catch (denial) {
              if (
                epoch === operatorEpoch.value &&
                denial instanceof ApiError &&
                [401, 403].includes(denial.status)
              )
                clearOperator();
            }
          }
        }
        if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
        throw error;
      }
    };
  },
});
async function revokeOperatorToken(token: string): Promise<void> {
  const response = await fetch('/api/control/auth/logout', {
    method: 'POST',
    credentials: 'omit',
    headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' },
    body: '{}',
  });
  if (!response.ok) throw new ApiError(response.status, 'logout_failed', 'Operator logout failed.');
}
async function establish(
  value: unknown,
  epoch: number,
  onVerified?: () => Promise<void> | undefined,
): Promise<void> {
  if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
  if (!isTokens(value)) throw new ApiResponseError('/auth/login');
  tokens.value = value;
  return verifyAccess(epoch, onVerified);
}

// A scoped credential is issued only on entry to the operator area. The account
// client retains the browser cookie and the server checks all operator assignments.
export async function openOperatorWorkspace(source: WorkspaceOperator): Promise<void> {
  clearOperator();
  const epoch = operatorEpoch.value;
  const grant = await source.issue();
  if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
  workspace = source;
  tokens.value = grant;
  return verifyAccess(epoch);
}

async function verifyAccess(
  epoch: number,
  onVerified?: () => Promise<void> | undefined,
): Promise<void> {
  try {
    const identity = await operatorHttp.get<OperatorIdentity>('/operator/me', {
      retryTransient: false,
    });
    if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
    if (
      !identity?.user?.id ||
      (workspace && identity.user.id !== workspace.userId) ||
      typeof identity.user.email !== 'string' ||
      typeof identity.privacy !== 'boolean' ||
      typeof identity.finance !== 'boolean' ||
      typeof identity.catalog !== 'boolean' ||
      (!identity.privacy && !identity.finance && !identity.catalog)
    )
      throw new ApiResponseError('/operator/me');
    if (onVerified) await onVerified();
    if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
    operatorIdentity.value = identity;
    operatorChallenge.value = '';
  } catch (error) {
    if (epoch === operatorEpoch.value) {
      const token = workspace ? null : tokens.value?.access_token;
      clearOperator();
      if (token) {
        try {
          await revokeOperatorToken(token);
        } catch {
          /* Revoke this failed operator attempt only. */
        }
      }
    }
    throw error;
  }
}
export async function loginOperator(email: string, password: string): Promise<void> {
  clearOperator();
  const epoch = operatorEpoch.value;
  const value = await auth('/login', { email, password });
  await acceptOperatorLogin(value, epoch);
}
export async function loginOperatorWithPasskey(
  signal: AbortSignal,
  onSubmit: () => void,
): Promise<void> {
  clearOperator();
  const epoch = operatorEpoch.value;
  const options = await rawOperatorHttp.post<RequestOptionsJson>(
    '/auth/passkeys/authentication/start',
    {},
    { auth: false, signal, validate: isRequestOptions },
  );
  if (epoch !== operatorEpoch.value) throw new SupersededOperationError();
  const credential = await authenticatePasskey(options, signal);
  if (epoch !== operatorEpoch.value || signal.aborted) throw new SupersededOperationError();
  onSubmit();
  // Let this request finish so a superseded session can be explicitly revoked.
  const value = await rawOperatorHttp.post<unknown>(
    '/auth/passkeys/authentication/complete',
    { credential },
    { auth: false },
  );
  await acceptOperatorLogin(value, epoch);
}
async function acceptOperatorLogin(value: unknown, epoch: number): Promise<void> {
  if (epoch !== operatorEpoch.value) {
    if (isTokens(value)) await revokeOperatorToken(value.access_token);
    throw new SupersededOperationError();
  }
  if (
    value &&
    typeof value === 'object' &&
    (value as { status?: string }).status === 'mfa_required'
  ) {
    const token = (value as { challenge_token?: string }).challenge_token;
    if (typeof token !== 'string' || !token || isTokens(value))
      throw new ApiResponseError('/auth/login');
    operatorChallenge.value = token;
    return;
  }
  await establish(value, epoch);
}
export async function verifyOperator(
  code: string,
  recovery: boolean,
  onVerified?: () => Promise<void> | undefined,
): Promise<void> {
  const epoch = operatorEpoch.value;
  const value = await auth('/mfa/login/verify', {
    challenge_token: operatorChallenge.value,
    ...(recovery ? { recovery_code: code } : { code }),
  });
  await establish(value, epoch, onVerified);
}
export async function logoutOperator(): Promise<void> {
  const token = workspace ? null : tokens.value?.access_token;
  clearOperator();
  if (token) await revokeOperatorToken(token);
}
