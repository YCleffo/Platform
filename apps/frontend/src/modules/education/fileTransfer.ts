import { createSHA256 } from 'hash-wasm';
import { watch } from 'vue';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError, ApiResponseError, SupersededOperationError } from '@/shared/api/errors';
import type { MediaSource, ResolveMediaSource } from '@/shared/media/types';

export interface SignedRequest {
  url: string;
  method: 'GET' | 'PUT';
  headers: Record<string, string>;
  expiresAt: string;
}
export interface TransferProgress {
  loaded: number;
  total: number;
  phase: 'hashing' | 'uploading' | 'downloading' | 'verifying';
}
export interface TransferOptions {
  signal?: AbortSignal;
  progress?: (value: TransferProgress) => void;
}
export const educationFileAccept =
  '.pdf,.docx,.xlsx,.pptx,.png,.jpg,.jpeg,.webp,.gif,.txt,.md,.markdown,.json,.csv,.tsv,.log,.js,.ts,.jsx,.tsx,.vue,.css,.html,.xml,.py,.php,.sql,.sh,.yaml,.yml,.java,.c,.cpp,.cs,.go,.rs,.rb,.kt,.swift,.ps1,.toml,.ini,.mp3,.wav,.ogg,.m4a,.mp4,.webm';
export const educationFileLimit = 10 * 1024 * 1024;
const record = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);
export function signedRequestGuard(value: unknown): value is SignedRequest {
  return (
    record(value) &&
    typeof value.url === 'string' &&
    ['GET', 'PUT'].includes(String(value.method)) &&
    typeof value.expiresAt === 'string' &&
    Number.isFinite(Date.parse(value.expiresAt)) &&
    record(value.headers) &&
    Object.values(value.headers).every((header) => typeof header === 'string')
  );
}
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
  let url: URL;
  try {
    url = new URL(request.url);
  } catch {
    throw new ApiResponseError('Object transfer');
  }
  if (
    request.method !== method ||
    url.username ||
    url.password ||
    url.hash ||
    (url.protocol !== 'https:' &&
      !(url.protocol === 'http:' && ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname))) ||
    Object.keys(request.headers).some((name) =>
      /^(authorization|cookie|proxy-authorization)$/i.test(name),
    )
  ) {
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

/** Hashing retains one four-MiB chunk regardless of the source file size. */
export async function hashBlob(blob: Blob, options: TransferOptions = {}): Promise<string> {
  const epoch = coreAdminSession.epoch();
  const hash = await createSHA256();
  hash.init();
  for (let offset = 0; offset < blob.size; offset += 4 * 1024 * 1024) {
    assertTransferCurrent(epoch, options.signal);
    const chunk = await blob.slice(offset, offset + 4 * 1024 * 1024).arrayBuffer();
    assertTransferCurrent(epoch, options.signal);
    hash.update(new Uint8Array(chunk));
    options.progress?.({
      loaded: Math.min(offset + chunk.byteLength, blob.size),
      total: blob.size,
      phase: 'hashing',
    });
  }
  assertTransferCurrent(epoch, options.signal);
  return hash.digest('hex');
}

/** The object request carries only the signed S3 headers and never the Core access token. */
export function uploadSigned(
  request: SignedRequest,
  blob: Blob,
  options: TransferOptions = {},
): Promise<void> {
  safeRequest(request, 'PUT');
  const epoch = coreAdminSession.epoch();
  assertTransferCurrent(epoch, options.signal);
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('PUT', request.url);
    xhr.withCredentials = false;
    for (const [name, value] of Object.entries(request.headers)) {
      if (!/^(host|content-length|user-agent)$/i.test(name)) xhr.setRequestHeader(name, value);
    }
    xhr.upload.onprogress = (event) => {
      if (!options.signal?.aborted && epoch === coreAdminSession.epoch()) {
        options.progress?.({ loaded: event.loaded, total: blob.size, phase: 'uploading' });
      }
    };
    const unobserve = observeTransferAbort(options.signal, () => xhr.abort());
    const finish = (failure?: unknown) => {
      unobserve();
      try {
        assertTransferCurrent(epoch, options.signal);
        if (failure) reject(failure);
        else resolve();
      } catch (error) {
        reject(error);
      }
    };
    xhr.onload = () =>
      finish(xhr.status >= 200 && xhr.status < 300 ? undefined : signedResponseError(xhr.status));
    xhr.onerror = () => finish(signedResponseError(0));
    xhr.onabort = () => finish(new DOMException('Aborted', 'AbortError'));
    try {
      xhr.send(blob);
    } catch (error) {
      finish(error);
    }
  });
}

export async function downloadVerified(
  request: SignedRequest,
  size: number,
  sha256: string,
  mime: string,
  signal?: AbortSignal,
): Promise<Blob> {
  return downloadObject(request, size, sha256, mime, educationFileLimit, { signal });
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
  const url = URL.createObjectURL(blob);
  clickDownload(url, name);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
  return 'verified';
}

