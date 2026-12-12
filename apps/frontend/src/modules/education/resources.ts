import { onScopeDispose, shallowRef, ref, watch, type WatchSource } from 'vue';
import {
  ApiError,
  ApiResponseError,
  NetworkError,
  RequestAbortedError,
  SupersededOperationError,
} from '@/shared/api/errors';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { educationMeasurements } from './cache';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
import { useResourceRouteActive } from './organizationResource';

export function educationPageErrorKind(error: unknown): AppErrorKind | undefined {
  if (!error) return undefined;
  if (error instanceof NetworkError) return navigator.onLine === false ? 'offline' : 'network';
  if (error instanceof ApiError) {
    if (error.status === 403) return 'access-denied';
    if (error.status === 404) return 'not-found';
    if (error.status === 400 || error.status === 422) return 'validation';
    return 'recoverable';
  }
  return 'unexpected';
}

export function useEducationError() {
  const { t } = useEducationI18n();
  return (error: unknown): string => {
    if (error instanceof ApiResponseError) return t('education.unexpected');
    if (error instanceof ApiError) {
      const reason = error.meta?.storageCode ?? error.meta?.educationCode ?? error.code;
      switch (reason) {
        case 'group_has_scheduled_lessons':
          return t('education.archiveBlocked');
        case 'group_archived':
          return t('education.groupArchived');
        case 'group_owner_mismatch':
          return t('education.groupOwnerMismatch');
        case 'lesson_not_started':
          return t('education.lessonNotStarted');
        case 'lesson_cancelled':
          return t('education.cancelled');
        case 'assignment_unavailable':
          return t('education.learningAssignmentUnavailable');
        case 'attempt_limit_reached':
          return t('education.learningAttemptLimit');
        case 'quota_exceeded':
          return t('education.storageQuotaExceeded');
        case 'version_conflict':
          return t('education.storageVersionConflict');
        case 'transfer_in_progress':
          return t('education.storageTransferInProgress');
        case 'storage.object_missing':
          return t('education.storageObjectMissing');
        case 'checksum_mismatch':
        case 'file_integrity_failed':
        case 'storage.integrity_failed':
          return t('education.storageIntegrityFailed');
        case 's3_signature_invalid':
        case 'storage.signed_request_rejected':
          return t('education.storagePermissionExpired');
        case 's3_configuration_missing':
        case 's3_configuration_invalid':
        case 's3_https_required':
        case 's3_credentials_rejected':
        case 's3_access_denied':
        case 's3_bucket_missing':
          return t('education.storageConfigurationFailed');
        case 's3_unavailable':
        case 'file_store_unavailable':
        case 'storage_unavailable':
        case 'storage.unavailable':
          return t('education.storageUnavailable');
        case 'storage.object_transfer_failed':
          return t('education.storageTransferFailed');
        default:
          return t(
            `education.${error.status === 403 ? 'denied' : error.status === 404 ? 'notFound' : error.status === 409 ? 'conflict' : error.status < 500 ? 'invalid' : 'error'}`,
          );
      }
    }
    return t('education.error');
  };
}

export function useEducationResource<T>(
  load: (org: string, signal: AbortSignal) => Promise<T>,
  dependencies: WatchSource[] = [],
  enabled: () => boolean = () => true,
) {
  const workspace = useEducationWorkspace();
  const active = useResourceRouteActive();
  const data = shallowRef<T | null>(null);
  const loading = ref(false);
  const error = shallowRef<unknown>(null);
  let generation = 0;
  let controller: AbortController | null = null;
  let scope = '';
  watch(
    [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
    () => {
      scope = '';
      generation++;
      controller?.abort();
      data.value = null;
      error.value = null;
      loading.value = false;
    },
    { flush: 'sync' },
  );
  async function refresh(): Promise<void> {
    controller?.abort();
    if (!active() || !enabled()) {
      generation++;
      data.value = null;
      error.value = null;
      loading.value = false;
      return;
    }
    controller = new AbortController();
    const signal = controller.signal;
    const version = ++generation;
    const epoch = coreAdminSession.epoch();
    const org = workspace.organizationId;
    const revision = workspace.revision;
    const nextScope = `${epoch}:${org}:${revision}`;
    if (scope !== nextScope) data.value = null;
    scope = nextScope;
    error.value = null;
    loading.value = !!org;
    if (!org) return;
    const current = () =>
      !signal.aborted &&
      version === generation &&
      epoch === coreAdminSession.epoch() &&
      revision === workspace.revision;
    try {
      let result: T;
      try {
        result = await load(org, signal);
      } catch (caught) {
        // A write can invalidate a shared read after this screen starts loading.
        if (
          !current() ||
          !(caught instanceof RequestAbortedError || caught instanceof SupersededOperationError)
        )
          throw caught;
        result = await load(org, signal);
      }
      if (current()) data.value = result;
    } catch (caught) {
      if (current()) {
        error.value = caught;
        if (caught instanceof ApiError && caught.status === 403) {
          workspace.reset();
          workspace.error = caught;
        }
      }
    } finally {
      if (current()) loading.value = false;
    }
  }
  watch(
    [() => workspace.organizationId, () => workspace.revision, active, enabled, ...dependencies],
    () => {
      void refresh();
    },
    { immediate: true },
  );
  onScopeDispose(() => {
    generation++;
    controller?.abort();
  });
  return { data, loading, error, refresh };
}

export function useEducationMutation(context: WatchSource = () => null) {
  const workspace = useEducationWorkspace();
  const busy = ref(false);
  const error = shallowRef<unknown>(null);
  const uncertain = ref(false);
  let generation = 0;
  watch(
    [context, () => workspace.revision, coreAdminSessionEpoch],
    () => {
      generation++;
      busy.value = false;
      error.value = null;
      uncertain.value = false;
    },
    { flush: 'sync' },
  );
  onScopeDispose(() => {
    generation++;
  });
  async function run<T>(
    action: () => Promise<T>,
    accept: (result: T) => void | Promise<void>,
  ): Promise<void> {
    if (busy.value || uncertain.value) return;
    const started = performance.now();
    const epoch = coreAdminSession.epoch();
    const revision = workspace.revision;
    const version = generation;
    busy.value = true;
    error.value = null;
    const current = () =>
      version === generation &&
      epoch === coreAdminSession.epoch() &&
      revision === workspace.revision;
    try {
      const result = await action();
      if (current()) await accept(result);
    } catch (caught) {
      if (current() && !(caught instanceof SupersededOperationError)) {
        error.value = caught;
        uncertain.value = !(caught instanceof ApiError && caught.status < 500);
        if (caught instanceof ApiError && caught.status === 403) {
          workspace.reset();
          workspace.error = caught;
        }
      }
    } finally {
      educationMeasurements.record('action', started);
      if (current()) busy.value = false;
    }
  }
  return { busy, error, uncertain, run };
}
