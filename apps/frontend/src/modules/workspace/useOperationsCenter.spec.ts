import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { watch } from 'vue';
import { coreAdminSession } from '@/core/admin/session';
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
    vi.clearAllMocks();
    vi.mocked(workspaceApi.listOperations).mockReset();
    vi.mocked(workspaceApi.getContext).mockReset();
  });
  afterEach(() => vi.restoreAllMocks());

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
    availableModules: ['notifications'],
  };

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
