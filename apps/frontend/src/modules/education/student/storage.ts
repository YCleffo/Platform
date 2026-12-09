import { watch } from 'vue';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError, ApiResponseError, NetworkError } from '@/shared/api/errors';
import {
  isSignedObjectRequest,
  type SignedObjectRequest as SignedRequest,
} from '@/shared/api/signedObjectRequest';
import type { Page } from '../../education/api';
import {
  assertTransferCurrent,
  hashBlob,
  uploadSigned,
  downloadStorageObject,
  signedRequestRejected,
  signedPreviewSource,
  type TransferOptions,
} from '../fileTransfer';

export interface StorageSpace {
  id: string;
  studentId: string;
  maxFiles: number;
  maxBytes: number;
  fileCount: number;
  totalBytes: number;
  createdAt: string;
}
export interface StorageFile {
  id: string;
  path: string;
  version: number | null;
  sizeBytes: number | null;
  sha256: string | null;
  createdAt: string | null;
}
export interface StorageDirectory extends Page<StorageFile> {
  folders: string[];
}
export interface FileVersion {
  id: string;
  version: number;
  sizeBytes: number;
  sha256: string;
  createdAt: string;
}
export interface FileConflict {
  id: string;
  path: string;
  serverVersion: number | null;
  deviceVersion: number | null;
  serverSha256: string | null;
  deviceSha256: string | null;
  resolvedAt: string | null;
  createdAt: string;
}
export interface TransferTicket {
  id: string;
  spaceId: string;
  purpose: 'upload' | 'download';
  path: string;
  token: string;
  expiresAt: string;
}
export interface UploadResult {
  path: string;
  version: number;
  sha256: string;
  size?: number;
}

type Guard<T> = (value: unknown) => value is T;
const record = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);
const text = (value: unknown): value is string => typeof value === 'string';
const uuid = (value: unknown): value is string =>
  text(value) && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(value);
const instant = (value: unknown): value is string =>
  text(value) && Number.isFinite(Date.parse(value)) && value.includes('T');
const integer = (value: unknown): value is number =>
  typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
const pageGuard =
  <T>(item: Guard<T>): Guard<Page<T>> =>
  (v): v is Page<T> =>
    record(v) &&
    Array.isArray(v.items) &&
    v.items.length <= 50 &&
    v.items.every(item) &&
    integer(v.limit) &&
    integer(v.offset) &&
    (v.nextOffset === null || integer(v.nextOffset));

const spaceGuard: Guard<StorageSpace> = (v): v is StorageSpace =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.studentId) &&
  integer(v.maxFiles) &&
  integer(v.maxBytes) &&
  integer(v.fileCount) &&
  integer(v.totalBytes) &&
  instant(v.createdAt);
const fileGuard: Guard<StorageFile> = (v): v is StorageFile =>
  record(v) &&
  uuid(v.id) &&
  text(v.path) &&
  (v.version === null || integer(v.version)) &&
  (v.sizeBytes === null || integer(v.sizeBytes)) &&
  (v.sha256 === null || text(v.sha256)) &&
  (v.createdAt === null || instant(v.createdAt));
const filePageGuard = pageGuard(fileGuard);
const directoryGuard: Guard<StorageDirectory> = (v): v is StorageDirectory =>
  record(v) && Array.isArray(v.folders) && v.folders.every(text) && filePageGuard(v);
const versionGuard: Guard<FileVersion> = (v): v is FileVersion =>
  record(v) &&
  uuid(v.id) &&
  integer(v.version) &&
  integer(v.sizeBytes) &&
  text(v.sha256) &&
  instant(v.createdAt);
const conflictGuard: Guard<FileConflict> = (v): v is FileConflict =>
  record(v) &&
  uuid(v.id) &&
  text(v.path) &&
  (v.serverVersion === null || integer(v.serverVersion)) &&
  (v.deviceVersion === null || integer(v.deviceVersion)) &&
  (v.serverSha256 === null || text(v.serverSha256)) &&
  (v.deviceSha256 === null || text(v.deviceSha256)) &&
  (v.resolvedAt === null || instant(v.resolvedAt)) &&
  instant(v.createdAt);
