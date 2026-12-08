import { afterEach, describe, expect, it, vi } from 'vitest';
import { hashBlobSha256, sendBinary } from './binaryTransfer';
import { NetworkError } from './errors';

class TestRequest {
  static latest: TestRequest;
  status = 503;
  responseText = 'unavailable';
  upload: { onprogress?: (event: { loaded: number }) => void } = {};
  onload?: () => void;
  onabort?: () => void;
  setRequestHeader = vi.fn();
  open = vi.fn();
  send = vi.fn();
  abort = vi.fn(() => this.onabort?.());

  constructor() {
    TestRequest.latest = this;
  }
}

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('shared binary transport', () => {
  it('passes the response to its domain adapter without trying to interpret it', async () => {
    vi.stubGlobal('XMLHttpRequest', TestRequest);
    const result = sendBinary(new Blob(['body']), {
      url: '/transfer',
      method: 'PUT',
      headers: { 'Content-Length': '4', 'Content-Type': 'text/plain' },
    });
    const xhr = TestRequest.latest;
    xhr.onload?.();
    await expect(result).resolves.toEqual({ status: 503, text: 'unavailable' });
    expect(xhr.setRequestHeader).toHaveBeenCalledExactlyOnceWith('Content-Type', 'text/plain');
  });

  it('honors cancellation even if a late successful response arrives', async () => {
    vi.stubGlobal('XMLHttpRequest', TestRequest);
    const controller = new AbortController();
    const cancelled = new Error('context changed');
    const result = sendBinary(new Blob(['body']), {
      url: '/transfer',
      method: 'PUT',
      signal: controller.signal,
    });
    const xhr = TestRequest.latest;
    controller.abort(cancelled);
    xhr.status = 200;
    xhr.onload?.();
    await expect(result).rejects.toBe(cancelled);
    expect(xhr.abort).toHaveBeenCalledOnce();
  });

  it('only extends the idle deadline when more bytes have actually been sent', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('XMLHttpRequest', TestRequest);
    const result = sendBinary(new Blob(['body']), {
      url: '/transfer',
      method: 'PUT',
      idleTimeoutMs: 100,
    });
    const rejection = expect(result).rejects.toBeInstanceOf(NetworkError);
    vi.advanceTimersByTime(90);
    TestRequest.latest.upload.onprogress?.({ loaded: 1 });
    vi.advanceTimersByTime(90);
    TestRequest.latest.upload.onprogress?.({ loaded: 1 });
    expect(TestRequest.latest.abort).not.toHaveBeenCalled();
    vi.advanceTimersByTime(10);
    await rejection;
    expect(TestRequest.latest.abort).toHaveBeenCalledOnce();
  });

  it('hashes an object incrementally without reading the entire blob into a second buffer', async () => {
    const blob = new Blob([new Uint8Array(5 * 1024 * 1024)]);
    const wholeRead = vi.spyOn(blob, 'arrayBuffer');
    const progress = vi.fn();
    await expect(hashBlobSha256(blob, undefined, progress)).resolves.toMatch(/^[a-f0-9]{64}$/);
    expect(wholeRead).not.toHaveBeenCalled();
    expect(progress.mock.calls).toEqual([[4 * 1024 * 1024], [blob.size]]);
  });
});
