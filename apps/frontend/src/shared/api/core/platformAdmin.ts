import { ApiError } from '../errors';
import { createHttpClient } from '../http';

const healthChecks = ['live', 'ready', 'storage'] as const;
export interface ServiceHealthItem {
  check: (typeof healthChecks)[number];
  status: 'healthy' | 'unhealthy' | 'unknown';
  latencyMs: number | null;
  lastCheckedAt: string;
}

const object = (v: unknown): v is Record<string, unknown> =>
  typeof v === 'object' && v !== null && !Array.isArray(v);

const healthHttp = createHttpClient({
  baseUrl: '/health',
  credentials: 'omit',
  getAccessToken: () => null,
  getSessionEpoch: () => 0,
  refreshTokens: async () => ({ status: 'stale' }),
  onUnauthorized: () => {},
});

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

export const platformAdminApi = {
  async getServicesHealth(): Promise<ServiceHealthItem[]> {
    return Promise.all(healthChecks.map(measureHealth));
  },
};
