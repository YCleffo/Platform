import type { Ref } from 'vue';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { mediaController } from '@/shared/media/mediaController';
import { assetImagePreview, assetPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import { useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';

export interface DrivePreviewContext {
  activeOrgId: () => string;
  visibleAssets: Ref<MediaAsset[]>;
}

export function useDrivePreview(context: DrivePreviewContext) {
  const viewer = useFileViewer();

  function viewerAsset(asset: MediaAsset, org: string): ViewerFile {
    return {
      id: asset.id,
      name: asset.originalName,
      mime: asset.verifiedMime || asset.originalMime,
      sizeBytes: asset.sizeBytes,
      durationHint: asset.durationSeconds ?? undefined,
      kind: isPlayableMedia(asset.kind) ? asset.kind : undefined,
      ...assetPlayback(org, asset.id),
      previewSource:
        asset.kind === 'image' && asset.previewUrl ? assetImagePreview(org, asset.id) : undefined,
      onStart: () => queueFolderMedia(asset),
    };
  }

  function queueFolderMedia(selected: MediaAsset): void {
    const org = context.activeOrgId();
    const visible = context.visibleAssets.value;
    const queue = visible.some((asset) => asset.id === selected.id) ? visible : [selected];
    const items = queue.flatMap((asset) => {
      if (!isPlayableMedia(asset.kind) || asset.status !== 'READY') return [];
      return [
        {
          ...assetPlayback(org, asset.id),
          id: asset.id,
          kind: asset.kind,
          src: '',
          title: asset.originalName,
          durationHint: asset.durationSeconds ?? undefined,
        },
      ];
    });
    mediaController.setQueue(
      items,
      items.findIndex((item) => item.id === selected.id),
    );
  }

  function openPreviewModal(asset: MediaAsset): void {
    const org = context.activeOrgId();
    viewer.open(
      viewerAsset(asset, org),
      context.visibleAssets.value
        .filter((entry) => entry.status === 'READY')
        .map((entry) => viewerAsset(entry, org)),
    );
  }

  function close(): void {
    viewer.close();
  }

  return { openPreviewModal, close, currentId: viewer.currentId };
}
