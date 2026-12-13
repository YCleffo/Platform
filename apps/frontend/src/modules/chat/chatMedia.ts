import { mediaApi } from '@/shared/api/mediaApi';
import { assetImagePreview, assetPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import { downloadViewerFile, type ViewerFile } from '@/shared/media/fileViewer';
import type { ChatMessage } from './chatApi';
import { kindLabel } from './chatLabels';

export function chatMessageFile(
  organizationId: string,
  message: ChatMessage,
): ViewerFile | undefined {
  const { kind, media } = message;
  const assetId = media?.id || message.mediaAssetId;
  if (
    message.deletedAt ||
    !assetId ||
    (!isPlayableMedia(kind) && !['image', 'file', 'document'].includes(kind)) ||
    (media?.status && media.status !== 'READY')
  )
    return undefined;
  const name = media?.name || kindLabel(kind);
  return {
    id: message.id,
    name,
    mime: media?.mime,
    sizeBytes: media?.size,
    durationHint: media?.duration ?? undefined,
    kind: kind === 'image' || isPlayableMedia(kind) ? kind : undefined,
    ...assetPlayback(organizationId, assetId, `${message.id}:${media?.mediaState ?? ''}`),
    previewSource: kind === 'image' ? assetImagePreview(organizationId, assetId) : undefined,
    download: async (signal) => {
      const src = await mediaApi.getDownloadUrl(organizationId, assetId, signal);
      await downloadViewerFile({ id: assetId, name, src }, signal);
    },
  };
}
