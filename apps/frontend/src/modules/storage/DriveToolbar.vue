<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppTableToolbar, {
  type AppTableSort,
  type AppTableSortOption,
} from '@/shared/ui/data/AppTableToolbar.vue';
import type { DropdownOption } from '@/shared/ui/menus/types';
import type { DriveBreadcrumb, DriveKindFilter, DriveSortDir, DriveSortField } from './driveModel';

defineProps<{
  breadcrumbs: DriveBreadcrumb[];
  currentFolder: string;
}>();

const emit = defineEmits<{ openFolder: [path: string] }>();

const search = defineModel<string>('search', { default: '' });
const kind = defineModel<DriveKindFilter>('kind', { required: true });
const sort = defineModel<DriveSortField>('sort', { required: true });
const sortDir = defineModel<DriveSortDir>('sortDir', { required: true });

const { t } = useI18n();

const kindOptions = computed<DropdownOption<DriveKindFilter>[]>(() => [
  { value: 'all', label: t('drive.filterAll') },
  { value: 'document', label: t('drive.filterDocuments') },
  { value: 'image', label: t('drive.filterImages') },
  { value: 'video', label: t('drive.filterVideos') },
  { value: 'audio', label: t('drive.filterAudio') },
]);

const sortFields = ['date', 'name', 'size'] as const;
const sortOptions = computed<AppTableSortOption[]>(() =>
  sortFields.flatMap((key) =>
    (['asc', 'desc'] as const).map((direction) => ({
      value: { key, direction },
      label: t(direction === 'asc' ? 'dataTable.sortAsc' : 'dataTable.sortDesc', {
        column: t({ date: 'drive.sortDate', name: 'drive.sortName', size: 'drive.sortSize' }[key]),
      }),
    })),
  ),
);
const tableSort = computed<AppTableSort>(() => ({ key: sort.value, direction: sortDir.value }));

function selectSort(value: AppTableSort | null): void {
  sort.value = sortFields.find((key) => key === value?.key) ?? 'date';
  sortDir.value = value?.direction ?? 'desc';
}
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
        size="s"
        variant="ghost"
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
          size="s"
          variant="ghost"
          @click="emit('openFolder', crumb.path)"
        >
          {{ crumb.name }}
        </AppButton>
      </template>
    </nav>
    <AppTableToolbar
      :label="t('drive.title')"
      :sort="tableSort"
      :sort-options="sortOptions"
      @update:sort="selectSort"
    >
      <template #search>
        <AppSearchField
          header-search="local"
          id="drive-search-input"
          v-model="search"
          :label="$t('drive.searchPlaceholder')"
          size="s"
          data-testid="drive-search-input"
        />
      </template>
      <template #filters>
        <AppDropdown
          v-model="kind"
          :label="$t('drive.filterAll')"
          :options="kindOptions"
          size="s"
        />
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
