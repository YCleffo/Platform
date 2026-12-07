import { PreviewLimitError, readPreviewBytes } from './documentBytes';
import { normalizeMime, safeFileUrl, type createFileSource, type ViewerFile } from './fileViewer';
import type { MediaSource } from './types';

const limit = 25 * 1024 * 1024;

export async function imagePreviewUrl(
  file: ViewerFile,
  resolved: MediaSource,
  source: ReturnType<typeof createFileSource>,
  signal: AbortSignal,
): Promise<string> {
  if (!file.previewSource && file.sizeBytes !== undefined && file.sizeBytes > limit)
    throw new PreviewLimitError();
  if (!resolved.headers || Object.keys(resolved.headers).length === 0)
    return safeFileUrl(resolved).href;
  const response = await source.fetch();
  const mime = normalizeMime(response.headers.get('content-type') ?? file.mime);
  const bytes = await readPreviewBytes(response, limit);
  signal.throwIfAborted();
  const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
  signal.addEventListener('abort', () => URL.revokeObjectURL(url), { once: true });
  return url;
}
