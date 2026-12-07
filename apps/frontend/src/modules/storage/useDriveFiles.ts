import { ref } from 'vue';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';

export interface DriveFilesContext {
  activeOrgId: () => string;
  hasExplicitOrganization: () => boolean;
  ensureOrganization: () => Promise<unknown>;
}

export function useDriveFiles(context: DriveFilesContext) {
  const assets = ref<MediaAsset[]>([]);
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
        assets.value = [];
        return false;
      }
      const res = await mediaApi.listAssets(orgId, { signal: request.signal });
      if (request.signal.aborted || orgId !== context.activeOrgId()) return false;
      assets.value = res.items ?? [];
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

  function applyAsset(updated: MediaAsset): void {
    const idx = assets.value.findIndex((asset) => asset.id === updated.id);
    if (idx !== -1) assets.value[idx] = updated;
  }

  function prependAsset(asset: MediaAsset): void {
    assets.value.unshift(asset);
  }

  function removeAssets(ids: ReadonlySet<string>): void {
    assets.value = assets.value.filter((asset) => !ids.has(asset.id));
  }

  function clear(): void {
    assets.value = [];
  }

  function abort(): void {
    listRequest?.abort();
  }

  return {
    assets,
    loading,
    error,
    loadFiles,
    applyAsset,
    prependAsset,
    removeAssets,
    clear,
    abort,
  };
}
