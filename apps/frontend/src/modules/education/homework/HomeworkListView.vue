<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useEducationWorkspace } from '../workspace';
import { studentSession } from '../student/session';
import { useEducationI18n } from '../i18n';
import { educationApi } from '../api';
import EducationState from '../EducationState.vue';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useEducationError } from '../resources';
import GroupNavigation from '../GroupNavigation.vue';
import {
  assignmentStates,
  submissionStates,
  homeworkApi,
  studentAssignment,
  studentState,
  type HomeworkAssignment,
} from './api';
import { useHomeworkResource } from './resources';
const props = defineProps<{ student?: boolean }>();
const workspace = useEducationWorkspace(),
  route = useRoute(),
  router = useRouter();
const { t, locale } = useEducationI18n();
const issue = useEducationError();
const org = () => (props.student ? studentSession.organizationId : workspace.organizationId);
const queryString = (key: string): string =>
  typeof route.query[key] === 'string' ? (route.query[key] as string) : '';
const search = ref(queryString('search')),
  state = ref(queryString(props.student ? 'state' : 'status')),
  group = ref(queryString('groupId')),
  studentId = ref(queryString('studentId'));
const overdue = ref(queryString('overdue') === 'true'),
  sort = ref(queryString('sort') || 'dueAt');
const studentOffset = ref(0);
const filters = computed(() => ({
  search: queryString('search'),
  [props.student ? 'state' : 'status']: queryString(props.student ? 'state' : 'status'),
  groupId: queryString('groupId'),
  studentId: queryString('studentId'),
  overdue: queryString('overdue') || undefined,
  sort: queryString('sort') || 'dueAt',
  offset: Math.max(0, Number(queryString('offset')) || 0),
}));
const navigationGroupId = computed(() => (props.student ? '' : filters.value.groupId));
watch(
  () => route.query,
  () => {
    search.value = queryString('search');
    state.value = queryString(props.student ? 'state' : 'status');
    group.value = queryString('groupId');
    studentId.value = queryString('studentId');
    overdue.value = queryString('overdue') === 'true';
    sort.value = queryString('sort') || 'dueAt';
  },
);
const { data, loading, error, refresh } = useHomeworkResource(
  org,
  async (organization, signal) =>
    props.student
      ? homeworkApi.studentList(organization, filters.value, signal)
      : homeworkApi.list(organization, filters.value, signal),
  [filters, () => props.student],
);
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
          label: t('education.homeworkReturned'),
          value: (row: HomeworkRow) => row.returned ?? 0,
          mobile: 'hidden' as const,
        },
      ]
    : []),
]);
const choices = useHomeworkResource(
  org,
  async (organization, signal) => {
    if (props.student) return null;
    return educationApi.students(organization, studentOffset.value, signal);
  },
  [studentOffset, () => props.student],
);
const hasFilters = computed(
  () =>
    !!search.value.trim() ||
    !!state.value ||
    (!props.student && (!!group.value || !!studentId.value)) ||
    overdue.value,
);
function apply(): void {
  void router.replace({
    query: {
      ...(search.value.trim() ? { search: search.value.trim() } : {}),
      ...(state.value ? { [props.student ? 'state' : 'status']: state.value } : {}),
      ...(!props.student && group.value ? { groupId: group.value } : {}),
      ...(!props.student && studentId.value ? { studentId: studentId.value } : {}),
      ...(overdue.value ? { overdue: 'true' } : {}),
      ...(sort.value !== 'dueAt' ? { sort: sort.value } : {}),
    },
  });
}
function reset(): void {
  search.value = '';
  state.value = '';
  group.value = '';
  studentId.value = '';
  overdue.value = false;
  sort.value = 'dueAt';
  studentOffset.value = 0;
  void router.replace({ query: {} });
}
function page(offset: number): void {
  void router.replace({ query: { ...route.query, offset } });
}
function date(value: string): string {
  return new Intl.DateTimeFormat(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.student ? studentSession.timezone : (workspace.header?.timezone ?? 'UTC'),
  }).format(new Date(value));
}
</script>
<template>
  <AppCollectionPage
    :title="t(student ? 'education.myHomework' : 'education.homework')"
    :width="student ? 'standard' : 'wide'"
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :empty="data && !data.items.length && !hasFilters ? t('education.noHomeworkAtAll') : null"
    :search-active="Boolean(data && !data.items.length && hasFilters)"
    :search-empty="t('education.noHomework')"
    mode="offset"
    :offset="data?.offset ?? 0"
    :limit="data?.limit ?? 50"
    :has-more="data?.nextOffset !== null && data?.nextOffset !== undefined"
    :show-pagination="Boolean(data)"
    @update:offset="page"
    @prev="page(Math.max(0, (data?.offset ?? 0) - (data?.limit ?? 50)))"
    @next="page(data?.nextOffset ?? (data?.offset ?? 0) + (data?.limit ?? 50))"
    @clear-search="reset"
    @retry="refresh"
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
    <template #header-actions>
      <AppButton
        v-if="!student"
        :to="{
          path: '/homework/new',
          query: { groupId: group || undefined, studentId: studentId || undefined },
        }"
        variant="primary"
      >
        {{ t('education.createHomework') }}
      </AppButton>
      <RouterLink
        v-else
        to="/student/activities"
        class="edu-link"
      >
        {{ t('education.activities') }}
      </RouterLink>
    </template>
    <template #toolbar>
      <AppDisclosure :label="t('education.homeworkFilters')">
        <form
          class="edu-homework-filters"
          @submit.prevent="apply"
        >
          <AppInput
            id="homework-search"
            v-model="search"
            :label="t('education.homeworkSearch')"
            type="search"
            maxlength="240"
          />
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
          <AppDropdown
            v-model="sort"
            :label="t('education.position')"
            show-label
            :options="[
              { value: 'dueAt', label: t('education.homeworkSortDue') },
              { value: 'newest', label: t('education.homeworkSortNewest') },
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
            <AppDropdown
              v-if="choices.data.value"
              v-model="studentId"
              clearable
              searchable
              :label="t('education.student')"
              show-label
              :options="
                choices.data.value.items.map((item) => ({
                  value: item.id,
                  label: item.name ?? item.id,
                }))
              "
            />
          </template>
          <AppCheckbox
            id="homework-overdue"
            v-model="overdue"
            :label="t('education.homeworkOverdue')"
          />
          <div class="edu-form-actions">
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
          </div>
          <template v-if="!student && choices.data.value">
            <AppPagination
              mode="offset"
              :label="t('education.students')"
              :offset="studentOffset"
              :limit="50"
              :has-more="choices.data.value.nextOffset !== null"
              @prev="studentOffset = Math.max(0, studentOffset - 50)"
              @next="studentOffset = choices.data.value.nextOffset ?? studentOffset"
            />
          </template>
        </form>
      </AppDisclosure>
    </template>
    <EducationState
      v-if="choices.error.value"
      :error="choices.error.value"
      @retry="choices.refresh"
    />
    <AppDataTable
      :columns="columns"
      :rows="homeworkRows"
      :label="t(student ? 'education.myHomework' : 'education.homework')"
      row-key="id"
      mobile-layout="list"
      framed
    >
      <template #cell-title="{ row }">
        <RouterLink
          :to="`${student ? '/student' : ''}/homework/${row.id}`"
          class="edu-link"
        >
          {{ row.title }}
        </RouterLink>
      </template>
      <template #cell-rowStatus="{ row }">
        <EducationStatusBadge :status="row.rowStatus">
          {{ t(`education.homework${row.rowStatus}`) }}
        </EducationStatusBadge>
      </template>
      <template #cell-dueAt="{ row }">
        <span :class="{ 'edu-error': row.isOverdue }">
          {{ row.dueAt ? date(row.dueAt) : t('education.homeworkNoDue') }}
          <template v-if="row.isOverdue">· {{ t('education.homeworkOverdue') }}</template>
        </span>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>
