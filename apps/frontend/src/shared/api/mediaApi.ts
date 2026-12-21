import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { watch } from 'vue';
import {
  ApiError,
  ApiResponseError,
  NetworkError,
  SupersededOperationError,
} from '@/shared/api/errors';
import { hashBlobSha256, sendBinary } from './binaryTransfer';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { coreClientHeaders } from '@/core/admin/clientInstance';

export interface ReservedMediaUpload {
  id: string;
  uploadUrl: string;
  expiresAt: string;
}

export interface UploadedMediaResult {
  id: string;
  status: string;
  sizeBytes: number;
  sha256: string;
  verifiedMime?: string;
}

export interface MediaVariant {
  variantKey: string;
  mimeType: string;
  sizeBytes: number;
  width: number | null;
  height: number | null;
  durationSeconds?: number | null;
  profile?: string;
  profileVersion?: number;
  state?: string;
  url?: string;
  metadata?: Record<string, unknown>;
}

export interface MediaListPage {
  items: MediaAsset[];
  total: number;
  fileCount: number;
  totalBytes: number;
  folders: string[];
  limit: number;
  offset: number;
}

export type MediaSort = 'date' | 'name' | 'kind' | 'size';
export interface MediaListQuery {
  folder?: string;
  kind?: string;
  q?: string;
  offset?: number;
  limit?: number;
  sort?: MediaSort;
  direction?: 'asc' | 'desc';
}

export interface MediaAsset {
  id: string;
  kind: string;
  originalName: string;
  originalMime: string;
  verifiedMime?: string;
  sizeBytes: number;
  sha256: string;
  durationSeconds?: number | null;
  width?: number | null;
  height?: number | null;
  codec?: string | null;
  status: string;
  mediaState?: 'NONE' | 'PENDING' | 'PROCESSING' | 'READY' | 'FAILED' | 'CANCELLED';
  mediaError?: string | null;
  mediaProfileVersion?: number;
  processedAt?: string | null;
  metadata?: Record<string, unknown>;
  variants?: MediaVariant[];
  thumbnailUrl?: string | null;
  previewUrl?: string | null;
  playbackVariantUrl?: string | null;
  waveformUrl?: string | null;
  createdAt: string;
  updatedAt?: string;
}

export interface PlaybackInfo {
  url: string;
  mime: string;
  durationSeconds: number | null;
  expiresAt: string;
  mediaState?: string;
  variant?: string | null;
}

export interface UploadProgressInfo {
  loaded: number;
  total: number;
  lengthComputable: boolean;
  percent: number | null;
}

function parseXhrResponse(raw: string): unknown {
  if (!raw) return undefined;
  try {
    const parsed = JSON.parse(raw) as unknown;
    if (
      typeof parsed === 'object' &&
      parsed !== null &&
      (parsed as { status?: unknown }).status === 'success' &&
      'data' in parsed
    ) {
      return (parsed as { data: unknown }).data;
    }
    return parsed;
  } catch {
    return raw;
  }
}

function parseXhrError(status: number, raw: string): ApiError {
  try {
    const parsed = JSON.parse(raw) as Record<string, unknown>;
    if (
      parsed &&
      typeof parsed.error === 'object' &&
      parsed.error !== null &&
      typeof (parsed.error as { code?: unknown }).code === 'string'
    ) {
      const err = parsed.error as {
        code: string;
        message?: string;
        meta?: Record<string, unknown>;
      };
      return new ApiError(status, err.code, err.message ?? 'Upload failed.', null, err.meta);
    }
    if (typeof parsed?.error === 'string' && typeof parsed?.message === 'string') {
      return new ApiError(status, parsed.error, parsed.message, null, parsed);
    }
  } catch {
    // Non-JSON response
  }
  return new ApiError(status, 'upload_failed', 'Upload failed.');
}

