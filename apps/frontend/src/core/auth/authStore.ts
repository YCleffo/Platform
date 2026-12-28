import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { commercialAccount, commercialAuth } from '@/core/api';
import type { SupportedLocale } from '@/shared/i18n';
import { SupersededOperationError } from '@/shared/api/errors';
import {
  isCommercialUnauthorized,
  type CommercialBrowserChallenge,
  type CommercialBrowserLogin,
} from '@/shared/api/commercial/auth';
import { authenticatePasskey } from '@/shared/webauthn';
import {
  beginSession,
  endSession,
  getSessionEpoch,
  getSessionPrincipal,
  hasSession,
} from './session';
import type {
  CurrentUser,
  RecoveryCodesResult,
  RegisterResult,
  StatusResult,
} from '@/shared/types';

export type AuthStatus =
  'anonymous' | 'authenticating' | 'mfa_required' | 'authenticated' | 'signing_out';

export class MfaChallengeMissingError extends Error {
  constructor() {
    super('MFA challenge is not active.');
    this.name = 'MfaChallengeMissingError';
  }
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<CurrentUser | null>(null);
  const mfaChallenge = ref<CommercialBrowserChallenge | null>(null);
  const status = ref<AuthStatus>(hasSession() ? 'authenticated' : 'anonymous');
  const restoreUnavailable = ref(false);

  // Monotonic token: a login/MFA/logout that is superseded must never apply its result.
  let operationId = 0;
  let refreshUserId = 0;
  let restoring: Promise<void> | null = null;
  let restoreController: AbortController | null = null;
  let checkedSession = hasSession();

  function cancelRestore(): void {
    restoreController?.abort();
    restoreController = null;
    restoring = null;
  }

  const isAuthenticated = computed(() => status.value === 'authenticated' && hasSession());
  const currentUser = computed(() => user.value);

  async function establishSession(operation: number, signal?: AbortSignal): Promise<void> {
    try {
      const me = await commercialAccount.me(signal);
      if (operation !== operationId) {
        return;
      }
      checkedSession = true;
      beginSession(me.id);
      user.value = me;
      status.value = 'authenticated';
    } catch (error) {
      if (operation !== operationId) {
        return;
      }
      // Never leave the app "authenticated" without a loaded user context.
      endSession();
      user.value = null;
      status.value = 'anonymous';
      throw error;
    }
  }

  function restoreBrowserSession(force = false): Promise<void> {
    if (restoring !== null) return restoring;
    if (status.value !== 'anonymous' || (checkedSession && !force)) return Promise.resolve();

    const operation = ++operationId;
    checkedSession = true;
    const controller = new AbortController();
    restoreController = controller;
    status.value = 'authenticating';
    const request = (async () => {
      try {
        await establishSession(operation, controller.signal);
        if (operation === operationId) restoreUnavailable.value = false;
      } catch (error) {
        if (operation !== operationId) return;
        restoreUnavailable.value = !isCommercialUnauthorized(error);
      }
    })().finally(() => {
      if (restoring === request) restoring = null;
      if (restoreController === controller) restoreController = null;
    });
    restoring = request;
    return request;
  }

  async function register(email: string, locale: SupportedLocale): Promise<RegisterResult> {
    return commercialAuth.register(email, locale);
  }

  async function resendVerification(email: string): Promise<StatusResult> {
    return commercialAuth.resendVerification(email);
  }

  async function verifyEmail(
    token: string,
    password: string,
    signal?: AbortSignal,
  ): Promise<StatusResult> {
    return commercialAuth.verifyEmail(token, password, signal);
  }

  async function requestPasswordReset(email: string): Promise<StatusResult> {
    return commercialAuth.requestPasswordReset(email);
  }

  async function confirmPasswordReset(
    token: string,
    password: string,
    signal?: AbortSignal,
  ): Promise<StatusResult> {
    return commercialAuth.confirmPasswordReset(token, password, signal);
  }

  async function changePassword(currentPassword: string, password: string): Promise<StatusResult> {
    return commercialAuth.changePassword(currentPassword, password);
  }

  async function regenerateRecoveryCodes(): Promise<RecoveryCodesResult> {
    return commercialAuth.regenerateRecoveryCodes();
  }

  async function disableMfa(): Promise<void> {
    return commercialAuth.disableMfa();
  }

  async function revokeSession(sessionId: string): Promise<void> {
    return commercialAuth.revokeSession(sessionId);
  }

