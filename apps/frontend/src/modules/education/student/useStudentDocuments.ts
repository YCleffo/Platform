import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';
import type { TransferProgress } from '../fileTransfer';
import { useEducationError } from '../resources';
import { useEducationI18n } from '../i18n';
import { studentSession } from './session';
import {
  storageApi,
  storageVersionConflict,
  type StorageSpace,
  type StorageFile,
  type FileVersion,
  type FileConflict,
} from './storage';
import type { Page } from '../api';
import { formatBytes, formatDate } from './studentDocumentsFormat';

export interface StudentDocumentsConfirmation {
  title: string;
  description?: string;
  confirmLabel: string;
  danger?: boolean;
  run: () => Promise<void>;
}

export function useStudentDocuments() {
  const { t, locale } = useEducationI18n();
  const issue = useEducationError();
  const viewer = useFileViewer();
  const org = computed(() => studentSession.organizationId);
  const data = shallowRef<{
    space: StorageSpace;
    files: StorageFile[];
    conflicts: Page<FileConflict>;
  } | null>(null);
  const loading = ref(false),
    error = shallowRef<unknown>(null),
    uploadBusy = ref(false),
    uploadError = ref(''),
    actionMessage = ref('');
  const transferProgress = ref<TransferProgress | null>(null);
  const failedUpload = shallowRef<{ file: File; path: string; review: boolean } | null>(null);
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

  function context() {
    const id = org.value,
      epoch = coreAdminSession.epoch(),
      revision = generation;
    return {
      org: id,
      current: () =>
        active && id === org.value && epoch === coreAdminSession.epoch() && revision === generation,
    };
  }

  async function refresh(): Promise<void> {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    const ctx = context();
    data.value = null;
    error.value = null;
    loading.value = !!ctx.org && !!coreAdminSession.accessToken();
    if (!ctx.org || !coreAdminSession.accessToken()) return;
    try {
      const [space, files, conflicts] = await Promise.all([
        storageApi.space(ctx.org, request.signal),
        storageApi.allFiles(ctx.org, request.signal),
        storageApi.conflicts(ctx.org, conflictOffset.value, request.signal),
      ]);
      if (ctx.current() && !request.signal.aborted) data.value = { space, files, conflicts };
    } catch (failure) {
      if (ctx.current() && !request.signal.aborted) error.value = failure;
    } finally {
      if (ctx.current() && !request.signal.aborted) loading.value = false;
    }
  }

  watch(
    [org, coreAdminSessionEpoch],
    () => {
      viewer.close();
      generation++;
      versionGeneration++;
      controller?.abort();
      transferController?.abort();
      downloadController?.abort();
      transferController = null;
      downloadController = null;
      transferProgress.value = null;
      failedUpload.value = null;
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
    [org, () => studentSession.personId],
    ([organization, person], _, onCleanup) => {
      if (!organization || !person) return;
      const unsubscribe = realtimeClient.subscribe('user:' + person, (event) => {
        if (
          event.organizationId === organization &&
          event.eventType === 'storage.file.changed' &&
          !uploadBusy.value
        )
          void refresh();
      });
      onCleanup(unsubscribe);
    },
    { immediate: true },
  );
  watch(conflictOffset, () => {
    void refresh();
  });
  watch(folder, () => {
    offset.value = 0;
    uploadFolder.value = folder.value;
  });
  onScopeDispose(() => {
    active = false;
    controller?.abort();
    transferController?.abort();
    downloadController?.abort();
  });

  const quotaPercent = computed(() =>
    data.value?.space.maxBytes
      ? Math.min(100, Math.round((data.value.space.totalBytes / data.value.space.maxBytes) * 100))
      : 0,
  );
  const folders = computed(() => {
    const paths = new Set<string>();
    for (const file of data.value?.files ?? []) {
      const parts = file.path.split('/');
      parts.pop();
      while (parts.length) {
        paths.add(parts.join('/'));
        parts.pop();
      }
    }
    return [...paths].sort();
  });
  const childFolders = computed(() =>
    folders.value.filter(
      (path) => (path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '') === folder.value,
    ),
  );
  const matchingFiles = computed(() =>
    (data.value?.files ?? []).filter(
      (file) =>
        (file.path.includes('/') ? file.path.slice(0, file.path.lastIndexOf('/')) : '') ===
        folder.value,
    ),
  );
  const visibleFiles = computed(() => matchingFiles.value.slice(offset.value, offset.value + 50));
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
  async function action(
    task: (id: string) => Promise<unknown>,
    success: string,
    accept = () => undefined,
  ): Promise<void> {
    if (uploadBusy.value) return;
    const ctx = context();
    uploadBusy.value = true;
    uploadError.value = '';
    actionMessage.value = '';
    try {
      await task(ctx.org);
      if (ctx.current()) {
        accept();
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
      run: () => action((id) => storageApi.deleteFile(id, file.path), t('education.fileDeleted')),
    });
  }
  async function renameFile(): Promise<void> {
    const target = renameTarget.value;
    if (!target || !newPath.value.trim()) return;
    await action(
      (id) => storageApi.renameFile(id, target.path, newPath.value.trim()),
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
    const path = [uploadFolder.value.trim().replace(/^\/+|\/+$/g, ''), file.name]
      .filter(Boolean)
      .join('/');
    if (data.value?.files.some((item) => item.path === path)) {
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
      }
      if (ctx.current()) uploadBusy.value = false;
    }
  }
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
    viewer.open(describe(file), matchingFiles.value.map(describe));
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
  function formatSize(value: number): string {
    return formatBytes(value);
  }
  function formatWhen(value: string | null): string {
    return formatDate(value, locale.value);
  }

  return {
    data,
    loading,
    error,
    uploadBusy,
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
    matchingFiles,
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
    formatSize,
    formatWhen,
  };
}
