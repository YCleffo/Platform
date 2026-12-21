import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';

export interface NotificationItem {
  id: string;
  category: string;
  kind: string;
  title: string;
  body: string;
  roomId: string | null;
  messageId: string | null;
  resourceType: string | null;
  resourceId: string | null;
  resourcePath: string | null;
  resourceAvailable?: boolean;
  fileName?: string;
  parentStudentId: string | null;
  priority: 'low' | 'normal' | 'high' | 'urgent';
  payload: Record<string, unknown> | [];
  createdAt: string;
  readAt: string | null;
  archivedAt?: string | null;
  groupKey?: string | null;
}

export interface NotificationGroup {
  groupKey: string;
  latestAt: string;
  category: string;
  count: number;
  unreadCount: number;
  items: NotificationItem[];
}

export interface PushStatusInfo {
  configured: boolean;
  active?: boolean;
  status:
    | 'active'
    | 'permission_denied'
    | 'not_configured'
    | 'delivery_unavailable'
    | 'unsupported'
    | 'unsubscribed';
  reason?: string;
  vapidPublicKey?: string | null;
  subscriptionCount?: number;
  previewMode?: 'generic' | 'title' | 'full';
}

export interface PushSubscriptionInfo {
  id: string;
  deviceLabel: string;
  createdAt: string;
  updatedAt: string;
  lastSuccessAt: string | null;
  lastFailureAt: string | null;
  lastFailureCode: string | null;
}

export interface NotificationListResponse {
  items: NotificationItem[];
  groups?: NotificationGroup[];
  hasMore: boolean;
  offset: number;
  total?: number;
  unreadCount: number;
  pushStatus?: PushStatusInfo;
}

export interface NotificationListOptions {
  offset?: number;
  limit?: number;
  category?: string;
  q?: string;
  searchKinds?: readonly string[];
  includeTotal?: boolean;
  unreadOnly?: boolean;
  grouped?: boolean;
  includeArchived?: boolean;
  subscriptionId?: string;
}

export interface NotificationPreference {
  category: string;
  inApp: boolean;
  realtime: boolean;
  webPush: boolean;
  email: boolean;
  sound: boolean;
}

export interface NotificationDeliverySettings {
  quietStart: string | null;
  quietEnd: string | null;
  timezone: string;
  displayToasts: boolean;
  vibrate: boolean;
  emailAvailable?: boolean;
  quiet?: boolean;
}

export type BillingRecipientStatus =
  | { status: 'disabled' }
  | { status: 'none'; address: string; bindingId: null }
  | { status: 'confirmed' | 'pending' | 'revoking'; address: string; bindingId: string };

