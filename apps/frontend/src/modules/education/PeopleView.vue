<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { educationApi, type Group, type Student } from './api';
import { useEducationResource, useEducationError } from './resources';
import { useEducationI18n } from './i18n';

const route = useRoute();
const router = useRouter();
const { t, students } = useEducationI18n();
const auth = useAdminAuthStore();
const canManagePeople = computed(() => auth.can('education.people.manage'));
const issue = useEducationError();
const groups = computed(() => route.query.tab === 'groups');

function queryString(key: string): string {
  return typeof route.query[key] === 'string' ? (route.query[key] as string) : '';
}
function queryOffset(): number {
  return Math.max(0, Number(queryString('offset')) || 0);
}
const search = ref(queryString('search'));
const offset = ref(queryOffset());
const groupSearch = computed(() => (groups.value ? queryString('search') : ''));
const pageKey = computed(() => `${groups.value}:${offset.value}:${groupSearch.value}`);
const {
  data: response,
  loading,
  error,
  refresh,
} = useEducationResource(
  async (org, signal) => ({
    key: pageKey.value,
    students: groups.value ? null : await educationApi.students(org, offset.value, signal),
    groups: groups.value
      ? await educationApi.groups(org, offset.value, signal, { q: groupSearch.value })
      : null,
  }),
  [pageKey],
);
const data = computed(() => (response.value?.key === pageKey.value ? response.value : null));

const activeItems = computed(() => data.value?.groups?.items ?? data.value?.students?.items ?? []);
const groupColumns = computed<AppDataTableColumn<Group>[]>(() => [
  { key: 'name', label: t('education.groups'), mobile: 'primary' },
  { key: 'students', label: t('education.students') },
]);
const studentColumns = computed<AppDataTableColumn<Student>[]>(() => [
  { key: 'name', label: t('education.students'), mobile: 'primary' },
  { key: 'createdAt', label: t('education.date'), format: 'date' },
]);
const filteredStudents = computed(() => {
  const term = search.value.toLocaleLowerCase().trim();
  return (data.value?.students?.items ?? []).filter(
    (item) => !term || (item.name ?? '').toLocaleLowerCase().includes(term),
  );
});
const filteredCount = computed(() =>
  data.value?.groups ? data.value.groups.items.length : filteredStudents.value.length,
);
const noMatches = computed(
  () => !!data.value && filteredCount.value === 0 && !!search.value.trim(),
);
const nextOffset = computed(
  () => data.value?.groups?.nextOffset ?? data.value?.students?.nextOffset,
);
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

watch(
  () => route.query.search,
  (value) => {
    const next = typeof value === 'string' ? value : '';
    if (next !== search.value) search.value = next;
  },
);
watch(
  () => route.query.offset,
  () => {
    const next = queryOffset();
    if (next !== offset.value) offset.value = next;
  },
);
let searchTimer: ReturnType<typeof setTimeout> | null = null;
watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    const next = search.value.trim();
    if (next === queryString('search') && offset.value === 0) return;
    if (offset.value !== 0) offset.value = 0;
    void router.replace({
      path: '/people',
      query: {
        ...(groups.value ? { tab: 'groups' } : {}),
        ...(next ? { search: next } : {}),
      },
    });
  }, 300);
});
onScopeDispose(() => {
  if (searchTimer) clearTimeout(searchTimer);
});
function clearSearch(): void {
  search.value = '';
}
function page(next: number): void {
  const target = next || undefined;
  if (target === (queryString('offset') ? Number(queryString('offset')) : undefined)) return;
  void router.replace({
    path: '/people',
    query: {
      ...route.query,
      ...(target ? { offset: String(target) } : { offset: undefined }),
    },
  });
}
</script>
<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.people')"
    title-visually-hidden
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :empty="
      data && !activeItems.length && !noMatches
        ? t(groups ? 'education.noGroups' : 'education.noPeople')
        : null
    "
    :search-active="noMatches"
    :search-empty="t('education.noSearchResults')"
    mode="offset"
    :offset="offset"
    :limit="50"
    :has-more="nextOffset !== null && nextOffset !== undefined"
    :show-pagination="Boolean(data)"
    @update:offset="page"
    @prev="page(Math.max(0, offset - 50))"
    @next="page(nextOffset ?? offset + 50)"
    @clear-search="clearSearch"
    @retry="refresh"
  >
    <template #header-actions>
      <AppButton
        to="/devices"
        variant="soft"
      >
        {{ t('education.computers') }}
      </AppButton>
      <AppButton
        v-if="canManagePeople"
        :to="groups ? '/groups/new' : '/students/new'"
        variant="primary"
      >
        {{ t(groups ? 'education.createGroup' : 'education.addStudent') }}
      </AppButton>
    </template>
    <template #navigation>
      <AppTabs
        :model-value="groups ? 'groups' : 'students'"
        :items="tabItems"
        :label="t('education.people')"
      />
    </template>
    <template #toolbar>
      <AppToolbar>
        <template #filters>
          <AppSearchField
            id="education-people-search"
            v-model="search"
            :label="t('education.search')"
          />
        </template>
      </AppToolbar>
    </template>
    <AppDataTable
      v-if="data?.groups"
      :rows="data.groups.items"
      :columns="groupColumns"
      :label="t('education.groups')"
      row-key="id"
      mobile-layout="list"
      framed
    >
      <template #cell-name="{ row }">
        <div class="edu-row-meta">
          <RouterLink
            :to="`/groups/${row.id}`"
            class="edu-link"
          >
            {{ row.name }}
          </RouterLink>
          <EducationStatusBadge
            v-if="row.archivedAt"
            status="cancelled"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
        </div>
      </template>
      <template #cell-students="{ row }">{{ students(row.studentCount ?? 0) }}</template>
      <template
        v-if="canManagePeople"
        #actions="{ row }"
      >
        <AppButton
          v-if="!row.archivedAt"
          icon="plus"
          :label="t('education.addStudent')"
          :to="{
            path: '/students/new',
            query: {
              group: row.id,
              mode: auth.can('education.students.create') ? undefined : 'existing',
            },
          }"
          variant="ghost"
        />
      </template>
    </AppDataTable>
    <AppDataTable
      v-else-if="data?.students"
      :rows="filteredStudents"
      :columns="studentColumns"
      :label="t('education.students')"
      row-key="id"
      mobile-layout="list"
      framed
    >
      <template #cell-name="{ row }">
        <RouterLink
          :to="`/students/${row.id}`"
          class="edu-link"
        >
          {{ row.name ?? row.id }}
        </RouterLink>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>
