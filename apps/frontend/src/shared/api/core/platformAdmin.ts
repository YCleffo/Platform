import { ApiError, ApiResponseError } from '../errors';
import { createHttpClient } from '../http';
import { coreAdminHttp } from './adminHttp';

export interface PlatformSuspiciousSession {
  id: string;
  accountId: string;
  accountEmail: string;
  ipAddress: string;
  userAgent: string;
  location: string;
  riskScore: 'low' | 'medium' | 'high';
  suspiciousReason: string;
  lastActiveAt: string;
  createdAt: string;
}

const healthChecks = ['live', 'ready', 'storage'] as const;
export interface ServiceHealthItem {
  check: (typeof healthChecks)[number];
  status: 'healthy' | 'unhealthy' | 'unknown';
  latencyMs: number | null;
  lastCheckedAt: string;
}

const object = (v: unknown): v is Record<string, unknown> =>
  typeof v === 'object' && v !== null && !Array.isArray(v);
const text = (v: unknown): v is string => typeof v === 'string' && v !== '';

const healthHttp = createHttpClient({
  baseUrl: '/health',
  credentials: 'omit',
  getAccessToken: () => null,
  getSessionEpoch: () => 0,
  refreshTokens: async () => ({ status: 'stale' }),
  onUnauthorized: () => {},
});

export function isPlatformSuspiciousSession(v: unknown): v is PlatformSuspiciousSession {
  return (
    object(v) &&
    text(v.id) &&
    text(v.accountId) &&
    text(v.accountEmail) &&
    text(v.ipAddress) &&
    text(v.userAgent) &&
    text(v.location) &&
    (v.riskScore === 'low' || v.riskScore === 'medium' || v.riskScore === 'high') &&
    text(v.suspiciousReason) &&
    text(v.lastActiveAt) &&
    text(v.createdAt)
  );
}

async function measureHealth(check: ServiceHealthItem['check']): Promise<ServiceHealthItem> {
  const start = performance.now();
  let status: ServiceHealthItem['status'];
  try {
    await healthHttp.get(check, {
      // Report this probe's result without hiding a 503 behind a retry.
      retryTransient: false,
      signal: AbortSignal.timeout(5000),
      validate: (payload) => object(payload) && payload.status === 'ok',
    });
    status = 'healthy';
  } catch (error) {
    status = error instanceof ApiError && error.status === 503 ? 'unhealthy' : 'unknown';
  }
  return {
    check,
    status,
    latencyMs: status === 'unknown' ? null : Math.round(performance.now() - start),
    lastCheckedAt: new Date().toISOString(),
  };
}

function checked<T>(value: unknown, valid: (v: unknown) => boolean, path: string): T {
  if (!valid(value)) throw new ApiResponseError(path);
  return value as T;
}

export const platformAdminApi = {
  async listSuspiciousSessions(): Promise<PlatformSuspiciousSession[]> {
    const path = '/core/security/suspicious-sessions';
    const res = await coreAdminHttp.get(path);
    return checked<{ items: PlatformSuspiciousSession[] }>(
      res,
      (v) => object(v) && Array.isArray(v.items) && v.items.every(isPlatformSuspiciousSession),
      path,
    ).items;
  },

  async revokeSession(sessionId: string): Promise<void> {
    const path = `/core/security/sessions/${encodeURIComponent(sessionId)}/revoke`;
    await coreAdminHttp.post(path);
  },

  async getServicesHealth(): Promise<ServiceHealthItem[]> {
    return Promise.all(healthChecks.map(measureHealth));
  },
};
