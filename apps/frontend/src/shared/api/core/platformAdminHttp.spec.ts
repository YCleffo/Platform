import { afterEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiResponseError } from '../errors';
import { platformAdminApi } from './platformAdmin';

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('platformAdminApi service health', () => {
  it('queries only the three same-origin probes without forwarding admin credentials', async () => {
    const adminAccessToken = vi
      .spyOn(coreAdminSession, 'accessToken')
      .mockReturnValue('fixture-admin-token');
    const fetcher = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(Response.json({ status: 'ok' }))
      .mockResolvedValueOnce(Response.json({ status: 'not_ready' }, { status: 503 }))
      .mockResolvedValueOnce(new Response('<html>SPA fallback</html>'));
    vi.stubGlobal('fetch', fetcher);

    const results = await platformAdminApi.getServicesHealth();

    expect(adminAccessToken).not.toHaveBeenCalled();
    expect(fetcher.mock.calls.map(([url]) => url)).toEqual(
      ['/health/live', '/health/ready', '/health/storage'].map(
        (path) => new URL(path, location.origin).href,
      ),
    );
    for (const [, request] of fetcher.mock.calls) {
      expect(request).toMatchObject({ method: 'GET', credentials: 'omit', cache: 'no-store' });
      expect(new Headers(request?.headers).has('Authorization')).toBe(false);
      expect(request?.signal).toBeInstanceOf(AbortSignal);
    }
    expect(results).toEqual([
      {
        check: 'live',
        status: 'healthy',
        latencyMs: expect.any(Number),
        lastCheckedAt: expect.any(String),
      },
      {
        check: 'ready',
        status: 'unhealthy',
        latencyMs: expect.any(Number),
        lastCheckedAt: expect.any(String),
      },
      { check: 'storage', status: 'unknown', latencyMs: null, lastCheckedAt: expect.any(String) },
    ]);
  });

  it('keeps HTTP and network failures honest without leaking probe details', async () => {
    const fetcher = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(Response.json({ status: 'error' }, { status: 401 }))
      .mockRejectedValueOnce(new TypeError('Network unavailable'))
      .mockResolvedValueOnce(
        Response.json({ status: 'not_ready', reason: 'storage-probe-detail' }, { status: 503 }),
      );
    vi.stubGlobal('fetch', fetcher);

    const results = await platformAdminApi.getServicesHealth();

    expect(fetcher).toHaveBeenCalledTimes(3);
    expect(results).toEqual([
      { check: 'live', status: 'unknown', latencyMs: null, lastCheckedAt: expect.any(String) },
      { check: 'ready', status: 'unknown', latencyMs: null, lastCheckedAt: expect.any(String) },
      {
        check: 'storage',
        status: 'unhealthy',
        latencyMs: expect.any(Number),
        lastCheckedAt: expect.any(String),
      },
    ]);
  });

  it('uses the authenticated Core endpoint for the byte counts', async () => {
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('fixture-admin-token');
    const capacity = { freeBytes: 0, totalBytes: 128000 };
    const fetcher = vi
      .fn<typeof fetch>()
      .mockResolvedValue(Response.json({ status: 'success', data: capacity }));
    vi.stubGlobal('fetch', fetcher);

    await expect(platformAdminApi.getCoreDiskCapacity()).resolves.toEqual(capacity);
    expect(fetcher).toHaveBeenCalledOnce();
    const [url, request] = fetcher.mock.calls[0]!;
    expect(url).toBe(new URL('/api/core/diagnostics/disk', location.origin).href);
    expect(request).toMatchObject({ method: 'GET', cache: 'no-store' });
    expect(new Headers(request?.headers).get('Authorization')).toBe('Bearer fixture-admin-token');
  });

  it.each([
    { freeBytes: -1, totalBytes: 128000 },
    { freeBytes: 500, totalBytes: 1 },
    { freeBytes: 0, totalBytes: 0 },
    { freeBytes: '500', totalBytes: 128000 },
  ])('rejects invalid disk counts %o', async (data) => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({ status: 'success', data })));
    await expect(platformAdminApi.getCoreDiskCapacity()).rejects.toBeInstanceOf(ApiResponseError);
  });
});
