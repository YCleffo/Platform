import { computed, ref, shallowRef } from 'vue';
import { defineStore } from 'pinia';
import { ApiError, SupersededOperationError } from '@/shared/api/errors';
import {
  coreAdminAuth,
  type CoreAdminIdentity,
  type CoreAdminLoginResult,
  type CoreExternalProvider,
} from '@/shared/api/core/adminAuth';
import { coreAdminSession, type CoreAdminTokens } from '@/core/admin/session';
import {
  currentBrowserTab,
  forgetBrowserSession,
  hasBrowserSession,
  rememberBrowserSession,
} from './browserSession';
import { coreProfile, type CoreOwnProfile } from '@/shared/api/core/profile';
import { coreAccount, type CorePreferences } from '@/shared/api/core/account';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { authenticatePasskey } from '@/shared/webauthn';
import { applyAccountLocale } from '@/shared/i18n';
import { revokePushRegistrationsForLogout } from '@/shared/session/pushSession';

type AdminStatus =
  'anonymous' | 'authenticating' | 'mfa_required' | 'password_change_required' | 'authenticated';
interface Operation {
  generation: number;
  controller: AbortController;
}

function tokensFromResult(result: CoreAdminLoginResult): CoreAdminTokens {
  if (
    ![
      result.accessToken,
      result.refreshToken,
      result.accessExpiresAt,
      result.sessionExpiresAt,
      result.sessionId,
    ].every((value) => typeof value === 'string' && value !== '')
  ) {
    throw new ApiError(502, 'unexpected_response', 'The authentication response is incomplete.');
  }
  return result as CoreAdminTokens;
}

