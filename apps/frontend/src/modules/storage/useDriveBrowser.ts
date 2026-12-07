import { computed, ref, type Ref } from 'vue';
import type { MediaAsset } from '@/shared/api/mediaApi';
import {
  getAssetFolder,
  type DriveBreadcrumb,
  type DriveFolder,
  type DriveKindFilter,
  type DriveSortDir,
  type DriveSortField,
  type DriveViewMode,
} from './driveModel';

export interface DriveBrowserContext {
  assets: Ref<MediaAsset[]>;
}

export function useDriveBrowser(context: DriveBrowserContext) {
  const currentFolder = ref('');
  const createdFolders = ref<string[]>([]);
  const searchQuery = ref('');
  const kindFilter = ref<DriveKindFilter>('all');
  const sortField = ref<DriveSortField>('date');
  const sortDir = ref<DriveSortDir>('desc');
  const viewMode = ref<DriveViewMode>('list');

  const breadcrumbs = computed<DriveBreadcrumb[]>(() => {
    if (!currentFolder.value) return [];
    const parts = currentFolder.value.split('/').filter(Boolean);
    return parts.map((name, idx) => ({
      name,
      path: parts.slice(0, idx + 1).join('/'),
    }));
  });

  const allKnownFolders = computed<string[]>(() => {
    const set = new Set<string>();
    const addAncestors = (folder: string) => {
      const parts = folder.split('/').filter(Boolean);
      for (let i = 1; i <= parts.length; i += 1) {
        set.add(parts.slice(0, i).join('/'));
      }
    };
    for (const f of createdFolders.value) addAncestors(f);
    for (const asset of context.assets.value) {
      const f = getAssetFolder(asset);
      if (f) addAncestors(f);
    }
    return Array.from(set).sort();
  });

  const childFolders = computed<DriveFolder[]>(() => {
    const prefix = currentFolder.value ? `${currentFolder.value}/` : '';
    const needle = searchQuery.value.trim().toLowerCase();
    const seen = new Set<string>();
    const result: DriveFolder[] = [];

    for (const fullPath of allKnownFolders.value) {
      if (!fullPath.startsWith(prefix)) continue;
      const rest = fullPath.slice(prefix.length);
      if (!rest || rest.includes('/')) continue;
      if (needle && !rest.toLowerCase().includes(needle)) continue;
      if (!seen.has(fullPath)) {
        seen.add(fullPath);
        result.push({ name: rest, path: fullPath });
      }
    }
    return result.sort((a, b) => a.name.localeCompare(b.name));
  });

  const visibleAssets = computed<MediaAsset[]>(() => {
    const needle = searchQuery.value.trim().toLowerCase();
    const filtered = context.assets.value.filter((asset) => {
      if (!needle && getAssetFolder(asset) !== currentFolder.value) {
        return false;
      }
      if (needle && !asset.originalName.toLowerCase().includes(needle)) {
        return false;
      }
      if (kindFilter.value !== 'all') {
        const k = asset.kind;
        if (kindFilter.value === 'audio' && k !== 'audio' && k !== 'voice') return false;
        if (kindFilter.value === 'video' && k !== 'video' && k !== 'video_note') return false;
        if (
          kindFilter.value !== 'audio' &&
          kindFilter.value !== 'video' &&
          k !== kindFilter.value
        ) {
          return false;
        }
      }
      return true;
    });

    const dir = sortDir.value === 'asc' ? 1 : -1;
    return [...filtered].sort((a, b) => {
      if (sortField.value === 'name') {
        return a.originalName.localeCompare(b.originalName) * dir;
      }
      if (sortField.value === 'size') {
        return (a.sizeBytes - b.sizeBytes) * dir;
      }
      const ta = Date.parse(a.updatedAt ?? a.createdAt) || 0;
      const tb = Date.parse(b.updatedAt ?? b.createdAt) || 0;
      return (ta - tb) * dir;
    });
  });

  const totalBytes = computed(() =>
    context.assets.value.reduce((sum, asset) => sum + (asset.sizeBytes || 0), 0),
  );

  function openFolder(path: string): void {
    currentFolder.value = path;
  }

  function goUpFolder(): void {
    if (!currentFolder.value) return;
    const parts = currentFolder.value.split('/').filter(Boolean);
    parts.pop();
    currentFolder.value = parts.join('/');
  }

  function addCreatedFolder(full: string): void {
    if (!createdFolders.value.includes(full)) {
      createdFolders.value.push(full);
    }
  }

  function resetFolder(): void {
    currentFolder.value = '';
  }

  return {
    currentFolder,
    createdFolders,
    searchQuery,
    kindFilter,
    sortField,
    sortDir,
    viewMode,
    breadcrumbs,
    childFolders,
    visibleAssets,
    totalBytes,
    openFolder,
    goUpFolder,
    addCreatedFolder,
    resetFolder,
  };
}
