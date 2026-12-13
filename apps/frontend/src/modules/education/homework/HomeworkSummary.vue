<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import { resultStatusKey } from '../journal';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatDate } from '@/shared/formatting/date';
import { computed } from 'vue';
import { useEducationWorkspace } from '../workspace';
import { studentSession } from '../student/session';
import { useEducationI18n } from '../i18n';
import { homeworkApi, studentAssignment, studentState, type HomeworkSummaryData } from './api';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
const { stateError } = useEducationFeedback();

const props = defineProps<{
  student?: boolean;
  studentId?: string;
  groupId?: string;
  compact?: boolean;
  dashboard?: { homework: HomeworkSummaryData | null };
}>();
const workspace = props.student ? null : useEducationWorkspace();
const { t, locale } = useEducationI18n();
const org = () =>
  props.dashboard
    ? ''
    : props.student
      ? studentSession.organizationId
      : (workspace?.organizationId ?? '');
const filters = computed(() => ({
  ...(props.studentId ? { studentId: props.studentId } : {}),
  ...(props.groupId ? { groupId: props.groupId } : {}),
}));

const {
  data: loaded,
  loading,
  error,
  refresh,
} = useOrganizationResource(
  org,
  async (organization, signal) => {
    const [progress, tasks, recent] = await Promise.all([
      homeworkApi.progress(organization, filters.value, props.student, signal),
      props.compact
        ? null
        : props.student
          ? homeworkApi.studentList(organization, { sort: 'dueAt', offset: 0 }, signal)
          : homeworkApi.list(organization, { ...filters.value, sort: 'dueAt', offset: 0 }, signal),
      props.student && !props.compact
        ? homeworkApi.studentList(
            organization,
            { state: 'REVIEWED', sort: 'reviewedAt', offset: 0 },
            signal,
          )
        : null,
    ]);
    return { progress, tasks, recent };
  },
  [filters, () => props.student, () => props.compact],
);
const data = computed(() => (props.dashboard ? props.dashboard.homework : loaded.value));
const link = computed(() => ({
  path: props.student ? '/student/homework' : '/homework',
  query: props.student ? {} : filters.value,
}));
const timezone = computed(() =>
  props.student ? studentSession.timezone : (workspace?.header?.timezone ?? 'UTC'),
);
</script>
<template>
  <AppCard
    class="edu-homework-summary"
    as="section"
    stacked
  >
    <header class="app-section-heading">
      <h2>{{ t('education.homeworkProgress') }}</h2>
      <RouterLink
        :to="link"
        class="app-compact-link"
      >
        {{ t('education.homeworkAll') }}
      </RouterLink>
    </header>
    <AppContentState
      :loading="loading"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <template v-if="data">
      <dl class="edu-homework-counts">
        <div
          v-for="key in ['assigned', 'completed', 'pendingReview', 'returned', 'overdue'] as const"
          :key="key"
        >
          <dt>{{ t(`education.homework${key[0]!.toUpperCase()}${key.slice(1)}`) }}</dt>
          <dd>{{ data.progress[key] }}</dd>
        </div>
      </dl>
      <nav
        v-if="student"
        class="app-inline-actions"
      >
        <RouterLink
          v-for="state in ['NOT_STARTED', 'IN_PROGRESS', 'SUBMITTED', 'RETURNED'] as const"
          :key="state"
          :to="{ path: '/student/homework', query: { state } }"
          class="app-compact-link"
        >
          {{ t(`education.homework${state}`) }}
        </RouterLink>
      </nav>
      <AppItemList
        v-if="!compact && data.tasks?.items.length"
        flush
      >
        <li
          v-for="row in data.tasks.items.slice(0, 5)"
          :key="studentAssignment(row).id"
          class="app-item-list__row"
        >
          <RouterLink
            :to="`${student ? '/student' : ''}/homework/${studentAssignment(row).id}`"
            class="app-compact-link"
          >
            {{ studentAssignment(row).title }}
          </RouterLink>
          <span>
            {{
              studentAssignment(row).dueAt
                ? formatDate(studentAssignment(row).dueAt, locale, timezone)
                : t('education.homeworkNoDue')
            }}
            ·
            {{
              t(`education.homework${student ? studentState(row) : studentAssignment(row).status}`)
            }}
          </span>
        </li>
      </AppItemList>
      <p
        v-if="data.tasks ? !data.tasks.items.length : data.progress.assigned === 0"
        class="app-secondary-text"
      >
        {{ t('education.noHomeworkAtAll') }}
      </p>
      <template v-if="student && data.recent?.items.length && !compact">
        <h3>{{ t('education.homeworkRecentResults') }}</h3>
        <AppItemList flush>
          <li
            v-for="row in data.recent.items.slice(0, 3)"
            :key="studentAssignment(row).id"
            class="app-item-list__row"
          >
            <RouterLink
              :to="`/student/homework/${studentAssignment(row).id}`"
              class="app-compact-link"
            >
              {{ studentAssignment(row).title }}
            </RouterLink>
            <span>
              {{
                studentAssignment(row).resultStatus
                  ? t(`education.${resultStatusKey(studentAssignment(row).resultStatus!)}`)
                  : t('education.homeworkAccepted')
              }}
            </span>
          </li>
        </AppItemList>
      </template>
    </template>
  </AppCard>
</template>

<style scoped>
.edu-homework-counts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 110px), 1fr));
  gap: var(--space-8);
  margin: 0;
}
.edu-homework-counts > div {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
  padding: var(--space-8) var(--space-10);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
}
.edu-homework-counts dt {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
.edu-homework-counts dd {
  margin: 0;
  color: var(--text-1);
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  font-variant-numeric: tabular-nums;
}
</style>
