<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { educationApi } from './api';
import { useEducationResource, useEducationError } from './resources';
import { useEducationI18n } from './i18n';

const route = useRoute();
const router = useRouter();
const { t, students, locale } = useEducationI18n();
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
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => ({
    students: groups.value ? null : await educationApi.students(org, offset.value, signal),
    groups: groups.value ? await educationApi.groups(org, offset.value, signal) : null,
  }),
  [groups, offset],
);

const activeItems = computed(() => data.value?.groups?.items ?? data.value?.students?.items ?? []);
const filteredGroups = computed(() => {
  const term = search.value.toLocaleLowerCase().trim();
  return (data.value?.groups?.items ?? []).filter(
    (item) => !term || item.name.toLocaleLowerCase().includes(term),
  );
});
const filteredStudents = computed(() => {
  const term = search.value.toLocaleLowerCase().trim();
  return (data.value?.students?.items ?? []).filter(
    (item) => !term || (item.name ?? '').toLocaleLowerCase().includes(term),
  );
});
const filteredCount = computed(() =>
  data.value?.groups ? filteredGroups.value.length : filteredStudents.value.length,
);
const noMatches = computed(
  () => activeItems.value.length > 0 && filteredCount.value === 0 && !!search.value.trim(),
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
function shortDate(value: string): string {
  return new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium' }).format(new Date(value));
}
</script>
<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.people')"
    :description="t('education.peopleDescription')"
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :empty="
      data && !activeItems.length ? t(groups ? 'education.noGroups' : 'education.noPeople') : null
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
        :to="groups ? '/groups/new' : '/students/new'"
        variant="primary"
      >
        {{ t(groups ? 'education.createGroup' : 'education.addStudent') }}
      </AppButton>
    </template>
    <template #toolbar>
      <AppTabs
        class="edu-toolbar"
        :model-value="groups ? 'groups' : 'students'"
        :items="tabItems"
        :label="t('education.people')"
        scrollable
      />
      <AppToolbar>
        <template #filters>
          <AppSearchField
            id="education-people-search"
            v-model="search"
            :label="t('education.search')"
          />
        </template>
        <template #summary>
          <p
            v-if="data"
            class="edu-filter-summary"
            role="status"
          >
            {{ t('education.resultsCount', { count: filteredCount }) }}
          </p>
        </template>
      </AppToolbar>
    </template>
    <ul
      v-if="data?.groups"
      class="edu-list edu-people-grid"
    >
      <li
        v-for="item in filteredGroups"
        :key="item.id"
        class="edu-list__item edu-people-card"
      >
        <div class="edu-list__main">
          <strong>{{ item.name }}</strong>
          <p class="edu-row-meta">
            <span>{{ students(item.studentCount ?? 0) }}</span>
            <EducationStatusBadge
              v-if="item.archivedAt"
              status="cancelled"
            >
              {{ t('education.archived') }}
            </EducationStatusBadge>
          </p>
        </div>
        <div class="edu-row-actions">
          <AppButton
            :to="`/groups/${item.id}`"
            variant="soft"
          >
            {{ t('education.openGroup') }}
          </AppButton>
          <AppButton
            v-if="!item.archivedAt"
            :to="`/students/new?group=${item.id}`"
            variant="soft"
          >
            {{ t('education.addStudent') }}
          </AppButton>
        </div>
      </li>
    </ul>
    <ul
      v-else
      class="edu-list edu-people-grid"
    >
      <li
        v-for="item in filteredStudents"
        :key="item.id"
        class="edu-list__item edu-people-card"
      >
        <div class="edu-list__main">
          <strong>{{ item.name }}</strong>
          <p
            v-if="item.createdAt"
            class="edu-row-meta"
          >
            <span>{{ shortDate(item.createdAt) }}</span>
          </p>
        </div>
        <div class="edu-row-actions">
          <AppButton
            :to="`/students/${item.id}`"
            variant="soft"
          >
            {{ t('education.openStudentCard') }}
          </AppButton>
        </div>
      </li>
    </ul>
  </AppCollectionPage>
</template>
