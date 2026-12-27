import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { useWorkspaceResource } from '@/modules/workspace/useWorkspaceResource';
import { ApiError } from '@/shared/api/errors';
import { extractRestoreConflict, workspaceApi } from '@/shared/api/workspaceApi';
import { useToast } from '@/shared/composables/useToast';
import { useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';
import type { TransferProgress } from '@/shared/api/signedObjectTransfer';
import { useEducationFeedback } from '../resources';
import { useEducationI18n } from '../i18n';
import { studentSession } from './session';
import {
  storageApi,
  storageVersionConflict,
  type StorageSpace,
  type StorageDirectory,
  type StorageFile,
  type FileVersion,
  type FileConflict,
} from './storage';
import type { Page } from '../educationTypes';

export interface StudentDocumentsConfirmation {
  title: string;
  description?: string;
  confirmLabel: string;
  danger?: boolean;
  run: () => Promise<void>;
}

export function useStudentDocuments() {
  const { t } = useEducationI18n();
  const { t: sharedText } = useI18n();
  const { issue } = useEducationFeedback();
  const viewer = useFileViewer();
  const toast = useToast();
  const undoToastIds = new Set<number>();
  const org = computed(() => studentSession.organizationId);
  const person = computed(() => studentSession.personId);
  const data = shallowRef<{
    space: StorageSpace;
    directory: StorageDirectory;
    path: string;
    conflicts: Page<FileConflict>;
  } | null>(null);
  const loading = ref(false),
    error = shallowRef<unknown>(null),
    uploadBusy = ref(false),
    uploadError = ref(''),
    actionMessage = ref('');
  const transferProgress = ref<TransferProgress | null>(null);
  const failedUpload = shallowRef<{ file: File; path: string; review: boolean } | null>(null);
  const activeUpload = shallowRef<File | null>(null);
  const uploadPreview = computed(() => activeUpload.value ?? failedUpload.value?.file ?? null);
  const downloading = ref<string | null>(null);
  const downloadProgress = ref<TransferProgress | null>(null);
  const folder = ref(''),
    uploadFolder = ref(''),
    offset = ref(0),
    conflictOffset = ref(0);
  const versionFile = ref<StorageFile | null>(null),
    fileVersions = ref<FileVersion[]>([]),
    versionLoading = ref(false),
    versionError = ref('');
  const renameTarget = ref<StorageFile | null>(null),
    newPath = ref('');
  const confirmation = shallowRef<StudentDocumentsConfirmation | null>(null);
  let active = true,
    generation = 0,
    versionGeneration = 0;
  let controller: AbortController | null = null,
    transferController: AbortController | null = null,
    downloadController: AbortController | null = null;
  let requestedQuery = '';
  const listQuery = () => JSON.stringify([folder.value, offset.value, conflictOffset.value]);

  function context() {
    const id = org.value,
      personId = person.value,
      epoch = coreAdminSession.epoch(),
      revision = generation;
    return {
      org: id,
      current: () =>
        active &&
        id === org.value &&
        personId === person.value &&
        epoch === coreAdminSession.epoch() &&
        revision === generation,
    };
  }

  async function refresh(): Promise<void> {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    const ctx = context();
    const path = folder.value;
    const start = offset.value;
    requestedQuery = listQuery();
    error.value = null;
    loading.value = !!ctx.org && !!coreAdminSession.accessToken();
    if (!ctx.org || !coreAdminSession.accessToken()) return;
    try {
      const [space, directory, conflicts] = await Promise.all([
        storageApi.space(ctx.org, request.signal),
        storageApi.directory(ctx.org, path, start, request.signal),
        storageApi.conflicts(ctx.org, conflictOffset.value, request.signal),
      ]);
      if (!ctx.current() || request.signal.aborted || requestedQuery !== listQuery()) return;
      if (!directory.items.length && start > 0) {
        offset.value = Math.max(0, start - directory.limit);
        return;
      }
      data.value = { space, directory, path, conflicts };
    } catch (failure) {
      if (ctx.current() && !request.signal.aborted && requestedQuery === listQuery()) {
        if (failure instanceof ApiError && [401, 403, 404].includes(failure.status)) {
          data.value = null;
          viewer.close();
          versionGeneration++;
          versionFile.value = null;
          fileVersions.value = [];
          renameTarget.value = null;
          confirmation.value = null;
          dismissUndoToasts();
        }
        error.value = failure;
      }
    } finally {
      if (ctx.current() && !request.signal.aborted) loading.value = false;
    }
  }

  watch(
    [org, person, coreAdminSessionEpoch],
    () => {
      viewer.close();
      dismissUndoToasts();
      generation++;
      versionGeneration++;
      controller?.abort();
      transferController?.abort();
      downloadController?.abort();
      transferController = null;
      downloadController = null;
      transferProgress.value = null;
      failedUpload.value = null;
      activeUpload.value = null;
      downloading.value = null;
      downloadProgress.value = null;
      data.value = null;
      versionFile.value = null;
      renameTarget.value = null;
      fileVersions.value = [];
      uploadBusy.value = false;
      versionLoading.value = false;
      folder.value = '';
      uploadFolder.value = '';
      offset.value = 0;
      conflictOffset.value = 0;
      uploadError.value = '';
      versionError.value = '';
      actionMessage.value = '';
      confirmation.value = null;
      void refresh();
    },
    { immediate: true, flush: 'sync' },
  );
  watch(
    [org, person, coreAdminSessionEpoch],
    ([organization, personId], _, onCleanup) => {
      if (!organization || !personId) return;
      const ctx = context();
      const refreshFiles = () => {
        if (ctx.current() && !uploadBusy.value) void refresh();
      };
      onCleanup(
        subscribeUserEvents(
          { organizationId: organization, personId },
          (event) => {
            if (event.eventType === 'storage.file.changed') refreshFiles();
          },
          refreshFiles,
        ),
      );
    },
    { immediate: true },
  );
  watch(
    folder,
    () => {
      offset.value = 0;
      uploadFolder.value = folder.value;
    },
    { flush: 'sync' },
  );
  watch([folder, offset, conflictOffset], () => {
    if (requestedQuery !== listQuery()) void refresh();
  });
  onScopeDispose(() => {
    active = false;
    dismissUndoToasts();
    controller?.abort();
    transferController?.abort();
    downloadController?.abort();
  });

  function dismissUndoToasts(): void {
    for (const id of undoToastIds) toast.dismiss(id);
    undoToastIds.clear();
  }

  const quotaPercent = computed(() =>
    data.value?.space.maxBytes
      ? Math.min(100, Math.round((data.value.space.totalBytes / data.value.space.maxBytes) * 100))
      : 0,
  );
  const directory = computed(() =>
    data.value?.path === folder.value ? data.value.directory : null,
  );
  const childFolders = computed(() => directory.value?.folders ?? []);
  const folders = computed(() => {
    const parts = folder.value ? folder.value.split('/') : [];
    return [...parts.map((_, i) => parts.slice(0, i + 1).join('/')), ...childFolders.value];
  });
  const visibleFiles = computed(() => directory.value?.items ?? []);
  const conflicts = computed(() =>
    (data.value?.conflicts.items ?? []).filter((conflict) => !conflict.resolvedAt),
  );
  const parentFolder = computed(() =>
    folder.value.includes('/') ? folder.value.slice(0, folder.value.lastIndexOf('/')) : '',
  );

  async function openVersions(file: StorageFile): Promise<void> {
    const ctx = context(),
      request = ++versionGeneration;
    versionFile.value = file;
    fileVersions.value = [];
    versionLoading.value = true;
    versionError.value = '';
    try {
      const result = await storageApi.fileVersions(ctx.org, file.path);
      if (ctx.current() && request === versionGeneration) fileVersions.value = result.items;
    } catch (failure) {
      if (ctx.current() && request === versionGeneration) versionError.value = issue(failure);
    } finally {
      if (ctx.current() && request === versionGeneration) versionLoading.value = false;
    }
  }
  function setRenameOpen(open: boolean): void {
    if (!open) renameTarget.value = null;
  }
  function setVersionsOpen(open: boolean): void {
    if (!open) closeVersions();
  }
  function closeVersions(): void {
    versionGeneration++;
    versionFile.value = null;
    fileVersions.value = [];
  }
  function askConfirmation(next: StudentDocumentsConfirmation): void {
    confirmation.value = next;
  }
  function cancelConfirmation(): void {
    confirmation.value = null;
    activeUpload.value = null;
  }
  function confirm(): void {
    const next = confirmation.value;
    confirmation.value = null;
    if (next) void next.run();
  }

  function restoreVersion(file: StorageFile, version: number): void {
    if (versionLoading.value) return;
    askConfirmation({
      title: t('education.restoreVersion'),
      description: t('education.restoreConfirm'),
      confirmLabel: t('education.restoreVersion'),
      run: () => performRestoreVersion(file, version),
    });
  }
  async function performRestoreVersion(file: StorageFile, version: number): Promise<void> {
    const ctx = context();
    versionLoading.value = true;
    versionError.value = '';
    try {
      await storageApi.restoreFile(ctx.org, file.path, version);
      if (ctx.current()) {
        closeVersions();
        actionMessage.value = t('education.versionRestored');
        await refresh();
      }
    } catch (failure) {
      if (ctx.current()) versionError.value = issue(failure);
    } finally {
      if (ctx.current()) versionLoading.value = false;
    }
  }
  async function action<T>(
    task: (id: string) => Promise<T>,
    success: string,
    accept?: (result: T, ctx: ReturnType<typeof context>) => void,
  ): Promise<void> {
    if (uploadBusy.value) return;
    const ctx = context();
    uploadBusy.value = true;
    uploadError.value = '';
    actionMessage.value = '';
    try {
      const result = await task(ctx.org);
      if (ctx.current()) {
        accept?.(result, ctx);
        actionMessage.value = success;
        await refresh();
      }
    } catch (failure) {
      if (ctx.current()) uploadError.value = issue(failure);
    } finally {
      if (ctx.current()) uploadBusy.value = false;
    }
  }
  function deleteFile(file: StorageFile): void {
    askConfirmation({
      title: t('education.deleteFile'),
      description: t('education.confirmDelete'),
      confirmLabel: t('education.deleteFile'),
      danger: true,
      run: () =>
        action(
          (id) => storageApi.deleteFile(id, file.path, file.id),
          '',
          (result, ctx) => {
            if (!result.trashItemId) return;
            const trashId = result.trashItemId;
            const visibleIds = new Set(toast.toasts.value.map(({ id }) => id));
            for (const id of undoToastIds) if (!visibleIds.has(id)) undoToastIds.delete(id);
            const id = toast.show(t('education.fileMovedToTrash'), 'success', 10_000, {
              label: t('education.undoFileDelete'),
              run: async () => {
                undoToastIds.delete(id);
                if (!ctx.current()) return;
                try {
                  const restored = await workspaceApi.restoreTrashItem(trashId, {
                    organizationId: ctx.org,
                  });
                  if (ctx.current() && restored.restored) {
                    toast.success(sharedText('workspace.trashRestored'));
                    await refresh();
                  }
                } catch (failure) {
                  if (ctx.current())
                    toast.error(
                      extractRestoreConflict(failure)
                        ? t('education.undoFileDeleteConflict')
                        : issue(failure),
                    );
                }
              },
            });
            undoToastIds.add(id);
          },
        ),
    });
  }
  async function renameFile(path: string): Promise<void> {
    const target = renameTarget.value;
    if (!target) return;
    await action(
      (id) => storageApi.renameFile(id, target.path, path),
      t('education.fileRenamed'),
      () => {
        renameTarget.value = null;
      },
    );
  }
  function resolveConflict(conflict: FileConflict): void {
    askConfirmation({
      title: t('education.keepServer'),
      description: t('education.keepServerConfirm'),
      confirmLabel: t('education.keepServer'),
      run: () =>
        action(
          (id) => storageApi.resolveConflict(id, conflict.id),
          t('education.conflictResolved'),
        ),
    });
  }
  async function onFilesSelected(files: File[]): Promise<void> {
    const file = files[0];
    if (!file || uploadBusy.value || downloading.value !== null) return;
    activeUpload.value = file;
    const path = [uploadFolder.value.trim().replace(/^\/+|\/+$/g, ''), file.name]
      .filter(Boolean)
      .join('/');
    const ctx = context();
    let exists = visibleFiles.value.some((item) => item.path === path);
    if (!exists) {
      const request = new AbortController();
      transferController = request;
      uploadBusy.value = true;
      uploadError.value = '';
      try {
        exists = (await storageApi.fileVersions(ctx.org, path, request.signal)).items.length > 0;
      } catch (failure) {
        if (ctx.current() && !request.signal.aborted) uploadError.value = issue(failure);
        if (activeUpload.value === file) activeUpload.value = null;
        return;
      } finally {
        if (transferController === request) transferController = null;
        if (ctx.current()) uploadBusy.value = false;
      }
      if (!ctx.current() || request.signal.aborted) {
        if (activeUpload.value === file) activeUpload.value = null;
        return;
      }
    }
    if (exists) {
      askConfirmation({
        title: t('education.uploadFile'),
        description: t('education.overwriteFileConfirm'),
        confirmLabel: t('education.uploadFile'),
        run: () => uploadFile(file, path),
      });
      return;
    }
    await uploadFile(file, path);
  }
  async function retryUpload(): Promise<void> {
    const pending = failedUpload.value;
    if (!pending) return;
    if (pending.review) {
      if (!data.value) return;
      askConfirmation({
        title: t('education.retryUpload', { file: pending.path }),
        description: t('education.retryOverwriteConfirm'),
        confirmLabel: t('education.retryUpload', { file: pending.path }),
        run: () => uploadFile(pending.file, pending.path),
      });
      return;
    }
    await uploadFile(pending.file, pending.path);
  }
  async function uploadFile(file: File, path: string): Promise<void> {
    if (uploadBusy.value || downloading.value !== null) return;
    const ctx = context();
    transferController?.abort();
    const request = new AbortController();
    transferController = request;
    activeUpload.value = file;
    uploadBusy.value = true;
    failedUpload.value = null;
    uploadError.value = '';
    actionMessage.value = '';
    try {
      transferProgress.value = { loaded: 0, total: file.size, phase: 'hashing' };
      await storageApi.uploadFile(ctx.org, path, file, {
        signal: request.signal,
        progress: (value) => {
          if (ctx.current() && !request.signal.aborted) transferProgress.value = value;
        },
      });
      if (ctx.current()) {
        actionMessage.value = t('education.uploaded');
        await refresh();
      }
    } catch (failure) {
      if (!ctx.current()) return;
      if (request.signal.aborted) {
        actionMessage.value = t('education.uploadRequestStopped');
        await refresh();
      } else {
        uploadError.value = issue(failure);
        const review = storageVersionConflict(failure);
        if (!(failure instanceof ApiError && (failure.status === 401 || failure.status === 403))) {
          failedUpload.value = { file, path, review };
        }
        if (review) await refresh();
      }
    } finally {
      if (transferController === request) {
        transferController = null;
        transferProgress.value = null;
        activeUpload.value = null;
      }
      if (ctx.current()) uploadBusy.value = false;
    }
  }
  useWorkspaceResource(
    'education-student-documents',
    'fileId',
    org,
    async (organization, id, signal) => {
      const file = await storageApi.file(organization, id, signal);
      if (!signal.aborted) openFile(file);
    },
    viewer.currentId,
    viewer.close,
  );

  function openFile(file: StorageFile): void {
    const orgId = org.value;
    if (!orgId) return;
    const describe = (item: StorageFile): ViewerFile => ({
      id: item.id,
      name: item.path.split('/').pop() ?? item.path,
      sizeBytes: item.sizeBytes ?? undefined,
      resolveSource: storageApi.previewSource(orgId, item),
      download: async (signal) => {
        await storageApi.downloadFile(orgId, item.path, signal);
      },
    });
    viewer.open(describe(file), visibleFiles.value.map(describe));
  }

  async function download(file: StorageFile): Promise<void> {
    if (uploadBusy.value || downloadController) return;
    const ctx = context();
    const request = new AbortController();
    downloadController = request;
    downloading.value = file.path;
    downloadProgress.value = { loaded: 0, total: file.sizeBytes ?? 0, phase: 'downloading' };
    uploadError.value = '';
    actionMessage.value = '';
    try {
      const outcome = await storageApi.downloadFile(ctx.org, file.path, request.signal, (value) => {
        if (ctx.current() && !request.signal.aborted) downloadProgress.value = value;
      });
      if (ctx.current()) {
        actionMessage.value = t(
          outcome === 'verified' ? 'education.downloadVerified' : 'education.downloadInBrowser',
        );
      }
    } catch (failure) {
      if (!ctx.current()) return;
      if (request.signal.aborted) actionMessage.value = t('education.downloadStopped');
      else uploadError.value = issue(failure);
    } finally {
      if (downloadController === request) {
        downloadController = null;
        downloading.value = null;
        downloadProgress.value = null;
      }
    }
  }

  function abortTransfer(): void {
    transferController?.abort();
  }
  function abortDownload(): void {
    downloadController?.abort();
  }

  return {
    data,
    loading,
    error,
    uploadBusy,
    uploadPreview,
    uploadError,
    actionMessage,
    transferProgress,
    failedUpload,
    downloading,
    downloadProgress,
    folder,
    uploadFolder,
    offset,
    conflictOffset,
    versionFile,
    fileVersions,
    versionLoading,
    versionError,
    renameTarget,
    newPath,
    confirmation,
    quotaPercent,
    folders,
    childFolders,
    directory,
    visibleFiles,
    conflicts,
    parentFolder,
    refresh,
    openVersions,
    setRenameOpen,
    setVersionsOpen,
    closeVersions,
    restoreVersion,
    deleteFile,
    renameFile,
    resolveConflict,
    onFilesSelected,
    retryUpload,
    uploadFile,
    openFile,
    download,
    abortTransfer,
    abortDownload,
    confirm,
    cancelConfirmation,
  };
}