  async function revokeOtherSessions(): Promise<void> {
    return commercialAuth.revokeOtherSessions();
  }

  async function login(email: string, password: string, signal?: AbortSignal): Promise<void> {
    return signIn(() => commercialAuth.login(email, password, signal), signal);
  }

  async function loginWithPasskey(signal: AbortSignal, onSubmit?: () => void): Promise<void> {
    return signIn(async (current) => {
      const options = await commercialAuth.authenticationOptions(signal);
      if (!current()) throw new SupersededOperationError();
      const credential = await authenticatePasskey(options, signal);
      if (!current()) throw new SupersededOperationError();
      // Once submitted, the server may have issued the browser's session cookie.
      onSubmit?.();
      return commercialAuth.authenticate(credential, signal);
    }, signal);
  }

  async function signIn(
    start: (current: () => boolean) => Promise<CommercialBrowserLogin>,
    signal?: AbortSignal,
  ): Promise<void> {
    const operation = ++operationId;
    cancelRestore();
    if (hasSession()) endSession();
    user.value = null;
    restoreUnavailable.value = false;
    status.value = 'authenticating';
    mfaChallenge.value = null;
    try {
      const current = () => operation === operationId && !signal?.aborted;
      const result = await start(current);
      if (!current()) {
        throw new SupersededOperationError();
      }
      if (result.status === 'mfa_required') {
        mfaChallenge.value = result;
        status.value = 'mfa_required';
        return;
      }
      await establishSession(operation, signal);
    } catch (error) {
      if (operation !== operationId) {
        throw new SupersededOperationError();
      }
      status.value = mfaChallenge.value !== null ? 'mfa_required' : 'anonymous';
      throw error;
    }
  }

  async function verifyMfa(
    code?: string,
    recoveryCode?: string,
    signal?: AbortSignal,
  ): Promise<void> {
    const challenge = mfaChallenge.value;
    if (challenge === null) {
      throw new MfaChallengeMissingError();
    }
    const operation = ++operationId;
    status.value = 'authenticating';
    try {
      await commercialAuth.verifyMfaLogin({ code, recoveryCode }, signal);
      if (operation !== operationId) {
        throw new SupersededOperationError();
      }
      mfaChallenge.value = null;
      await establishSession(operation, signal);
    } catch (error) {
      if (operation !== operationId) {
        throw new SupersededOperationError();
      }
      status.value = mfaChallenge.value !== null ? 'mfa_required' : 'anonymous';
      throw error;
    }
  }

  async function refreshUser(): Promise<void> {
    if (status.value !== 'authenticated') {
      return;
    }
    const operation = operationId;
    const epoch = getSessionEpoch();
    const refresh = ++refreshUserId;
    let me: CurrentUser;
    try {
      me = await commercialAccount.me();
    } catch (error) {
      if (operation !== operationId || epoch !== getSessionEpoch() || refresh !== refreshUserId) {
        return;
      }
      throw error;
    }
    if (
      operation !== operationId ||
      epoch !== getSessionEpoch() ||
      refresh !== refreshUserId ||
      status.value !== 'authenticated'
    ) {
      return;
    }
    user.value = me;
  }

  async function logout(): Promise<void> {
    const principal = getSessionPrincipal();
    const operation = ++operationId;
    cancelRestore();
    status.value = 'signing_out';
    try {
      await commercialAuth.logout(principal);
      if (operation === operationId) reset();
    } catch (error) {
      if (operation !== operationId) return;
      if (isCommercialUnauthorized(error)) {
        reset();
        return;
      }
      status.value = hasSession() ? 'authenticated' : 'anonymous';
      throw error;
    }
  }

  function reset(): void {
    operationId += 1;
    cancelRestore();
    checkedSession = true;
    restoreUnavailable.value = false;
    endSession();
    user.value = null;
    mfaChallenge.value = null;
    status.value = 'anonymous';
  }

  return {
    user,
    mfaChallenge,
    status,
    isAuthenticated,
    restoreUnavailable,
    currentUser,
    register,
    resendVerification,
    verifyEmail,
    requestPasswordReset,
    confirmPasswordReset,
    changePassword,
    regenerateRecoveryCodes,
    disableMfa,
    revokeSession,
    revokeOtherSessions,
    login,
    loginWithPasskey,
    restoreBrowserSession,
    verifyMfa,
    refreshUser,
    logout,
    reset,
  };
});
