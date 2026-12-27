import { computed, reactive, ref, shallowRef, watch } from 'vue';
import { defineStore } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { canOpenWorkspacePage } from './workspaceAccess';
import { i18n } from '@/shared/i18n';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import type { UploadProgressInfo } from '@/shared/api/mediaApi';
import {
  isUndoWindowExpiredError,
  normalizeWorkspaceOperation,
  workspaceApi,
  type ExecuteWorkspaceActionPayload,
  type ExecuteWorkspaceActionResponse,
  type WorkspaceCapabilities,
  type WorkspaceContext,
  type WorkspaceOperation,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';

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
  cancel: () => boolean;
  updateProgress: (info: Partial<UploadProgressInfo> & { loaded: number; total?: number }) => void;
  markCompleted: () => void;
  markCancelled: () => void;
  markFailed: (errorMessage: string) => void;
}

function computeRemainingSeconds(deadlineIso: string | null | undefined, nowMs: number): number {
  if (!deadlineIso) return 0;
  const deadlineMs = Date.parse(deadlineIso);
  if (!Number.isFinite(deadlineMs)) return 0;
  return Math.max(0, Math.ceil((deadlineMs - nowMs) / 1000));
}

function isScheduled(op: WorkspaceOperation): boolean {
  return (
    op.status === 'scheduled' ||
    op.status === 'deferred' ||
    (op.status === 'pending' && op.mode === 'deferred')
  );
}
function isRunning(op: WorkspaceOperation): boolean {
  return (
    (op.status === 'pending' && !isScheduled(op)) ||
    op.status === 'queued' ||
    op.status === 'running'
  );
}
function isUndoableOp(op: WorkspaceOperation, nowMs: number): boolean {
  return (
    op.status === 'undoable' &&
    op.canUndo !== false &&
    !!op.undoDeadline &&
    computeRemainingSeconds(op.undoDeadline, nowMs) > 0
  );
}

function keepCurrent(
  current: WorkspaceOperation | undefined,
  incoming: WorkspaceOperation,
): current is WorkspaceOperation {
  return current?.revision !== undefined && current.revision >= (incoming.revision ?? 0);
}

