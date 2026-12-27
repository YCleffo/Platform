import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { watch } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { ApiError } from '@/shared/api/errors';
import {
  workspaceApi,
  type WorkspaceOperation,
  type WorkspaceOperationsResponse,
} from '@/shared/api/workspaceApi';
import { useOperationsCenter } from './useOperationsCenter';

vi.mock('@/shared/api/workspaceApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/shared/api/workspaceApi')>();
  return {
    ...actual,
    workspaceApi: {
      getContext: vi.fn(),
      getCapabilities: vi.fn(),
      listOperations: vi.fn(),
      saveUpload: vi.fn(),
      undoOperation: vi.fn(),
      cancelOperation: vi.fn(),
      retryOperation: vi.fn(),
      executeAction: vi.fn(),
    },
  };
});

function deferred<T>() {
  let resolve!: (result: T) => void;
  let reject!: (error: unknown) => void;
  const promise = new Promise<T>((accept, fail) => {
    resolve = accept;
    reject = fail;
  });
  return { promise, resolve, reject };
}

describe('useOperationsCenter', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'account-1', personId: 'person-1' },
      roles: [],
      permissions: ['workspace.use'],
      locale: 'en',
      timezone: 'UTC',
      sessionId: 'operations-session',
    };
    useOperationsCenter().availableModules = ['workspace'];
    vi.clearAllMocks();
    vi.mocked(workspaceApi.listOperations).mockReset();
    vi.mocked(workspaceApi.getContext).mockReset();
    vi.mocked(workspaceApi.getCapabilities)
      .mockReset()
      .mockResolvedValue({
        modules: { workspace: true, notifications: true },
        features: {},
        limits: {},
      });
  });
  afterEach(() => {
    useOperationsCenter().reset();
    vi.restoreAllMocks();
  });

  it('receives live operations without chat or notifications, scopes reconnects and stops on revocation', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('session');
    vi.mocked(workspaceApi.listOperations).mockResolvedValue({
      items: [],
      activeCount: 0,
      total: 0,
    });
    const unsubscribe = vi.fn();
    const unwatchStatus = vi.fn();
    const channel = vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(unsubscribe);
    const status = vi.spyOn(realtimeClient, 'onStatusChange').mockReturnValue(unwatchStatus);
    const store = useOperationsCenter();
    store.notificationsAvailable = false;
    store.setOrganizationId('school');
    const emit = channel.mock.lastCall![1];
    const connection = status.mock.lastCall![0];
    connection('connected', 'school');
    expect(channel).toHaveBeenCalledWith('user:person-1', expect.any(Function));
    expect(workspaceApi.listOperations).toHaveBeenCalledOnce();
    await Promise.resolve();
    const event = {
      seq: 1,
      eventId: 'evt-1',
      organizationId: 'school',
      channel: 'user:person-1',
      eventType: 'workspace.operation.updated',
      aggregateType: 'workspace.operation',
      aggregateId: 'op-1',
      actorAccountId: null,
      actorPersonId: null,
      targetPersonIds: ['person-1'],
      createdAt: new Date().toISOString(),
      payload: {
        operation: {
          id: 'op-1',
          actionCode: 'media.upload',
          organizationId: 'school',
          status: 'completed',
        },
      },
    };
    emit({ ...event, organizationId: 'other' });
    expect(store.operations).toEqual([]);
    emit(event);
    expect(store.completedOperations).toMatchObject([{ id: 'op-1' }]);
    connection('disconnected', 'school');
    connection('connected', 'other');
    expect(workspaceApi.listOperations).toHaveBeenCalledOnce();
    connection('connected', 'school');
    expect(workspaceApi.listOperations).toHaveBeenCalledTimes(2);
    useAdminAuthStore().identity!.permissions = [];
    expect(unsubscribe).toHaveBeenCalledOnce();
    expect(unwatchStatus).toHaveBeenCalledOnce();
    emit(event);
    connection('connected', 'school');
    await Promise.resolve();
    expect(store.operations).toEqual([]);
    expect(workspaceApi.listOperations).toHaveBeenCalledTimes(2);
  });

  it('only saves by request, keeps a batch key across retries and reconciles history', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('school');
    const upload = store.registerUpload({ label: 'private.jpg', organizationId: 'school' });
    await store.saveUpload(upload.id);
    upload.markCompleted();
    expect(workspaceApi.saveUpload).not.toHaveBeenCalled();
    const request = deferred<WorkspaceOperation>();
    vi.mocked(workspaceApi.saveUpload).mockReturnValueOnce(request.promise);
    const saving = store.saveUpload(upload.id);
    expect(await store.saveUpload(upload.id)).toBeNull();
    expect(workspaceApi.saveUpload).toHaveBeenCalledTimes(1);
    request.reject(new Error('offline'));
    await expect(saving).rejects.toThrow('offline');
    const batchId = vi.mocked(workspaceApi.saveUpload).mock.calls[0]![1];
    const op: WorkspaceOperation = {
      id: 'saved',
      organizationId: 'school',
      entityId: batchId,
      entityType: 'workspace.upload',
      actionCode: 'media.upload',
      status: 'completed',
      createdAt: '',
      updatedAt: '',
      title: '',
    };
    vi.mocked(workspaceApi.saveUpload).mockResolvedValueOnce(op);
    await store.saveUpload(upload.id);
    expect(workspaceApi.saveUpload).toHaveBeenLastCalledWith('school', batchId);
    expect(store.finishedUploads).toHaveLength(0);
    expect(store.completedOperations).toEqual([op]);
    expect(await store.saveUpload(upload.id)).toBeNull();
    expect(workspaceApi.saveUpload).toHaveBeenCalledTimes(2);
  });

  it('ignores a completion from the previous organization', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('school');
    const upload = store.registerUpload({ label: 'a', organizationId: 'school' });
    upload.markCompleted();
    const request = deferred<WorkspaceOperation>();
    vi.mocked(workspaceApi.saveUpload).mockReturnValueOnce(request.promise);
    const pending = store.saveUpload(upload.id);
    store.setOrganizationId('other');
    request.reject(new Error('old organization'));
    expect(await pending).toBeNull();
    expect(await store.saveUpload(upload.id)).toBeNull();
    expect(store.completedOperations).toEqual([]);
  });

  const context = {
    organizations: [
      { id: 'default', name: 'Default' },
      { id: 'school', name: 'School' },
    ],
    availableModules: ['notifications', 'workspace'],
  };

  it('pins the effective module list, features and limits to one active organization and session', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('test-session');
    const store = useOperationsCenter();
    const request = vi.mocked(workspaceApi.getCapabilities);
    vi.mocked(workspaceApi.getContext).mockResolvedValue(context);
    request.mockResolvedValueOnce({
      modules: { workspace: false, notifications: true, education: true },
      features: { 'chat.calls.video': true },
      limits: { users: 4 },
    });
    await Promise.all([store.ensureOrganization(), store.ensureOrganization()]);
    expect(request).toHaveBeenCalledExactlyOnceWith('default', expect.any(AbortSignal));
    expect(store.availableModules).toEqual(['notifications']);
    expect(store.capabilities?.limits).toEqual({ users: 4 });
    expect(store.capabilities?.features['chat.calls.video']).toBe(true);

    const stale = deferred<Awaited<ReturnType<typeof workspaceApi.getCapabilities>>>();
    request.mockReturnValueOnce(stale.promise);
    store.setOrganizationId('school');
    expect(store.availableModules).toEqual([]);
    expect(store.capabilities).toBeNull();
    expect(request.mock.calls[1]![0]).toBe('school');
    request.mockResolvedValueOnce({ modules: { notifications: true }, features: {}, limits: {} });
    store.setOrganizationId('default');
    await store.ensureOrganization();
    expect(request.mock.calls[1]![1]!.aborted).toBe(true);
    stale.resolve({
      modules: { workspace: true },
      features: { 'chat.calls.video': true },
      limits: { users: 88 },
    });
    await stale.promise;
    expect(request).toHaveBeenCalledTimes(3);
    expect(store.availableModules).toEqual(['notifications']);
    expect(store.capabilities?.features).toEqual({});
    expect(store.capabilities?.limits).toEqual({});
    store.reset();
    expect(store.capabilities).toBeNull();
    expect(store.availableModules).toEqual([]);
  });

  it('exposes a membership-only module solely in its effective organization and clears it on departure', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('test-session');
    const store = useOperationsCenter();
    vi.mocked(workspaceApi.getContext)
      .mockResolvedValueOnce({ ...context, availableModules: ['workspace', 'media'] })
      .mockResolvedValueOnce({
        organizations: [{ id: 'default', name: 'Default' }],
        availableModules: ['workspace'],
      });
    vi.mocked(workspaceApi.getCapabilities).mockImplementation(async (org) => ({
      modules: { workspace: true, media: org === 'school' },
      limits: {},
      features: {},
    }));
    expect(await store.ensureOrganization()).toBe('default');
    expect(store.availableModules).toEqual(['workspace']);
    store.setOrganizationId('school');
    expect(store.availableModules).toEqual([]);
    expect(await store.ensureOrganization()).toBe('school');
    expect(store.availableModules).toEqual(['workspace', 'media']);
    expect(await store.ensureOrganization(true)).toBe('default');
    expect(store.availableModules).toEqual(['workspace']);
    expect(store.organizations.map(({ id }) => id)).toEqual(['default']);
  });

  it('fails closed on unavailable capabilities and allows an explicit retry', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('test-session');
    vi.mocked(workspaceApi.getContext).mockResolvedValue(context);
    vi.mocked(workspaceApi.getCapabilities).mockRejectedValueOnce(new Error('offline'));
    const store = useOperationsCenter();
    await expect(store.ensureOrganization()).rejects.toThrow('offline');
    expect(store.contextError).toBeInstanceOf(Error);
    expect(store.contextLoaded).toBe(false);
    expect(store.availableModules).toEqual([]);
    expect(store.historyAllowed).toBe(false);
    await store.ensureOrganization(true);
    expect(store.contextLoaded).toBe(true);
    expect(store.contextError).toBeNull();
    expect(store.availableModules).toEqual(context.availableModules);
  });

  it.each([true, false])(
    'connects only to the explicit school when metadata arrives first: %s',
    async (first) => {
      vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('test-session');
      vi.mocked(workspaceApi.listOperations).mockResolvedValue({
        items: [],
        activeCount: 0,
        total: 0,
      });
      const pending = deferred<typeof context>();
      vi.mocked(workspaceApi.getContext).mockReturnValueOnce(pending.promise);
      const store = useOperationsCenter();
      const changes: (string | null)[] = [];
      const stop = watch(
        () => store.organizationId,
        (org) => changes.push(org),
        { flush: 'sync' },
      );
      store.setLayoutSelection(true);
      const loading = store.ensureOrganization();
      if (!first) store.setOrganizationId('school');
      pending.resolve(context);
      await loading;
      if (first) {
        expect(store.organizationId).toBeNull();
        store.setOrganizationId('school');
      }
      expect(store.notificationsAvailable).toBe(true);
      store.setLayoutSelection(false);
      expect(await store.ensureOrganization()).toBe('school');
      expect(changes).toEqual(['school']);
      expect(workspaceApi.getContext).toHaveBeenCalledOnce();
      expect(workspaceApi.listOperations).toHaveBeenCalledOnce();
      stop();
    },
  );

  it('cannot reuse a workspace context from before a membership change', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('session');
    const auth = useAdminAuthStore();
    vi.spyOn(auth, 'refreshAccess').mockResolvedValue(undefined);
    const store = useOperationsCenter();
    store.setLayoutSelection(true);
    const previous = deferred<typeof context>();
    vi.mocked(workspaceApi.getContext)
      .mockReturnValueOnce(previous.promise)
      .mockResolvedValueOnce(context);
    const loading = store.ensureOrganization();
    await store.refreshWorkspaceAccess({ afterChange: true });
    expect(vi.mocked(workspaceApi.getContext).mock.calls[0]?.[0]?.aborted).toBe(true);
    expect(auth.refreshAccess).toHaveBeenCalledExactlyOnceWith({ afterChange: true });
    previous.resolve({ ...context, organizations: [], availableModules: [] });
    await loading;
    expect(store.organizations).toEqual(context.organizations);
    expect(store.availableModules).toEqual(context.availableModules);
    expect(store.organizationId).toBeNull();
  });

  it('does not request server history or keep old records after workspace access is withdrawn', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('session');
    const auth = useAdminAuthStore();
    const store = useOperationsCenter();
    const pending = deferred<WorkspaceOperationsResponse>();
    vi.mocked(workspaceApi.listOperations).mockReturnValueOnce(pending.promise);
    store.setOrganizationId('school');
    const request = vi.mocked(workspaceApi.listOperations).mock.calls[0]![1]!;
    store.drawerOpen = true;
    const record: WorkspaceOperation = {
      id: 'one',
      title: 'Private',
      actionCode: 'media.upload',
      status: 'completed',
      createdAt: '',
      updatedAt: '',
    };
    store.upsertOperation(record);
    auth.identity!.permissions = [];
    expect(request.aborted).toBe(true);
    expect(store.drawerOpen).toBe(false);
    pending.resolve({ items: [record], activeCount: 0, total: 1 });
    await pending.promise;
    await store.syncOperations();
    expect(store.operations).toEqual([]);
    expect(workspaceApi.listOperations).toHaveBeenCalledOnce();
  });

  it('uses the current selection policy on late responses and when returning to Core', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('test-session');
    const pending = deferred<typeof context>();
    vi.mocked(workspaceApi.getContext).mockReturnValueOnce(pending.promise);
    const store = useOperationsCenter();
    const loading = store.ensureOrganization();
    store.setLayoutSelection(true);
    pending.resolve(context);
    expect(await loading).toBeNull();
    await store.syncOperations();
    expect(workspaceApi.listOperations).not.toHaveBeenCalled();
    store.setLayoutSelection(false);
    expect(await store.ensureOrganization()).toBe('default');
    expect(workspaceApi.getContext).toHaveBeenCalledOnce();
  });

  it('projects the same progress into the tracker and requests cancellation only once', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('org-1');
    const controller = new AbortController();
    const cancel = vi.fn();
    controller.signal.addEventListener('abort', cancel);
    const tracker = store.registerUpload({
      label: 'lecture.mp4',
      total: 1000,
      organizationId: 'org-1',
      abortController: controller,
    });
    tracker.updateProgress({ loaded: 400, total: 1000, lengthComputable: true });

    expect(store.runningUploads).toHaveLength(1);
    expect(store.runningUploads[0]?.percent).toBe(40);
    expect(tracker.percent).toBe(40);
    expect(store.activeBadgeCount).toBe(1);

    const cancelled = await store.cancelUpload(tracker.id);
    expect(cancelled).toBe(true);
    expect(controller.signal.aborted).toBe(true);
    expect(await store.cancelUpload(tracker.id)).toBe(false);
    expect(cancel).toHaveBeenCalledOnce();
    expect(store.runningUploads).toHaveLength(0);
    expect(store.finishedUploads[0]?.status).toBe('cancelled');
  });

  it('isolates upload names and actions when the selected organization changes or clears', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('school');
    const controller = new AbortController();
    const running = store.registerUpload({ label: 'private.mp4', abortController: controller });
    const saved = store.registerUpload({ label: 'private.jpg' });
    saved.markCompleted();
    store.registerUpload({ label: 'private.txt' }).markFailed('offline');
    expect(store.clientUploads).toHaveLength(3);

    store.setOrganizationId(null);
    expect(store.clientUploads).toEqual([]);
    expect(store.activeBadgeCount).toBe(0);
    expect(await store.cancelUpload(running.id)).toBe(false);
    expect(controller.signal.aborted).toBe(false);
    store.dismissUpload(saved.id);
    store.clearCompleted();

    store.setOrganizationId('other');
    const other = store.registerUpload({ label: 'other.jpg' });
    other.markCompleted();
    expect(store.clientUploads.map((entry) => entry.id)).toEqual([other.id]);
    store.clearCompleted();
    expect(store.clientUploads).toEqual([]);
    expect(await store.saveUpload(saved.id)).toBeNull();
    running.cancel();
    expect(controller.signal.aborted).toBe(true);

    store.setOrganizationId('school');
    expect(store.finishedUploads.map((entry) => entry.id)).toEqual([saved.id, running.id]);
    store.clearCompleted();
    expect(store.finishedUploads).toEqual([]);
    expect(store.failedUploads).toHaveLength(1);
    store.dismissUpload(store.failedUploads[0]!.id);
    expect(store.clientUploads).toEqual([]);
  });

  it('handles 409 undo_window_expired honestly without pretending undo succeeded', async () => {
    vi.mocked(workspaceApi.undoOperation).mockRejectedValueOnce(
      new ApiError(409, 'undo_window_expired', 'Undo window expired'),
    );
    vi.mocked(workspaceApi.listOperations).mockResolvedValueOnce({
      items: [],
      activeCount: 0,
      total: 0,
    });

    const store = useOperationsCenter();
    store.upsertOperation({
      id: 'op-undo-1',
      actionCode: 'file.trash',
      title: 'Moved file to trash',
      status: 'undoable',
      canUndo: true,
      undoDeadline: new Date(Date.now() + 8000).toISOString(),
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    });

    expect(store.undoQueue).toHaveLength(1);
    const result = await store.undoOperation('op-undo-1');
    expect(result?.ok).toBe(false);
    expect(result?.expired).toBe(true);
    expect(store.undoQueue[0]?.expired).toBe(true);
    expect(store.undoQueue[0]?.error).toBeTruthy();
  });

  it('keeps new revisions during a refresh and drops late or foreign events', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('org-1');
    const pending: WorkspaceOperation = {
      id: 'later',
      actionCode: 'chat.pin',
      title: 'Pin',
      status: 'pending',
      mode: 'deferred',
      revision: 1,
      organizationId: 'org-1',
      scheduledFor: new Date(Date.now() + 30000).toISOString(),
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    };
    store.upsertOperation(pending);
    expect(store.scheduledOperations.map((op) => op.id)).toEqual(['later']);
    expect(store.runningOperations).toEqual([]);
    const late = deferred<WorkspaceOperationsResponse>();
    vi.mocked(workspaceApi.listOperations).mockReturnValueOnce(late.promise);
    const refresh = store.syncOperations();
    const completed: WorkspaceOperation = { ...pending, status: 'completed', revision: 2 };
    store.upsertOperation(completed);
    store.upsertOperation({ ...completed, id: 'new', status: 'committed', canUndo: true });
    late.resolve({ items: [pending], activeCount: 1, total: 1 });
    await refresh;
    store.upsertOperation(pending);
    store.upsertOperation({ ...pending, revision: undefined });
    store.upsertOperation({ ...pending, organizationId: 'org-2', revision: 4 });
    expect(store.completedOperations.map((op) => op.id)).toEqual(['new', 'later']);
    expect(store.operations).toHaveLength(2);
    expect(store.scheduledOperations).toEqual([]);
    expect(store.undoQueue).toEqual([]);
    store.clearCompleted();
    expect(store.operations).toEqual([]);
  });

  it('appends history without losing a realtime update or duplicating a shifted page', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('org-1');
    const first: WorkspaceOperation = {
      id: 'a',
      title: 'A',
      actionCode: 'chat.pin',
      revision: 1,
      status: 'pending',
      createdAt: '',
      updatedAt: '',
    };
    vi.mocked(workspaceApi.listOperations)
      .mockResolvedValueOnce({ items: [first], activeCount: 1, total: 1, hasMore: true })
      .mockResolvedValueOnce({
        items: [first, { ...first, id: 'b' }],
        activeCount: 2,
        total: 2,
        hasMore: false,
      });
    await store.syncOperations();
    expect(store.hasMoreOperations).toBe(true);
    store.upsertOperation({ ...first, status: 'completed', revision: 2 });
    await store.syncOperations(true);
    expect(vi.mocked(workspaceApi.listOperations).mock.calls[1]?.[0]).toEqual({
      organizationId: 'org-1',
      offset: 1,
    });
    expect(store.operations.map((op) => op.id)).toEqual(['a', 'b']);
    expect(store.operations[0]?.status).toBe('completed');
    expect(store.hasMoreOperations).toBe(false);
  });

  it('clears old organization operations and ignores an in-flight response after a switch', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('org-1');
    const oldOperation: WorkspaceOperationsResponse['items'][number] = {
      id: 'old-operation',
      actionCode: 'file.trash',
      title: 'Private document',
      status: 'undoable',
      undoDeadline: new Date(Date.now() + 10_000).toISOString(),
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    };
    store.upsertOperation(oldOperation);
    let resolveOldRequest!: (result: WorkspaceOperationsResponse) => void;
    vi.mocked(workspaceApi.listOperations)
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            resolveOldRequest = resolve;
          }),
      )
      .mockResolvedValueOnce({ items: [], activeCount: 0, total: 0 });

    const oldRequest = store.syncOperations();
    const oldSignal = vi.mocked(workspaceApi.listOperations).mock.calls[0]?.[1];
    store.setOrganizationId('org-2');
    expect(oldSignal?.aborted).toBe(true);
    expect(store.operations).toHaveLength(0);
    expect(store.undoQueue).toHaveLength(0);
    await store.syncOperations();
    resolveOldRequest({ items: [oldOperation], activeCount: 1, total: 1 });
    await oldRequest;

    expect(store.operations).toHaveLength(0);
    expect(store.undoQueue).toHaveLength(0);
    expect(store.organizationId).toBe('org-2');
  });

  it('guards each operation across action types without blocking other rows', async () => {
    const store = useOperationsCenter();
    store.setOrganizationId('org-1');
    const first = deferred<Awaited<ReturnType<typeof workspaceApi.cancelOperation>>>();
    const second = deferred<Awaited<ReturnType<typeof workspaceApi.retryOperation>>>();
    vi.mocked(workspaceApi.cancelOperation).mockReturnValueOnce(first.promise);
    vi.mocked(workspaceApi.retryOperation).mockReturnValueOnce(second.promise);

    const firstAction = store.cancelOperation('first');
    const secondAction = store.retryOperation('second');
    expect(store.isOperationBusy('first')).toBe(true);
    expect(store.isOperationBusy('second')).toBe(true);
    expect(await store.cancelOperation('first')).toBeNull();
    expect(await store.undoOperation('first')).toBeNull();
    expect(workspaceApi.cancelOperation).toHaveBeenCalledExactlyOnceWith('first', 'org-1');
    expect(workspaceApi.undoOperation).not.toHaveBeenCalled();

    const operation: WorkspaceOperation = {
      id: 'first',
      actionCode: 'export',
      title: 'First export',
      status: 'cancelled',
      createdAt: '2026-12-12T10:00:00Z',
      updatedAt: '2026-12-12T10:00:00Z',
    };
    first.resolve({ operation, cancelled: true });
    expect(await firstAction).toEqual(operation);
    expect(store.isOperationBusy('first')).toBe(false);
    expect(store.isOperationBusy('second')).toBe(true);
    expect(await store.retryOperation('second')).toBeNull();
    expect(workspaceApi.retryOperation).toHaveBeenCalledExactlyOnceWith('second', 'org-1');

    second.resolve({ operation: { ...operation, id: 'second', status: 'queued' } });
    await secondAction;
    expect(store.isOperationBusy('second')).toBe(false);
  });

  it('keeps old requests isolated when changing organizations and revisiting a row', async () => {
    const store = useOperationsCenter();
    const old = deferred<Awaited<ReturnType<typeof workspaceApi.undoOperation>>>();
    const current = deferred<Awaited<ReturnType<typeof workspaceApi.retryOperation>>>();
    vi.mocked(workspaceApi.undoOperation).mockReturnValueOnce(old.promise);
    vi.mocked(workspaceApi.retryOperation).mockReturnValueOnce(current.promise);

    store.setOrganizationId('org-1');
    const oldAction = store.undoOperation('same-id');
    store.setOrganizationId('org-2');
    expect(store.isOperationBusy('same-id')).toBe(false);
    const currentAction = store.retryOperation('same-id');
    expect(store.isOperationBusy('same-id')).toBe(true);

    store.setOrganizationId('org-1');
    expect(store.isOperationBusy('same-id')).toBe(true);
    expect(await store.undoOperation('same-id')).toBeNull();
    store.setOrganizationId('org-2');

    old.reject(new ApiError(409, 'undo_window_expired', 'Previous scope failure'));
    expect(await oldAction).toBeNull();
    expect(store.isOperationBusy('same-id')).toBe(true);
    expect(store.undoQueue).toHaveLength(0);
    const operation: WorkspaceOperation = {
      id: 'same-id',
      actionCode: 'export',
      title: 'New organization export',
      status: 'queued',
      createdAt: '2026-12-12T10:00:00Z',
      updatedAt: '2026-12-12T10:00:00Z',
    };
    current.resolve({ operation });
    expect(await currentAction).toBeNull();
    expect(store.operations).toHaveLength(0);
    expect(store.isOperationBusy('same-id')).toBe(false);
    expect(workspaceApi.undoOperation).toHaveBeenCalledExactlyOnceWith('same-id', 'org-1');
    expect(workspaceApi.retryOperation).toHaveBeenCalledExactlyOnceWith('same-id', 'org-2');
  });
});
