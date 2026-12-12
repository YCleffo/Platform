import { ApiError, ApiResponseError } from '../errors';
import { createHttpClient } from '../http';
import { coreAdminHttp } from './adminHttp';

const healthChecks = ['live', 'ready', 'storage'] as const;
export interface ServiceHealthItem {
  check: (typeof healthChecks)[number];
  status: 'healthy' | 'unhealthy' | 'unknown';
  latencyMs: number | null;
  lastCheckedAt: string;
}

export interface CoreDiskCapacity {
  freeBytes: number;
  totalBytes: number;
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

function probeSignal(signal?: AbortSignal): AbortSignal {
  const timeout = AbortSignal.timeout(5000);
  return signal ? AbortSignal.any([signal, timeout]) : timeout;
}

async function measureHealth(
  check: ServiceHealthItem['check'],
  signal?: AbortSignal,
): Promise<ServiceHealthItem> {
  const start = performance.now();
  let status: ServiceHealthItem['status'];
  try {
    await healthHttp.get(check, {
      // Report this probe's result without hiding a 503 behind a retry.
      retryTransient: false,
      signal: probeSignal(signal),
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
  async getServicesHealth(signal?: AbortSignal): Promise<ServiceHealthItem[]> {
    return Promise.all(healthChecks.map((check) => measureHealth(check, signal)));
  },
  async getCoreDiskCapacity(signal?: AbortSignal): Promise<CoreDiskCapacity> {
    const path = '/core/diagnostics/disk';
    const value = await coreAdminHttp.request<unknown>(path, {
      method: 'GET',
      retryTransient: false,
      signal: probeSignal(signal),
    });
    if (
      !object(value) ||
      typeof value.freeBytes !== 'number' ||
      typeof value.totalBytes !== 'number' ||
      !Number.isSafeInteger(value.freeBytes) ||
      !Number.isSafeInteger(value.totalBytes) ||
      value.freeBytes < 0 ||
      value.totalBytes <= 0 ||
      value.freeBytes > value.totalBytes
    ) {
      throw new ApiResponseError(path);
    }
    return { freeBytes: value.freeBytes, totalBytes: value.totalBytes };
  },
};
