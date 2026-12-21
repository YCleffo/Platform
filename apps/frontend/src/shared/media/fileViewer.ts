import { onScopeDispose, ref, shallowReadonly, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { downloadFromUrl } from '@/shared/browser/download';
import type { MediaKind } from '@/shared/ui/media/types';
import type { MediaSource, ResolveMediaSource } from './types';

export interface ViewerFile {
  id: string;
  name: string;
  mime?: string;
  sizeBytes?: number;
  durationHint?: number;
  kind?: MediaKind;
  src?: string;
  trackKey?: string;
  resolveSource?: ResolveMediaSource;
  previewSource?: ResolveMediaSource;
  resolveWaveform?: (signal: AbortSignal) => Promise<number[]>;
  download?: (signal: AbortSignal) => Promise<void>;
  downloadable?: boolean;
  onStart?: () => void;
}

export function hasViewerSource(file: ViewerFile): boolean {
  return Boolean(file.src || file.resolveSource);
}

export function canDownloadViewerFile(file: ViewerFile): boolean {
  return file.downloadable !== false && (hasViewerSource(file) || Boolean(file.download));
}

export function useViewerDownload(current: () => ViewerFile | undefined) {
  const downloading = ref(false);
  const downloadError = ref(false);
  let request: AbortController | undefined;

  function cancel(): void {
    request?.abort();
    request = undefined;
    downloading.value = false;
    downloadError.value = false;
  }

  watch(
    [
      () => current()?.id,
      () => current()?.trackKey,
      () => current()?.src,
      () => current()?.downloadable,
      coreAdminSessionEpoch,
    ],
    cancel,
    { flush: 'sync' },
  );
  onScopeDispose(cancel);

  async function download(): Promise<void> {
    const file = current();
    if (!file || request || !canDownloadViewerFile(file)) return;
    const controller = new AbortController();
    request = controller;
    downloading.value = true;
    downloadError.value = false;
    try {
      await downloadViewerFile(file, controller.signal);
    } catch {
      if (!controller.signal.aborted) downloadError.value = true;
    } finally {
      if (request === controller) {
        request = undefined;
        downloading.value = false;
      }
    }
  }

  return { downloading, downloadError, download, cancel };
}

const session = shallowRef<{ files: ViewerFile[]; index: number } | null>(null);
export const fileViewerSession = shallowReadonly(session);

export function closeFileViewer(): void {
  session.value = null;
}

watch(coreAdminSessionEpoch, closeFileViewer, { flush: 'sync' });

export function useFileViewer() {
  let owned: typeof session.value = null;
  function close() {
    if (session.value === owned) closeFileViewer();
    owned = null;
  }
  onScopeDispose(close);
  return {
    close,
    currentId: () =>
      session.value && session.value === owned
        ? session.value.files[session.value.index]?.id
        : undefined,
    open(file: ViewerFile, collection: ViewerFile[] = []) {
      const index = collection.findIndex((entry) => entry.id === file.id);
      owned = index < 0 ? { files: [file], index: 0 } : { files: collection.slice(), index };
      session.value = owned;
    },
  };
}

export function fileExtension(name: string): string {
  return /\.([a-z0-9]+)$/i.exec(name)?.[1]?.toLowerCase() ?? '';
}

export function normalizeMime(value?: string): string {
  return value?.split(';')[0]?.trim().toLowerCase() ?? '';
}

export type PreviewCapability = MediaKind | 'pdf' | 'text' | 'office' | 'unsupported';
const raster = /^image\/(?:png|jpeg|gif|webp|avif|bmp|x-icon|vnd\.microsoft\.icon)$/;
const officeExtensions = /^(docx|xlsx|pptx)$/;
const textExtensions =
  /^(txt|md|markdown|json|jsonl|csv|tsv|log|js|mjs|cjs|jsx|ts|tsx|vue|css|scss|html|xml|svg|py|php|sql|sh|ps1|yaml|yml|toml|ini|java|cpp|c|h|cs|go|rs|rb|kt|swift|diff|patch)$/;

export function fileCapability(
  file: Pick<ViewerFile, 'mime' | 'name' | 'kind'>,
): PreviewCapability {
  const mime = normalizeMime(file.mime);
  const extension = fileExtension(file.name);
  const generic = !mime || mime === 'application/octet-stream' || mime === 'binary/octet-stream';
  if (mime === 'application/pdf' || (generic && extension === 'pdf')) return 'pdf';
  if (
    /^application\/vnd\.openxmlformats-officedocument\.(wordprocessingml\.document|spreadsheetml\.sheet|presentationml\.presentation)$/.test(
      mime,
    ) ||
    ((generic || mime === 'application/zip') && officeExtensions.test(extension))
  )
    return 'office';
  if (raster.test(mime) || (generic && /^(png|jpg|jpeg|gif|webp|avif|bmp|ico)$/.test(extension)))
    return 'image';
  if (
    mime.startsWith('audio/') ||
    (generic && /^(mp3|wav|ogg|m4a|flac|aac)$/.test(extension)) ||
    (mime === 'video/webm' && (file.kind === 'voice' || file.kind === 'audio'))
  )
    return file.kind === 'voice' ? 'voice' : 'audio';
  if (mime.startsWith('video/') || (generic && /^(mp4|webm|mov|mkv)$/.test(extension)))
    return file.kind === 'video_note' ? 'video_note' : 'video';
  if (
    mime.startsWith('text/') ||
    /^application\/(json|xml|javascript|x-javascript|x-yaml)$/.test(mime) ||
    (generic && textExtensions.test(extension))
  )
    return 'text';
  if (generic && file.kind && file.kind !== 'document') return file.kind;
  return 'unsupported';
}

export function isCarouselMedia(file: ViewerFile): boolean {
  const kind = fileCapability(file);
  return kind === 'image' || kind === 'video' || kind === 'video_note';
}

export function safeFileUrl(source: MediaSource): URL {
  const url = new URL(source.url, window.location.href);
  const loopback = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
  if (
    url.username ||
    url.password ||
    (url.origin !== window.location.origin && !source.allowCrossOrigin) ||
    !(
      ['https:', 'blob:'].includes(url.protocol) ||
      (url.protocol === 'http:' && (loopback || url.origin === location.origin))
    )
  ) {
    throw new Error('Invalid viewer URL');
  }
  return url;
}

export function createFileSource(file: ViewerFile, signal: AbortSignal) {
  let current: MediaSource | undefined;
  let pending: Promise<MediaSource> | undefined;
  function resolve(rejected?: MediaSource): Promise<MediaSource> {
    signal.throwIfAborted();
    if (
      current &&
      current !== rejected &&
      (!current.expiresAt || Date.parse(current.expiresAt) > Date.now() + 5000)
    ) {
      return Promise.resolve(current);
    }
    if (!pending) {
      pending = Promise.resolve()
        .then(async () => {
          const next: MediaSource = await (file.resolveSource?.(signal) ?? { url: file.src ?? '' });
          try {
            signal.throwIfAborted();
            if (!next.url) throw new Error('File source unavailable');
            safeFileUrl(next);
          } catch (error) {
            next.release?.();
            throw error;
          }
          current?.release?.();
          current = next;
          return next;
        })
        .finally(() => {
          pending = undefined;
        });
    }
    return pending;
  }
  signal.addEventListener(
    'abort',
    () => {
      current?.release?.();
      current = undefined;
    },
    { once: true },
  );

  return {
    resolve,
    async fetch(range?: string): Promise<Response> {
      const request = async (source: MediaSource) => {
        const headers = new Headers(source.headers);
        if (range) headers.set('Range', range);
        return fetch(safeFileUrl(source), {
          headers,
          signal: AbortSignal.any([signal, AbortSignal.timeout(30_000)]),
          credentials: 'omit',
          redirect: 'error',
          referrerPolicy: 'no-referrer',
        });
      };
      const source = await resolve();
      const response = await request(source);
      if (!file.resolveSource || ![401, 403, 410].includes(response.status)) return response;
      await response.body?.cancel();
      return request(await resolve(source));
    },
  };
}

export async function downloadViewerFile(file: ViewerFile, signal: AbortSignal): Promise<void> {
  signal.throwIfAborted();
  if (!canDownloadViewerFile(file)) throw new Error('File is not downloadable');
  if (file.download) return file.download(signal);
  const controller = new AbortController();
  const abort = () => controller.abort();
  signal.addEventListener('abort', abort, { once: true });
  try {
    const source = await createFileSource(file, controller.signal).resolve();
    const url = safeFileUrl(source);
    if (source.headers && Object.keys(source.headers).length)
      throw new Error('Download requires headers');
    if (url.origin === location.origin && url.pathname.startsWith('/api/media/stream/')) {
      url.searchParams.set('download', '1');
    }
    downloadFromUrl(url, file.name);
    if (source.release) {
      setTimeout(abort, 1000);
      return;
    }
  } catch (error) {
    abort();
    throw error;
  } finally {
    signal.removeEventListener('abort', abort);
  }
}