export const notificationsApi = {
  billingRecipient(organizationId: string, signal?: AbortSignal): Promise<BillingRecipientStatus> {
    return coreAdminHttp.request(
      `/notifications/billing-recipients/${encodeURIComponent(organizationId)}`,
      {
        method: 'GET',
        signal,
        retryTransient: false,
        headers: organizationHeaders(organizationId),
      },
    );
  },
  confirmBillingRecipient(organizationId: string, bindingId: string): Promise<{ confirmed: true }> {
    return coreAdminHttp.request(
      `/notifications/billing-recipients/${encodeURIComponent(organizationId)}/${encodeURIComponent(bindingId)}`,
      {
        method: 'PUT',
        body: {},
        headers: organizationHeaders(organizationId),
      },
    );
  },
  revokeBillingRecipient(organizationId: string, bindingId: string): Promise<{ revoked: true }> {
    return coreAdminHttp.request(
      `/notifications/billing-recipients/${encodeURIComponent(organizationId)}/${encodeURIComponent(bindingId)}`,
      {
        method: 'DELETE',
        headers: organizationHeaders(organizationId),
      },
    );
  },
  deliverySettings(
    organizationId: string,
    signal?: AbortSignal,
  ): Promise<NotificationDeliverySettings> {
    return coreAdminHttp.request('/notifications/delivery-settings', {
      method: 'GET',
      retryTransient: false,
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  saveDeliverySettings(
    organizationId: string,
    body: NotificationDeliverySettings,
  ): Promise<NotificationDeliverySettings> {
    return coreAdminHttp.request('/notifications/delivery-settings', {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body,
    });
  },

  resolvePushClick(
    token: string,
    signal: AbortSignal,
  ): Promise<{ organizationId: string; item: NotificationItem; parentStudentId?: string | null }> {
    return coreAdminHttp.request('/notifications/push-click/' + encodeURIComponent(token), {
      method: 'GET',
      signal,
    });
  },

  summary(
    organizationId: string,
    studentId?: string,
    signal?: AbortSignal,
  ): Promise<{ unreadCount: number }> {
    return coreAdminHttp.request('/notifications/summary', {
      method: 'GET',
      retryTransient: false,
      headers: organizationHeaders(organizationId, studentId),
      signal,
    });
  },

  async list(
    organizationId: string,
    params?: NotificationListOptions,
    signal?: AbortSignal,
    studentId?: string,
  ): Promise<NotificationListResponse> {
    const q = new URLSearchParams();
    if (params?.offset) q.set('offset', String(params.offset));
    if (params?.limit) q.set('limit', String(params.limit));
    if (params?.category) q.set('category', params.category);
    if (params?.q) q.set('q', params.q);
    if (params?.searchKinds?.length) q.set('searchKinds', params.searchKinds.join(','));
    if (params?.includeTotal) q.set('includeTotal', '1');
    if (params?.unreadOnly) q.set('unreadOnly', '1');
    if (params?.subscriptionId) q.set('subscriptionId', params.subscriptionId);
    if (params?.includeArchived) q.set('includeArchived', '1');
    if (params?.grouped) q.set('grouped', '1');
    const qs = q.toString();
    return coreAdminHttp.request<NotificationListResponse>(`/notifications${qs ? '?' + qs : ''}`, {
      method: 'GET',
      retryTransient: false,
      headers: organizationHeaders(organizationId, studentId),
      signal,
    });
  },

  async markRead(
    organizationId: string,
    id: string,
    studentId?: string,
    signal?: AbortSignal,
  ): Promise<{ read: boolean; unreadCount: number }> {
    return coreAdminHttp.request(`/notifications/${encodeURIComponent(id)}/read`, {
      method: 'POST',
      headers: organizationHeaders(organizationId, studentId),
      body: {},
      signal,
    });
  },

  async markAllRead(
    organizationId: string,
    category?: string,
    studentId?: string,
    signal?: AbortSignal,
  ): Promise<{ readAll: boolean; unreadCount: number }> {
    return coreAdminHttp.request('/notifications/read-all', {
      method: 'POST',
      headers: organizationHeaders(organizationId, studentId),
      body: category ? { category } : {},
      signal,
    });
  },

  async bulkRead(
    organizationId: string,
    payload: { ids?: string[]; category?: string; read?: boolean },
    studentId?: string,
  ): Promise<{ updatedCount: number; unreadCount: number; ids: string[] }> {
    const res = await coreAdminHttp.request<{
      updated: number;
      unreadCount: number;
      ids: string[];
    }>('/notifications/bulk-read', {
      method: 'POST',
      headers: organizationHeaders(organizationId, studentId),
      body: payload,
    });
    return { updatedCount: res.updated, unreadCount: res.unreadCount, ids: res.ids };
  },

  async bulkArchive(
    organizationId: string,
    payload: { ids?: string[]; category?: string; readOnly?: boolean; archived?: boolean },
    studentId?: string,
  ): Promise<{ archivedCount: number; unreadCount: number; ids: string[] }> {
    const res = await coreAdminHttp.request<{
      archived: number;
      unreadCount: number;
      ids: string[];
    }>('/notifications/bulk-archive', {
      method: 'POST',
      headers: organizationHeaders(organizationId, studentId),
      body: payload,
    });
    return { archivedCount: res.archived, unreadCount: res.unreadCount, ids: res.ids };
  },

  async getPreferences(
    organizationId: string,
    signal?: AbortSignal,
  ): Promise<{ items: NotificationPreference[] }> {
    return coreAdminHttp.request('/notifications/preferences', {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async updatePreference(
    organizationId: string,
    pref: Pick<NotificationPreference, 'category'> &
      Partial<Omit<NotificationPreference, 'category'>>,
  ): Promise<{ items: NotificationPreference[] }> {
    return coreAdminHttp.request('/notifications/preferences', {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: pref,
    });
  },

  async registerPushSubscription(
    organizationId: string,
    sub: { endpoint: string; p256dh?: string; authSecret?: string; deviceLabel?: string },
  ): Promise<{ id: string; registered: boolean }> {
    return coreAdminHttp.request('/notifications/push-subscriptions', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: sub,
    });
  },

  async revokePushSubscription(
    organizationId: string,
    id: string,
    signal?: AbortSignal,
  ): Promise<void> {
    await coreAdminHttp.request(`/notifications/push-subscriptions/${encodeURIComponent(id)}`, {
      method: 'DELETE',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async listPushSubscriptions(organizationId: string): Promise<{ items: PushSubscriptionInfo[] }> {
    return coreAdminHttp.request('/notifications/push-subscriptions', {
      method: 'GET',
      headers: organizationHeaders(organizationId),
    });
  },
};
