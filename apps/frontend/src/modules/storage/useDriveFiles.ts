import { ref, shallowReactive, type Ref } from 'vue';
import { mediaApi, type MediaAsset, type MediaListQuery } from '@/shared/api/mediaApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';

export interface DriveFilesContext {
  query: () => MediaListQuery;
  folders: Ref<string[]>;
  activeOrgId: () => string;
  hasExplicitOrganization: () => boolean;
  ensureOrganization: () => Promise<unknown>;
}

export function useDriveFiles(context: DriveFilesContext) {
  const assets = ref<MediaAsset[]>([]);
  const localFiles = shallowReactive(new Map<string, File>());
  const total = ref(0);
  const fileCount = ref(0);
  const totalBytes = ref(0);
  const loading = ref(true);
  const error = ref('');
  let listRequest: AbortController | null = null;

  async function loadFiles(): Promise<boolean> {
    listRequest?.abort();
    const request = new AbortController();
    listRequest = request;
    loading.value = true;
    error.value = '';
    try {
      if (!context.hasExplicitOrganization()) {
        await context.ensureOrganization();
      }
      if (request.signal.aborted) return false;
      const orgId = context.activeOrgId();
      if (!orgId) {
        clear();
        return false;
      }
      const res = await mediaApi.listAssets(orgId, { ...context.query(), signal: request.signal });
      if (request.signal.aborted || orgId !== context.activeOrgId()) return false;
      assets.value = res.items;
      context.folders.value = res.folders;
      total.value = res.total;
      fileCount.value = res.fileCount;
      totalBytes.value = res.totalBytes;
      for (const asset of res.items) {
        if (asset.thumbnailUrl || asset.previewUrl) localFiles.delete(asset.id);
      }
      return true;
    } catch (caught) {
      if (!request.signal.aborted) error.value = resolveErrorMessage(caught);
      return false;
    } finally {
      if (listRequest === request) {
        loading.value = false;
        listRequest = null;
      }
    }
  }

  function rememberUpload(asset: MediaAsset, file: File): void {
    if (asset.kind !== 'document' && !asset.thumbnailUrl && !asset.previewUrl)
      localFiles.set(asset.id, file);
  }

  function clear(): void {
    abort();
    assets.value = [];
    localFiles.clear();
    total.value = fileCount.value = totalBytes.value = 0;
  }

  function abort(): void {
    listRequest?.abort();
  }

  return {
    assets,
    loading,
    error,
    loadFiles,
    total,
    fileCount,
    totalBytes,
    localFiles,
    rememberUpload,
    clear,
    abort,
  };
}
