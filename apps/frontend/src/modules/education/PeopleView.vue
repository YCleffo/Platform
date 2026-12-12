<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import type { ContextMenuItem } from '@/shared/ui/menus/types';
import { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { educationApi, type Group, type Student } from './api';
import { educationPageErrorKind, useEducationResource, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import { useEducationCollectionSearch } from './useEducationCollectionSearch';

const route = useRoute();
const router = useRouter();
const { t, students } = useEducationI18n();
const auth = useAdminAuthStore();
const canManagePeople = computed(() => auth.can('education.people.manage'));
const issue = useEducationError();
const groups = computed(() => route.query.tab === 'groups');

const { queryString, search, offset, applySearch } = useEducationCollectionSearch();
const groupSearch = computed(() => (groups.value ? queryString('search') : ''));
const pageKey = computed(() => `${groups.value}:${offset.value}:${groupSearch.value}`);
const {
  data: response,
  loading,
  error,
  refresh,
} = useEducationResource(
  async (org, signal) => {
    const key = pageKey.value;
    const cursor = offset.value;
    return groups.value
      ? {
          key,
          students: null,
          groups: await educationApi.groups(org, cursor, signal, { q: groupSearch.value }),
        }
      : { key, groups: null, students: await educationApi.students(org, cursor, signal) };
  },
  [pageKey],
);
const data = computed(() => (response.value?.key === pageKey.value ? response.value : null));

type PersonRow = Group | Student;
const singularLabel = computed(() => t(groups.value ? 'education.groups' : 'education.students'));
const columns = computed<AppDataTableColumn<PersonRow>[]>(() => [
  {
    key: 'name',
    label: singularLabel.value,
    mobile: 'primary',
    value: (row) => row.name || row.id,
  },
  groups.value
    ? {
        key: 'students',
        label: t('education.students'),
        value: (row) => students('personId' in row ? 0 : (row.studentCount ?? 0)),
      }
    : { key: 'createdAt', label: t('education.date'), format: 'date' },
]);
const currentPage = computed(() => data.value?.groups ?? data.value?.students);
const rows = computed<PersonRow[]>(() => {
  if (groups.value) return data.value?.groups?.items ?? [];
  const term = search.value.trim().toLocaleLowerCase();
  return (data.value?.students?.items ?? []).filter(
    (item) => !term || (item.name ?? '').toLocaleLowerCase().includes(term),
  );
});
const pagination = computed(() => {
  const page = currentPage.value;
  return page
    ? {
        offset: page.offset,
        limit: page.limit,
        nextOffset: page.nextOffset,
        total: null,
        loading: loading.value,
      }
    : undefined;
});
const errorKind = computed(() => educationPageErrorKind(error.value));

function personActions(row: PersonRow): ContextMenuItem[] {
  if (!groups.value || 'personId' in row || row.archivedAt || !canManagePeople.value) return [];
  return [
    {
      id: 'enroll',
      icon: 'plus',
      label: t('education.addStudent'),
      to: {
        path: '/students/new',
        query: {
          group: row.id,
          mode: auth.can('education.students.create') ? undefined : 'existing',
        },
      },
    },
  ];
}

function isArchived(row: PersonRow): boolean {
  return 'archivedAt' in row && Boolean(row.archivedAt);
}
const groupTab = computed(() => ({
  path: '/people',
  query: {
    tab: 'groups',
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  },
}));
const studentTab = computed(() => ({
  path: '/people',
  query: search.value.trim() ? { search: search.value.trim() } : {},
}));
const tabItems = computed<AppTabItem[]>(() => [
  { value: 'students', label: t('education.students'), to: studentTab.value },
  { value: 'groups', label: t('education.groups'), to: groupTab.value },
]);

function clearSearch(): void {
  search.value = '';
  applySearch();
}
function page(next: number): void {
  if (next === offset.value) return;
  void router.replace({
    path: '/people',
    query: {
      ...route.query,
      offset: next ? String(next) : undefined,
    },
  });
}
</script>
<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.people')"
    title-visually-hidden
    :error-kind="errorKind"
    :error="isTerminalPageError(errorKind) ? issue(error) : null"
    @retry="refresh"
    :show-pagination="false"
  >
    <template #navigation>
      <AppTabs
        :model-value="groups ? 'groups' : 'students'"
        :items="tabItems"
        :label="t('education.people')"
      />
    </template>
    <AppDataTable
      :rows="rows"
      :columns="columns"
      :pagination="pagination"
      :loading="loading"
      :error="error ? issue(error) : null"
      :empty="t(groups ? 'education.noGroups' : 'education.noPeople')"
      :search-active="Boolean(search.trim())"
      :search-empty="t('education.noSearchResults')"
      :row-menu="groups ? personActions : undefined"
      @retry="refresh"
      @clear-search="clearSearch"
      @update:offset="page"
      :label="singularLabel"
      row-key="id"
      mobile-layout="accordion"
    >
      <template #search>
        <AppSearchField
          header-search="local"
          id="education-people-search"
          v-model="search"
          :label="t('education.search')"
          @submit="applySearch"
          @clear="clearSearch"
        />
      </template>
      <template #toolbar-actions="{ compact }">
        <AppButton
          to="/devices"
          variant="secondary"
        >
          {{ t('education.computers') }}
        </AppButton>
        <AppButton
          variant="secondary"
          :label="t('education.refresh')"
          :icon="compact ? undefined : 'restart'"
          :leading-icon="compact ? 'restart' : undefined"
          :loading="loading"
          @click="refresh"
        >
          <template v-if="compact">{{ t('education.refresh') }}</template>
        </AppButton>
        <AppButton
          v-if="canManagePeople"
          :to="groups ? '/groups/new' : '/students/new'"
          leading-icon="plus"
          variant="primary"
        >
          {{ t(groups ? 'education.createGroup' : 'education.addStudent') }}
        </AppButton>
      </template>
      <template #cell-name="{ row }">
        <div class="app-row-meta">
          <RouterLink
            :to="`/${groups ? 'groups' : 'students'}/${row.id}`"
            class="app-compact-link"
          >
            {{ row.name ?? row.id }}
          </RouterLink>
          <EducationStatusBadge
            v-if="isArchived(row)"
            status="cancelled"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
        </div>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>
