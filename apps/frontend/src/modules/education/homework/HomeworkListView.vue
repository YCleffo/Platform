<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import AppDataTable, {
  type AppDataTableColumn,
  type AppDataTableSort,
} from '@/shared/ui/data/AppDataTable.vue';
import { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { useEducationWorkspace } from '../workspace';
import { studentSession } from '../student/session';
import { useEducationI18n } from '../i18n';
import EducationStudentPicker from '../EducationStudentPicker.vue';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useEducationFeedback } from '../resources';
import { useEducationCollectionSearch } from '../useEducationCollectionSearch';
import GroupNavigation from '../GroupNavigation.vue';
import {
  assignmentStates,
  submissionStates,
  homeworkApi,
  studentAssignment,
  studentState,
  type HomeworkAssignment,
} from './api';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import { readCollectionOffset } from '@/shared/ui/data/collectionPreferences';
const props = defineProps<{ student?: boolean }>();
const workspace = useEducationWorkspace(),
  route = useRoute(),
  router = useRouter();
const { t, locale } = useEducationI18n();
const { issue } = useEducationFeedback();
const org = () => (props.student ? studentSession.organizationId : workspace.organizationId);
const preferenceKey = () =>
  `collections.education.${props.student ? 'studentHomework' : 'homework'}`;
const { value: savedSort, ready: preferencesReady } = useWorkspacePreference(
  () => `${preferenceKey()}.sort`,
  (value) => (value === 'newest' ? value : 'dueAt'),
  () => org() || undefined,
);
const { value: savedOffset } = useWorkspacePreference(
  () => `${preferenceKey()}.offset`,
  readCollectionOffset,
  () => org() || undefined,
);
const { queryString, search, offset: currentOffset, applySearch } = useEducationCollectionSearch();
const state = ref(queryString(props.student ? 'state' : 'status')),
  group = ref(queryString('groupId')),
  studentId = ref(queryString('studentId'));
