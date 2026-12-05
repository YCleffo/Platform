import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiResponseError } from '@/shared/api/errors';
import { blobPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import {
  downloadViewerFile,
  fileCapability,
  useFileViewer,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { educationApi, type Material } from './api';
export function useEducationDownload(organization: () => string, scope: () => string | number) {
  const busy = ref('');
  const error = shallowRef<unknown>(null);
  const viewer = useFileViewer();
  let controller: AbortController | undefined;

  function cancel(): void {
    viewer.close();
    controller?.abort();
    controller = undefined;
    busy.value = '';
    error.value = null;
  }

  watch([organization, scope, coreAdminSessionEpoch], cancel, { flush: 'sync' });
  onScopeDispose(cancel);

  function verifiedFile(org: string, file: Material) {
    return blobPlayback(async (signal) => {
      const blob = await educationApi.download(org, file.id, signal);
      if (blob.size !== file.sizeBytes || blob.type.split(';')[0] !== file.mime)
        throw new ApiResponseError('/education/files');
      return blob;
    });
  }

  function preview(file: Material, collection: Material[]): void {
    const org = organization();
    const describe = (item: Material): ViewerFile => {
      const verified = verifiedFile(org, item);
      return {
        ...item,
        trackKey: JSON.stringify([org, 'materials', item.id]),
        resolveSource: isPlayableMedia(fileCapability(item))
          ? verified
          : educationApi.previewSource(org, item),
        download: (signal) => downloadViewerFile({ ...item, resolveSource: verified }, signal),
      };
    };
    viewer.open(describe(file), collection.map(describe));
  }

  async function download(file: Material): Promise<void> {
    if (busy.value) return;
    const request = new AbortController();
    controller = request;
    busy.value = file.id;
    error.value = null;
    try {
      await downloadViewerFile(
        { ...file, resolveSource: verifiedFile(organization(), file) },
        request.signal,
      );
    } catch (caught) {
      if (controller === request) error.value = caught;
    } finally {
      if (controller === request) {
        controller = undefined;
        busy.value = '';
      }
    }
  }
  return { busy, error, download, preview };
}
