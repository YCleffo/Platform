import { ApiError, ApiResponseError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';
import { readPreferences, type WorkspacePreferences } from './workspacePreferences';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
export type { WorkspacePreferences } from './workspacePreferences';

export interface WorkspaceSummaryItem {
  key: string;
  label: string;
  value: number | string;
  route?: string;
  badge?: string;
  tone?: 'default' | 'primary' | 'success' | 'warning' | 'danger';
}

export interface WorkspaceWidgetItem {
  id: string;
  title: string;
  subtitle?: string;
  route?: string;
  status?: string;
  updatedAt?: string;
  dueAt?: string;
  badge?: string;
  metadata?: Record<string, unknown>;
}

export interface WorkspaceDashboardWidget {
  id: string;
  kind: string;
  title: string;
  description?: string;
  route?: string;
  emptyText?: string;
  items?: WorkspaceWidgetItem[];
  data?: Record<string, unknown>;
}

export interface WorkspaceQuickAction {
  id: string;
  actionCode?: string;
  title: string;
  description?: string;
  route?: string;
  permission?: string;
  module?: string;
  dangerous?: boolean;
  icon?: string;
}

export interface WorkspaceActivityEntry {
  id: string;
  type?: string;
  title: string;
  subtitle?: string;
  category?: string;
  route?: string;
  createdAt: string;
  status?: string;
}

export interface WorkspaceDashboardResponse {
  organizationId: string | null;
  accountId: string;
  roleContext: string;
  availableModules: string[];
  unavailableProviders?: string[];
  summary: Record<string, number | string> | WorkspaceSummaryItem[];
  widgets: WorkspaceDashboardWidget[];
  quickActions: WorkspaceQuickAction[];
  recentActivity: WorkspaceActivityEntry[];
}

export interface WorkspaceContext {
  organizations: { id: string; name: string }[];
  availableModules: string[];
  notificationsAvailable?: boolean;
}

export type WorkspaceSearchCategory =
  | 'all'
  | 'users'
  | 'orgs'
  | 'students'
  | 'teachers'
  | 'groups'
  | 'lessons'
  | 'homework'
  | 'tests'
  | 'documents'
  | 'files'
  | 'chats'
  | 'messages'
  | 'devices'
  | 'sections';

export type WorkspaceSearchScope = 'current_org' | 'all';

export interface WorkspaceSearchItem {
  id: string;
  entityType: string;
  entityId: string;
  category: string;
  title: string;
  subtitle?: string | null;
  snippet?: string | null;
  route: string;
  module?: string | null;
  organizationId?: string | null;
  updatedAt?: string | null;
  score?: number;
  metadata?: Record<string, unknown>;
}

export interface WorkspaceSearchResponse {
  query: string;
  category: string;
  total: number;
  items: WorkspaceSearchItem[];
  facets: Record<string, number>;
  hasMore?: boolean;
}

const operationStatuses = [
  'pending',
  'queued',
  'running',
  'undoable',
  'scheduled',
  'deferred',
  'completed',
  'committed',
  'failed',
  'cancelled',
  'undone',
] as const;
export type WorkspaceOperationStatus = (typeof operationStatuses)[number];

const operationModes = ['immediate', 'reversible', 'deferred', 'background'] as const;
type WorkspaceOperationMode = (typeof operationModes)[number];

export interface WorkspaceOperation {
  id: string;
  actionCode: string;
  title: string;
  description?: string | null;
  status: WorkspaceOperationStatus;
  mode?: WorkspaceOperationMode;
  revision?: number;
  progress?: number | null;
  canUndo?: boolean;
  undoDeadline?: string | null;
  canCancel?: boolean;
  canRetry?: boolean;
  errorMessage?: string | null;
  errorCode?: string | null;
  scheduledFor?: string | null;
  entityType?: string | null;
  entityId?: string | null;
  organizationId?: string | null;
  createdAt: string;
  updatedAt: string;
  completedAt?: string | null;
  metadata?: Record<string, unknown>;
}

export interface WorkspaceOperationsResponse {
  items: WorkspaceOperation[];
  activeCount: number;
  total: number;
  hasMore?: boolean;
}

export interface ExecuteWorkspaceActionPayload {
  actionCode: string;
  targetType?: string;
  targetId?: string;
  organizationId?: string;
  confirmed?: boolean;
  mode?: Exclude<WorkspaceOperationMode, 'background'>;
  delaySeconds?: number;
  params?: Record<string, unknown>;
}

export interface ExecuteWorkspaceActionResponse {
  operation: WorkspaceOperation;
  result?: unknown;
  undoToken?: string;
}

export interface TrashItem {
  id: string;
  entityType: string;
  entityId: string;
  category: string;
  title: string;
  subtitle?: string | null;
  originalPath?: string | null;
  organizationId?: string | null;
  deletedAt: string;
  expiresAt?: string | null;
  deletedBy?: string | null;
  canRestore?: boolean;
  thumbnailAvailable?: boolean;
  metadata?: Record<string, unknown>;
}

export interface TrashListResponse {
  items: TrashItem[];
  total: number;
  canEmptyOrganizationTrash?: boolean;
  hasMore?: boolean;
  offset?: number;
}

export interface RestoreConflictDetails {
  error: string;
  message: string;
  conflictField?: string;
  existingId?: string;
  suggestedName?: string;
}

function normalizeWorkspaceRoute(route: unknown): string | undefined {
  if (typeof route !== 'string' || route === '') return undefined;

  return route;
}

function asObject(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

export function normalizeWorkspaceOperation(rawInput: unknown): WorkspaceOperation | null {
  const envelope = asObject(rawInput);
  const raw =
    envelope.operation && typeof envelope.operation === 'object'
      ? asObject(envelope.operation)
      : envelope;
  const status = operationStatuses.find((value) => value === raw.status);
  const mode = operationModes.find((value) => value === raw.mode);
  const revision = raw.revision;
  const actionCode =
    typeof raw.actionCode === 'string'
      ? raw.actionCode
      : typeof raw.actionKey === 'string'
        ? raw.actionKey
        : '';
  if (
    typeof raw.id !== 'string' ||
    !raw.id.trim() ||
    !actionCode.trim() ||
    !status ||
    (raw.mode !== undefined && !mode) ||
    (revision !== undefined &&
      (typeof revision !== 'number' || !Number.isSafeInteger(revision) || revision < 1))
  )
    return null;
  return {
    id: raw.id,
    mode,
    revision,
    actionCode,
    title: typeof raw.title === 'string' && raw.title !== '' ? raw.title : actionCode,
    description: typeof raw.description === 'string' ? raw.description : null,
    status,
    progress: typeof raw.progress === 'number' ? raw.progress : null,
    canUndo: status === 'undoable' && raw.canUndo !== false,
    undoDeadline: typeof raw.undoDeadline === 'string' ? raw.undoDeadline : null,
    canCancel: raw.canCancel === true,
    canRetry: raw.canRetry === true,
    errorMessage: typeof raw.errorMessage === 'string' ? raw.errorMessage : null,
    errorCode: typeof raw.errorCode === 'string' ? raw.errorCode : null,
    scheduledFor:
      typeof raw.scheduledFor === 'string'
        ? raw.scheduledFor
        : typeof raw.executeAt === 'string'
          ? raw.executeAt
          : null,
    entityType: typeof raw.entityType === 'string' ? raw.entityType : null,
    entityId: typeof raw.entityId === 'string' ? raw.entityId : null,
    organizationId: typeof raw.organizationId === 'string' ? raw.organizationId : null,
    createdAt: typeof raw.createdAt === 'string' ? raw.createdAt : new Date().toISOString(),
    updatedAt: typeof raw.updatedAt === 'string' ? raw.updatedAt : new Date().toISOString(),
    completedAt:
      typeof raw.completedAt === 'string'
        ? raw.completedAt
        : typeof raw.finalizedAt === 'string'
          ? raw.finalizedAt
          : null,
  };
}

function requireOperation(
  raw: unknown,
  path: string,
  organizationId?: string | null,
  id?: string,
  statuses?: readonly WorkspaceOperationStatus[],
): WorkspaceOperation {
  const operation = normalizeWorkspaceOperation(raw);
  if (
    !operation ||
    (organizationId && organizationId !== operation.organizationId) ||
    (id !== undefined && id !== operation.id) ||
    (statuses && !statuses.includes(operation.status))
  ) {
    throw new ApiResponseError(path);
  }
  return operation;
}

function normalizeTrashCategory(entityType: string): string {
  switch (entityType) {
    case 'storage.file':
    case 'media.asset':
      return 'files';
    case 'activity.definition':
    case 'activity.item':
      return 'activities';
    case 'education.homework':
      return 'homework';
    default:
      return entityType;
  }
}

function normalizeTrashItem(rawInput: unknown): TrashItem {
  const raw = asObject(rawInput);
  const entityType = typeof raw.entityType === 'string' ? raw.entityType : 'files';
  return {
    ...(raw as Partial<TrashItem>),
    id: String(raw.id ?? ''),
    entityType,
    entityId: String(raw.entityId ?? ''),
    category: normalizeTrashCategory(entityType),
    title: typeof raw.title === 'string' ? raw.title : String(raw.entityId ?? ''),
    subtitle: typeof raw.subtitle === 'string' ? raw.subtitle : null,
    originalPath: typeof raw.originalPath === 'string' ? raw.originalPath : null,
    organizationId: typeof raw.organizationId === 'string' ? raw.organizationId : null,
    deletedAt: typeof raw.deletedAt === 'string' ? raw.deletedAt : new Date().toISOString(),
    expiresAt: typeof raw.expiresAt === 'string' ? raw.expiresAt : null,
    thumbnailAvailable: raw.thumbnailAvailable === true,
    deletedBy:
      typeof raw.deletedBy === 'string'
        ? raw.deletedBy
        : typeof raw.deletedByAccountId === 'string'
          ? raw.deletedByAccountId
          : null,
    canRestore:
      typeof raw.canRestore === 'boolean'
        ? raw.canRestore
        : raw.restoreStatus === undefined || raw.restoreStatus === 'trashed',
  };
}

function normalizeDashboard(rawInput: unknown): WorkspaceDashboardResponse {
  const raw = asObject(rawInput);
  let roleContext = 'member';
  if (typeof raw.roleContext === 'string') {
    roleContext = raw.roleContext;
  } else if (raw.roleContext && typeof raw.roleContext === 'object') {
    const rc = asObject(raw.roleContext);
    const edu = Array.isArray(rc.education) ? (rc.education as string[]) : [];
    const roles = Array.isArray(rc.roles) ? (rc.roles as string[]) : [];
    if (edu.length > 0) roleContext = edu.join(', ');
    else if (rc.isSuperadmin) roleContext = 'superadmin';
    else if (rc.isOrgAdmin) roleContext = 'org_admin';
    else if (roles.length > 0) roleContext = roles.join(', ');
  }

  const rawActions = Array.isArray(raw.quickActions) ? raw.quickActions : [];
  const quickActions: WorkspaceQuickAction[] = rawActions.map((entry, idx) => {
    const a = asObject(entry);
    return {
      ...(a as Partial<WorkspaceQuickAction>),
      id: String(a.id ?? a.key ?? `qa-${idx}`),
      title: String(a.title ?? a.label ?? a.key ?? ''),
      route: normalizeWorkspaceRoute(a.route),
    };
  });

  const rawWidgets = Array.isArray(raw.widgets) ? raw.widgets : [];
  const widgets: WorkspaceDashboardWidget[] = rawWidgets.map((entry, idx) => {
    const w = asObject(entry);
    let items = Array.isArray(w.items) ? (w.items as WorkspaceWidgetItem[]) : undefined;
    if (!items && w.data && typeof w.data === 'object') {
      const dataObj = asObject(w.data);
      if (Array.isArray(dataObj.items)) {
        items = (dataObj.items as unknown[]).map((sub, subIdx) => {
          const s = asObject(sub);
          return {
            id: String(s.id ?? `item-${subIdx}`),
            title: String(s.displayTitle ?? s.title ?? s.actionKey ?? s.name ?? s.id ?? ''),
            badge: typeof s.badge === 'string' ? s.badge : undefined,
            subtitle: typeof s.subtitle === 'string' ? s.subtitle : undefined,
            route: normalizeWorkspaceRoute(s.route),
            status: typeof s.status === 'string' ? s.status : undefined,
          };
        });
      }
    }
    return {
      ...(w as Partial<WorkspaceDashboardWidget>),
      id: String(w.id ?? `widget-${idx}`),
      kind: String(w.kind ?? w.module ?? 'card'),
      title: String(w.title ?? ''),
      route: normalizeWorkspaceRoute(w.route),
      items,
    };
  });

  const rawRecent = Array.isArray(raw.recentActivity) ? raw.recentActivity : [];
  const recentActivity: WorkspaceActivityEntry[] = rawRecent.map((entry, idx) => {
    const r = asObject(entry);
    return {
      ...(r as Partial<WorkspaceActivityEntry>),
      id: String(r.id ?? `act-${idx}`),
      title: String(r.title ?? ''),
      category:
        typeof r.category === 'string'
          ? r.category
          : typeof r.module === 'string'
            ? r.module
            : undefined,
      route: normalizeWorkspaceRoute(r.route),
      createdAt: String(r.createdAt ?? r.occurredAt ?? new Date().toISOString()),
    };
  });

  return {
    organizationId: typeof raw.organizationId === 'string' ? raw.organizationId : null,
    accountId: String(raw.accountId ?? ''),
    roleContext,
    availableModules: Array.isArray(raw.availableModules) ? (raw.availableModules as string[]) : [],
    unavailableProviders: Array.isArray(raw.unavailableProviders)
      ? raw.unavailableProviders.filter((code): code is string => typeof code === 'string')
      : [],
    summary: (raw.summary as WorkspaceDashboardResponse['summary']) ?? {},
    widgets,
    quickActions,
    recentActivity,
  };
}

function normalizeSearchResponse(rawInput: unknown): WorkspaceSearchResponse {
  const raw = asObject(rawInput);
  const facetsRaw = asObject(raw.facets) as Record<string, number>;
  const facets: Record<string, number> = { ...facetsRaw };
  if (typeof facets.people === 'number' && facets.users === undefined) facets.users = facets.people;
  if (typeof facets.organizations === 'number' && facets.orgs === undefined)
    facets.orgs = facets.organizations;
  if (typeof facets.activities === 'number' && facets.tests === undefined)
    facets.tests = facets.activities;
  return {
    query: String(raw.query ?? ''),
    category: String(raw.category ?? 'all'),
    total: typeof raw.total === 'number' ? raw.total : 0,
    items: Array.isArray(raw.items)
      ? (raw.items as WorkspaceSearchItem[]).map((item) => ({
          ...item,
          route: normalizeWorkspaceRoute(item.route) ?? '',
        }))
      : [],
    facets,
    hasMore: raw.hasMore === true,
  };
}

export function extractRestoreConflict(error: unknown): RestoreConflictDetails | null {
  if (!(error instanceof ApiError) || error.status !== 409) return null;
  const meta = error.meta ?? {};
  const code = typeof meta.error === 'string' ? meta.error : error.code;
  if (code !== 'restore_conflict' && !('suggestedName' in meta) && !('conflictField' in meta)) {
    return null;
  }
  return {
    error: code,
    message: typeof meta.message === 'string' ? meta.message : error.message,
    conflictField: typeof meta.conflictField === 'string' ? meta.conflictField : undefined,
    existingId: typeof meta.existingId === 'string' ? meta.existingId : undefined,
    suggestedName: typeof meta.suggestedName === 'string' ? meta.suggestedName : undefined,
  };
}

export function isConfirmationRequiredError(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 422) return false;
  return error.code === 'confirmation_required' || error.meta?.error === 'confirmation_required';
}

export function isUndoWindowExpiredError(error: unknown): boolean {
  if (!(error instanceof ApiError) || error.status !== 409) return false;
  return error.code === 'undo_window_expired' || error.meta?.error === 'undo_window_expired';
}

export interface WorkspaceCapabilities {
  modules: Record<string, boolean>;
  features: Record<string, boolean>;
  limits: Record<string, number>;
}

function booleanMap(value: unknown): boolean {
  return isRecord(value) && Object.values(value).every((item) => typeof item === 'boolean');
}

export const workspaceApi = {
  async getCapabilities(
    organizationId: string | null,
    signal?: AbortSignal,
  ): Promise<WorkspaceCapabilities> {
    const path = '/auth/me/capabilities';
    const capabilities = await coreAdminHttp.request<WorkspaceCapabilities | null>(path, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
      retryTransient: false,
    });
    if (
      !capabilities ||
      !booleanMap(capabilities.modules) ||
      !booleanMap(capabilities.features) ||
      !isRecord(capabilities.limits) ||
      !Object.values(capabilities.limits).every(
        (limit) => Number.isSafeInteger(limit) && limit >= 0,
      )
    )
      throw new ApiResponseError(path);
    return capabilities;
  },
  async getContext(signal?: AbortSignal): Promise<WorkspaceContext> {
    const path = '/workspace/context';
    const context = await coreAdminHttp.request<WorkspaceContext | null>(path, {
      method: 'GET',
      signal,
      retryTransient: false,
    });
    if (
      !context ||
      !Array.isArray(context.organizations) ||
      !Array.isArray(context.availableModules) ||
      !context.organizations.every(
        (item) => item && typeof item.id === 'string' && typeof item.name === 'string',
      ) ||
      !context.availableModules.every((code) => typeof code === 'string') ||
      (context.notificationsAvailable !== undefined &&
        typeof context.notificationsAvailable !== 'boolean')
    )
      throw new ApiResponseError(path);
    return context;
  },
  async getDashboard(
    organizationId?: string | null,
    signalOrOptions?: AbortSignal | { signal?: AbortSignal; studentId?: string; view?: 'student' },
  ): Promise<WorkspaceDashboardResponse> {
    const isSignal = typeof AbortSignal !== 'undefined' && signalOrOptions instanceof AbortSignal;
    const opts = isSignal
      ? undefined
      : (signalOrOptions as
          { signal?: AbortSignal; studentId?: string; view?: 'student' } | undefined);
    const signal = isSignal ? (signalOrOptions as AbortSignal) : opts?.signal;
    const studentId = opts?.studentId;
    const view = opts?.view;
    const raw = await coreAdminHttp.request<WorkspaceDashboardResponse>('/workspace/dashboard', {
      method: 'GET',
      retryTransient: false,
      query: studentId || view ? { studentId, view } : undefined,
      headers: organizationHeaders(organizationId),
      signal,
    });
    return normalizeDashboard(raw);
  },

  async search(
    params: {
      q: string;
      category?: string;
      limit?: number;
      offset?: number;
      scope?: WorkspaceSearchScope;
      organizationId?: string | null;
    },
    signal?: AbortSignal,
  ): Promise<WorkspaceSearchResponse> {
    const raw = await coreAdminHttp.request<WorkspaceSearchResponse>('/workspace/search', {
      method: 'GET',
      query: {
        q: params.q,
        category: params.category && params.category !== 'all' ? params.category : undefined,
        limit: params.limit,
        offset: params.offset,
        scope: params.scope,
      },
      headers: organizationHeaders(params.organizationId),
      signal,
    });
    return normalizeSearchResponse(raw);
  },

  async executeAction(
    payload: ExecuteWorkspaceActionPayload,
    signal?: AbortSignal,
  ): Promise<ExecuteWorkspaceActionResponse> {
    const { organizationId, ...body } = payload;
    const path = '/workspace/actions/execute';
    const raw = await coreAdminHttp.request<ExecuteWorkspaceActionResponse | WorkspaceOperation>(
      path,
      {
        method: 'POST',
        body,
        headers: organizationHeaders(organizationId),
        signal,
      },
    );
    const obj = asObject(raw);
    const expected = {
      immediate: 'completed',
      reversible: 'undoable',
      deferred: 'pending',
    } as const;
    const mode = body.mode ?? 'immediate';
    const operation = requireOperation(raw, path, organizationId, undefined, [expected[mode]]);
    if (operation.actionCode !== body.actionCode || (operation.mode && operation.mode !== mode))
      throw new ApiResponseError(path);
    return {
      operation,
      result: obj.result,
      undoToken: typeof obj.undoToken === 'string' ? obj.undoToken : undefined,
    };
  },

  async saveUpload(organizationId: string, batchId: string): Promise<WorkspaceOperation> {
    const raw = await coreAdminHttp.request<unknown>('/workspace/operations', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: {
        actionKey: 'media.upload',
        entityType: 'workspace.upload',
        entityId: batchId,
        status: 'completed',
      },
    });
    const op = requireOperation(raw, '/workspace/operations', organizationId);
    if (
      op.actionCode !== 'media.upload' ||
      op.entityType !== 'workspace.upload' ||
      op.entityId !== batchId ||
      op.status !== 'completed'
    ) {
      throw new ApiResponseError('/workspace/operations');
    }
    return op;
  },

  async listOperations(
    params?: { status?: string; limit?: number; offset?: number; organizationId?: string | null },
    signal?: AbortSignal,
  ): Promise<WorkspaceOperationsResponse> {
    const raw = await coreAdminHttp.request<WorkspaceOperationsResponse>('/workspace/operations', {
      method: 'GET',
      query: {
        status: params?.status,
        limit: params?.limit,
        offset: params?.offset,
      },
      headers: organizationHeaders(params?.organizationId),
      signal,
    });
    const obj = asObject(raw);
    const path = '/workspace/operations';
    if (!Array.isArray(obj.items)) throw new ApiResponseError(path);
    const items = obj.items.map((item) => requireOperation(item, path, params?.organizationId));
    const activeCount =
      typeof obj.activeCount === 'number'
        ? obj.activeCount
        : items.filter((op) =>
            ['pending', 'queued', 'running', 'undoable', 'scheduled', 'deferred'].includes(
              op.status,
            ),
          ).length;
    return {
      items,
      activeCount,
      hasMore: obj.hasMore === true,
      total: typeof obj.total === 'number' ? obj.total : items.length,
    };
  },

  async undoOperation(
    id: string,
    organizationId?: string | null,
  ): Promise<{ operation: WorkspaceOperation; restored: boolean }> {
    const path = `/workspace/operations/${encodeURIComponent(id)}/undo`;
    const raw = await coreAdminHttp.request<Record<string, unknown>>(path, {
      method: 'POST',
      body: {},
      headers: organizationHeaders(organizationId),
    });
    const operation = requireOperation(raw, path, organizationId, id, ['undone']);
    if (raw.restored === false) throw new ApiResponseError(path);
    return { operation, restored: true };
  },

  async cancelOperation(
    id: string,
    organizationId?: string | null,
  ): Promise<{ operation: WorkspaceOperation; cancelled: boolean }> {
    const path = `/workspace/operations/${encodeURIComponent(id)}/cancel`;
    const raw = await coreAdminHttp.request<Record<string, unknown>>(path, {
      method: 'POST',
      body: {},
      headers: organizationHeaders(organizationId),
    });
    const operation = requireOperation(raw, path, organizationId, id, ['cancelled']);
    if (raw.cancelled === false) throw new ApiResponseError(path);
    return { operation, cancelled: true };
  },

  async retryOperation(
    id: string,
    organizationId?: string | null,
  ): Promise<{ operation: WorkspaceOperation }> {
    const path = `/workspace/operations/${encodeURIComponent(id)}/retry`;
    const raw = await coreAdminHttp.request<Record<string, unknown>>(path, {
      method: 'POST',
      body: {},
      headers: organizationHeaders(organizationId),
    });
    const operation = requireOperation(raw, path, organizationId, id, ['completed', 'failed']);

    return { operation };
  },

  async getTrashThumbnail(id: string, organizationId: string, signal?: AbortSignal): Promise<Blob> {
    return coreAdminHttp.binary(
      `/workspace/trash/${encodeURIComponent(id)}/thumbnail`,
      organizationHeaders(organizationId) ?? {},
      signal,
    );
  },

  async listTrash(
    params?: { category?: string; limit?: number; offset?: number; organizationId?: string | null },
    signal?: AbortSignal,
  ): Promise<TrashListResponse> {
    const raw = await coreAdminHttp.request<TrashListResponse>('/workspace/trash', {
      method: 'GET',
      retryTransient: false,
      query: {
        category: params?.category && params.category !== 'all' ? params.category : undefined,
        limit: params?.limit,
        offset: params?.offset,
      },
      headers: organizationHeaders(params?.organizationId),
      signal,
    });
    const obj = asObject(raw);
    const items = Array.isArray(obj.items) ? obj.items.map(normalizeTrashItem) : [];
    return {
      items,
      canEmptyOrganizationTrash: obj.canEmptyOrganizationTrash === true,
      total: typeof obj.total === 'number' ? obj.total : items.length,
      ...(typeof obj.hasMore === 'boolean' ? { hasMore: obj.hasMore } : {}),
      ...(typeof obj.offset === 'number' ? { offset: obj.offset } : {}),
    };
  },

  async moveToTrash(payload: {
    entityType: string;
    entityId: string;
    category?: string;
    title?: string;
    organizationId?: string | null;
    metadata?: Record<string, unknown>;
  }): Promise<{ item: TrashItem; operation?: WorkspaceOperation }> {
    const { organizationId, ...body } = payload;
    const raw = await coreAdminHttp.request<Record<string, unknown>>('/workspace/trash', {
      method: 'POST',
      body,
      headers: organizationHeaders(organizationId),
    });
    const obj = asObject(raw);
    return {
      item: normalizeTrashItem(obj.item ?? obj),
      operation: obj.operation
        ? requireOperation(obj.operation, '/workspace/trash', organizationId)
        : undefined,
    };
  },

  async restoreTrashItem(
    id: string,
    options?: { renameOnConflict?: boolean; organizationId?: string | null },
  ): Promise<{ item: TrashItem; restored: boolean }> {
    const raw = await coreAdminHttp.request<Record<string, unknown>>(
      `/workspace/trash/${encodeURIComponent(id)}/restore`,
      {
        method: 'POST',
        body: options?.renameOnConflict ? { renameOnConflict: true } : {},
        headers: organizationHeaders(options?.organizationId),
      },
    );
    const obj = asObject(raw);
    return {
      item: normalizeTrashItem(obj.item ?? obj),
      restored: typeof obj.restored === 'boolean' ? obj.restored : obj.restoreStatus === 'restored',
    };
  },

  async purgeTrashItem(
    id: string,
    organizationId?: string | null,
  ): Promise<{ deleted: boolean; id: string }> {
    const raw = await coreAdminHttp.request<Record<string, unknown>>(
      `/workspace/trash/${encodeURIComponent(id)}`,
      {
        method: 'DELETE',
        headers: organizationHeaders(organizationId),
      },
    );
    const obj = asObject(raw);
    return {
      deleted: typeof obj.deleted === 'boolean' ? obj.deleted : Boolean(obj.purged),
      id: typeof obj.id === 'string' ? obj.id : id,
    };
  },

  async emptyTrash(organizationId?: string | null): Promise<{ purgedCount: number }> {
    return coreAdminHttp.request<{ purgedCount: number }>('/workspace/trash/empty', {
      method: 'POST',
      body: {},
      headers: organizationHeaders(organizationId),
    });
  },

  async emptyOrganizationTrash(organizationId: string): Promise<{ purgedCount: number }> {
    return coreAdminHttp.request<{ purgedCount: number }>('/workspace/trash/empty-organization', {
      method: 'POST',
      body: { confirmed: true },
      headers: organizationHeaders(organizationId),
    });
  },

  async getPreferences(
    organizationId: string | null,
    signal?: AbortSignal,
  ): Promise<WorkspacePreferences> {
    const data = await coreAdminHttp.request<unknown>('/workspace/preferences', {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
    return readPreferences(data, organizationId);
  },

  async updatePreferences(
    preference: { key: string; value: unknown; scope?: 'global' | 'organization' },
    organizationId: string | null,
    signal?: AbortSignal,
  ): Promise<WorkspacePreferences> {
    const data = await coreAdminHttp.request<unknown>('/workspace/preferences', {
      method: 'PUT',
      body: preference,
      headers: organizationHeaders(organizationId),
      ...(signal ? { signal } : {}),
    });
    return readPreferences(data, organizationId);
  },
};
