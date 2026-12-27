import { watch } from 'vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import {
  ApiError,
  ApiResponseError,
  NetworkError,
  SupersededOperationError,
} from '@/shared/api/errors';
import { createTransferHash, hashBlobSha256, sendBinary } from '@/shared/api/binaryTransfer';
import { downloadBlob, downloadFromUrl } from '@/shared/browser/download';
import {
  isSignedObjectRequest,
  type SignedObjectRequest as SignedRequest,
} from '@/shared/api/signedObjectRequest';
import type { MediaSource } from '@/shared/media/types';

export interface TransferProgress {
  loaded: number;
  total: number;
  phase: 'hashing' | 'uploading' | 'downloading' | 'verifying';
}
export interface TransferOptions {
  signal?: AbortSignal;
  progress?: (value: TransferProgress) => void;
}
// Stop a stalled object request without limiting the duration of an upload that is making progress.
const objectUploadIdleMs = 15_000;
export function assertTransferCurrent(epoch: number, signal?: AbortSignal): void {
  if (epoch !== coreAdminSession.epoch()) throw new SupersededOperationError();
  signal?.throwIfAborted();
}
function observeTransferAbort(signal: AbortSignal | undefined, abort: () => void): () => void {
  signal?.addEventListener('abort', abort, { once: true });
  const unwatch = watch(coreAdminSessionEpoch, abort, { flush: 'sync' });
  return () => {
    unwatch();
    signal?.removeEventListener('abort', abort);
  };
}
export function signedRequestRejected(error: unknown): boolean {
  return error instanceof ApiError && error.code === 'storage.signed_request_rejected';
}
function signedResponseError(status: number): ApiError {
  if (status === 403)
    return new ApiError(
      status,
      'storage.signed_request_rejected',
      'The signed object request was rejected.',
    );
  if (status === 404)
    return new ApiError(status, 'storage.object_missing', 'The object could not be found.');
  if (status >= 400 && status < 500)
    return new ApiError(status, 'storage.object_transfer_failed', 'The object transfer failed.');
  return new ApiError(503, 'storage.unavailable', 'Object storage is unavailable.');
}
function safeRequest(request: SignedRequest, method: 'GET' | 'PUT'): void {
  if (request.method !== method || !isSignedObjectRequest(request)) {
    throw new ApiResponseError('Object transfer');
  }
}

export function signedPreviewSource(request: SignedRequest): MediaSource {
  safeRequest(request, 'GET');
  return {
    url: request.url,
    headers: request.headers,
    expiresAt: request.expiresAt,
    allowCrossOrigin: true,
  };
}

export async function hashBlob(blob: Blob, options: TransferOptions = {}): Promise<string> {
  const epoch = coreAdminSession.epoch();
  assertTransferCurrent(epoch, options.signal);
  const controller = new AbortController();
  const unobserve = observeTransferAbort(options.signal, () => controller.abort());
  try {
    return await hashBlobSha256(blob, controller.signal, (loaded) =>
      options.progress?.({ loaded, total: blob.size, phase: 'hashing' }),
    );
  } catch (error) {
    assertTransferCurrent(epoch, options.signal);
    throw error;
  } finally {
    unobserve();
  }
}