async function uploadMediaBinary(
  assetId: string,
  blob: Blob,
  headers: Record<string, string>,
  options: { signal?: AbortSignal; onProgress?: (info: UploadProgressInfo) => void },
): Promise<UploadedMediaResult> {
  options.signal?.throwIfAborted();
  const url = '/api/media/upload/' + encodeURIComponent(assetId);
  const token = coreAdminSession.accessToken();
  const requestHeaders = {
    ...coreClientHeaders(),
    ...headers,
    ...(token ? { Authorization: 'Bearer ' + token } : {}),
  };
  const onProgress = ({
    loaded,
    total,
    lengthComputable,
  }: Pick<ProgressEvent, 'loaded' | 'total' | 'lengthComputable'>) => {
    const size = lengthComputable ? total : blob.size;
    options.onProgress?.({
      loaded,
      total: size,
      lengthComputable: lengthComputable || size > 0,
      percent: size > 0 ? Math.max(0, Math.min(100, Math.round((loaded / size) * 100))) : null,
    });
  };
  let response: { status: number; text: string };
  if (typeof XMLHttpRequest === 'undefined') {
    const result = await fetch(url, {
      method: 'POST',
      body: blob,
      headers: requestHeaders,
      signal: options.signal,
      credentials: 'same-origin',
    });
    response = { status: result.status, text: await result.text() };
    if (result.ok) onProgress({ loaded: blob.size, total: blob.size, lengthComputable: true });
  } else {
    response = await sendBinary(blob, {
      url,
      method: 'POST',
      headers: requestHeaders,
      signal: options.signal,
      authenticated: true,
      onProgress,
    });
  }
  if (response.status < 200 || response.status >= 300)
    throw parseXhrError(response.status, response.text);
  return parseXhrResponse(response.text) as UploadedMediaResult;
}

function requireFolder(payload: unknown, folderPath: string): void {
  if (
    !payload ||
    typeof payload !== 'object' ||
    !('folderPath' in payload) ||
    payload.folderPath !== folderPath
  )
    throw new ApiResponseError('/media/folders');
}