const ticketGuard: Guard<TransferTicket> = (v): v is TransferTicket =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.spaceId) &&
  ['upload', 'download'].includes(String(v.purpose)) &&
  text(v.path) &&
  text(v.token) &&
  instant(v.expiresAt);
const uploadGuard: Guard<UploadResult> = (v): v is UploadResult =>
  record(v) &&
  text(v.path) &&
  integer(v.version) &&
  text(v.sha256) &&
  (v.size === undefined || integer(v.size));
// coreAdminHttp already prefixes paths with /api.
const storagePath = '/storage';

async function get<T>(
  path: string,
  org: string,
  guard: Guard<T>,
  signal?: AbortSignal,
): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'GET',
    headers: { 'X-Education-Organization': org },
    signal,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}
async function post<T>(
  path: string,
  org: string,
  body: unknown,
  guard: Guard<T>,
  signal?: AbortSignal,
): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'POST',
    headers: { 'X-Education-Organization': org },
    body,
    signal,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}

interface ObjectTransfer {
  id: string;
  ticketId: string;
  direction: 'upload' | 'download';
  status: string;
  mode: 'single' | 'multipart';
  expectedSize: number;
  expectedSha256: string;
  partSize: number | null;
  totalParts: number | null;
  request: SignedRequest | null;
  completedParts: { partNumber: number; sizeBytes: number; etag: string }[];
  result: UploadResult | null;
}
const objectTransferGuard: Guard<ObjectTransfer> = (value): value is ObjectTransfer =>
  record(value) &&
  uuid(value.id) &&
  ['upload', 'download'].includes(String(value.direction)) &&
  ['single', 'multipart'].includes(String(value.mode)) &&
  text(value.status) &&
  integer(value.expectedSize) &&
  text(value.expectedSha256) &&
  (value.request === null || isSignedObjectRequest(value.request)) &&
  Array.isArray(value.completedParts) &&
  value.completedParts.every(
    (part) => record(part) && integer(part.partNumber) && integer(part.sizeBytes),
  ) &&
  (value.result === null || uploadGuard(value.result));
const uploads = new Map<string, { id: string; sent: boolean }>();
watch(coreAdminSessionEpoch, () => uploads.clear(), { flush: 'sync' });
async function transferPost(
  org: string,
  path: string,
  body: unknown,
  signal?: AbortSignal,
): Promise<ObjectTransfer> {
  const value = await coreAdminHttp.request<unknown>(path, {
    method: 'POST',
    headers: { 'X-Education-Organization': org },
    body,
    signal,
  });
  if (!objectTransferGuard(value)) throw new ApiResponseError(path);
  return value;
}
async function readTransfer(
  org: string,
  id: string,
  signal?: AbortSignal,
): Promise<ObjectTransfer> {
  return get(
    `${storagePath}/transfers/${encodeURIComponent(id)}`,
    org,
    objectTransferGuard,
    signal,
  );
}

async function resumeUpload(
  org: string,
  id: string,
  signal?: AbortSignal,
): Promise<ObjectTransfer | undefined> {
  try {
    const transfer = await readTransfer(org, id, signal);
    return transfer.status === 'expired' || transfer.status === 'aborted' ? undefined : transfer;
  } catch (error) {
    if (!(error instanceof ApiError) || error.status !== 404) throw error;
    return undefined;
  }
}

function storageCode(error: ApiError): unknown {
  return error.meta?.storageCode ?? error.code;
}

export function storageVersionConflict(error: unknown): boolean {
  return (
    error instanceof ApiError && error.status === 409 && storageCode(error) === 'version_conflict'
  );
}

function renewSignedRequest(request: SignedRequest, error: unknown): boolean {
  return (
    signedRequestRejected(error) ||
    (error instanceof ApiError &&
      error.code === 'storage.unavailable' &&
      Date.parse(request.expiresAt) <= Date.now())
  );
}