function createOperationsCenterState() {
  const operations = ref<WorkspaceOperation[]>([]);
  const nextOffset = ref<number | null>(null);
  const clientUploads = ref<ClientUploadEntry[]>([]);
  const undoQueue = ref<UndoToastEntry[]>([]);
  const drawerOpen = ref(false);
  const commandPaletteOpen = ref(false);
  const loading = ref(false);
  const error = ref('');
  const organizationId = ref<string | null>(null);
  const organizations = ref<Array<{ id: string; name: string }>>([]);
  const availableModules = ref<string[]>([]);
  const capabilities = shallowRef<WorkspaceCapabilities | null>(null);
  const auth = useAdminAuthStore();
  const historyAllowed = computed(() =>
    canOpenWorkspacePage('workspace', {
      isAdminAuthenticated: auth.isAuthenticated,
      can: auth.can,
      availableModules: availableModules.value,
    }),
  );
  const notificationsAvailable = ref<boolean | null>(null);
  const nowMs = ref(Date.now());
  const pendingActions = reactive(new Map<string, symbol>());

  let countdownTimer: ReturnType<typeof setInterval> | null = null;
  let uploadSeq = 0;
  let scopeRevision = 0;
  let syncRequest: AbortController | undefined;
  const contextLoaded = ref(false);
  const contextError = shallowRef<unknown>(null);
  let selectionOwnedByLayout = false;
  let contextRequest: { controller: AbortController; result: Promise<string | null> } | undefined;
  let workspaceContext: WorkspaceContext | undefined;
  let capabilityRequest:
    { controller: AbortController; result: Promise<string | null> } | undefined;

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
    const deadline = op.undoDeadline;
    if (!deadline || !isUndoableOp(op, nowMs.value)) {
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
    if (op.organizationId && op.organizationId !== organizationId.value) return;
    const idx = operations.value.findIndex((item) => item.id === op.id);
    if (keepCurrent(operations.value[idx], op)) return;
    reconcileUpload(op);
    if (idx >= 0) {
      operations.value[idx] = op;
    } else {
      operations.value.unshift(op);
    }
    syncUndoEntryFromOp(op);
  }

  function clearCapabilities(): void {
    capabilityRequest?.controller.abort();
    capabilityRequest = undefined;
    capabilities.value = null;
    availableModules.value = [];
    contextLoaded.value = false;
  }

  async function ensureCapabilities(refresh = false): Promise<string | null> {
    if (capabilityRequest) return capabilityRequest.result;
    if (!workspaceContext || (contextLoaded.value && !refresh)) return organizationId.value;
    contextError.value = null;
    const controller = new AbortController();
    const result = workspaceApi
      .getCapabilities(organizationId.value, controller.signal)
      .then((value) => {
        if (controller.signal.aborted || !workspaceContext) return null;
        capabilities.value = value;
        availableModules.value = workspaceContext.availableModules.filter(
          (code) => value.modules[code] === true,
        );
        notificationsAvailable.value = workspaceContext.notificationsAvailable ?? true;
        contextLoaded.value = true;
        return organizationId.value;
      })
      .catch((failure) => {
        if (controller.signal.aborted) return null;
        clearCapabilities();
        contextError.value = failure;
        throw failure;
      })
      .finally(() => {
        if (capabilityRequest?.controller === controller) capabilityRequest = undefined;
      });
    capabilityRequest = { controller, result };
    return result;
  }

  function setOrganizationId(nextOrgId: string | null): void {
    if (nextOrgId === organizationId.value) return;
    if (workspaceContext) clearCapabilities();
    clearOperations();
    organizationId.value = nextOrgId;
    if (workspaceContext) void ensureCapabilities().catch(() => undefined);
  }

  watch(
    [organizationId, historyAllowed, () => auth.identity?.account.personId],
    ([org, allowed, personId], _, onCleanup) => {
      if (!allowed) {
        clearOperations();
        commandPaletteOpen.value = false;
        if (!clientUploads.value.some((item) => item.organizationId === org))
          drawerOpen.value = false;
      } else if (org && personId && coreAdminSession.accessToken()) {
        onCleanup(
          subscribeUserEvents(
            { organizationId: org, personId },
            (event) => {
              if (event.eventType !== 'workspace.operation.updated') return;
              const op = normalizeWorkspaceOperation(event.payload);
              if (op?.organizationId === org) upsertOperation(op);
            },
            () => void syncOperations(),
          ),
        );
        void syncOperations();
      }
    },
    { flush: 'sync' },
  );

  function setLayoutSelection(active: boolean): void {
    selectionOwnedByLayout = active;
  }

  function resolveOrganization(refresh = false): Promise<string | null> {
    // The destination may have changed while Workspace metadata was in flight.
    // A pending layout selection must not briefly connect to the first organization.
    if (
      !selectionOwnedByLayout &&
      !organizations.value.some((org) => org.id === organizationId.value)
    ) {
      setOrganizationId(organizations.value[0]?.id ?? null);
    }
    return ensureCapabilities(refresh);
  }

  async function refreshWorkspaceAccess(options: { afterChange?: boolean } = {}): Promise<void> {
    if (options.afterChange) {
      // A lookup begun before the membership change cannot confirm the new scope.
      contextRequest?.controller.abort();
      contextRequest = undefined;
      workspaceContext = undefined;
      clearCapabilities();
    }
    await Promise.all([auth.refreshAccess(options), ensureOrganization(true)]);
  }

  async function ensureOrganization(forceReload = false): Promise<string | null> {
    if (!coreAdminSession.accessToken()) return null;
    if (contextRequest) return contextRequest.result;
    if (workspaceContext && !forceReload) return resolveOrganization();
    contextError.value = null;
    const controller = new AbortController();
    const result = workspaceApi
      .getContext(controller.signal)
      .then((context) => {
        if (controller.signal.aborted) return null;
        organizations.value = context.organizations;
        workspaceContext = context;
        if (context.notificationsAvailable === false) notificationsAvailable.value = false;
        return resolveOrganization(forceReload);
      })
      .catch((failure) => {
        if (!controller.signal.aborted) {
          clearCapabilities();
          workspaceContext = undefined;
          contextError.value = failure;
        }
        throw failure;
      })
      .finally(() => {
        if (contextRequest?.controller === controller) contextRequest = undefined;
      });
    contextRequest = { controller, result };
    return result;
  }

  async function syncOperations(append = false): Promise<void> {
    if (!historyAllowed.value) return;
    if (append && (loading.value || nextOffset.value === null)) return;
    const offset = append ? (nextOffset.value ?? 0) : 0;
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
    if (
      !historyAllowed.value ||
      !org ||
      org !== organizationId.value ||
      epoch !== coreAdminSession.epoch() ||
      (!currentOrganization && syncRequest)
    )
      return;
    syncRequest?.abort();
    const before = new Map(operations.value.map((op) => [op.id, op]));
    const request = new AbortController();
    syncRequest = request;
    loading.value = true;
    error.value = '';
    try {
      const res = await workspaceApi.listOperations(
        {
          ...(append ? { offset } : {}),
          organizationId: org,
        },
        request.signal,
      );
      if (
        request.signal.aborted ||
        org !== organizationId.value ||
        epoch !== coreAdminSession.epoch()
      )
        return;
      // A response can predate a realtime update, even on the first page.
      const current = new Map(operations.value.map((op) => [op.id, op]));
      const received = new Map(res.items.map((op) => [op.id, op]));
      const merged = operations.value
        .filter((op) => append || (!received.has(op.id) && before.get(op.id) !== op))
        .map((op) => {
          const update = received.get(op.id);
          received.delete(op.id);
          return !update || keepCurrent(op, update) ? op : update;
        });
      for (const op of received.values()) {
        const local = current.get(op.id);
        merged.push(keepCurrent(local, op) ? local : op);
      }
      operations.value = merged;
      nextOffset.value = res.hasMore && res.items.length ? offset + res.items.length : null;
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
      // The upload owner can still abort its request while leaving the old organization.
      cancel: () => cancelTrackedUpload(entry),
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

  function cancelTrackedUpload(entry: ClientUploadEntry): boolean {
    if (entry.status !== 'preparing' && entry.status !== 'uploading') return false;

    entry.status = 'cancelled';
    entry.indeterminate = false;
    entry.updatedAt = new Date().toISOString();

    entry.abortController?.abort();
    return true;
  }

  async function cancelUpload(uploadId: string): Promise<boolean> {
    const entry = visibleUploads.value.find((item) => item.id === uploadId);
    return !!entry && cancelTrackedUpload(entry);
  }

  function dismissUpload(uploadId: string): void {
    const entry = visibleUploads.value.find((item) => item.id === uploadId);
    if (entry && entry.status !== 'preparing' && entry.status !== 'uploading') {
      clientUploads.value = clientUploads.value.filter((item) => item !== entry);
    }
  }

  function reconcileUpload(op: WorkspaceOperation): void {
    if (op.entityType !== 'workspace.upload' || !op.entityId || op.status !== 'completed') return;
    const entry = visibleUploads.value.find(
      (item) => item.organizationId === op.organizationId && item.batchId === op.entityId,
    );
    if (entry) dismissUpload(entry.id);
  }

  function canSaveUpload(upload: ClientUploadEntry): boolean {
    return (
      historyAllowed.value &&
      upload.status === 'completed' &&
      !!organizationId.value &&
      upload.organizationId === organizationId.value &&
      typeof globalThis.crypto?.randomUUID === 'function'
    );
  }

  async function saveUpload(uploadId: string): Promise<WorkspaceOperation | null> {
    return runOperationAction(uploadId, async (org, isCurrent) => {
      const upload = visibleUploads.value.find((item) => item.id === uploadId);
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
    const finished = new Set(finishedUploads.value);
    clientUploads.value = clientUploads.value.filter((item) => !finished.has(item));
    operations.value = operations.value.filter(
      (op) =>
        isRunning(op) || isScheduled(op) || op.status === 'failed' || isUndoableOp(op, nowMs.value),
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

  function clearOperations(): void {
    scopeRevision += 1;
    syncRequest?.abort();
    syncRequest = undefined;
    stopTicker();
    operations.value = [];
    nextOffset.value = null;
    undoQueue.value = [];
    error.value = '';
    loading.value = false;
  }

  function reset(): void {
    clearOperations();
    pendingActions.clear();
    contextRequest?.controller.abort();
    contextRequest = undefined;
    workspaceContext = undefined;
    clearCapabilities();
    contextError.value = null;
    organizationId.value = null;
    organizations.value = [];
    notificationsAvailable.value = null;
    drawerOpen.value = false;
    commandPaletteOpen.value = false;
    for (const upload of clientUploads.value) upload.abortController?.abort();
    clientUploads.value = [];
  }

  watch(coreAdminSessionEpoch, reset, { flush: 'sync' });

  const visibleUploads = computed(() =>
    clientUploads.value.filter(
      (upload) => upload.organizationId === (organizationId.value ?? undefined),
    ),
  );
  const runningUploads = computed(() =>
    visibleUploads.value.filter((u) => u.status === 'preparing' || u.status === 'uploading'),
  );
  const failedUploads = computed(() => visibleUploads.value.filter((u) => u.status === 'failed'));
  const finishedUploads = computed(() =>
    visibleUploads.value.filter((u) => u.status === 'completed' || u.status === 'cancelled'),
  );

  const runningOperations = computed(() => operations.value.filter(isRunning));
  const undoableOperations = computed(() =>
    operations.value.filter((op) => isUndoableOp(op, nowMs.value)),
  );
  const scheduledOperations = computed(() => operations.value.filter(isScheduled));
  const failedOperations = computed(() => operations.value.filter((op) => op.status === 'failed'));
  const completedOperations = computed(() =>
    operations.value.filter(
      (op) =>
        op.status === 'completed' ||
        op.status === 'committed' ||
        (op.status === 'undoable' && !isUndoableOp(op, nowMs.value)) ||
        op.status === 'cancelled' ||
        op.status === 'undone',
    ),
  );

  const activeBadgeCount = computed(
    () =>
      runningUploads.value.length +
      runningOperations.value.length +
      scheduledOperations.value.length +
      undoableOperations.value.length,
  );

  return {
    operations,
    clientUploads: visibleUploads,
    undoQueue,
    drawerOpen,
    commandPaletteOpen,
    loading,
    hasMoreOperations: computed(() => nextOffset.value !== null),
    error,
    organizationId,
    historyAllowed,
    organizations,
    availableModules,
    capabilities,
    contextLoaded,
    contextError,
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
    refreshWorkspaceAccess,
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
    reset,
  };
}

export const useOperationsCenter = defineStore('operationsCenter', createOperationsCenterState);
