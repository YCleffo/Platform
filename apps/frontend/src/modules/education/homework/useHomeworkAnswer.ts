import { computed, ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import type { HomeworkAnswer } from './api';

export function useHomeworkAnswer(
  id: Readonly<Ref<string>>,
  organization: () => string,
  person: () => string | undefined,
  load: (org: string, id: string, signal?: AbortSignal) => Promise<HomeworkAnswer>,
) {
  const identity = computed(
    () => [organization(), person(), id.value, coreAdminSessionEpoch.value] as const,
  );
  const { data, loading, error, revalidate } = useOrganizationResource(
    organization,
    (org, signal) => load(org, id.value, signal),
    [id, person],
  );
  const {
    busy,
    error: actionError,
    uncertain,
    run,
  } = useOrganizationMutation(organization, identity);
  const confirm = ref(false);
  const blocked = computed(
    () =>
      busy.value ||
      uncertain.value ||
      loading.value ||
      !!error.value ||
      (actionError.value instanceof ApiError && actionError.value.status === 409),
  );
  watch(
    data,
    (next, previous) => {
      if (
        !next ||
        next.assignment.version !== previous?.assignment.version ||
        next.submission.version !== previous.submission.version ||
        next.submission.state !== previous.submission.state
      )
        confirm.value = false;
    },
    { flush: 'sync' },
  );

  async function reconcile() {
    if (busy.value || loading.value) return;
    const owner = identity.value;
    await revalidate();
    if (owner === identity.value && data.value && !error.value && !loading.value) {
      uncertain.value = false;
      actionError.value = null;
    }
  }

  watch(
    identity,
    ([organizationId, personId], _, cleanup) => {
      if (!organizationId) return;
      let pending = false;
      function invalidate() {
        if (busy.value || loading.value) pending = true;
        else void reconcile();
      }
      const stop = personId
        ? subscribeUserEvents(
            { organizationId, personId },
            (event) => {
              if (
                event.eventType === 'notification.created' &&
                event.payload.category === 'homework'
              )
                invalidate();
            },
            invalidate,
          )
        : undefined;
      const drain = watch([busy, loading], ([writing, reading]) => {
        if (pending && !writing && !reading) {
          pending = false;
          void reconcile();
        }
      });
      function resume() {
        if (document.visibilityState !== 'hidden' && !loading.value && !busy.value)
          void reconcile();
      }
      window.addEventListener('focus', resume);
      window.addEventListener('online', resume);
      document.addEventListener('visibilitychange', resume);
      cleanup(() => {
        stop?.();
        drain();
        window.removeEventListener('focus', resume);
        window.removeEventListener('online', resume);
        document.removeEventListener('visibilitychange', resume);
      });
    },
    { immediate: true, flush: 'sync' },
  );
  return {
    data,
    loading,
    error,
    busy,
    actionError,
    uncertain,
    run,
    blocked,
    confirm,
    reconcile,
    identity,
    revalidate,
  };
}
