import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref } from 'vue';
import { coreAdminSession } from '@/core/admin/session';
import {
  createFileSource,
  fileCapability,
  fileViewerSession,
  useFileViewer,
  useViewerDownload,
  type ViewerFile,
} from './fileViewer';
import { PreviewLimitError, previewText, readPreviewBytes } from './documentBytes';

afterEach(() => vi.unstubAllGlobals());

describe('file viewer sources', () => {
  it('uses MIME before extensions and supports generic metadata', () => {
    expect(fileCapability({ mime: 'text/plain', name: 'fake.pdf', kind: 'image' })).toBe('text');
    expect(fileCapability({ mime: 'application/zip', name: 'plan.xlsx' })).toBe('office');
    expect(fileCapability({ mime: 'application/octet-stream', name: 'page.pdf' })).toBe('pdf');
    expect(fileCapability({ mime: 'application/x-dosexec', name: 'picture.png' })).toBe(
      'unsupported',
    );
    expect(fileCapability({ mime: 'video/webm', name: 'voice.webm', kind: 'voice' })).toBe('voice');
  });

  it('refreshes one rejected ticket and sends a range without credentials', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValueOnce(new Response(null, { status: 401 }))
      .mockResolvedValueOnce(new Response('test', { status: 206 }));
    vi.stubGlobal('fetch', fetch);
    const resolveSource = vi
      .fn()
      .mockResolvedValueOnce({ url: '/old' })
      .mockResolvedValueOnce({ url: '/new' });
    const abort = new AbortController();
    const source = createFileSource({ id: 'pdf', name: 'a.pdf', resolveSource }, abort.signal);
    await expect(source.fetch('bytes=0-3')).resolves.toMatchObject({ status: 206 });
    expect(resolveSource).toHaveBeenCalledTimes(2);
    expect(fetch.mock.calls.map(([url]) => url.pathname)).toEqual(['/old', '/new']);
    expect(fetch.mock.calls[1]?.[1].headers.get('range')).toBe('bytes=0-3');
    expect(fetch.mock.calls[1]?.[1]).toMatchObject({ credentials: 'omit', redirect: 'error' });
    abort.abort();
    expect(fetch.mock.calls[1]?.[1].signal.aborted).toBe(true);
  });

  it('rejects external URLs supplied as raw file links', async () => {
    const abort = new AbortController();
    const source = createFileSource(
      { id: 'bad', name: 'a.pdf', src: '//third-party.test/viewer' },
      abort.signal,
    );
    await expect(source.resolve()).rejects.toThrow('Invalid viewer URL');
    abort.abort();
  });

  it('releases a source that arrives after closing', async () => {
    const release = vi.fn();
    const abort = new AbortController();
    const resolveSource = vi.fn().mockResolvedValue({ url: '/file', release });
    const source = createFileSource({ id: 'late', name: 'a.pdf', resolveSource }, abort.signal);
    const result = source.resolve();
    abort.abort();
    await expect(result).rejects.toMatchObject({ name: 'AbortError' });
    expect(release).toHaveBeenCalledOnce();
  });

  it('clears only the owning dialog on scope disposal and resets on session change', () => {
    const first = effectScope();
    const second = effectScope();
    first.run(() => useFileViewer().open({ id: 'a', name: 'a.txt' }));
    second.run(() => useFileViewer().open({ id: 'b', name: 'b.txt' }));
    first.stop();
    expect(fileViewerSession.value?.files[0]?.id).toBe('b');
    coreAdminSession.clear();
    expect(fileViewerSession.value).toBeNull();
    second.stop();
  });

  it('keeps a single download in flight and cancels it when the file context changes', async () => {
    let firstSignal: AbortSignal | undefined;
    let rejectFirst: (() => void) | undefined;
    const first = vi.fn((signal: AbortSignal) => {
      firstSignal = signal;
      return new Promise<void>((_resolve, reject) => {
        rejectFirst = () => reject(new Error('old request'));
      });
    });
    const second = vi.fn(async (_signal: AbortSignal) => undefined);
    const file = ref<ViewerFile>({ id: 'same', trackKey: 'first', name: 'a.zip', download: first });
    const scope = effectScope();
    const state = scope.run(() => useViewerDownload(() => file.value))!;
    const pending = state.download();
    await state.download();
    expect(first).toHaveBeenCalledOnce();
    expect(state.downloading.value).toBe(true);
    file.value = { id: 'same', trackKey: 'second', name: 'b.zip', download: second };
    expect(firstSignal?.aborted).toBe(true);
    rejectFirst?.();
    await pending;
    expect(state.downloadError.value).toBe(false);
    await state.download();
    expect(second).toHaveBeenCalledOnce();
    file.value = { ...file.value, downloadable: false };
    await state.download();
    expect(second).toHaveBeenCalledOnce();
    scope.stop();
  });

  it('cancels a stream that exceeds the byte limit without trusting length', async () => {
    const cancel = vi.fn();
    const body = new ReadableStream<Uint8Array>({
      start(controller) {
        controller.enqueue(new Uint8Array(8));
      },
      cancel,
    });
    await expect(readPreviewBytes(new Response(body), 4)).rejects.toBeInstanceOf(PreviewLimitError);
    expect(cancel).toHaveBeenCalledOnce();
    expect(() => previewText(Uint8Array.of(0, 0))).toThrow('Invalid text');
  });
});