export async function uploadStorageFile(
  org: string,
  path: string,
  file: File,
  options: TransferOptions = {},
): Promise<UploadResult> {
  const epoch = coreAdminSession.epoch();
  const sha256 = await hashBlob(file, options);
  assertTransferCurrent(epoch, options.signal);
  const key = `${epoch}:${org}:${path}:${sha256}:${file.size}`;
  let pending = uploads.get(key);
  let transfer = pending ? await resumeUpload(org, pending.id, options.signal) : undefined;
  assertTransferCurrent(epoch, options.signal);
  if (!transfer) {
    uploads.delete(key);
    const ticket = await storageApi.ticket(
      org,
      'upload',
      path,
      { expectedSize: file.size, expectedSha256: sha256 },
      options.signal,
    );
    assertTransferCurrent(epoch, options.signal);
    transfer = await transferPost(
      org,
      `${storagePath}/transfers`,
      { ticketId: ticket.id, token: ticket.token },
      options.signal,
    );
    if (epoch !== coreAdminSession.epoch()) assertTransferCurrent(epoch);
    pending = { id: transfer.id, sent: false };
    uploads.set(key, pending);
  }
  const metadata = `${storagePath}/transfers/${encodeURIComponent(transfer.id)}`;
  const receipt = (value: ObjectTransfer): UploadResult | null => {
    if (
      value.direction !== 'upload' ||
      value.expectedSize !== file.size ||
      value.expectedSha256 !== sha256
    ) {
      throw new ApiResponseError(metadata);
    }
    if (value.status !== 'confirmed') return null;
    if (
      !value.result ||
      value.result.path !== path ||
      value.result.sha256 !== sha256 ||
      (value.result.size !== undefined && value.result.size !== file.size)
    )
      throw new ApiResponseError(metadata);
    uploads.delete(key);
    return value.result;
  };
  try {
    assertTransferCurrent(epoch, options.signal);
    const saved = receipt(transfer);
    if (saved) return saved;
    if (transfer.status !== 'verifying' && !pending?.sent) {
      if (transfer.mode === 'single') {
        if (!transfer.request) throw new ApiResponseError(metadata);
        try {
          await uploadSigned(transfer.request, file, options);
        } catch (error) {
          if (!renewSignedRequest(transfer.request, error)) throw error;
          assertTransferCurrent(epoch, options.signal);
          transfer = await transferPost(org, metadata + '/refresh', {}, options.signal);
          assertTransferCurrent(epoch, options.signal);
          if (!transfer.request) throw new ApiResponseError(metadata);
          await uploadSigned(transfer.request, file, options);
        }
      } else {
        if (
          !integer(transfer.partSize) ||
          transfer.partSize < 5242880 ||
          !integer(transfer.totalParts)
        )
          throw new ApiResponseError(metadata);
        const done = new Set(transfer.completedParts.map((part) => part.partNumber));
        let uploaded = transfer.completedParts.reduce((sum, part) => sum + part.sizeBytes, 0);
        for (let number = 1; number <= transfer.totalParts; number++) {
          assertTransferCurrent(epoch, options.signal);
          if (done.has(number)) continue;
          const part = file.slice(
            (number - 1) * transfer.partSize,
            Math.min(number * transfer.partSize, file.size),
          );
          const partSha = await hashBlob(part, { signal: options.signal });
          const sign = async (): Promise<SignedRequest> => {
            assertTransferCurrent(epoch, options.signal);
            const value = await coreAdminHttp.request<unknown>(metadata + '/parts', {
              method: 'POST',
              headers: { 'X-Education-Organization': org },
              signal: options.signal,
              body: { parts: [{ partNumber: number, sha256: partSha, sizeBytes: part.size }] },
            });
            assertTransferCurrent(epoch, options.signal);
            if (
              !record(value) ||
              !Array.isArray(value.items) ||
              !record(value.items[0]) ||
              !isSignedObjectRequest(value.items[0].request)
            )
              throw new ApiResponseError(metadata);
            return value.items[0].request;
          };
          const progress = (value: { loaded: number }) =>
            options.progress?.({
              loaded: uploaded + value.loaded,
              total: file.size,
              phase: 'uploading',
            });
          const signed = await sign();
          assertTransferCurrent(epoch, options.signal);
          try {
            await uploadSigned(signed, part, { signal: options.signal, progress });
          } catch (error) {
            if (!renewSignedRequest(signed, error)) throw error;
            const renewed = await sign();
            assertTransferCurrent(epoch, options.signal);
            await uploadSigned(renewed, part, { signal: options.signal, progress });
          }
          uploaded += part.size;
          options.progress?.({ loaded: uploaded, total: file.size, phase: 'uploading' });
        }
      }
    }
    assertTransferCurrent(epoch, options.signal);
    options.progress?.({ loaded: file.size, total: file.size, phase: 'verifying' });
    assertTransferCurrent(epoch, options.signal);
    if (pending) pending.sent = true;
    try {
      const result = await transferPost(org, metadata + '/complete', {}, options.signal);
      assertTransferCurrent(epoch);
      const saved = receipt(result);
      if (saved) return saved;
      throw new ApiResponseError(metadata);
    } catch (error) {
      const ambiguous =
        !(error instanceof ApiError) ||
        error instanceof NetworkError ||
        error instanceof ApiResponseError ||
        error.status >= 500;
      if (!ambiguous) throw error;
      assertTransferCurrent(epoch, options.signal);
      const status = await readTransfer(org, transfer.id, options.signal).catch(
        (failure: unknown) => {
          if (failure instanceof ApiError && (failure.status === 401 || failure.status === 403))
            throw failure;
          return null;
        },
      );
      assertTransferCurrent(epoch, options.signal);
      const saved = status && receipt(status);
      if (saved) return saved;
      throw error;
    }
  } catch (error) {
    if (epoch === coreAdminSession.epoch()) {
      if (options.signal?.aborted || storageVersionConflict(error)) {
        const response = await transferPost(org, metadata + '/abort', {}).catch(() => null);
        assertTransferCurrent(epoch);
        if (response) {
          const saved = receipt(response);
          if (saved) return saved;
          if (response.status === 'aborted') uploads.delete(key);
        }
        if (storageVersionConflict(error)) uploads.delete(key);
      } else if (
        pending &&
        error instanceof ApiError &&
        ['upload_incomplete', 'upload_missing'].includes(String(storageCode(error)))
      ) {
        pending.sent = false;
      }
    }
    throw error;
  }
}