const overdue = ref(queryString('overdue') === 'true');
const hasFilters = computed(
  () =>
    !!queryString('search') ||
    !!queryString(props.student ? 'state' : 'status') ||
    (!props.student && (!!queryString('groupId') || !!queryString('studentId'))) ||
    queryString('overdue') === 'true',
);
const filters = computed(() => ({
  search: queryString('search'),
  [props.student ? 'state' : 'status']: queryString(props.student ? 'state' : 'status'),
  groupId: queryString('groupId'),
  studentId: queryString('studentId'),
  overdue: queryString('overdue') || undefined,
  sort: queryString('sort') || savedSort.value,
  offset:
    route.query.offset !== undefined || hasFilters.value || route.query.sort !== undefined
      ? currentOffset.value
      : savedOffset.value,
}));
const navigationGroupId = computed(() => (props.student ? '' : filters.value.groupId));
watch(
  [
    () => queryString(props.student ? 'state' : 'status'),
    () => queryString('groupId'),
    () => queryString('studentId'),
    () => queryString('overdue'),
  ],
  ([nextState, nextGroup, nextStudent, nextOverdue]) => {
    state.value = nextState;
    group.value = nextGroup;
    studentId.value = nextStudent;
    overdue.value = nextOverdue === 'true';
  },
);
const { data, loading, error, refresh } = useOrganizationResource(
  () => (preferencesReady.value ? org() : ''),
  async (organization, signal) =>
    props.student
      ? homeworkApi.studentList(organization, filters.value, signal)
      : homeworkApi.list(organization, filters.value, signal),
  [filters, () => props.student],
);
const errorKind = computed(() => resolvePageErrorKind(error.value));
const pagination = computed(() => {
  const page = data.value;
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
const newestSort: AppDataTableSort = { key: 'newest', direction: 'desc' };
const sort = computed(() => (filters.value.sort === newestSort.key ? newestSort : null));
const sortOptions = computed(() => [
  { value: null, label: t('education.homeworkSortDue') },
  { value: newestSort, label: t('education.homeworkSortNewest') },
]);
type HomeworkRow = HomeworkAssignment & { rowStatus: string; isOverdue: boolean };
const homeworkRows = computed<HomeworkRow[]>(() =>
  (data.value?.items ?? []).map((row) => ({
    ...studentAssignment(row),
    rowStatus: props.student ? studentState(row) : studentAssignment(row).status,
    isOverdue: row.overdue === true,
  })),
);
const columns = computed<AppDataTableColumn<HomeworkRow>[]>(() => [
  { key: 'title', label: t('education.homework'), mobile: 'primary' },
  { key: 'rowStatus', label: t('education.homeworkState') },
  { key: 'dueAt', label: t('education.homeworkDue') },
  ...(!props.student
    ? [
        {
          key: 'assigned',
          label: t('education.homeworkAssigned'),
          value: (row: HomeworkRow) => row.assigned ?? 0,
          mobile: 'hidden' as const,
        },
        {
          key: 'submitted',
          label: t('education.homeworkSubmitted'),
          value: (row: HomeworkRow) => row.submitted ?? 0,
          mobile: 'hidden' as const,
        },
        {
          key: 'pendingReview',
          label: t('education.homeworkPendingReview'),
          value: (row: HomeworkRow) => row.pendingReview ?? 0,
        },
        {
          key: 'returned',
          label: t('education.homeworkRevisions'),
          value: (row: HomeworkRow) => row.returned ?? 0,
          mobile: 'hidden' as const,
        },
      ]
    : []),
]);
function applySort(value: AppDataTableSort | null): void {
  savedSort.value = value?.key === 'newest' ? 'newest' : 'dueAt';
  if (savedOffset.value) savedOffset.value = 0;
  void router.replace({
    query: {
      ...route.query,
      search: search.value.trim() || undefined,
      sort: savedSort.value,
      offset: '0',
    },
  });
}
function apply(): void {
  void router.replace({
    query: {
      ...(search.value.trim() ? { search: search.value.trim() } : {}),
      ...(state.value ? { [props.student ? 'state' : 'status']: state.value } : {}),
      ...(!props.student && group.value ? { groupId: group.value } : {}),
      ...(!props.student && studentId.value ? { studentId: studentId.value } : {}),
      ...(overdue.value ? { overdue: 'true' } : {}),
      ...(sort.value ? { sort: sort.value.key } : {}),
    },
  });
}
function reset(): void {
  search.value = '';
  state.value = '';
  group.value = '';
  studentId.value = '';
  overdue.value = false;
  void router.replace({ query: {} });
}
function page(offset: number): void {
  if (!hasFilters.value) savedOffset.value = offset;
  void router.replace({ query: { ...route.query, offset } });
}
const timezone = computed(() =>
  props.student ? studentSession.timezone : (workspace.header?.timezone ?? 'UTC'),
);
</script>
<template>
  <AppCollectionPage
    :title="t(student ? 'education.myHomework' : 'education.homework')"
    :width="student ? 'standard' : 'wide'"
    :error="isTerminalPageError(errorKind) ? issue(error) : null"
    :error-kind="errorKind"
    @retry="refresh"
    :show-pagination="false"
  >
    <template
      v-if="navigationGroupId"
      #navigation
    >
      <GroupNavigation
        :group-id="navigationGroupId"
        active="homework"
      />
    </template>
    <AppDataTable
      refreshable
      :columns="columns"
      :rows="homeworkRows"
      :label="t(student ? 'education.myHomework' : 'education.homework')"
      :loading="!preferencesReady || loading"
      :error="error ? issue(error) : null"
      :empty="t('education.noHomeworkAtAll')"
      :search-active="hasFilters || Boolean(search.trim())"
      :search-empty="t('education.noHomework')"
      :pagination="pagination"
      :sort="sort"
      :sort-options="sortOptions"
      row-key="id"
      mobile-layout="accordion"
      @retry="refresh"
      @clear-search="reset"
      @update:offset="page"
      @update:sort="applySort"
    >
      <template #search>
        <AppSearchField
          id="homework-search"
          v-model="search"
          :label="t('education.homeworkSearch')"
          header-search="local"
          maxlength="240"
          @submit="applySearch"
          @clear="applySearch"
        />
      </template>
      <template #filters>
        <AppFormPage
          width="full"
          :submit-disabled="loading"
          @submit="apply"
        >
          <div class="edu-homework-filters">
            <AppDropdown
              v-model="state"
              :label="t('education.homeworkState')"
              show-label
              :options="[
                { value: '', label: t('education.homeworkAll') },
                ...(student ? submissionStates : assignmentStates).map((value) => ({
                  value,
                  label: t(`education.homework${value}`),
                })),
              ]"
            />
            <template v-if="!student">
              <EducationGroupPicker
                id="education-homework-group-filter"
                v-model="group"
                clearable
                :active-only="false"
                :label="t('education.group')"
              />
              <EducationStudentPicker
                v-model="studentId"
                clearable
                :label="t('education.student')"
              />
            </template>
            <AppCheckbox
              id="homework-overdue"
              v-model="overdue"
              :label="t('education.homeworkOverdue')"
            />
          </div>
          <template #actions>
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="loading"
            >
              {{ t('education.apply') }}
            </AppButton>
            <AppButton
              v-if="hasFilters"
              type="button"
              variant="soft"
              @click="reset"
            >
              {{ t('education.resetFilters') }}
            </AppButton>
          </template>
        </AppFormPage>
      </template>
      <template #toolbar-actions>
        <AppButton
          v-if="!student"
          :to="{
            path: '/homework/new',
            query: { groupId: group || undefined, studentId: studentId || undefined },
          }"
          leading-icon="plus"
          variant="primary"
        >
          {{ t('education.createHomework') }}
        </AppButton>
        <AppButton
          v-else
          to="/student/activities"
          variant="secondary"
        >
          {{ t('education.activities') }}
        </AppButton>
      </template>
      <template #cell-title="{ row }">
        <RouterLink
          :to="`${student ? '/student' : ''}/homework/${row.id}`"
          class="app-compact-link"
        >
          {{ row.title }}
        </RouterLink>
      </template>
      <template #cell-rowStatus="{ row }">
        <AppBadge
          size="s"
          :variant="educationStatusVariant(row.rowStatus)"
        >
          {{ t(`education.homework${row.rowStatus}`) }}
        </AppBadge>
      </template>
      <template #cell-dueAt="{ row }">
        <span :class="{ 'app-feedback-error': row.isOverdue }">
          {{
            row.dueAt ? formatDateTime(row.dueAt, locale, timezone) : t('education.homeworkNoDue')
          }}
          <template v-if="row.isOverdue">· {{ t('education.homeworkOverdue') }}</template>
        </span>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>

<style scoped>
.edu-homework-filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  align-items: start;
  gap: var(--space-12);
}
</style>
