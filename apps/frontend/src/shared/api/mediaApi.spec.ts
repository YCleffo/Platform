import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiResponseError, NetworkError } from '@/shared/api/errors';
import { mediaApi } from './mediaApi';

vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: {
    request: vi.fn(),
  },
}));

describe('mediaApi upload and cancellation', () => {
  const originalXhr = globalThis.XMLHttpRequest;

  beforeEach(() => {
    vi.clearAllMocks();
  });

  afterEach(() => {
    globalThis.XMLHttpRequest = originalXhr;
    vi.restoreAllMocks();
  });

  it('creates and removes a folder only in the selected organization and validates both replies', async () => {
    const folderPath = 'Notes/July & August';
    const headers = { 'X-Platform-Organization': 'org-1' };
    vi.mocked(coreAdminHttp.request)
      .mockResolvedValueOnce({ folderPath })
      .mockResolvedValueOnce({ folderPath });
    await mediaApi.createFolder('org-1', folderPath);
    await mediaApi.deleteFolder('org-1', folderPath);
    expect(coreAdminHttp.request).toHaveBeenNthCalledWith(1, '/media/folders', {
      method: 'POST',
      headers,
      body: { folderPath },
    });
    expect(coreAdminHttp.request).toHaveBeenNthCalledWith(2, '/media/folders', {
      method: 'DELETE',
      headers,
      query: { folderPath },
    });
    vi.mocked(coreAdminHttp.request)
      .mockResolvedValueOnce({})
      .mockResolvedValueOnce({ folderPath: 'Notes' });
    await expect(mediaApi.createFolder('org-1', folderPath)).rejects.toBeInstanceOf(
      ApiResponseError,
    );
    await expect(mediaApi.deleteFolder('org-1', folderPath)).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  });

  it('requests processing again in the active organization', async () => {
    const pending = { id: 'media-1', mediaState: 'PENDING' };
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce(pending);
    await expect(mediaApi.reprocessAsset('org-1', pending.id)).resolves.toEqual(pending);
    expect(coreAdminHttp.request).toHaveBeenCalledExactlyOnceWith('/media/media-1/reprocess', {
      method: 'POST',
      headers: { 'X-Platform-Organization': 'org-1' },
    });
  });

  it('reports real upload progress via XMLHttpRequest upload.onprogress', async () => {
    const sent: unknown[] = [];
    const headers: Record<string, string> = {};

    class MockXhr {
      upload: {
        onprogress:
          ((e: { loaded: number; total: number; lengthComputable: boolean }) => void) | null;
      } = {
        onprogress: null,
      };
      onload: (() => void) | null = null;
      onerror: (() => void) | null = null;
      onabort: (() => void) | null = null;
      withCredentials = false;
      status = 200;
      responseText = JSON.stringify({ status: 'success', data: { id: 'm-1', status: 'uploaded' } });
      open = vi.fn();
      setRequestHeader = vi.fn((k: string, v: string) => {
        headers[k] = v;
      });
      abort = vi.fn();
      send = vi.fn((body: unknown) => {
        sent.push(body);
        this.upload.onprogress?.({ loaded: 50, total: 100, lengthComputable: true });
        this.onload?.();
      });
    }

    globalThis.XMLHttpRequest = MockXhr as unknown as typeof XMLHttpRequest;

    const progressSpy = vi.fn();
    const blob = new Blob(['hello world'], { type: 'text/plain' });
    const res = await mediaApi.uploadBinary('org-1', 'm-1', blob, 'abc', {
      onProgress: progressSpy,
    });

    expect(sent).toHaveLength(1);
    expect(headers['X-Content-Sha256']).toBe('abc');
    expect(headers['X-Platform-Organization']).toBe('org-1');
    expect(progressSpy).toHaveBeenCalledWith({
      loaded: 50,
      total: 100,
      lengthComputable: true,
      percent: 50,
    });
    expect(res).toEqual({ id: 'm-1', status: 'uploaded' });
  });

  it('aborts XMLHttpRequest and rejects with AbortError when AbortSignal fires', async () => {
    const abortSpy = vi.fn();
    class HangingXhr {
      upload = { onprogress: null };
      onload: (() => void) | null = null;
      onerror: (() => void) | null = null;
      onabort: (() => void) | null = null;
      withCredentials = false;
      status = 0;
      responseText = '';
      open = vi.fn();
      setRequestHeader = vi.fn();
      abort = abortSpy;
      send = vi.fn();
    }

    globalThis.XMLHttpRequest = HangingXhr as unknown as typeof XMLHttpRequest;

    const controller = new AbortController();
    const promise = mediaApi.uploadBinary('org-1', 'm-2', new Blob(['x']), 'abc', {
      signal: controller.signal,
      onProgress: vi.fn(),
    });
    controller.abort();

    await expect(promise).rejects.toMatchObject({ name: 'AbortError' });
    expect(abortSpy).toHaveBeenCalledTimes(1);
  });

  it('reconciles a lost confirmation from the original asset without a new binary or reservation', async () => {
    const reserve = vi.spyOn(mediaApi, 'reserveUpload').mockResolvedValue({
      id: 'm-ready',
      uploadUrl: '/media/upload/m-ready',
      expiresAt: '2099-01-01',
    });
    const upload = vi.spyOn(mediaApi, 'uploadBinary').mockResolvedValue({
      id: 'm-ready',
      status: 'uploaded',
      sizeBytes: 1,
      sha256: '2d711642b726b04401627ca9fbac32f5c8530fb1903cc4db02258717921a4881',
    });
    const confirm = vi.spyOn(mediaApi, 'confirmUpload').mockRejectedValue(new NetworkError());
    const asset = {
      id: 'm-ready',
      status: 'READY',
      sizeBytes: 1,
      kind: 'document',
      originalMime: 'text/plain',
      originalName: 'note.txt',
      metadata: { folderPath: 'notes' },
      createdAt: '2026-01-01',
      sha256: '2d711642b726b04401627ca9fbac32f5c8530fb1903cc4db02258717921a4881',
    };
    const get = vi.spyOn(mediaApi, 'getAsset').mockResolvedValue(asset);
    await expect(
      mediaApi.uploadAsset('org-1', new Blob(['x']), {
        kind: 'document',
        name: 'note.txt',
        filePlacement: { folderPath: 'notes' },
      }),
    ).resolves.toEqual({ id: 'm-ready', asset });
    expect(reserve).toHaveBeenCalledOnce();
    expect(reserve).toHaveBeenCalledWith('org-1', expect.objectContaining({ folderPath: 'notes' }));
    expect(confirm.mock.calls[0]?.[2]).not.toHaveProperty('folderPath');
    expect(upload).toHaveBeenCalledOnce();
    expect(confirm).toHaveBeenCalledOnce();
    expect(get).toHaveBeenCalledExactlyOnceWith('org-1', 'm-ready', expect.any(AbortSignal));
  });

  it('calls POST /api/media/{id}/cancel via cancelUpload', async () => {
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      asset: { id: 'm-9', status: 'cancelled' },
      cancelled: true,
    });

    const res = await mediaApi.cancelUpload('m-9', 'org-1');
    expect(res.cancelled).toBe(true);
    expect(coreAdminHttp.request).toHaveBeenCalledWith('/media/m-9/cancel', {
      method: 'POST',
      body: {},
      headers: { 'X-Platform-Organization': 'org-1' },
    });
  });
});
