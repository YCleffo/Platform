import { computed, ref, watch } from 'vue';
import { defineStore } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { ApiError } from '@/shared/api/errors';
import { commercialAuth } from '@/core/api';
import { useAuthStore } from './authStore';
import { getSessionEpoch, getSessionPrincipal, sessionEpoch } from './session';

// This hint only decides whether a standalone installation needs to contact the
// optional account service. Both servers authenticate every restored session.
export const platformSessionHint = 'platform.browser.signed-in';

export function hasPlatformSessionHint(): boolean {
  try {
    return localStorage.getItem(platformSessionHint) === '1';
  } catch {
    return false;
  }
}

function rememberPlatformSession(active: boolean): void {
  try {
    if (active) localStorage.setItem(platformSessionHint, '1');
    else localStorage.removeItem(platformSessionHint);
  } catch {
    // When storage is disabled the server cookie still works in this tab.
  }
}

export const usePlatformSession = defineStore('platformSession', () => {
  const personal = useAuthStore();
  const core = useAdminAuthStore();
  const workspaceFailure = ref<'unavailable' | 'rate-limited' | null>(null);
  const workspaceUnavailable = computed(() => workspaceFailure.value !== null);
  const signingOut = ref(false);
  const subject = computed(() => core.identity?.account.platformUserId);
  const linked = computed(
    () =>
      !!subject.value &&
      subject.value === getSessionPrincipal() &&
      personal.isAuthenticated &&
      core.isAuthenticated,
  );
  const hasPersonalAccount = computed(
    () => personal.isAuthenticated && (!core.isAuthenticated || linked.value),
  );
  const hasOperatorAccess = computed(
    () => hasPersonalAccount.value && personal.currentUser?.operator_access === true,
  );
  const restoreBlocked = computed(
    () => !!subject.value && !linked.value && personal.restoreUnavailable,
  );
  // A guest may open a shared tool on a standalone Core installation.
  // An unavailable personal API is only a restoration failure for a known session.
  const workspaceRestoreUnavailable = computed(
    () =>
      workspaceUnavailable.value ||
      core.restoreUnavailable ||
      (personal.restoreUnavailable && (!!subject.value || hasPlatformSessionHint())),
  );
  const hasChallenge = computed(
    () => core.status === 'mfa_required' || core.status === 'password_change_required',
  );
  let connecting: { epoch: number; request: Promise<void> } | undefined;

  watch(
    sessionEpoch,
    () => {
      workspaceFailure.value = null;
      const user = getSessionPrincipal();
      if (connecting && connecting.epoch !== getSessionEpoch()) {
        connecting = undefined;
        core.cancelPendingAuthentication();
      }
      if (user) rememberPlatformSession(true);
    },
    { flush: 'sync' },
  );

  watch(
    getSessionPrincipal,
    (user, previous) => {
      if (previous && subject.value && subject.value !== user && !signingOut.value)
        void core.logout();
    },
    { flush: 'sync' },
  );

  watch(
    subject,
    (next, previous) => {
      if (!next && previous && !signingOut.value && personal.isAuthenticated) {
        // A revoked workspace session must never be silently recreated in the same tab.
        workspaceFailure.value = 'unavailable';
      }
    },
    { flush: 'sync' },
  );

  async function connect(retry = false): Promise<void> {
    const epoch = getSessionEpoch();
    const user = getSessionPrincipal();
    if (connecting?.epoch === epoch) return connecting.request;
    if (
      !user ||
      !personal.isAuthenticated ||
      signingOut.value ||
      core.status !== 'anonymous' ||
      core.restoreUnavailable ||
      (workspaceUnavailable.value && !retry)
    )
      return;
    workspaceFailure.value = null;
    const request = (async () => {
      try {
        await core.loginWithWorkspace(user, commercialAuth.issueWorkspaceLogin);
        if (core.isAuthenticated && (!linked.value || epoch !== getSessionEpoch())) {
          await core.logout();
          if (epoch === getSessionEpoch()) workspaceFailure.value = 'unavailable';
        }
      } catch (error) {
        if (epoch === getSessionEpoch() && personal.isAuthenticated)
          workspaceFailure.value =
            error instanceof ApiError && error.status === 429 ? 'rate-limited' : 'unavailable';
      } finally {
        if (connecting?.epoch === epoch) connecting = undefined;
      }
    })();
    connecting = { epoch, request };
    return request;
  }

  async function restore(checkPersonal: boolean, retry = false): Promise<void> {
    if (signingOut.value) return;
    if (connecting) await connecting.request;
    await core.restoreBrowserSession(retry);
    if (core.isAuthenticated && !subject.value) return;
    if (checkPersonal || subject.value || hasPlatformSessionHint()) {
      await personal.restoreBrowserSession(retry);
    }
    // A temporary outage is not a change of identity. Hide the workspace until
    // both sessions are verified and keep the browser's recovery credentials.
    if (restoreBlocked.value || signingOut.value) return;
    if (subject.value && !linked.value) {
      // A shared cookie can change in a different tab. Never show two users together.
      await core.logout();
    }
    await connect(retry);
  }

  async function logout(): Promise<void> {
    if (signingOut.value) return;
    signingOut.value = true;
    try {
      const endPersonal = hasPersonalAccount.value;
      // The workspace logout uses the still-active parent session for authorization.
      if (core.status !== 'anonymous') await core.logout();
      if (endPersonal) {
        try {
          await personal.logout();
          rememberPlatformSession(false);
        } catch (error) {
          workspaceFailure.value = 'unavailable';
          throw error;
        }
      }
      workspaceFailure.value = null;
    } finally {
      signingOut.value = false;
    }
  }

  return {
    linked,
    hasPersonalAccount,
    hasOperatorAccess,
    hasChallenge,
    signingOut,
    workspaceFailure,
    workspaceUnavailable,
    workspaceRestoreUnavailable,
    restoreBlocked,
    restore,
    logout,
  };
});
