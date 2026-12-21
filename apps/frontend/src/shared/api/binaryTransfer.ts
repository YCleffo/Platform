import { NetworkError } from './errors';

interface BinaryRequest {
  url: string;
  method: 'POST' | 'PUT';
  headers?: Record<string, string>;
  signal?: AbortSignal;
  authenticated?: boolean;
  idleTimeoutMs?: number;
  timeoutMs?: number;
  onProgress?: (event: Pick<ProgressEvent, 'loaded' | 'total' | 'lengthComputable'>) => void;
}

/** Browser transport only. The caller owns credentials, HTTP semantics and retry. */
export function sendBinary(
  blob: Blob,
  request: BinaryRequest,
): Promise<{ status: number; text: string }> {
  return new Promise((resolve, reject) => {
    request.signal?.throwIfAborted();
    const xhr = new XMLHttpRequest();
    let settled = false;
    let sentBytes = 0;
    let idleTimer: ReturnType<typeof setTimeout> | undefined;

    function settle(action: () => void): void {
      if (settled) return;
      settled = true;
      clearTimeout(idleTimer);
      request.signal?.removeEventListener('abort', onAbort);
      action();
    }
    const fail = (cause: unknown) => settle(() => reject(cause));
    const aborted = () => request.signal?.reason ?? new DOMException('Aborted', 'AbortError');

    function onAbort(): void {
      fail(aborted());
      xhr.abort();
    }
    function armIdleDeadline(): void {
      if (!request.idleTimeoutMs) return;
      clearTimeout(idleTimer);
      idleTimer = setTimeout(() => {
        fail(new NetworkError('The upload stopped making progress.'));
        xhr.abort();
      }, request.idleTimeoutMs);
    }

    try {
      xhr.open(request.method, request.url, true);
      xhr.withCredentials = request.authenticated ?? false;
      if (request.timeoutMs !== undefined) xhr.timeout = request.timeoutMs;
      for (const [name, value] of Object.entries(request.headers ?? {})) {
        if (!/^(host|content-length|user-agent)$/i.test(name)) xhr.setRequestHeader(name, value);
      }
      if (xhr.upload) {
        xhr.upload.onprogress = (event) => {
          if (settled) return;
          if (event.loaded > sentBytes) {
            sentBytes = event.loaded;
            armIdleDeadline();
          }
          request.onProgress?.(event);
        };
      }
      xhr.onload = () => settle(() => resolve({ status: xhr.status, text: xhr.responseText }));
      xhr.onerror = xhr.ontimeout = () => fail(new NetworkError());
      xhr.onabort = () => fail(aborted());
      request.signal?.addEventListener('abort', onAbort, { once: true });
      armIdleDeadline();
      xhr.send(blob);
    } catch (error) {
      fail(error);
    }
  });
}

/** Load the streaming implementation only when a transfer actually needs it. */
export async function createTransferHash(signal?: AbortSignal) {
  signal?.throwIfAborted();
  const { createSHA256 } = await import('hash-wasm');
  signal?.throwIfAborted();
  const hash = await createSHA256();
  signal?.throwIfAborted();
  return hash.init();
}

/** Hash chunks incrementally to avoid a second, whole-file allocation. */
export async function hashBlobSha256(
  blob: Blob,
  signal?: AbortSignal,
  onProgress?: (loaded: number) => void,
): Promise<string> {
  const hash = await createTransferHash(signal);
  const chunkSize = 4 * 1024 * 1024;
  for (let offset = 0; offset < blob.size; offset += chunkSize) {
    signal?.throwIfAborted();
    const chunk = await blob.slice(offset, offset + chunkSize).arrayBuffer();
    signal?.throwIfAborted();
    hash.update(new Uint8Array(chunk));
    onProgress?.(offset + chunk.byteLength);
  }
  signal?.throwIfAborted();
  return hash.digest('hex');
}
