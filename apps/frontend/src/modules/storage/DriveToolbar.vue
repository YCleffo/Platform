<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppTableToolbar, {
  type AppTableSort,
  type AppTablePagination,
  type AppTableSelection,
} from '@/shared/ui/data/AppTableToolbar.vue';
import type { DropdownOption } from '@/shared/ui/menus/types';
import type { DriveBreadcrumb, DriveKindFilter } from './driveModel';

defineProps<{
  breadcrumbs: DriveBreadcrumb[];
  currentFolder: string;
  sort: AppTableSort;
  pagination: AppTablePagination;
  selection: AppTableSelection;
  selectAll?: { checked: boolean; indeterminate: boolean; disabled: boolean };
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  sort: [value: AppTableSort | null];
  selection: [active: boolean];
  selectAll: [];
  bulkAction: [action: string];
  offset: [offset: number];
  pageSize: [size: number];
  refresh: [];
}>();

const search = defineModel<string>('search', { default: '' });
const kind = defineModel<DriveKindFilter>('kind', { required: true });
const { t } = useI18n();

const kindOptions = computed<DropdownOption<DriveKindFilter>[]>(() => [
  { value: 'all', label: t('drive.filterAll') },
  { value: 'document', label: t('drive.filterDocuments') },
  { value: 'image', label: t('drive.filterImages') },
  { value: 'video', label: t('drive.filterVideos') },
  { value: 'audio', label: t('drive.filterAudio') },
]);

const sortColumns = computed(
  () =>
    [
      { key: 'date', label: t('drive.sortDate'), sortable: true },
      { key: 'name', label: t('drive.sortName'), sortable: true },
      { key: 'kind', label: t('drive.fileType'), sortable: true },
      { key: 'size', label: t('drive.sortSize'), sortable: true },
    ] as const,
);
</script>

<template>
  <div class="cloud-drive__toolbar">
    <nav
      class="cloud-drive__breadcrumbs"
      :aria-label="$t('drive.breadcrumbs')"
    >
      <span
        v-if="!currentFolder"
        aria-current="location"
      >
        {{ $t('drive.rootFolder') }}
      </span>
      <AppButton
        v-else
        variant="text"
        @click="emit('openFolder', '')"
      >
        {{ $t('drive.rootFolder') }}
      </AppButton>
      <template
        v-for="crumb in breadcrumbs"
        :key="crumb.path"
      >
        <span
          class="cloud-drive__crumb-sep"
          aria-hidden="true"
        >
          /
        </span>
        <span
          v-if="currentFolder === crumb.path"
          aria-current="location"
        >
          {{ crumb.name }}
        </span>
        <AppButton
          v-else
          variant="text"
          @click="emit('openFolder', crumb.path)"
        >
          {{ crumb.name }}
        </AppButton>
      </template>
    </nav>
    <AppTableToolbar
      :label="t('drive.title')"
      :sort="sort"
      :pagination="pagination"
      :selection="selection"
      :select-all="selectAll"
      @update:selection="emit('selection', $event)"
      @select-all="emit('selectAll')"
      @bulk-action="emit('bulkAction', $event)"
      @update:offset="emit('offset', $event)"
      @update:page-size="emit('pageSize', $event)"
      :sort-columns="sortColumns"
      sort-required
      @update:sort="emit('sort', $event)"
    >
      <template #search>
        <AppSearchField
          header-search="local"
          id="drive-search-input"
          v-model="search"
          :label="$t('drive.searchPlaceholder')"
          data-testid="drive-search-input"
        />
      </template>
      <template #filters>
        <AppDropdown
          v-model="kind"
          fit="content"
          :label="$t('drive.fileType')"
          :options="kindOptions"
        />
      </template>
      <template #actions="{ compact }">
        <AppButton
          :icon="compact ? undefined : 'restart'"
          :leading-icon="compact ? 'restart' : undefined"
          :label="compact ? undefined : t('configuration.refresh')"
          variant="secondary"
          :loading="pagination.loading"
          @click="emit('refresh')"
        >
          <template v-if="compact">{{ t('configuration.refresh') }}</template>
        </AppButton>
      </template>
    </AppTableToolbar>
  </div>
</template>

<style scoped>
.cloud-drive__toolbar {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
}

.cloud-drive__breadcrumbs {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
  min-inline-size: 0;
}

.cloud-drive__breadcrumbs > * {
  max-inline-size: 100%;
}

.cloud-drive__breadcrumbs [aria-current] {
  color: var(--text-1);
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  overflow-wrap: anywhere;
}
.cloud-drive__crumb-sep {
  color: var(--text-2);
}
</style>
