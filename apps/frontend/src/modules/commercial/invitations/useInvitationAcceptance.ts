import { computed, getCurrentScope, onScopeDispose, ref } from 'vue';
import { commercialInvitation } from '@/core/api';
import { getSessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import {
  captureInvitationTokenFromLocation,
  clearInvitationToken,
  getInvitationToken,
} from './invitationSession';
import type { InvitationAcceptResult, InvitationPreview } from '@/shared/types';

export function useInvitationAcceptance() {
  const token = ref<string | null>(null);
  const preview = ref<InvitationPreview | null>(null);
  const loading = ref(true);
  const error = ref<unknown>(null);
  const errorMessage = computed(() =>
    error.value === null ? null : resolveErrorMessage(error.value),
  );
  const acting = ref(false);
  const actionError = ref<unknown>(null);
  const actionErrorMessage = computed(() =>
    actionError.value === null ? null : resolveErrorMessage(actionError.value),
  );
  const declined = ref(false);
  const hasToken = computed(() => token.value !== null);
  let disposed = false;
  let previewRequest: AbortController | null = null;

  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true;
      previewRequest?.abort();
    });
  }

  async function load(): Promise<void> {
    if (disposed) return;
    previewRequest?.abort();
    const target = captureInvitationTokenFromLocation();
    if (target !== null && target !== token.value) {
      declined.value = false;
      actionError.value = null;
    }
    token.value = target;
    preview.value = null;
    error.value = null;
    if (target === null) {
      loading.value = false;
      return;
    }
    const request = new AbortController();
    previewRequest = request;
    // Preview is public and belongs to this token. Browser-session restoration can finish later.
    const current = () => !request.signal.aborted && getInvitationToken() === target;
    loading.value = true;
    try {
      const result = await commercialInvitation.preview(target, request.signal);
      if (current()) preview.value = result;
    } catch (failure) {
      if (current() && !(failure instanceof RequestAbortedError)) {
        error.value = failure;
      }
    } finally {
      if (previewRequest === request) {
        previewRequest = null;
        loading.value = false;
      }
    }
  }

  function actionIsCurrent(target: string, epoch: number): boolean {
    return !disposed && getSessionEpoch() === epoch && getInvitationToken() === target;
  }

  async function accept(): Promise<InvitationAcceptResult | null> {
    const target = token.value;
    if (!target || acting.value) {
      return null;
    }
    const epoch = getSessionEpoch();
    acting.value = true;
    actionError.value = null;
    try {
      const result = await commercialInvitation.accept(target);
      if (!actionIsCurrent(target, epoch)) return null;
      clearInvitationToken();
      token.value = null;
      return result;
    } catch (failure) {
      if (actionIsCurrent(target, epoch)) actionError.value = failure;
      return null;
    } finally {
      acting.value = false;
    }
  }

  async function decline(): Promise<boolean> {
    const target = token.value;
    if (!target || acting.value) {
      return false;
    }
    const epoch = getSessionEpoch();
    acting.value = true;
    actionError.value = null;
    try {
      await commercialInvitation.decline(target);
      if (!actionIsCurrent(target, epoch)) return false;
      clearInvitationToken();
      token.value = null;
      declined.value = true;
      return true;
    } catch (failure) {
      if (actionIsCurrent(target, epoch)) actionError.value = failure;
      return false;
    } finally {
      acting.value = false;
    }
  }

  return {
    preview,
    loading,
    error,
    errorMessage,
    actionError,
    actionErrorMessage,
    acting,
    declined,
    hasToken,
    load,
    accept,
    decline,
  };
}
