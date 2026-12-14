import { computed, ref } from 'vue';
import type { AppTableSort } from '@/shared/ui/data/AppTableToolbar.vue';
import { readCollectionSort } from '@/shared/ui/data/collectionPreferences';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import type { DriveBreadcrumb, DriveFolder, DriveKindFilter, DriveViewMode } from './driveModel';

const sortKeys = ['date', 'name', 'kind', 'size'] as const;

export function useDriveBrowser(organization: () => string | undefined) {
  const currentFolder = ref('');
  const createdFolders = ref<string[]>([]);
  const folders = ref<string[]>([]);
  const searchQuery = ref('');
  const kindFilter = ref<DriveKindFilter>('all');
  const { value: sort } = useWorkspacePreference(
    () => 'collections.drive.sort',
    (value) => readCollectionSort(value, sortKeys) ?? { key: 'date', direction: 'desc' } as const,
    organization,
  );
  const { value: viewMode } = useWorkspacePreference<DriveViewMode>(
    () => 'collections.drive.view',
    (value) => value === 'grid' ? value : 'list',
    organization,
  );

  function selectSort(value: AppTableSort | null): void {
    const next = readCollectionSort(value, sortKeys);
    if (next) sort.value = next;
  }

  const breadcrumbs = computed<DriveBreadcrumb[]>(() => {
    if (!currentFolder.value) return [];
    const parts = currentFolder.value.split('/').filter(Boolean);
    return parts.map((name, idx) => ({
      name,
      path: parts.slice(0, idx + 1).join('/'),
    }));
  });

  const childFolders = computed<DriveFolder[]>(() => {
    const prefix = currentFolder.value ? currentFolder.value + '/' : '';
    const names = new Set(folders.value);
    for (const fullPath of createdFolders.value) {
      if (fullPath.startsWith(prefix)) {
        const child = fullPath.slice(prefix.length).split('/')[0];
        if (child) names.add(child);
      }
    }
    const needle = searchQuery.value.trim().toLowerCase();
    const direction = sort.value.key === 'name' && sort.value.direction === 'desc' ? -1 : 1;
    return Array.from(names)
      .filter((name) => name.toLowerCase().includes(needle))
      .sort((a, b) => direction * a.localeCompare(b))
      .map((name) => ({ name, path: prefix + name }));
  });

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
    folders.value = [];
    createdFolders.value = [];
  }

  return {
    currentFolder,
    folders,
    searchQuery,
    kindFilter,
    sort,
    selectSort,
    viewMode,
    breadcrumbs,
    childFolders,
    openFolder,
    goUpFolder,
    addCreatedFolder,
    resetFolder,
  };
}
