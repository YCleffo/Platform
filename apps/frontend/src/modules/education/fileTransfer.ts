import { isRecord as record } from '@/shared/api/guards';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { coreAdminSession } from '@/core/admin/session';
import { ApiResponseError } from '@/shared/api/errors';
import {
  isSignedObjectRequest,
  type SignedObjectRequest as SignedRequest,
} from '@/shared/api/signedObjectRequest';
import {
  assertTransferCurrent,
  hashBlob,
  uploadSigned,
  signedRequestRejected,
  signedPreviewSource,
  downloadObject,
  type TransferOptions,
} from '@/shared/api/signedObjectTransfer';
import type { ResolveMediaSource } from '@/shared/media/types';

export const educationFileAccept =
  '.pdf,.docx,.xlsx,.pptx,.png,.jpg,.jpeg,.webp,.gif,.txt,.md,.markdown,.json,.csv,.tsv,.log,.js,.ts,.jsx,.tsx,.vue,.css,.html,.xml,.py,.php,.sql,.sh,.yaml,.yml,.java,.c,.cpp,.cs,.go,.rs,.rb,.kt,.swift,.ps1,.toml,.ini,.mp3,.wav,.ogg,.m4a,.mp4,.webm';
export const educationFileLimit = 10 * 1024 * 1024;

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
    (value.request === null || isSignedObjectRequest(value.request)) &&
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
  const headers = organizationHeaders(org);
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
    headers: organizationHeaders(org),
    signal,
  });
  assertTransferCurrent(epoch, signal);
  if (
    !record(result) ||
    typeof result.sizeBytes !== 'number' ||
    typeof result.sha256 !== 'string' ||
    typeof result.mime !== 'string' ||
    !isSignedObjectRequest(result.request)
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
    return downloadObject(
      result.request,
      result.sizeBytes,
      result.sha256,
      result.mime,
      educationFileLimit,
      { signal },
    );
  };
  try {
    return await download();
  } catch (error) {
    if (!signedRequestRejected(error)) throw error;
    return download();
  }
}