export const useAdminAuthStore = defineStore('adminAuth', () => {
  const status = ref<AdminStatus>('anonymous');
  const identity = ref<CoreAdminIdentity | null>(null);
  const profile = ref<CoreOwnProfile | null>(null);
  const displayName = computed(() => {
    const person = profile.value?.person;
    return person ? person.displayName || [person.givenName, person.familyName].join(' ') : null;
  });
  const challengeToken = ref<string | null>(null);
  const restoreUnavailable = ref(false);
  const isAuthenticated = computed(
    () => status.value === 'authenticated' && identity.value !== null,
  );
  const permissions = computed(() => identity.value?.permissions ?? []);
  const roles = computed(() => identity.value?.roles ?? []);
  const preferenceChange = shallowRef<AbortController | null>(null);
  const preferencesSaving = computed(() => preferenceChange.value !== null);
  let generation = 0;
  let pending: Operation | null = null;
  let restoring: Promise<void> | null = null;
  let profileLoad: { controller: AbortController; promise: Promise<CoreOwnProfile> } | null = null;

  function clearProfile(): void {
    profileLoad?.controller.abort();
    profileLoad = null;
    profile.value = null;
  }

  function takeProfile(value: CoreOwnProfile): void {
    if (identity.value?.account.personId !== value.person.id) throw new SupersededOperationError();
    profile.value = value;
  }

  async function savePreferences(patch: Partial<CorePreferences>): Promise<CorePreferences> {
    if (!isAuthenticated.value || preferenceChange.value) throw new SupersededOperationError();
    const epoch = coreAdminSession.epoch();
    const controller = new AbortController();
    preferenceChange.value = controller;
    try {
      const { locale, timezone } = await coreAccount.patchPreferences(patch, controller.signal);
      if (!identity.value || controller.signal.aborted || epoch !== coreAdminSession.epoch()) {
        throw new SupersededOperationError();
      }
      identity.value = { ...identity.value, locale, timezone };
      applyAccountLocale(locale);
      return { locale, timezone };
    } finally {
      if (preferenceChange.value === controller) preferenceChange.value = null;
    }
  }

  function loadProfile(): Promise<CoreOwnProfile> {
    if (profile.value) return Promise.resolve(profile.value);
    if (profileLoad) return profileLoad.promise;
    const controller = new AbortController();
    const promise = coreProfile.get(controller.signal)
      .then((value) => {
        controller.signal.throwIfAborted();
        takeProfile(value);
        return value;
      })
      .finally(() => {
        if (profileLoad?.controller === controller) profileLoad = null;
      });
    profileLoad = { controller, promise };
    return promise;
  }

  function invalidate(): void {
    generation += 1;
    pending?.controller.abort();
    pending = null;
  }

  function resetIdentity(): void {
    preferenceChange.value?.abort();
    preferenceChange.value = null;
    status.value = 'anonymous';
    identity.value = null;
    clearProfile();
    challengeToken.value = null;
  }

  coreAdminSession.setUnauthorizedHandler(() => {
    forgetBrowserSession();
    invalidate();
    resetIdentity();
  });

  function can(permission: string): boolean {
    return roles.value.includes('core.superadmin') || permissions.value.includes(permission);
  }

  function begin(): Operation {
    invalidate();
    const operation = { generation, controller: new AbortController() };
    pending = operation;
    return operation;
  }

  function current(operation: Operation): boolean {
    return operation.generation === generation && !operation.controller.signal.aborted;
  }

  function assertCurrent(operation: Operation): void {
    if (!current(operation)) throw new SupersededOperationError();
  }

  async function accept(
    result: CoreAdminLoginResult,
    operation: Operation,
    restoredIdentity?: CoreAdminIdentity,
  ): Promise<void> {
    assertCurrent(operation);
    if (result.status === 'mfa_required' || result.status === 'password_change_required') {
      if (!result.challengeToken)
        throw new ApiError(502, 'unexpected_response', 'The challenge is missing.');
      challengeToken.value = result.challengeToken;
      status.value = result.status;
      return;
    }
    if (result.status !== 'authenticated')
      throw new ApiError(502, 'unexpected_response', 'Unknown authentication status.');
    const tokens = tokensFromResult(result);
    coreAdminSession.set(tokens);
    const epoch = coreAdminSession.epoch();
    const me =
      restoredIdentity ?? (await coreAdminAuth.me(tokens.accessToken, operation.controller.signal));
    assertCurrent(operation);
    if (coreAdminSession.epoch() !== epoch) throw new SupersededOperationError();
    identity.value = me;
    realtimeClient.setAuthContext(me.account.id, tokens.sessionId);
    applyAccountLocale(me.locale);
    rememberBrowserSession();
    status.value = 'authenticated';
    challengeToken.value = null;
  }

  function restoreBrowserSession(force = false): Promise<void> {
    if (restoring) return restoring;
    if (
      pending ||
      status.value !== 'anonymous' ||
      !hasBrowserSession() ||
      (restoreUnavailable.value && !force)
    )
      return Promise.resolve();
    const operation = begin();
    restoreUnavailable.value = false;
    status.value = 'authenticating';
    const request = (async () => {
      try {
        const tokens = await coreAdminAuth.restoreBrowserSession(operation.controller.signal);
        assertCurrent(operation);
        if (tokens) {
          const { identity: restoredIdentity, ...sessionTokens } = tokens;
          await accept({ status: 'authenticated', ...sessionTokens }, operation, restoredIdentity);
        } else {
          forgetBrowserSession();
          coreAdminSession.clear();
          resetIdentity();
        }
      } catch (error) {
        if (!current(operation)) return;
        const expired =
          error instanceof ApiError &&
          error.status === 401 &&
          error.code === 'auth.refresh.invalid';
        if (expired) forgetBrowserSession();
        coreAdminSession.clear();
        resetIdentity();
        restoreUnavailable.value = !expired;
      } finally {
        if (current(operation)) pending = null;
      }
    })();
    restoring = request;
    void request.finally(() => {
      if (restoring === request) restoring = null;
    });
    return request;
  }

  function startSignIn(): Operation {
    const operation = begin();
    forgetBrowserSession();
    restoreUnavailable.value = false;
    coreAdminSession.clear();
    resetIdentity();
    status.value = 'authenticating';
    return operation;
  }

  async function login(identifier: string, password: string): Promise<void> {
    const operation = startSignIn();
    try {
      await accept(
        await coreAdminAuth.login(identifier.trim(), password, operation.controller.signal),
        operation,
      );
    } catch (error) {
      if (current(operation)) {
        coreAdminSession.clear();
        resetIdentity();
      }
      throw error;
    } finally {
      if (current(operation)) pending = null;
    }
  }

  async function continueChallenge(
    kind: 'mfa_required' | 'password_change_required',
    action: (token: string, signal: AbortSignal) => Promise<CoreAdminLoginResult>,
  ): Promise<void> {
    const token = challengeToken.value;
    if (status.value !== kind || token === null) {
      throw new ApiError(409, 'core_challenge_missing', 'Start sign-in again.');
    }
    const operation = begin();
    try {
      await accept(await action(token, operation.controller.signal), operation);
    } catch (error) {
      if (current(operation)) {
        coreAdminSession.clear();
        identity.value = null;
        clearProfile();
        status.value = kind;
        challengeToken.value = token;
      }
      throw error;
    } finally {
      if (current(operation)) pending = null;
    }
  }

  async function loginWithPasskey(): Promise<void> {
    const operation = startSignIn();
    try {
      const options = await coreAdminAuth.startPasskeyAuthentication(operation.controller.signal);
      assertCurrent(operation);
      const credential = await authenticatePasskey(options, operation.controller.signal);
      assertCurrent(operation);
      await accept(
        await coreAdminAuth.completePasskeyAuthentication(credential, operation.controller.signal),
        operation,
      );
    } catch (error) {
      if (current(operation)) {
        coreAdminSession.clear();
        resetIdentity();
      }
      throw error;
    } finally {
      if (current(operation)) pending = null;
    }
  }

  async function completeExternalLogin(
    provider: CoreExternalProvider,
    state: string,
    code: string,
  ): Promise<void> {
    const operation = startSignIn();
    try {
      await accept(
        await coreAdminAuth.completeExternalLogin(
          provider,
          state,
          code,
          operation.controller.signal,
        ),
        operation,
      );
    } catch (error) {
      if (current(operation)) {
        coreAdminSession.clear();
        resetIdentity();
      }
      throw error;
    } finally {
      if (current(operation)) pending = null;
    }
  }

  async function verifyMfa(code: string | null, recoveryCode: string | null): Promise<void> {
    await continueChallenge('mfa_required', (token, signal) =>
      coreAdminAuth.verifyMfa(token, code, recoveryCode, signal),
    );
  }

  async function completeRequiredPasswordChange(
    currentPassword: string,
    newPassword: string,
  ): Promise<void> {
    await continueChallenge('password_change_required', (token, signal) =>
      coreAdminAuth.completeRequiredPasswordChange(token, currentPassword, newPassword, signal),
    );
  }

  function cancelPendingAuthentication(): void {
    if (pending !== null || !isAuthenticated.value) {
      invalidate();
      coreAdminSession.clear();
      resetIdentity();
    }
  }

  async function logout(): Promise<void> {
    const accessToken = coreAdminSession.accessToken();
    const tab = currentBrowserTab();
    forgetBrowserSession();
    await revokePushRegistrationsForLogout();
    invalidate();
    coreAdminSession.clear();
    resetIdentity();
    if (accessToken !== null) {
      try {
        if (tab) await coreAdminAuth.logout(accessToken, tab);
        else await coreAdminAuth.logout(accessToken);
      } catch {
        /* Local session is already cleared. */
      }
    }
  }

  return {
    status,
    identity,
    displayName,
    profile,
    loadProfile,
    takeProfile,
    preferencesSaving,
    savePreferences,
    challengeToken,
    restoreUnavailable,
    isAuthenticated,
    permissions,
    roles,
    can,
    login,
    restoreBrowserSession,
    loginWithPasskey,
    verifyMfa,
    completeRequiredPasswordChange,
    completeExternalLogin,
    cancelPendingAuthentication,
    logout,
  };
});
