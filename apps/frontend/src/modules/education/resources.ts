import { onScopeDispose, shallowRef, ref, toValue, watch, type WatchSource } from 'vue';
import {
  ApiError,
  ApiResponseError,
  RequestAbortedError,
  SupersededOperationError,
} from '@/shared/api/errors';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { educationMeasurements } from './cache';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
import {
  useOrganizationMutation,
  useResourceRouteActive,
} from '@/shared/composables/useOrganizationResource';

export function useEducationFeedback() {
  const { t } = useEducationI18n();
  function issueForCode(reason: unknown): string | undefined {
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
    }
  }

  function issue(error: unknown): string {
    if (error instanceof ApiResponseError) return t('education.unexpected');
    if (error instanceof ApiError) {
      const reason = error.meta?.storageCode ?? error.meta?.educationCode ?? error.code;
      return (
        issueForCode(reason) ??
        t(
          `education.${error.status === 403 ? 'denied' : error.status === 404 ? 'notFound' : error.status === 409 ? 'conflict' : error.status < 500 ? 'invalid' : 'error'}`,
        )
      );
    }
    return t('education.error');
  }

  function stateError(error: unknown) {
    return { error: error ? issue(error) : undefined, errorKind: resolvePageErrorKind(error) };
  }

  function actionFailure(error: unknown, uncertain = false) {
    return {
      message: uncertain ? t('education.uncertain') : error ? issue(error) : undefined,
      retry: uncertain,
      retryLabel: t('education.checkList'),
    };
  }

  return { issue, issueForCode, stateError, actionFailure };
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
  return useOrganizationMutation(
    () => workspace.organizationId,
    () => [workspace.revision, toValue(context)],
    {
      onForbidden: (error) => {
        workspace.reset();
        workspace.error = error;
      },
      onSettled: (started) => educationMeasurements.record('action', started),
    },
  );
}
