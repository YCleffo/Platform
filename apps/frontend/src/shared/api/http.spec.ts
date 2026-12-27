import { afterEach, describe, expect, it, vi } from 'vitest';
import type { HttpClientConfig, RefreshOutcome } from './http';
import { createHttpClient } from './http';
import { ApiError, ApiResponseError, NetworkError, RequestAbortedError } from './errors';

function jsonResponse(
  status: number,
  body: unknown,
  headers: Record<string, string> = {},
): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  });
}

const unauthorized = () =>
  jsonResponse(401, {
    error: { code: 'authentication_required', message: 'Authentication required.' },
  });

const refreshed = (access: string, refresh: string): RefreshOutcome => ({
  status: 'refreshed',
  tokens: { access_token: access, refresh_token: refresh },
});

function makeClient(overrides: Partial<HttpClientConfig> = {}) {
  const onUnauthorized = vi.fn();
  const config: HttpClientConfig = {
    baseUrl: '/api/control',
    getAccessToken: () => 'access-1',
    getSessionEpoch: () => 1,
    refreshTokens: vi.fn(async () => ({ status: 'expired' }) as RefreshOutcome),
    onUnauthorized,
    ...overrides,
  };
  return { client: createHttpClient(config), onUnauthorized };
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('http client', () => {
  it('sends multipart bytes without a JSON Content-Type and keeps the refresh contract', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(unauthorized())
      .mockResolvedValueOnce(jsonResponse(201, { id: 'real-file' }));
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient({
      refreshTokens: vi.fn(async () => refreshed('access-2', 'r2')),
    });
    const form = new FormData();
    form.set('file', new Blob(['actual bytes'], { type: 'text/plain' }), 'lesson.txt');
    await expect(
      client.post('/files', form, { headers: { 'X-Education-Organization': 'organization' } }),
    ).resolves.toEqual({ id: 'real-file' });
    for (const call of fetchMock.mock.calls) {
      const options = call[1] as RequestInit;
      expect(options.body).toBe(form);
      expect(new Headers(options.headers).has('Content-Type')).toBe(false);
      expect(new Headers(options.headers).get('X-Education-Organization')).toBe('organization');
    }
  });

  it('returns binary data while still parsing authentication errors before refresh', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(unauthorized())
      .mockResolvedValueOnce(
        new Response('file bytes', { headers: { 'Content-Type': 'text/plain' } }),
      );
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient({
      refreshTokens: vi.fn(async () => refreshed('access-2', 'r2')),
    });
    const blob = await client.get<Blob>('/files/id', { responseType: 'blob' });
    expect(await blob.text()).toBe('file bytes');
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });
  it('refreshes once and retries the original request with the new token', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(unauthorized())
      .mockResolvedValueOnce(jsonResponse(200, { ok: true }));
    vi.stubGlobal('fetch', fetchMock);

    const refreshTokens = vi.fn(async () => refreshed('access-2', 'r2'));
    const { client } = makeClient({ refreshTokens });

    await expect(client.get<{ ok: boolean }>('/me')).resolves.toEqual({ ok: true });
    expect(refreshTokens).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(2);
    const retryInit = fetchMock.mock.calls[1]?.[1] as RequestInit;
    expect(new Headers(retryInit.headers).get('Authorization')).toBe('Bearer access-2');
  });

  it('retries one idempotent GET after a transport failure', async () => {
    const fetchMock = vi
      .fn()
      .mockRejectedValueOnce(new TypeError('fetch failed'))
      .mockResolvedValueOnce(jsonResponse(200, { ok: true }));
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient();

    await expect(client.get<{ ok: boolean }>('/x')).resolves.toEqual({ ok: true });
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('retries one idempotent GET after a proxy gateway failure', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(new Response(null, { status: 502 }))
      .mockResolvedValueOnce(jsonResponse(200, { ok: true }));
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient();

    await expect(client.get<{ ok: boolean }>('/x')).resolves.toEqual({ ok: true });
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('does not retry a POST after a transport failure', async () => {
    const fetchMock = vi.fn().mockRejectedValueOnce(new TypeError('fetch failed'));
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient();

    await expect(client.post('/x', {})).rejects.toBeInstanceOf(NetworkError);
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it('shares a single refresh across concurrent 401 responses', async () => {
    let release: (value: RefreshOutcome) => void = () => {};
    const pendingRefresh = new Promise<RefreshOutcome>((resolve) => {
      release = resolve;
    });
    const refreshTokens = vi.fn(() => pendingRefresh);
    const fetchMock = vi.fn(async (_url: string, init?: RequestInit) => {
      const auth = new Headers(init?.headers).get('Authorization');
      return auth === 'Bearer access-1' ? unauthorized() : jsonResponse(200, { ok: true });
    });
    vi.stubGlobal('fetch', fetchMock);

    const { client } = makeClient({ refreshTokens });
    const first = client.get('/a');
    const second = client.get('/b');
    await tick();
    release(refreshed('access-2', 'r2'));
    await Promise.all([first, second]);

    expect(refreshTokens).toHaveBeenCalledTimes(1);
  });

  it('shares an in-flight 401 refresh with a request that sees a known expired token', async () => {
    let expiresAt = Date.now() + 60_000;
    let access = 'access-1';
    let release!: (outcome: RefreshOutcome) => void;
    const refreshTokens = vi.fn(
      () => new Promise<RefreshOutcome>((resolve) => (release = resolve)),
    );
    const fetchMock = vi.fn(async (_url: string, init?: RequestInit) =>
      new Headers(init?.headers).get('Authorization') === 'Bearer access-1'
        ? unauthorized()
        : jsonResponse(200, { ok: true }),
    );
    vi.stubGlobal('fetch', fetchMock);
    const { client } = makeClient({
      getAccessToken: () => access,
      getAccessTokenExpiresAt: () => expiresAt,
      refreshTokens,
    });

    const rejectedToken = client.get('/first');
    await vi.waitFor(() => expect(refreshTokens).toHaveBeenCalledTimes(1));
    expiresAt = Date.now() - 1;
    const expiredToken = client.post('/realtime/ticket', {});
    expect(fetchMock).toHaveBeenCalledTimes(1);
    access = 'access-2';
    release(refreshed(access, 'r2'));

    await expect(Promise.all([rejectedToken, expiredToken])).resolves.toEqual([
      { ok: true },
      { ok: true },
    ]);
    expect(refreshTokens).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });

  it('uses the current access token for a 401 arriving after a completed refresh', async () => {
    let access = 'access-1';
    let releaseLate!: (response: Response) => void;
    const lateResponse = new Promise<Response>((resolve) => {
      releaseLate = resolve;
    });
    const refreshTokens = vi.fn(async () => {
      access = 'access-2';
      return refreshed(access, 'r2');
    });
    const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
      if (new Headers(init?.headers).get('Authorization') === 'Bearer access-2')
        return jsonResponse(200, { ok: true });
      return url.endsWith('/late') ? lateResponse : unauthorized();
    });
    vi.stubGlobal('fetch', fetchMock);
    const { client, onUnauthorized } = makeClient({ getAccessToken: () => access, refreshTokens });

    const late = client.get('/late');
    await client.get('/first');
    releaseLate(unauthorized());
    await expect(late).resolves.toEqual({ ok: true });
    expect(refreshTokens).toHaveBeenCalledOnce();
    expect(onUnauthorized).not.toHaveBeenCalled();
  });

  it('does not refresh a second time when the retry also returns 401 and ends the session', async () => {
    const fetchMock = vi.fn(async () => unauthorized());
    vi.stubGlobal('fetch', fetchMock);
    let access = 'access-1';
    const refreshTokens = vi.fn(async () => {
      access = 'access-2';
      return refreshed(access, 'r2');
    });
    const { client, onUnauthorized } = makeClient({ getAccessToken: () => access, refreshTokens });

    await expect(client.get('/me')).rejects.toBeInstanceOf(ApiError);
    expect(refreshTokens).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it('calls onUnauthorized when the refresh is rejected', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => unauthorized()),
    );
    const refreshTokens = vi.fn(async () => ({ status: 'expired' }) as RefreshOutcome);
    const { client, onUnauthorized } = makeClient({ refreshTokens });

    await expect(client.get('/me')).rejects.toMatchObject({ status: 401 });
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it('does not log out when the session changed during refresh (stale)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => unauthorized()),
    );
    const refreshTokens = vi.fn(async () => ({ status: 'stale' }) as RefreshOutcome);
    const { client, onUnauthorized } = makeClient({ refreshTokens });

    await expect(client.get('/me')).rejects.toMatchObject({ status: 401 });
    expect(onUnauthorized).not.toHaveBeenCalled();
  });

  it('surfaces a transient refresh failure without logging out', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => unauthorized()),
    );
    const refreshTokens = vi.fn(
      async () => ({ status: 'unavailable', error: new NetworkError() }) as RefreshOutcome,
    );
    const { client, onUnauthorized } = makeClient({ refreshTokens });

    await expect(client.get('/me')).rejects.toBeInstanceOf(NetworkError);
    expect(onUnauthorized).not.toHaveBeenCalled();
  });

  it('skips refresh when the session epoch changes after the request starts', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => unauthorized()),
    );
    const refreshTokens = vi.fn(async () => refreshed('access-2', 'r2'));
    let reads = 0;
    const { client } = makeClient({
      refreshTokens,
      getSessionEpoch: () => {
        reads += 1;
        return reads === 1 ? 1 : 2;
      },
    });

    await expect(client.get('/me')).rejects.toMatchObject({ status: 401 });
    expect(refreshTokens).not.toHaveBeenCalled();
  });

  it('rejects payloads that fail runtime validation', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(200, { wrong: true })));
    const { client } = makeClient();

    await expect(
      client.get('/me', {
        validate: (value) => typeof value === 'object' && value !== null && 'id' in value,
      }),
    ).rejects.toBeInstanceOf(ApiResponseError);
  });

  it('returns undefined for 204 responses', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 204 })));
    const { client } = makeClient();
    await expect(client.post('/logout')).resolves.toBeUndefined();
  });

  it('rejects a 204 response when the endpoint requires a validated payload', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 204 })));
    const { client } = makeClient();
    await expect(
      client.post(
        '/auth/register',
        {},
        { validate: (value) => typeof value === 'object' && value !== null },
      ),
    ).rejects.toBeInstanceOf(ApiResponseError);
  });

  it('maps aborted requests to RequestAbortedError', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new DOMException('aborted', 'AbortError')));
    const { client } = makeClient();
    await expect(client.get('/me')).rejects.toBeInstanceOf(RequestAbortedError);
  });

  it('maps a cancellation at any stage of a write to RequestAbortedError', async () => {
    const { client } = makeClient();
    const offline = new AbortController();
    vi.stubGlobal('fetch', async () => {
      offline.abort();
      throw new TypeError('fetch failed');
    });
    await expect(client.post('/a', {}, { signal: offline.signal })).rejects.toBeInstanceOf(
      RequestAbortedError,
    );

    const body = new AbortController();
    const response = jsonResponse(200, {});
    vi.spyOn(response, 'text').mockImplementation(async () => {
      body.abort();
      throw new DOMException('aborted', 'AbortError');
    });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response));
    await expect(client.post('/b', {}, { signal: body.signal })).rejects.toBeInstanceOf(
      RequestAbortedError,
    );

    const late = new AbortController();
    vi.stubGlobal('fetch', async () => {
      late.abort();
      return jsonResponse(200, {});
    });
    await expect(client.post('/c', {}, { signal: late.signal })).rejects.toBeInstanceOf(
      RequestAbortedError,
    );
  });

  it('discards a body that resolves after request cancellation', async () => {
    const controller = new AbortController();
    const response = jsonResponse(200, {});
    vi.spyOn(response, 'text').mockImplementation(async () => {
      controller.abort();
      return '{}';
    });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response));
    const { client } = makeClient();
    await expect(client.get('/late', { signal: controller.signal })).rejects.toBeInstanceOf(
      RequestAbortedError,
    );
  });

  it('reports a connection lost while reading the body as a network failure', async () => {
    const response = jsonResponse(200, {});
    vi.spyOn(response, 'text').mockRejectedValue(new TypeError('network error'));
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response));
    const { client } = makeClient();
    await expect(client.post('/a')).rejects.toBeInstanceOf(NetworkError);
  });

  it('exposes Retry-After on rate-limited responses', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(
          jsonResponse(
            429,
            { error: { code: 'rate_limited', message: 'Too many requests.' } },
            { 'Retry-After': '42' },
          ),
        ),
    );
    const { client } = makeClient();
    await expect(client.get('/x')).rejects.toMatchObject({ status: 429, retryAfterSeconds: 42 });
  });
});