export const mediaApi = {
  async createFolder(organizationId: string, folderPath: string): Promise<void> {
    const payload = await coreAdminHttp.request<unknown>('/media/folders', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { folderPath },
    });
    requireFolder(payload, folderPath);
  },

  async deleteFolder(organizationId: string, folderPath: string): Promise<void> {
    const payload = await coreAdminHttp.request<unknown>('/media/folders', {
      method: 'DELETE',
      headers: organizationHeaders(organizationId),
      query: { folderPath },
    });
    requireFolder(payload, folderPath);
  },

  async reserveUpload(
    organizationId: string,
    payload: {
      kind: 'voice' | 'video_note' | 'audio' | 'video' | 'image' | 'document';
      name: string;
      mime: string;
      sizeBytes: number;
      sha256: string;
      folderPath?: string;
    },
  ): Promise<ReservedMediaUpload> {
    return coreAdminHttp.request<ReservedMediaUpload>('/media/reserve', {
      method: 'POST',
      body: payload,
      headers: organizationHeaders(organizationId),
    });
  },

  async uploadBinary(
    organizationId: string,
    assetId: string,
    blob: Blob,
    sha256: string,
    options?: { signal?: AbortSignal; onProgress?: (info: UploadProgressInfo) => void },
  ): Promise<UploadedMediaResult> {
    const headers = {
      ...organizationHeaders(organizationId),
      'Content-Type': blob.type || 'application/octet-stream',
      'X-Content-Sha256': sha256,
    };
    if (options?.onProgress) {
      return uploadMediaBinary(assetId, blob, headers, options);
    }
    return coreAdminHttp.request<UploadedMediaResult>(
      '/media/upload/' + encodeURIComponent(assetId),
      {
        method: 'POST',
        body: blob,
        headers,
        signal: options?.signal,
      },
    );
  },

  async cancelUpload(
    mediaId: string,
    organizationId?: string,
  ): Promise<{ asset: MediaAsset; cancelled: boolean }> {
    return coreAdminHttp.request<{ asset: MediaAsset; cancelled: boolean }>(
      `/media/${encodeURIComponent(mediaId)}/cancel`,
      {
        method: 'POST',
        body: {},
        headers: organizationHeaders(organizationId),
      },
    );
  },

  async confirmUpload(
    organizationId: string,
    assetId: string,
    metadata?: Record<string, unknown>,
    signal?: AbortSignal,
  ): Promise<MediaAsset> {
    return coreAdminHttp.request<MediaAsset>(`/media/${assetId}/confirm`, {
      method: 'POST',
      body: { metadata },
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async getPlaybackUrl(
    organizationId: string,
    assetId: string,
    variant?: string,
    signal?: AbortSignal,
    original = false,
  ): Promise<PlaybackInfo> {
    return coreAdminHttp.request<PlaybackInfo>(`/media/${assetId}/playback`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      query: {
        ...(variant ? { variant } : {}),
        ...(original ? { original: '1' } : {}),
      },
      signal,
    });
  },

  async getAsset(
    organizationId: string,
    assetId: string,
    signal?: AbortSignal,
  ): Promise<MediaAsset> {
    const path = `/media/${encodeURIComponent(assetId)}`;
    const asset = await coreAdminHttp.request<MediaAsset>(path, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
    if (
      !asset ||
      asset.id !== assetId ||
      typeof asset.originalName !== 'string' ||
      typeof asset.status !== 'string' ||
      typeof asset.kind !== 'string'
    ) {
      throw new ApiResponseError(path);
    }
    return asset;
  },

  async getWaveform(
    organizationId: string,
    assetId: string,
    signal?: AbortSignal,
  ): Promise<number[]> {
    const playback = await this.getPlaybackUrl(organizationId, assetId, 'waveform', signal);
    const response = await fetch(playback.url, { signal, credentials: 'omit' });
    if (!response.ok) return [];
    const payload: unknown = await response.json();
    const peaks = (payload as { peaks?: unknown })?.peaks;
    if (!Array.isArray(peaks)) return [];
    return peaks
      .filter((value): value is number => typeof value === 'number' && Number.isFinite(value))
      .slice(0, 512)
      .map((value) => Math.max(0, Math.min(1, value)));
  },

  async listAssets(
    organizationId: string,
    options: MediaListQuery & { signal?: AbortSignal } = {},
  ): Promise<MediaListPage> {
    const { signal, ...query } = options;
    return coreAdminHttp.request<MediaListPage>('/media', {
      method: 'GET',
      signal,
      headers: organizationHeaders(organizationId),
      query,
    });
  },

  async renameAsset(organizationId: string, assetId: string, name: string): Promise<MediaAsset> {
    return coreAdminHttp.request<MediaAsset>(`/media/${encodeURIComponent(assetId)}/rename`, {
      method: 'POST',
      body: { name },
      headers: organizationHeaders(organizationId),
    });
  },

  async moveAsset(
    organizationId: string,
    assetId: string,
    folderPath: string,
  ): Promise<MediaAsset> {
    return coreAdminHttp.request<MediaAsset>(`/media/${encodeURIComponent(assetId)}/move`, {
      method: 'POST',
      body: { folderPath },
      headers: organizationHeaders(organizationId),
    });
  },

  async copyAsset(
    organizationId: string,
    assetId: string,
    folderPath?: string,
  ): Promise<MediaAsset> {
    return coreAdminHttp.request<MediaAsset>(`/media/${encodeURIComponent(assetId)}/copy`, {
      method: 'POST',
      body: folderPath !== undefined ? { folderPath } : {},
      headers: organizationHeaders(organizationId),
    });
  },

  async getDownloadUrl(
    organizationId: string,
    assetId: string,
    signal?: AbortSignal,
  ): Promise<string> {
    const playback = await this.getPlaybackUrl(organizationId, assetId, undefined, signal, true);
    const sep = playback.url.includes('?') ? '&' : '?';
    return `${playback.url}${sep}download=1`;
  },

  async reprocessAsset(organizationId: string, assetId: string): Promise<MediaAsset> {
    return coreAdminHttp.request<MediaAsset>(`/media/${encodeURIComponent(assetId)}/reprocess`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
    });
  },

  async uploadAsset(
    organizationId: string,
    blob: Blob,
    input: {
      kind: 'voice' | 'video_note' | 'audio' | 'video' | 'image' | 'document';
      name: string;
      durationSeconds?: number;
      filePlacement?: { folderPath: string };
    },
    options?: {
      signal?: AbortSignal;
      onProgress?: (info: UploadProgressInfo) => void;
      onReserved?: (reservation: ReservedMediaUpload) => void;
    },
  ): Promise<{ id: string; asset: MediaAsset | null }> {
    const epoch = coreAdminSession.epoch();
    const sessionAbort = new AbortController();
    const stopWatching = watch(
      coreAdminSessionEpoch,
      () => {
        sessionAbort.abort(new SupersededOperationError());
      },
      { flush: 'sync' },
    );
    const signal = options?.signal
      ? AbortSignal.any([options.signal, sessionAbort.signal])
      : sessionAbort.signal;
    const mime =
      blob.type ||
      (input.kind === 'voice'
        ? 'audio/webm'
        : input.kind === 'video_note'
          ? 'video/webm'
          : 'application/octet-stream');
    let reserved: ReservedMediaUpload | undefined;
    try {
      const sha256 = await hashBlobSha256(blob, signal);
      signal.throwIfAborted();
      reserved = await this.reserveUpload(organizationId, {
        kind: input.kind,
        name: input.name,
        mime,
        sizeBytes: blob.size,
        sha256,
        ...(input.filePlacement?.folderPath ? { folderPath: input.filePlacement.folderPath } : {}),
      });
      signal.throwIfAborted();
      options?.onReserved?.(reserved);
      signal.throwIfAborted();
      await this.uploadBinary(organizationId, reserved.id, blob, sha256, {
        signal,
        onProgress: options?.onProgress,
      });
      signal.throwIfAborted();
      const metadata = input.filePlacement
        ? {
            mimeType: mime,
            sizeBytes: blob.size,
            sha256,
          }
        : input.durationSeconds !== undefined
          ? { durationSeconds: input.durationSeconds }
          : null;
      let asset: MediaAsset | null = null;
      if (metadata) {
        try {
          asset = await this.confirmUpload(organizationId, reserved.id, metadata, signal);
        } catch (error) {
          signal.throwIfAborted();
          if (!(
            error instanceof NetworkError ||
            error instanceof ApiResponseError ||
            (error instanceof ApiError && error.status >= 500)
          )) {
            throw error;
          }
          // The server may have already committed the asset even though the response was lost.
          const confirmed = await this.getAsset(organizationId, reserved.id, signal).catch(
            () => null,
          );
          if (
            confirmed?.status !== 'READY' ||
            confirmed.sha256 !== sha256 ||
            confirmed.sizeBytes !== blob.size
          ) {
            throw error;
          }
          asset = confirmed;
        }
      }
      signal.throwIfAborted();
      return { id: reserved.id, asset };
    } catch (error) {
      if (reserved && signal.aborted && coreAdminSession.epoch() === epoch) {
        await this.cancelUpload(reserved.id, organizationId).catch(() => undefined);
      }
      signal.throwIfAborted();
      throw error;
    } finally {
      stopWatching();
    }
  },

  /**
   * Complete end-to-end media upload flow:
   * Blob -> SHA-256 -> Reserve -> Binary Upload -> Confirm -> READY media asset.
   */
  async uploadMediaBlob(
    organizationId: string,
    blob: Blob,
    kind: 'voice' | 'video_note' | 'audio' | 'video' | 'image' | 'document',
    durationSeconds?: number,
    options?: {
      signal?: AbortSignal;
      onProgress?: (info: UploadProgressInfo) => void;
      onReserved?: (reservation: ReservedMediaUpload) => void;
    },
  ): Promise<{
    id: string;
    url: string;
    mimeType: string;
    durationSeconds?: number;
    mediaState?: string;
  }> {
    const ext = blob.type.includes('ogg')
      ? 'ogg'
      : blob.type.includes('mp4')
        ? 'mp4'
        : blob.type.includes('webm') || kind === 'voice' || kind === 'video_note'
          ? 'webm'
          : 'bin';
    const epoch = coreAdminSession.epoch();
    const { id } = await this.uploadAsset(
      organizationId,
      blob,
      { kind, name: `${kind}_${Date.now()}.${ext}`, durationSeconds },
      options,
    );
    if (coreAdminSession.epoch() !== epoch) throw new SupersededOperationError();
    const playback = await this.getPlaybackUrl(organizationId, id, undefined, options?.signal);
    if (coreAdminSession.epoch() !== epoch) throw new SupersededOperationError();
    options?.signal?.throwIfAborted();

    return {
      id: id,
      url: playback.url,
      mimeType: playback.mime,
      durationSeconds: durationSeconds ?? playback.durationSeconds ?? undefined,
      mediaState: playback.mediaState,
    };
  },
};
