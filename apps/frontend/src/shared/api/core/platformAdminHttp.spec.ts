import { afterEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { platformAdminApi } from './platformAdmin';

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('platformAdminApi HTTP error propagation', () => {
  it('rejects the missing suspicious sessions endpoint without inventing rows', async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValue(Response.json({ status: 'error', code: 'NOT_FOUND' }, { status: 404 }));
    vi.stubGlobal('fetch', fetcher);

    await expect(platformAdminApi.listSuspiciousSessions()).rejects.toMatchObject({
      name: 'ApiError',
      status: 404,
    });
    expect(fetcher).toHaveBeenCalledExactlyOnceWith(
      new URL('/api/core/security/suspicious-sessions', location.origin).href,
      expect.objectContaining({ method: 'GET' }),
    );
  });

  it('rejects a denied revoke rather than reporting a successful mutation', async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValue(Response.json({ status: 'error', code: 'FORBIDDEN' }, { status: 403 }));
    vi.stubGlobal('fetch', fetcher);

    await expect(platformAdminApi.revokeSession('sess-1')).rejects.toMatchObject({
      name: 'ApiError',
      status: 403,
    });
    expect(fetcher).toHaveBeenCalledExactlyOnceWith(
      new URL('/api/core/security/sessions/sess-1/revoke', location.origin).href,
      expect.objectContaining({ method: 'POST' }),
    );
  });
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
});
