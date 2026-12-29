import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, ApiResponseError } from '@/shared/api/errors';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import {
  extractRestoreConflict,
  isConfirmationRequiredError,
  isUndoWindowExpiredError,
  workspaceApi,
} from './workspaceApi';

vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: {
    request: vi.fn(),
    binary: vi.fn(),
  },
}));

describe('workspaceApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('loads the current capabilities in the selected organization and rejects malformed flags and limits', async () => {
    const payload = {
      features: { 'chat.calls.audio': true },
      modules: { chat: true, education: false },
      limits: { users: 0 },
    };
    const request = vi.mocked(coreAdminHttp.request);
    request.mockResolvedValueOnce(payload);
    expect(await workspaceApi.getCapabilities('school')).toEqual(payload);
    expect(request).toHaveBeenLastCalledWith(
      '/auth/me/capabilities',
      expect.objectContaining({
        method: 'GET',
        headers: { 'X-Platform-Organization': 'school' },
      }),
    );
    for (const invalid of [
      { features: { 'chat.calls.video': 'false' } },
      { features: [] },
      { modules: null },
      { limits: { devices: 3.5 } },
      { limits: { users: -1 } },
    ]) {
      request.mockResolvedValueOnce({ ...payload, ...invalid });
      await expect(workspaceApi.getCapabilities(null)).rejects.toBeInstanceOf(ApiResponseError);
    }
    expect(request).toHaveBeenLastCalledWith(
      '/auth/me/capabilities',
      expect.objectContaining({ headers: undefined }),
    );
  });

  it('saves a single completed upload without local file metadata and validates the receipt', async () => {
    const body = {
      actionKey: 'media.upload',
      status: 'completed',
      entityType: 'workspace.upload',
      entityId: 'batch',
    };
    const op = { ...body, id: 'op', organizationId: 'org-1' };
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce(op);
    expect(await workspaceApi.saveUpload('org-1', 'batch')).toMatchObject({
      id: 'op',
      actionCode: 'media.upload',
    });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/operations', {
      method: 'POST',
      headers: { 'X-Platform-Organization': 'org-1' },
      body,
    });
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({ ...op, organizationId: 'org-2' });
    await expect(workspaceApi.saveUpload('org-1', 'batch')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });

  it('requests workspace dashboard with organization header', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      organizationId: 'org-1',
      accountId: 'acc-1',
      roleContext: 'teacher',
      availableModules: ['education'],
      summary: { activeLessons: 3 },
      widgets: [],
      quickActions: [],
      recentActivity: [],
    });

    const res = await workspaceApi.getDashboard('org-1');
    expect(res.roleContext).toBe('teacher');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/dashboard', {
      method: 'GET',
      retryTransient: false,
      query: undefined,
      headers: { 'X-Platform-Organization': 'org-1' },
      signal: undefined,
    });
  });

  it('uses localized dashboard titles and badges while preserving the module payload', async () => {
    const notice = {
      id: 'notice-1',
      title: 'Algebra',
      displayTitle: 'Опубликовано домашнее задание — Algebra',
    };
    const device = {
      id: 'device-1',
      name: 'Computer 2',
      status: 'OFFLINE',
      badge: 'Не в сети',
    };
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      organizationId: 'org-1',
      widgets: [
        { id: 'notifications.unread', data: { items: [notice] } },
        { id: 'device_management.alerts', data: { items: [device] } },
      ],
    });

    const { widgets } = await workspaceApi.getDashboard('org-1');
    expect(widgets[0]?.items?.[0]?.title).toBe(notice.displayTitle);
    expect(widgets[0]?.data).toEqual({ items: [notice] });
    expect(widgets[1]?.items?.[0]).toMatchObject({
      title: device.name,
      badge: device.badge,
      status: device.status,
    });
  });

  it('passes the chosen student view without changing the organization scope', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      organizationId: 'org-1',
      roleContext: 'parent',
      widgets: [],
    });
    const signal = new AbortController().signal;
    await workspaceApi.getDashboard('org-1', { studentId: 'student-1', view: 'student', signal });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/dashboard', {
      method: 'GET',
      retryTransient: false,
      query: { studentId: 'student-1', view: 'student' },
      headers: { 'X-Platform-Organization': 'org-1' },
      signal,
    });
  });

  it('sends search params without "all" category', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      query: 'algebra',
      category: 'all',
      total: 1,
      items: [],
      facets: {},
    });

    await workspaceApi.search({ q: 'algebra', category: 'all', scope: 'all', limit: 20 });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/search', {
      method: 'GET',
      query: { q: 'algebra', category: undefined, limit: 20, offset: undefined, scope: 'all' },
      headers: undefined,
      signal: undefined,
    });
  });

  it('executes actions, manages operations and trash', async () => {
    const receipt = { organizationId: 'org-1', actionKey: 'chat.pin', revision: 2 };
    vi.mocked(coreAdminHttp.request)
      .mockResolvedValueOnce({
        ...receipt,
        id: 'op-0',
        actionKey: 'trash.empty',
        status: 'completed',
      })
      .mockResolvedValueOnce({ ...receipt, id: 'op-1', status: 'undone' })
      .mockResolvedValueOnce({ ...receipt, id: 'op-2', status: 'cancelled' })
      .mockResolvedValueOnce({ ...receipt, id: 'op-3', status: 'completed' })
      .mockResolvedValue({ ok: true });

    await workspaceApi.executeAction({
      actionCode: 'trash.empty',
      confirmed: true,
      organizationId: 'org-1',
    });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/actions/execute', {
      method: 'POST',
      body: { actionCode: 'trash.empty', confirmed: true },
      headers: { 'X-Platform-Organization': 'org-1' },
      signal: undefined,
    });

    await workspaceApi.undoOperation('op-1');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/operations/op-1/undo', {
      method: 'POST',
      body: {},
      headers: undefined,
    });

    await workspaceApi.cancelOperation('op-2');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/operations/op-2/cancel', {
      method: 'POST',
      body: {},
      headers: undefined,
    });

    await workspaceApi.retryOperation('op-3');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/operations/op-3/retry', {
      method: 'POST',
      body: {},
      headers: undefined,
    });

    await workspaceApi.restoreTrashItem('tr-1', { renameOnConflict: true });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/trash/tr-1/restore', {
      method: 'POST',
      body: { renameOnConflict: true },
      headers: undefined,
    });

    await workspaceApi.purgeTrashItem('tr-1');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/trash/tr-1', {
      method: 'DELETE',
      headers: undefined,
    });

    await workspaceApi.emptyTrash('org-1');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/trash/empty', {
      method: 'POST',
      body: {},
      headers: { 'X-Platform-Organization': 'org-1' },
    });

    await workspaceApi.emptyOrganizationTrash('org-1');
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/trash/empty-organization', {
      method: 'POST',
      body: { confirmed: true },
      headers: { 'X-Platform-Organization': 'org-1' },
    });
  });

  it('rejects missing, stale or mismatched action receipts', async () => {
    const operation = {
      id: 'op',
      organizationId: 'org',
      actionKey: 'trash.empty',
      status: 'completed',
      revision: 1,
    };
    for (const invalid of [
      { ok: true },
      { ...operation, id: '' },
      { ...operation, organizationId: 'other' },
      { ...operation, status: 'pending' },
      { ...operation, actionKey: 'chat.pin' },
      { ...operation, revision: -1 },
    ]) {
      vi.mocked(coreAdminHttp.request).mockResolvedValueOnce(invalid);
      await expect(
        workspaceApi.executeAction({
          organizationId: 'org',
          actionCode: 'trash.empty',
          confirmed: true,
        }),
      ).rejects.toBeInstanceOf(ApiResponseError);
    }
    vi.mocked(coreAdminHttp.request).mockResolvedValue(operation);
    await expect(workspaceApi.undoOperation('op', 'org')).rejects.toBeInstanceOf(ApiResponseError);
    await expect(workspaceApi.cancelOperation('op', 'org')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
    await expect(workspaceApi.retryOperation('other', 'org')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({ items: [operation] });
    await expect(workspaceApi.listOperations({ organizationId: 'other' })).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });

  it('groups both kinds of files and real activity definitions in trash', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      items: [
        { entityType: 'media.asset', category: 'documents' },
        { entityType: 'storage.file' },
        { entityType: 'activity.definition' },
      ],
    });
    expect((await workspaceApi.listTrash()).items.map((item) => item.category)).toEqual([
      'files',
      'files',
      'activities',
    ]);
  });

  it('requests trash thumbnails as organization-scoped blobs', async () => {
    const signal = new AbortController().signal;
    const thumbnail = new Blob(['image fixture'], { type: 'image/png' });
    vi.mocked(coreAdminHttp.binary).mockResolvedValueOnce(thumbnail);

    await expect(workspaceApi.getTrashThumbnail('trash-1', 'org-1', signal)).resolves.toBe(
      thumbnail,
    );
    expect(coreAdminHttp.binary).toHaveBeenCalledWith(
      '/workspace/trash/trash-1/thumbnail',
      { 'X-Platform-Organization': 'org-1' },
      signal,
    );
  });

  it('enables previews only for confirmed thumbnails and accepts older trash lists', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      items: [
        { id: 'ready', entityType: 'media.asset', thumbnailAvailable: true },
        { id: 'old', entityType: 'media.asset' },
        { id: 'pending', entityType: 'media.asset', thumbnailAvailable: false },
      ],
    });

    const { items } = await workspaceApi.listTrash({ organizationId: 'org-1' });
    expect(items.map(({ thumbnailAvailable }) => thumbnailAvailable)).toEqual([true, false, false]);
  });

  it('sends one preference and preserves organization overrides alongside global values', async () => {
    const headers = { 'X-Platform-Organization': 'org-1' };
    const signal = new AbortController().signal;
    const key = 'defaultScope';
    const updatedAt = '2026-12-13T12:00:00Z';
    const result = {
      preferences: { defaultScope: 'all' },
      items: [
        { key, updatedAt, value: 'all', organizationId: 'org-1' },
        { key, updatedAt, value: 'current', organizationId: null },
      ],
    };
    vi.mocked(coreAdminHttp.request)
      .mockResolvedValueOnce({ preferences: [], items: [] })
      .mockResolvedValueOnce(result);
    await expect(workspaceApi.getPreferences('org-1', signal)).resolves.toEqual({
      preferences: {},
      items: [],
    });
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/preferences', {
      method: 'GET',
      headers,
      signal,
    });
    const preference = { key, value: 'all', scope: 'organization' } as const;
    await expect(workspaceApi.updatePreferences(preference, 'org-1')).resolves.toEqual(result);
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/workspace/preferences', {
      method: 'PUT',
      body: { key: 'defaultScope', value: 'all', scope: 'organization' },
      headers,
    });
  });

  it('rejects preferences from another organization', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      preferences: { theme: 'dark' },
      items: [
        { key: 'theme', value: 'dark', updatedAt: '2026-12-13T12:00:00Z', organizationId: 'org-2' },
      ],
    });
    await expect(workspaceApi.getPreferences('org-1')).rejects.toBeInstanceOf(ApiResponseError);
  });

  it('extracts restore conflict, confirmation required, and undo window expired errors', () => {
    const conflictErr = new ApiError(409, 'restore_conflict', 'Name exists', null, {
      error: 'restore_conflict',
      message: 'Name exists',
      conflictField: 'name',
      existingId: 'file-1',
      suggestedName: 'notes (restored).txt',
    });
    expect(extractRestoreConflict(conflictErr)).toEqual({
      error: 'restore_conflict',
      message: 'Name exists',
      conflictField: 'name',
      existingId: 'file-1',
      suggestedName: 'notes (restored).txt',
    });

    const confirmErr = new ApiError(422, 'confirmation_required', 'Confirmation needed');
    expect(isConfirmationRequiredError(confirmErr)).toBe(true);

    const expiredErr = new ApiError(409, 'undo_window_expired', 'Too late');
    expect(isUndoWindowExpiredError(expiredErr)).toBe(true);
  });
});