async function downloadObject(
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
    const hash = await createSHA256();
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

export function downloadInBrowser(request: SignedRequest, name: string): void {
  safeRequest(request, 'GET');
  if (Object.keys(request.headers).length !== 0) throw new ApiResponseError('Storage download');
  if (Date.parse(request.expiresAt) <= Date.now()) throw signedResponseError(403);
  clickDownload(request.url, name);
}

function clickDownload(url: string, name: string): void {
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = name;
  anchor.rel = 'noopener noreferrer';
  anchor.referrerPolicy = 'no-referrer';
  anchor.click();
}

interface EducationTransfer {
  id: string;
  status: string;
  expectedSize: number;
  expectedSha256: string;
  expiresAt: string;
  request: SignedRequest | null;
  result: Record<string, unknown> | null;
}
function educationTransferGuard(value: unknown): value is EducationTransfer {
  return (
    record(value) &&
    typeof value.id === 'string' &&
    typeof value.status === 'string' &&
    typeof value.expectedSize === 'number' &&
    typeof value.expectedSha256 === 'string' &&
    (value.request === null || signedRequestGuard(value.request)) &&
    (value.result === null || record(value.result))
  );
}
export async function educationUpload(
  org: string,
  path: string,
  file: File,
  settings: Record<string, unknown> = {},
  options: TransferOptions = {},
): Promise<Record<string, unknown>> {
  const epoch = coreAdminSession.epoch();
  const sha256 = await hashBlob(file, options);
  assertTransferCurrent(epoch, options.signal);
  const headers = { 'X-Education-Organization': org };
  const transfer = await coreAdminHttp.request<unknown>(path, {
    method: 'POST',
    headers,
    signal: options.signal,
    body: { ...settings, name: file.name, sizeBytes: file.size, sha256 },
  });
  if (!educationTransferGuard(transfer) || !transfer.request) throw new ApiResponseError(path);
  const metadata = `/education/file-transfers/${encodeURIComponent(transfer.id)}`;
  try {
    assertTransferCurrent(epoch, options.signal);
    try {
      await uploadSigned(transfer.request, file, options);
    } catch (error) {
      if (!signedRequestRejected(error)) throw error;
      assertTransferCurrent(epoch, options.signal);
      const renewed = await coreAdminHttp.request<unknown>(metadata, {
        method: 'GET',
        headers,
        signal: options.signal,
      });
      assertTransferCurrent(epoch, options.signal);
      if (!educationTransferGuard(renewed) || !renewed.request)
        throw new ApiResponseError(metadata);
      await uploadSigned(renewed.request, file, options);
    }
    assertTransferCurrent(epoch, options.signal);
    options.progress?.({ loaded: file.size, total: file.size, phase: 'verifying' });
    assertTransferCurrent(epoch, options.signal);
    const completed = await coreAdminHttp.request<unknown>(metadata + '/complete', {
      method: 'POST',
      headers,
      body: {},
      signal: options.signal,
    });
    if (!educationTransferGuard(completed) || completed.status !== 'confirmed' || !completed.result)
      throw new ApiResponseError(metadata);
    return completed.result;
  } catch (error) {
    if (options.signal?.aborted && epoch === coreAdminSession.epoch()) {
      await coreAdminHttp
        .request(metadata + '/abort', { method: 'POST', headers, body: {} })
        .catch(() => undefined);
    }
    throw error;
  }
}

export async function educationDownloadRequest(org: string, path: string, signal?: AbortSignal) {
  const epoch = coreAdminSession.epoch();
  const result = await coreAdminHttp.request<unknown>(path, {
    method: 'GET',
    headers: { 'X-Education-Organization': org },
    signal,
  });
  assertTransferCurrent(epoch, signal);
  if (
    !record(result) ||
    typeof result.sizeBytes !== 'number' ||
    typeof result.sha256 !== 'string' ||
    typeof result.mime !== 'string' ||
    !signedRequestGuard(result.request)
  )
    throw new ApiResponseError(path);
  return {
    request: result.request,
    sizeBytes: result.sizeBytes,
    sha256: result.sha256,
    mime: result.mime,
  };
}

export function educationPreviewSource(
  org: string,
  path: string,
  sizeBytes: number,
): ResolveMediaSource {
  let sha256: string | undefined;
  return async (signal) => {
    const result = await educationDownloadRequest(org, path, signal);
    if (result.sizeBytes !== sizeBytes || (sha256 !== undefined && result.sha256 !== sha256)) {
      throw new ApiResponseError(path);
    }
    sha256 = result.sha256;
    return signedPreviewSource(result.request);
  };
}

export async function educationDownload(
  org: string,
  path: string,
  signal?: AbortSignal,
): Promise<Blob> {
  const download = async (): Promise<Blob> => {
    const result = await educationDownloadRequest(org, path, signal);
    return downloadVerified(result.request, result.sizeBytes, result.sha256, result.mime, signal);
  };
  try {
    return await download();
  } catch (error) {
    if (!signedRequestRejected(error)) throw error;
    return download();
  }
}
