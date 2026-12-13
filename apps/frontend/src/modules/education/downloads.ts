import { ApiResponseError } from '@/shared/api/errors';
import { blobPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import {
  downloadViewerFile,
  fileCapability,
  normalizeMime,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import type { ResolveMediaSource } from '@/shared/media/types';
import type { Material } from './educationTypes';
import { educationApi } from './api';

export function educationViewerFile(
  file: Pick<ViewerFile, 'id' | 'name' | 'mime' | 'sizeBytes'>,
  context: readonly (string | boolean | undefined)[],
  downloadBlob: (signal: AbortSignal) => Promise<Blob>,
  previewSource?: ResolveMediaSource,
): ViewerFile & { trackKey: string } {
  const downloadSource = blobPlayback(downloadBlob);
  const trackKey = JSON.stringify([...context, file.id]);
  if (!previewSource || isPlayableMedia(fileCapability(file))) {
    return { ...file, trackKey, resolveSource: downloadSource };
  }
  return {
    ...file,
    trackKey,
    resolveSource: previewSource,
    download: (signal) => downloadViewerFile({ ...file, resolveSource: downloadSource }, signal),
  };
}

export function educationMaterialFile(organization: string, material: Material): ViewerFile {
  return educationViewerFile(
    material,
    [organization, 'materials'],
    async (signal) => {
      const blob = await educationApi.download(organization, material.id, signal);
      if (
        blob.size !== material.sizeBytes ||
        normalizeMime(blob.type) !== normalizeMime(material.mime)
      )
        throw new ApiResponseError('/education/files');
      return blob;
    },
    educationApi.previewSource(organization, material),
  );
}
