<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { educationApi, type GroupActivityAttempt, type Student } from './api';
import { activityApi } from './activityApi';
import { defaultActivityConfig, type ActivityConfig } from './activityTypes';
import { useEducationWorkspace } from './workspace';
import { useHomeworkMutation, useHomeworkResource } from './homework/resources';
import { useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import ActivityConfigFields from './ActivityConfigFields.vue';
import ActivityProgressPanel from './ActivityProgressPanel.vue';
import GroupNavigation from './GroupNavigation.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const issue = useEducationError();
const id = computed(() => String(route.params.id ?? ''));
const offset = ref(0);
const activity = ref('platform-typing');
const config = ref<ActivityConfig>({ ...defaultActivityConfig(), maxAttempts: 5 });
const activityOptions = computed(() =>
  (details.data.value?.catalog ?? []).map((item) => ({ value: item.code, label: item.name })),
);
const studentOptions = computed(() => [
  { value: '', label: t('education.wholeGroup') },
  ...(details.data.value?.students ?? []).map((student) => ({
    value: student.id,
    label: student.name ?? student.id,
  })),
]);
const studentId = ref('');
const from = ref(new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
const to = ref(new Date().toISOString().slice(0, 10));
const period = ref({ from: from.value, to: to.value });
const assigned = ref(false);
const periodValid = computed(() => !!from.value && !!to.value && from.value <= to.value);
watch(activity, (code) => {
  config.value = { ...defaultActivityConfig(code), maxAttempts: 5 };
  offset.value = 0;
  assigned.value = false;
});
watch(
  [id, () => workspace.organizationId, coreAdminSessionEpoch],
  () => {
    offset.value = 0;
    studentId.value = '';
    assigned.value = false;
  },
  { flush: 'sync' },
);
const organization = () => workspace.organizationId;
async function roster(org: string, signal: AbortSignal): Promise<Student[]> {
  const students: Student[] = [];
  let pageOffset = 0;
  for (;;) {
    const pageData = await educationApi.groupStudents(org, id.value, pageOffset, signal);
    students.push(...pageData.items);
    if (pageData.nextOffset === null) break;
    if (pageData.nextOffset <= pageOffset) throw new Error('Invalid roster pagination');
    pageOffset = pageData.nextOffset;
  }
  return students;
}
const details = useHomeworkResource(
  organization,
  async (org, signal) => {
    const [group, students, assignments, catalog] = await Promise.all([
      educationApi.group(org, id.value, signal),
      roster(org, signal),
      educationApi.activityAssignments(org, 0, signal),
      activityApi.catalog(org, signal),
    ]);
    return {
      group,
      students,
      catalog: catalog.items.filter(
        (a) => a.enabled && ['platform-typing', 'platform-logic'].includes(a.code),
      ),
      assignments: assignments.items.filter(
        (a) => a.groupId === id.value || students.some((s) => s.id === a.studentId),
      ),
    };
  },
  [id],
);
const results = useHomeworkResource(
  organization,
  (org, signal) =>
    educationApi.groupActivityResults(
      org,
      id.value,
      activity.value,
      offset.value,
      signal,
      period.value,
    ),
  [id, activity, offset, period],
);
const analytics = useHomeworkResource(
  organization,
  (org, signal) =>
    activityApi.groupProgress(
      org,
      id.value,
      period.value.from,
      period.value.to,
      activity.value,
      signal,
    ),
  [id, activity, period],
);
const displayedProgress = computed(
  () =>
    analytics.data.value?.items.filter(
      (s) => !studentId.value || studentId.value === s.studentId,
    ) ?? [],
);
const displayedResults = computed(
  () =>
    results.data.value?.items.filter((s) => !studentId.value || studentId.value === s.studentId) ??
    [],
);
const mutation = useHomeworkMutation(
  organization,
  () => `${id.value}:${activity.value}:${studentId.value}`,
);
const { busy, error: actionError, uncertain } = mutation;
const revocation = useHomeworkMutation(
  organization,
  () => `${id.value}:${activity.value}:${period.value.from}:${period.value.to}`,
);
const pendingRevoke = ref<GroupActivityAttempt | null>(null);
const revokeOpen = ref(false);
const revokeSuccess = ref(false);
watch(
  [id, activity, period, organization, coreAdminSessionEpoch],
  () => {
    pendingRevoke.value = null;
    revokeOpen.value = false;
    revokeSuccess.value = false;
  },
  { flush: 'sync' },
);
function askRevoke(attempt: GroupActivityAttempt): void {
  pendingRevoke.value = attempt;
  revokeSuccess.value = false;
  revocation.error.value = null;
  revokeOpen.value = true;
}
async function revoke(): Promise<void> {
  const attempt = pendingRevoke.value;
  if (!attempt) return;
  await revocation.run(
    () => educationApi.revokeActivityAttempt(organization(), attempt.id),
    async () => {
      revokeOpen.value = false;
      pendingRevoke.value = null;
      revokeSuccess.value = true;
      await Promise.all([results.refresh(), analytics.refresh()]);
    },
  );
}
async function reconcileRevoke(): Promise<void> {
  await Promise.all([results.refresh(), analytics.refresh()]);
  if (!results.error.value) {
    revocation.uncertain.value = false;
    revocation.error.value = null;
    revokeOpen.value = false;
  }
}
async function assign(): Promise<void> {
  assigned.value = false;
  await mutation.run(
    () =>
      educationApi.assignActivity(workspace.organizationId, activity.value, {
        ...(studentId.value ? { studentId: studentId.value } : { groupId: id.value }),
        config: { ...config.value },
      }),
    async () => {
      assigned.value = true;
      await details.refresh();
    },
  );
}
function applyPeriod(): void {
  if (periodValid.value) {
    period.value = { from: from.value, to: to.value };
    offset.value = 0;
  }
}
</script>
<template>
  <AppPage width="wide">
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="`${details.data.value?.group.name ?? t('education.groups')} · ${t('education.activities')}`"
        :back-to="`/groups/${id}`"
      />
    </template>
    <template #navigation>
      <GroupNavigation
        :group-id="id"
        active="activities"
      />
    </template>
    <EducationState
      :loading="details.loading.value"
      :error="details.error.value"
      @retry="details.refresh"
    />
    <template v-if="details.data.value">
      <AppPageSection :title="t('education.assignActivity')">
        <form
          class="edu-form"
          @submit.prevent="assign"
        >
          <div class="edu-form-actions">
            <AppDropdown
              id="group-activity"
              v-model="activity"
              :label="t('education.activity')"
              :options="activityOptions"
              show-label
              :disabled="busy"
            />
            <AppDropdown
              id="group-activity-student"
              v-model="studentId"
              :label="t('education.homeworkRecipients')"
              :options="studentOptions"
              show-label
              :disabled="busy"
            />
          </div>
          <p class="edu-subtle">
            {{
              t(
                activity === 'platform-logic'
                  ? 'education.logicDescription'
                  : 'education.typingDescription',
              )
            }}
          </p>
          <ActivityConfigFields
            v-model="config"
            :activity-code="activity"
            assignment
            :disabled="busy"
          />
          <div class="edu-form-actions">
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="busy || uncertain"
              variant="primary"
            >
              {{ t('education.assignActivity') }}
            </AppButton>
          </div>
          <p
            v-if="actionError"
            class="edu-error"
            role="alert"
          >
            {{ issue(actionError) }}
          </p>
          <p
            v-if="assigned"
            role="status"
          >
            {{ t('education.activityAssigned') }}
          </p>
          <p
            v-if="uncertain"
            class="edu-subtle"
          >
            {{ t('education.assignmentUncertain') }}
          </p>
        </form>
      </AppPageSection>
      <AppCard as="details">
        <summary>{{ t('education.activityAssignments') }}</summary>
        <ul class="edu-list">
          <li
            v-for="assignment in details.data.value.assignments"
            :key="assignment.id"
            class="edu-list__item"
          >
            <strong>{{ assignment.activityName }}</strong>
            <span>
              {{
                assignment.studentId
                  ? (details.data.value.students.find((s) => s.id === assignment.studentId)?.name ??
                    assignment.studentId)
                  : t('education.wholeGroup')
              }}
            </span>
            <span>
              {{
                assignment.completion
                  ? t('education.completedAssignments')
                  : t('education.attempt_running')
              }}
            </span>
          </li>
        </ul>
      </AppCard>
      <AppPageSection>
        <form
          class="edu-form"
          @submit.prevent="applyPeriod"
        >
          <AppDateRangeField
            id="group-activity-period"
            v-model:from="from"
            v-model:to="to"
            :from-label="t('education.from')"
            :to-label="t('education.to')"
            required
          />
          <div class="edu-form-actions">
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="!periodValid"
              variant="soft"
            >
              {{ t('education.apply') }}
            </AppButton>
          </div>
        </form>
      </AppPageSection>
      <AppPageSection :title="t('education.activityAnalytics')">
        <p class="edu-caption">{{ period.from }} — {{ period.to }}</p>
        <EducationState
          :loading="analytics.loading.value"
          :error="analytics.error.value"
          @retry="analytics.refresh"
        />
        <EducationState
          v-if="analytics.data.value && !displayedProgress.length"
          :empty="t('education.noTrainingResults')"
        />
        <AppCard
          v-for="student in displayedProgress"
          :key="student.studentId"
          as="details"
        >
          <summary>
            {{ student.name }} · Platform Typing: {{ student.typing.attempts }} · Platform Logic:
            {{ student.logic.attempts }} · {{ t('education.achievements') }}:
            {{ student.achievements.filter((a) => a.unlockedAt).length }}
          </summary>
          <p>
            <RouterLink
              :to="`/students/${student.studentId}`"
              class="edu-link"
            >
              {{ t('education.student') }}
            </RouterLink>
          </p>
          <ActivityProgressPanel
            :progress="student"
            show-achievements
          />
        </AppCard>
      </AppPageSection>
      <AppPageSection :title="t('education.trainingHistory')">
        <p
          v-if="revokeSuccess"
          role="status"
        >
          {{ t('education.activityAttemptRevoked') }}
        </p>
        <EducationState
          v-if="!revokeOpen"
          :error="revocation.error.value"
          @retry="reconcileRevoke"
        />
        <EducationState
          :loading="results.loading.value"
          :error="results.error.value"
          @retry="results.refresh"
        />
        <EducationState
          v-if="results.data.value && !displayedResults.length"
          :empty="t('education.noTrainingResults')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="attempt in displayedResults"
            :key="attempt.id"
            class="edu-list__item"
          >
            <RouterLink
              :to="`/students/${attempt.studentId}`"
              class="edu-list__main"
            >
              <strong>{{ attempt.name }}</strong>
              <p class="edu-subtle">{{ new Date(attempt.startedAt).toLocaleString() }}</p>
            </RouterLink>
            <span v-if="attempt.wpm !== null && attempt.wpm !== undefined">
              {{ attempt.wpm }} {{ t('education.wpm') }} · {{ attempt.accuracy }}%
            </span>
            <span v-else-if="attempt.score !== null && attempt.score !== undefined">
              {{ attempt.correctAnswers }} / {{ attempt.totalRounds }} · {{ attempt.accuracy }}% ·
              {{ attempt.score }}
            </span>
            <span v-else>{{ t(`education.attempt_${attempt.status}`) }}</span>
            <AppButton
              type="button"
              :disabled="revocation.busy.value || revocation.uncertain.value"
              variant="soft"
              @click="askRevoke(attempt)"
            >
              {{ t('education.revokeActivityAttempt') }}
            </AppButton>
          </li>
        </ul>
        <AppPagination
          v-if="results.data.value"
          mode="offset"
          :offset="offset"
          :limit="50"
          :has-more="results.data.value.nextOffset !== null"
          :label="t('education.trainingHistory')"
          @update:offset="offset = $event"
          @prev="offset = Math.max(0, offset - 50)"
          @next="offset = results.data.value?.nextOffset ?? offset"
        />
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="revokeOpen"
      :title="t('education.revokeActivityAttempt')"
      :description="
        t('education.revokeActivityAttemptConfirm', { name: pendingRevoke?.name ?? '' })
      "
      :confirm-label="t('education.confirm')"
      :cancel-label="t('education.cancel')"
      :busy="revocation.busy.value"
      danger
      @confirm="revocation.uncertain.value ? reconcileRevoke() : revoke()"
    >
      <p
        v-if="revocation.error.value"
        class="edu-error"
        role="alert"
      >
        {{ revocation.uncertain.value ? t('education.uncertain') : issue(revocation.error.value) }}
      </p>
    </AppConfirmDialog>
  </AppPage>
</template>