export const storageApi = {
  space: (org: string, signal?: AbortSignal) =>
    get(`${storagePath}/space`, org, spaceGuard, signal),
  directory: async (org: string, folder: string, offset = 0, signal?: AbortSignal) => {
    const query = new URLSearchParams({ folder, offset: String(offset) });
    const endpoint = `${storagePath}/files?${query}`;
    const page = await get(endpoint, org, directoryGuard, signal);
    if (page.offset !== offset || (page.nextOffset !== null && page.nextOffset <= offset)) {
      throw new ApiResponseError(endpoint);
    }
    return page;
  },
  renameFile: (org: string, path: string, newPath: string) =>
    post(`${storagePath}/files/rename`, org, { path, newPath }, fileGuard),
  conflicts: (org: string, offset = 0, signal?: AbortSignal) =>
    get(`${storagePath}/conflicts?offset=${offset}`, org, pageGuard(conflictGuard), signal),
  resolveConflict: (org: string, id: string) =>
    post(
      `${storagePath}/conflicts/${encodeURIComponent(id)}/resolve`,
      org,
      { resolution: 'keep_server' },
      conflictGuard,
    ),
  fileVersions: (org: string, path: string, signal?: AbortSignal) =>
    get(
      `${storagePath}/files/versions?path=${encodeURIComponent(path)}`,
      org,
      (v): v is { items: FileVersion[] } =>
        record(v) && Array.isArray(v.items) && v.items.every(versionGuard),
      signal,
    ),
  restoreFile: (org: string, path: string, version: number) =>
    post(`${storagePath}/files/restore`, org, { path, version }, fileGuard),
  deleteFile: async (
    org: string,
    path: string,
    fileId?: string,
  ): Promise<{ path: string; deleted: true; trashItemId?: string }> => {
    const payload = await coreAdminHttp.request<unknown>(`${storagePath}/files`, {
      method: 'DELETE',
      headers: { 'X-Education-Organization': org },
      body: { path, ...(fileId ? { fileId } : {}) },
    });
    if (
      record(payload) &&
      payload.path === path &&
      payload.deleted === true &&
      (payload.trashItemId === undefined || uuid(payload.trashItemId))
    ) {
      return {
        path,
        deleted: true,
        ...(payload.trashItemId ? { trashItemId: payload.trashItemId } : {}),
      };
    }
    throw new ApiResponseError(`${storagePath}/files`);
  },
  ticket: (
    org: string,
    purpose: 'upload' | 'download',
    path: string,
    expected: { expectedSize?: number; expectedSha256?: string } = {},
    signal?: AbortSignal,
  ) => post(`${storagePath}/tickets`, org, { purpose, path, ...expected }, ticketGuard, signal),
  uploadFile: uploadStorageFile,
  previewSource: (org: string, file: StorageFile) => {
    const epoch = coreAdminSession.epoch();
    let transfer: ObjectTransfer | undefined;
    return async (signal: AbortSignal) => {
      assertTransferCurrent(epoch, signal);
      if (transfer) {
        transfer = await transferPost(
          org,
          `${storagePath}/transfers/${encodeURIComponent(transfer.id)}/refresh`,
          {},
          signal,
        );
      } else {
        const ticket = await storageApi.ticket(org, 'download', file.path, {}, signal);
        assertTransferCurrent(epoch, signal);
        transfer = await transferPost(
          org,
          `${storagePath}/transfers`,
          { ticketId: ticket.id, token: ticket.token },
          signal,
        );
      }
      assertTransferCurrent(epoch, signal);
      if (
        !transfer.request ||
        transfer.direction !== 'download' ||
        (file.sha256 && file.sha256 !== transfer.expectedSha256) ||
        (file.sizeBytes !== null && file.sizeBytes !== transfer.expectedSize)
      ) {
        throw new ApiResponseError('Storage file changed');
      }
      return signedPreviewSource(transfer.request);
    };
  },
  downloadFile: async (
    org: string,
    path: string,
    signal?: AbortSignal,
    progress?: TransferOptions['progress'],
  ): Promise<'verified' | 'browser'> => {
    const epoch = coreAdminSession.epoch();
    const ticket = await storageApi.ticket(org, 'download', path, {}, signal);
    assertTransferCurrent(epoch, signal);
    let transfer = await transferPost(
      org,
      `${storagePath}/transfers`,
      { ticketId: ticket.id, token: ticket.token },
      signal,
    );
    assertTransferCurrent(epoch, signal);
    const refresh = async () => {
      const next = await transferPost(
        org,
        `${storagePath}/transfers/${encodeURIComponent(transfer.id)}/refresh`,
        {},
        signal,
      );
      assertTransferCurrent(epoch, signal);
      if (
        next.expectedSize !== transfer.expectedSize ||
        next.expectedSha256 !== transfer.expectedSha256
      ) {
        throw new ApiResponseError('Storage transfer');
      }
      transfer = next;
    };
    const download = () => {
      assertTransferCurrent(epoch, signal);
      if (!transfer.request || transfer.direction !== 'download')
        throw new ApiResponseError('Storage transfer');
      return downloadStorageObject(
        transfer.request,
        transfer.expectedSize,
        transfer.expectedSha256,
        path.split('/').pop() ?? 'file',
        { signal, progress },
      );
    };
    if (transfer.request && Date.parse(transfer.request.expiresAt) <= Date.now()) {
      await refresh();
      return download();
    }
    try {
      return await download();
    } catch (error) {
      if (!transfer.request || !renewSignedRequest(transfer.request, error)) throw error;
      await refresh();
      return download();
    }
  },
};
