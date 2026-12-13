import { computed, getCurrentInstance, reactive, ref, watch } from 'vue';
import { defineStore, getActivePinia } from 'pinia';
import { i18n } from '@/shared/i18n';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import type { UploadProgressInfo } from '@/shared/api/mediaApi';
import {
  isUndoWindowExpiredError,
  normalizeWorkspaceOperation,
  workspaceApi,
  type ExecuteWorkspaceActionPayload,
  type ExecuteWorkspaceActionResponse,
  type WorkspaceOperation,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { realtimeClient } from '@/shared/realtime/realtimeClient';

export type ClientUploadStatus = 'preparing' | 'uploading' | 'completed' | 'cancelled' | 'failed';

export interface ClientUploadEntry {
  id: string;
  batchId?: string;
  organizationId?: string;
  label: string;
  loaded: number;
  total: number;
  percent: number | null;
  indeterminate: boolean;
  status: ClientUploadStatus;
  error?: string;
  createdAt: string;
  updatedAt: string;
  abortController?: AbortController;
}

export interface UndoToastEntry {
  operationId: string;
  actionCode: string;
  title: string;
  description?: string;
  undoDeadline: string;
  remainingSeconds: number;
  error: string | null;
  expired: boolean;
}

export interface RegisterUploadInput {
  id?: string;
  organizationId?: string;
  label: string;
  total?: number;
  abortController?: AbortController;
}

export interface UploadTrackerHandle {
  id: string;
  readonly percent: number | null;
  updateProgress: (info: Partial<UploadProgressInfo> & { loaded: number; total?: number }) => void;
  markCompleted: () => void;
  markCancelled: () => void;
  markFailed: (errorMessage: string) => void;
}

const DEFAULT_UNDO_WINDOW_MS = 10_000;

function computeRemainingSeconds(deadlineIso: string | null | undefined, nowMs: number): number {
  if (!deadlineIso) return 0;
  const deadlineMs = Date.parse(deadlineIso);
  if (!Number.isFinite(deadlineMs)) return 0;
  return Math.max(0, Math.ceil((deadlineMs - nowMs) / 1000));
}

function isRunningStatus(status: WorkspaceOperation['status']): boolean {
  return status === 'pending' || status === 'queued' || status === 'running';
}

function isScheduledStatus(status: WorkspaceOperation['status']): boolean {
  return status === 'scheduled' || status === 'deferred';
}

function isUndoableOp(op: WorkspaceOperation, nowMs: number): boolean {
  if (op.status === 'undone' || op.status === 'cancelled' || op.status === 'failed') return false;
  const flag = op.status === 'undoable' || op.canUndo === true;
  if (!flag) return false;
  if (!op.undoDeadline) return true;
  return computeRemainingSeconds(op.undoDeadline, nowMs) > 0;
}

function createOperationsCenterState() {
  const operations = ref<WorkspaceOperation[]>([]);
  const clientUploads = ref<ClientUploadEntry[]>([]);
  const undoQueue = ref<UndoToastEntry[]>([]);
  const drawerOpen = ref(false);
  const commandPaletteOpen = ref(false);
  const loading = ref(false);
  const error = ref('');
  const organizationId = ref<string | null>(null);
  const organizations = ref<Array<{ id: string; name: string }>>([]);
  const availableModules = ref<string[]>([]);
  const notificationsAvailable = ref<boolean | null>(null);
  const nowMs = ref(Date.now());
  const pendingActions = reactive(new Map<string, symbol>());

  let countdownTimer: ReturnType<typeof setInterval> | null = null;
  let realtimeUnsub: (() => void) | null = null;
  let uploadSeq = 0;
  let scopeRevision = 0;
  let syncRequest: AbortController | undefined;
  let contextLoaded = false;
  let selectionOwnedByLayout = false;
  let contextRequest: { controller: AbortController; result: Promise<string | null> } | undefined;

  function operationActionKey(org: string | null, operationId: string): string {
    return JSON.stringify([org, operationId]);
  }

  function isOperationBusy(operationId: string): boolean {
    return pendingActions.has(operationActionKey(organizationId.value, operationId));
  }

  function undoRemainingFor(operationId: string, deadline?: string | null): number {
    const entry = undoQueue.value.find((item) => item.operationId === operationId);
    return entry?.remainingSeconds ?? computeRemainingSeconds(deadline, nowMs.value);
  }

  function ensureTicker(): void {
    const hasUndoable = undoQueue.value.some((u) => !u.expired && u.remainingSeconds > 0);
    if (hasUndoable && countdownTimer === null) {
      countdownTimer = setInterval(() => {
        nowMs.value = Date.now();
        let anyActive = false;
        for (const item of undoQueue.value) {
          if (item.expired) continue;
          const next = computeRemainingSeconds(item.undoDeadline, nowMs.value);
          item.remainingSeconds = next;
          if (next > 0) {
            anyActive = true;
          } else if (!isOperationBusy(item.operationId)) {
            item.expired = true;
          }
        }
        if (!anyActive) {
          stopTicker();
        }
      }, 250);
    } else if (!hasUndoable) {
      stopTicker();
    }
  }

  function stopTicker(): void {
    if (countdownTimer !== null) {
      clearInterval(countdownTimer);
      countdownTimer = null;
    }
  }

  function syncUndoEntryFromOp(op: WorkspaceOperation): void {
    const deadline =
      op.undoDeadline ??
      (op.status === 'undoable' || op.canUndo
        ? new Date(Date.now() + DEFAULT_UNDO_WINDOW_MS).toISOString()
        : null);

    if (!isUndoableOp({ ...op, undoDeadline: deadline }, nowMs.value) || !deadline) {
      const idx = undoQueue.value.findIndex((entry) => entry.operationId === op.id);
      if (idx >= 0 && !undoQueue.value[idx]!.error && !isOperationBusy(op.id)) {
        undoQueue.value.splice(idx, 1);
      }
      ensureTicker();
      return;
    }

    const remaining = computeRemainingSeconds(deadline, nowMs.value);
    const existing = undoQueue.value.find((entry) => entry.operationId === op.id);
    if (existing) {
      existing.actionCode = op.actionCode;
      existing.title = op.title;
      existing.description = op.description ?? undefined;
      existing.undoDeadline = deadline;
      existing.remainingSeconds = remaining;
      existing.expired = remaining <= 0;
    } else {
      undoQueue.value.unshift(
        reactive({
          operationId: op.id,
          actionCode: op.actionCode,
          title: op.title,
          description: op.description ?? undefined,
          undoDeadline: deadline,
          remainingSeconds: remaining,
          error: null,
          expired: remaining <= 0,
        }),
      );
    }
    ensureTicker();
  }

  function upsertOperation(op: WorkspaceOperation): void {
    reconcileUpload(op);
    const idx = operations.value.findIndex((item) => item.id === op.id);
    if (idx >= 0) {
      operations.value[idx] = op;
    } else {
      operations.value.unshift(op);
    }
    syncUndoEntryFromOp(op);
  }

  function applyOrganizationId(nextOrgId: string | null): boolean {
    if (nextOrgId === organizationId.value) return false;
    organizationId.value = nextOrgId;
    clearOperations();
    return true;
  }

  function setOrganizationId(nextOrgId: string | null): void {
    if (applyOrganizationId(nextOrgId) && nextOrgId && coreAdminSession.accessToken()) {
      void syncOperations().catch(() => undefined);
    }
  }

  function setLayoutSelection(active: boolean): void {
    selectionOwnedByLayout = active;
  }

  function resolveOrganization(): string | null {
    // The destination may have changed while Workspace metadata was in flight.
    // A pending layout selection must not briefly connect to the first organization.
    if (
      !selectionOwnedByLayout &&
      !organizations.value.some((org) => org.id === organizationId.value)
    ) {
      applyOrganizationId(organizations.value[0]?.id ?? null);
    }
    return organizationId.value;
  }

  async function ensureOrganization(forceReload = false): Promise<string | null> {
    if (!coreAdminSession.accessToken()) return null;
    if (contextRequest) return contextRequest.result;
    if (contextLoaded && !forceReload) return resolveOrganization();
    const controller = new AbortController();
    const result = workspaceApi
      .getContext(controller.signal)
      .then((context) => {
        if (controller.signal.aborted) return null;
        organizations.value = context.organizations;
        availableModules.value = context.availableModules;
        notificationsAvailable.value = context.notificationsAvailable ?? true;
        contextLoaded = true;
        return resolveOrganization();
      })
      .finally(() => {
        if (contextRequest?.controller === controller) contextRequest = undefined;
      });
    contextRequest = { controller, result };
    return result;
  }

  async function syncOperations(params?: {
    status?: string;
    limit?: number;
    offset?: number;
  }): Promise<void> {
    const epoch = coreAdminSession.epoch();
    const currentOrganization = organizationId.value;
    let org: string | null;
    try {
      org = currentOrganization ?? (await ensureOrganization());
    } catch (caught) {
      if (epoch === coreAdminSession.epoch() && currentOrganization === organizationId.value) {
        error.value = resolveErrorMessage(caught);
      }
      return;
    }
    if (!org || org !== organizationId.value || epoch !== coreAdminSession.epoch()) return;
    syncRequest?.abort();
    const request = new AbortController();
    syncRequest = request;
    loading.value = true;
    error.value = '';
    try {
      const res = await workspaceApi.listOperations(
        {
          ...params,
          organizationId: org,
        },
        request.signal,
      );
      if (request.signal.aborted) return;
      operations.value = res.items ?? [];
      nowMs.value = Date.now();
      for (const op of operations.value) {
        reconcileUpload(op);
        syncUndoEntryFromOp(op);
      }
    } catch (caught) {
      if (!request.signal.aborted) error.value = resolveErrorMessage(caught);
    } finally {
      if (syncRequest === request) {
        syncRequest = undefined;
        loading.value = false;
      }
    }
  }

  function registerUpload(input: RegisterUploadInput): UploadTrackerHandle {
    uploadSeq += 1;
    const id = input.id ?? `upload-${Date.now()}-${uploadSeq}`;
    const now = new Date().toISOString();
    const total = input.total ?? 0;
    const entry = reactive<ClientUploadEntry>({
      id,
      organizationId: input.organizationId ?? organizationId.value ?? undefined,
      label: input.label,
      loaded: 0,
      total,
      percent: total > 0 ? 0 : null,
      indeterminate: total <= 0,
      status: 'preparing',
      createdAt: now,
      updatedAt: now,
      abortController: input.abortController,
    });
    clientUploads.value.unshift(entry);

    return {
      id,
      get percent() {
        return entry.percent;
      },
      updateProgress(info) {
        if (
          entry.status === 'cancelled' ||
          entry.status === 'completed' ||
          entry.status === 'failed'
        ) {
          return;
        }
        entry.status = 'uploading';
        entry.loaded = info.loaded;
        const knownTotal = info.total ?? entry.total;
        entry.total = knownTotal;
        if (info.lengthComputable === false || knownTotal <= 0) {
          entry.percent = info.percent ?? null;
          entry.indeterminate = entry.percent === null;
        } else {
          const pct =
            info.percent ??
            Math.max(0, Math.min(100, Math.round((info.loaded / knownTotal) * 100)));
          entry.percent = pct;
          entry.indeterminate = false;
        }
        entry.updatedAt = new Date().toISOString();
      },
      markCompleted() {
        if (entry.status === 'cancelled') return;
        entry.status = 'completed';
        entry.percent = 100;
        entry.indeterminate = false;
        entry.loaded = entry.total || entry.loaded;
        entry.updatedAt = new Date().toISOString();
      },
      markCancelled() {
        entry.status = 'cancelled';
        entry.indeterminate = false;
        entry.updatedAt = new Date().toISOString();
      },
      markFailed(errorMessage: string) {
        if (entry.status === 'cancelled') return;
        entry.status = 'failed';
        entry.error = errorMessage;
        entry.indeterminate = false;
        entry.updatedAt = new Date().toISOString();
      },
    };
  }

  async function cancelUpload(uploadId: string): Promise<boolean> {
    const entry = clientUploads.value.find((item) => item.id === uploadId);
    if (!entry) return false;
    if (entry.status === 'completed' || entry.status === 'cancelled') return false;

    entry.status = 'cancelled';
    entry.indeterminate = false;
    entry.updatedAt = new Date().toISOString();

    entry.abortController?.abort();
    return true;
  }

  function dismissUpload(uploadId: string): void {
    clientUploads.value = clientUploads.value.filter((item) => item.id !== uploadId);
  }

  function reconcileUpload(op: WorkspaceOperation): void {
    if (op.entityType !== 'workspace.upload' || !op.entityId || op.status !== 'completed') return;
    const entry = clientUploads.value.find(
      (item) => item.organizationId === op.organizationId && item.batchId === op.entityId,
    );
    if (entry) dismissUpload(entry.id);
  }

  function canSaveUpload(upload: ClientUploadEntry): boolean {
    return (
      upload.status === 'completed' &&
      !!organizationId.value &&
      upload.organizationId === organizationId.value &&
      typeof globalThis.crypto?.randomUUID === 'function'
    );
  }

  async function saveUpload(uploadId: string): Promise<WorkspaceOperation | null> {
    return runOperationAction(uploadId, async (org, isCurrent) => {
      const upload = clientUploads.value.find((item) => item.id === uploadId);
      if (!org || !upload || !canSaveUpload(upload)) return null;
      // Reuse the batch key after a lost response. The label can contain a private file name.
      upload.batchId ??= crypto.randomUUID();
      const op = await workspaceApi.saveUpload(org, upload.batchId);
      if (isCurrent()) {
        syncRequest?.abort();
        upsertOperation(op);
      }
      return op;
    });
  }

  function clearCompleted(): void {
    clientUploads.value = clientUploads.value.filter(
      (item) => item.status === 'preparing' || item.status === 'uploading',
    );
    operations.value = operations.value.filter(
      (op) =>
        isRunningStatus(op.status) ||
        isScheduledStatus(op.status) ||
        op.status === 'failed' ||
        isUndoableOp(op, nowMs.value),
    );
  }

  async function runOperationAction<T>(
    operationId: string,
    run: (org: string | null, isCurrent: () => boolean) => Promise<T>,
  ): Promise<T | null> {
    const org = organizationId.value;
    const key = operationActionKey(org, operationId);
    if (pendingActions.has(key)) return null;
    const action = Symbol(operationId);
    pendingActions.set(key, action);
    const revision = scopeRevision;
    const isCurrent = () => revision === scopeRevision;

    try {
      const result = await run(org, isCurrent);
      return isCurrent() ? result : null;
    } catch (caught) {
      if (isCurrent()) throw caught;
      return null;
    } finally {
      if (pendingActions.get(key) === action) pendingActions.delete(key);
    }
  }

  function undoOperation(operationId: string) {
    return runOperationAction(operationId, async (org, isCurrent) => {
      const toastEntry = undoQueue.value.find((item) => item.operationId === operationId);
      if (toastEntry) toastEntry.error = null;
      try {
        const res = await workspaceApi.undoOperation(operationId, org);
        if (isCurrent()) {
          upsertOperation(res.operation);
          dismissUndo(operationId);
        }
        return { ok: true, restored: res.restored };
      } catch (caught) {
        const expired = isUndoWindowExpiredError(caught);
        const message = expired
          ? String(i18n.global.t('workspace.opsUndoExpired'))
          : resolveErrorMessage(caught);
        if (isCurrent()) {
          if (toastEntry) {
            toastEntry.expired = expired;
            toastEntry.error = message;
          }
          if (expired) {
            const op = operations.value.find((item) => item.id === operationId);
            if (op) {
              op.canUndo = false;
              if (op.status === 'undoable') op.status = 'completed';
            }
          }
          void syncOperations();
        }
        return { ok: false, expired, message };
      }
    });
  }

  function dismissUndo(operationId: string): void {
    undoQueue.value = undoQueue.value.filter((item) => item.operationId !== operationId);
    ensureTicker();
  }

  function changeOperation(operationId: string, action: 'cancelOperation' | 'retryOperation') {
    return runOperationAction(operationId, async (org, isCurrent) => {
      const { operation } = await workspaceApi[action](operationId, org);
      if (isCurrent()) upsertOperation(operation);
      return operation;
    });
  }

  function cancelOperation(operationId: string) {
    return changeOperation(operationId, 'cancelOperation');
  }

  function retryOperation(operationId: string) {
    return changeOperation(operationId, 'retryOperation');
  }

  async function executeAction(
    payload: ExecuteWorkspaceActionPayload,
  ): Promise<ExecuteWorkspaceActionResponse> {
    const revision = scopeRevision;
    const org = payload.organizationId ?? organizationId.value ?? undefined;
    const res = await workspaceApi.executeAction({
      ...payload,
      organizationId: org,
    });
    if (
      res.operation &&
      revision === scopeRevision &&
      org === (organizationId.value ?? undefined)
    ) {
      upsertOperation(res.operation);
    }
    return res;
  }

  function initRealtime(): () => void {
    if (realtimeUnsub) return realtimeUnsub;
    const unsubscribe = realtimeClient.onAnyEvent((ev) => {
      if (
        ev.eventType === 'workspace.operation.updated' &&
        ev.organizationId === organizationId.value
      ) {
        const raw = ev.payload.operation ?? ev.payload;
        if (raw && typeof raw === 'object' && 'id' in raw && 'status' in raw) {
          upsertOperation(normalizeWorkspaceOperation(raw));
        }
      }
    });
    realtimeUnsub = () => {
      unsubscribe();
      realtimeUnsub = null;
    };
    return realtimeUnsub;
  }

  function clearOperations(): void {
    scopeRevision += 1;
    syncRequest?.abort();
    syncRequest = undefined;
    stopTicker();
    operations.value = [];
    undoQueue.value = [];
    error.value = '';
    loading.value = false;
  }

  function reset(): void {
    clearOperations();
    pendingActions.clear();
    contextRequest?.controller.abort();
    contextRequest = undefined;
    contextLoaded = false;
    organizationId.value = null;
    organizations.value = [];
    availableModules.value = [];
    notificationsAvailable.value = null;
    drawerOpen.value = false;
    commandPaletteOpen.value = false;
    for (const upload of clientUploads.value) upload.abortController?.abort();
    clientUploads.value = [];
  }

  watch(coreAdminSessionEpoch, reset, { flush: 'sync' });

  const visibleUploads = computed(() =>
    clientUploads.value.filter(
      (upload) => !organizationId.value || upload.organizationId === organizationId.value,
    ),
  );
  const runningUploads = computed(() =>
    visibleUploads.value.filter((u) => u.status === 'preparing' || u.status === 'uploading'),
  );
  const failedUploads = computed(() => visibleUploads.value.filter((u) => u.status === 'failed'));
  const finishedUploads = computed(() =>
    visibleUploads.value.filter((u) => u.status === 'completed' || u.status === 'cancelled'),
  );

  const runningOperations = computed(() =>
    operations.value.filter((op) => isRunningStatus(op.status)),
  );
  const undoableOperations = computed(() =>
    operations.value.filter((op) => isUndoableOp(op, nowMs.value)),
  );
  const scheduledOperations = computed(() =>
    operations.value.filter((op) => isScheduledStatus(op.status)),
  );
  const failedOperations = computed(() => operations.value.filter((op) => op.status === 'failed'));
  const completedOperations = computed(() =>
    operations.value.filter(
      (op) =>
        (op.status === 'completed' && !isUndoableOp(op, nowMs.value)) ||
        op.status === 'cancelled' ||
        op.status === 'undone',
    ),
  );

  const activeBadgeCount = computed(
    () =>
      runningUploads.value.length +
      runningOperations.value.length +
      undoableOperations.value.length,
  );

  return {
    operations,
    clientUploads: visibleUploads,
    undoQueue,
    drawerOpen,
    commandPaletteOpen,
    loading,
    error,
    organizationId,
    organizations,
    availableModules,
    notificationsAvailable,
    runningUploads,
    failedUploads,
    finishedUploads,
    runningOperations,
    undoableOperations,
    scheduledOperations,
    failedOperations,
    completedOperations,
    activeBadgeCount,
    setLayoutSelection,
    setOrganizationId,
    ensureOrganization,
    syncOperations,
    upsertOperation,
    registerUpload,
    canSaveUpload,
    saveUpload,
    cancelUpload,
    dismissUpload,
    clearCompleted,
    undoOperation,
    dismissUndo,
    isOperationBusy,
    undoRemainingFor,
    cancelOperation,
    retryOperation,
    executeAction,
    initRealtime,
    reset,
  };
}

export const useOperationsCenterStore = defineStore(
  'operationsCenter',
  createOperationsCenterState,
);

let standaloneInstance: ReturnType<typeof useOperationsCenterStore> | null = null;

/**
 * Returns the Pinia Operations Center store when Pinia is active,
 * or a standalone reactive singleton in isolated unit tests without Pinia.
 */
export function useOperationsCenter(): ReturnType<typeof useOperationsCenterStore> {
  const vm = getCurrentInstance();
  const hasAppPinia = vm
    ? Boolean(
        (vm.appContext.config.globalProperties as Record<string, unknown> | undefined)?.$pinia,
      )
    : Boolean(getActivePinia());
  if (hasAppPinia) {
    return useOperationsCenterStore();
  }
  if (!standaloneInstance) {
    standaloneInstance = reactive(createOperationsCenterState()) as unknown as ReturnType<
      typeof useOperationsCenterStore
    >;
  }
  return standaloneInstance;
}
