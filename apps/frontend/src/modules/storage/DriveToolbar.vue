<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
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

const sortOptions = computed<DropdownOption<DriveSortField>[]>(() => [
  { value: 'date', label: t('drive.sortDate') },
  { value: 'name', label: t('drive.sortName') },
  { value: 'size', label: t('drive.sortSize') },
]);
</script>

<template>
  <div class="cloud-drive__toolbar">
    <nav
      class="cloud-drive__breadcrumbs"
      :aria-label="$t('drive.breadcrumbs')"
    >
      <button
        type="button"
        class="cloud-drive__crumb"
        :class="{ 'cloud-drive__crumb--active': !currentFolder }"
        @click="emit('openFolder', '')"
      >
        {{ $t('drive.rootFolder') }}
      </button>
      <template
        v-for="crumb in breadcrumbs"
        :key="crumb.path"
      >
        <span class="cloud-drive__crumb-sep">/</span>
        <button
          type="button"
          class="cloud-drive__crumb"
          :class="{ 'cloud-drive__crumb--active': currentFolder === crumb.path }"
          @click="emit('openFolder', crumb.path)"
        >
          {{ crumb.name }}
        </button>
      </template>
    </nav>

    <div class="cloud-drive__controls">
      <div class="cloud-drive__search">
        <AppSearchField
          id="drive-search-input"
          v-model="search"
          :label="$t('drive.searchPlaceholder')"
          :placeholder="$t('drive.searchPlaceholder')"
          size="s"
          data-testid="drive-search-input"
        />
      </div>
      <div class="cloud-drive__filter">
        <AppDropdown
          v-model="kind"
          :label="$t('drive.filterAll')"
          :options="kindOptions"
        />
      </div>
      <div class="cloud-drive__filter">
        <AppDropdown
          v-model="sort"
          :label="$t('drive.sortBy')"
          :options="sortOptions"
        />
      </div>
      <AppButton
        :icon="sortDir === 'asc' ? 'arrow-up' : 'arrow-down'"
        :label="$t(sortDir === 'asc' ? 'drive.sortDescending' : 'drive.sortAscending')"
        class="cloud-drive__sort-dir"
        variant="secondary"
        size="s"
        @click="sortDir = sortDir === 'asc' ? 'desc' : 'asc'"
      />
    </div>
  </div>
</template>

<style scoped>
.cloud-drive__toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
}

.cloud-drive__breadcrumbs {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.cloud-drive__crumb {
  padding: var(--space-4) var(--space-8);
  border-radius: var(--radius-control-s);
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__crumb--active {
  color: var(--text-1);
  background: var(--surface-2);
  font-weight: var(--type-body-small-emphasis-weight);
}

.cloud-drive__crumb-sep {
  color: var(--text-2);
}

.cloud-drive__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  width: 100%;
}

.cloud-drive__search {
  flex: 1 1 14rem;
  min-width: 0;
}

.cloud-drive__filter {
  flex: 1 1 6rem;
  min-width: 0;
}

.cloud-drive__sort-dir {
  flex: 0 0 auto;
}

@media (max-width: 767px) {
  .cloud-drive__search {
    flex-basis: 100%;
  }
}
</style>