/** The object request carries only the signed headers, never a Core access token. */
export async function uploadSigned(
  request: SignedRequest,
  blob: Blob,
  options: TransferOptions & { timeoutMs?: number } = {},
): Promise<void> {
  safeRequest(request, 'PUT');
  if (Date.parse(request.expiresAt) <= Date.now()) throw signedResponseError(403);
  const epoch = coreAdminSession.epoch();
  assertTransferCurrent(epoch, options.signal);
  const controller = new AbortController();
  const unobserve = observeTransferAbort(options.signal, () => controller.abort());
  try {
    const { status } = await sendBinary(blob, {
      url: request.url,
      method: 'PUT',
      headers: request.headers,
      signal: controller.signal,
      idleTimeoutMs: options.timeoutMs === undefined ? objectUploadIdleMs : undefined,
      timeoutMs: options.timeoutMs,
      onProgress: ({ loaded }) =>
        options.progress?.({ loaded, total: blob.size, phase: 'uploading' }),
    });
    assertTransferCurrent(epoch, options.signal);
    if (status < 200 || status >= 300) throw signedResponseError(status);
  } catch (error) {
    assertTransferCurrent(epoch, options.signal);
    if (error instanceof NetworkError) throw signedResponseError(0);
    throw error;
  } finally {
    unobserve();
  }
}
const bufferedDownloadLimit = 64 * 1024 * 1024;

export async function downloadStorageObject(
  request: SignedRequest,
  size: number,
  sha256: string,
  name: string,
  options: TransferOptions,
): Promise<'verified' | 'browser'> {
  if (size > bufferedDownloadLimit) {
    downloadInBrowser(request, name);
    return 'browser';
  }
  const epoch = coreAdminSession.epoch();
  const blob = await downloadObject(
    request,
    size,
    sha256,
    'application/octet-stream',
    bufferedDownloadLimit,
    options,
  );
  assertTransferCurrent(epoch, options.signal);
  downloadBlob(blob, name);
  return 'verified';
}

export async function downloadObject(
  request: SignedRequest,
  size: number,
  sha256: string,
  mime: string,
  maxBytes: number,
  { signal, progress }: TransferOptions,
): Promise<Blob> {
  safeRequest(request, 'GET');
  if (!Number.isSafeInteger(size) || size < 0 || size > maxBytes || !/^[a-f0-9]{64}$/.test(sha256))
    throw new ApiResponseError('Object transfer');
  const epoch = coreAdminSession.epoch();
  assertTransferCurrent(epoch, signal);
  const controller = new AbortController();
  const unobserve = observeTransferAbort(signal, () => controller.abort());
  let reader: ReadableStreamDefaultReader<Uint8Array> | undefined;
  try {
    const response = await fetch(request.url, {
      method: 'GET',
      headers: request.headers,
      credentials: 'omit',
      referrerPolicy: 'no-referrer',
      signal: controller.signal,
    });
    assertTransferCurrent(epoch, signal);
    if (!response.ok || !response.body) throw signedResponseError(response.status);
    reader = response.body.getReader();
    const hash = await createTransferHash(controller.signal);
    const chunks: Uint8Array<ArrayBuffer>[] = [];
    let received = 0;
    while (true) {
      assertTransferCurrent(epoch, signal);
      const part = await reader.read();
      assertTransferCurrent(epoch, signal);
      if (part.done) break;
      received += part.value.length;
      if (received > size)
        throw new ApiError(
          503,
          'storage.integrity_failed',
          'The downloaded file failed verification.',
        );
      hash.update(part.value);
      chunks.push(new Uint8Array(part.value));
      progress?.({ loaded: received, total: size, phase: 'downloading' });
    }
    assertTransferCurrent(epoch, signal);
    if (received !== size || hash.digest('hex') !== sha256)
      throw new ApiError(
        503,
        'storage.integrity_failed',
        'The downloaded file failed verification.',
      );
    return new Blob(chunks, { type: mime });
  } catch (error) {
    assertTransferCurrent(epoch, signal);
    if (error instanceof ApiError) throw error;
    throw signedResponseError(0);
  } finally {
    unobserve();
    if (reader) {
      await reader.cancel().catch(() => undefined);
      reader.releaseLock();
    }
  }
}

function downloadInBrowser(request: SignedRequest, name: string): void {
  safeRequest(request, 'GET');
  if (Object.keys(request.headers).length !== 0) throw new ApiResponseError('Storage download');
  if (Date.parse(request.expiresAt) <= Date.now()) throw signedResponseError(403);
  downloadFromUrl(request.url, name);
}
