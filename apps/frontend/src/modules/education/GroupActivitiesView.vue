<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { addCalendarDays, zonedDay } from '@/shared/formatting/calendar';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { educationApi, type GroupActivityAttempt, type Student } from './api';
import { activityApi } from './activityApi';
import { defaultActivityConfig, type ActivityConfig } from './activityTypes';
import { useEducationWorkspace } from './workspace';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { useOrganizationMutation, useOrganizationResource } from './organizationResource';
import { useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import ActivityConfigFields from './ActivityConfigFields.vue';
import ActivityProgressPanel from './ActivityProgressPanel.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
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
const today = zonedDay(new Date().toISOString(), 'UTC');
const from = ref(addCalendarDays(today, -29));
const to = ref(today);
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
const details = useOrganizationResource(
  organization,
  async (org, signal) => {
    const [students, assignments, catalog] = await Promise.all([
      roster(org, signal),
      educationApi.activityAssignments(org, 0, signal),
      activityApi.catalog(org, signal),
    ]);
    return {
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
const results = useOrganizationResource(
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
const analytics = useOrganizationResource(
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
const attemptColumns = computed<AppDataTableColumn<GroupActivityAttempt>[]>(() => [
  { key: 'name', label: t('education.students'), mobile: 'primary' },
  { key: 'startedAt', label: t('education.date') },
  { key: 'status', label: t('education.results') },
]);
const mutation = useOrganizationMutation(
  organization,
  () => `${id.value}:${activity.value}:${studentId.value}`,
);
const { busy, error: actionError, uncertain } = mutation;
const revocation = useOrganizationMutation(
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
  <EducationState
    :loading="details.loading.value"
    :error="details.error.value"
    @retry="details.refresh"
  />
  <template v-if="details.data.value">
    <AppPageSection :title="t('education.assignActivity')">
      <AppFormPage
        width="full"
        :submitting="busy"
        :submit-disabled="uncertain"
        :submit-label="t('education.assignActivity')"
        :show-cancel="false"
        :action-error="actionError ? issue(actionError) : null"
        @submit="assign"
      >
        <div class="app-inline-actions">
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
        <p class="app-secondary-text">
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
        <p
          v-if="assigned"
          role="status"
        >
          {{ t('education.activityAssigned') }}
        </p>
        <p
          v-if="uncertain"
          class="app-secondary-text"
        >
          {{ t('education.assignmentUncertain') }}
        </p>
      </AppFormPage>
    </AppPageSection>
    <AppDisclosure :label="t('education.activityAssignments')">
      <AppItemList flush>
        <li
          v-for="assignment in details.data.value.assignments"
          :key="assignment.id"
          class="app-item-list__row"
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
      </AppItemList>
    </AppDisclosure>
    <AppPageSection>
      <AppFormPage
        width="full"
        :submit-disabled="!periodValid"
        :submit-label="t('education.apply')"
        :show-cancel="false"
        @submit="applyPeriod"
      >
        <AppDateRangeField
          id="group-activity-period"
          v-model:from="from"
          v-model:to="to"
          :from-label="t('education.from')"
          :to-label="t('education.to')"
          :invalid="Boolean(from && to && !periodValid)"
          required
        />
      </AppFormPage>
    </AppPageSection>
    <AppPageSection :title="t('education.activityAnalytics')">
      <p class="app-caption">{{ period.from }} — {{ period.to }}</p>
      <EducationState
        :loading="analytics.loading.value"
        :error="analytics.error.value"
        @retry="analytics.refresh"
      />
      <EducationState
        v-if="analytics.data.value && !displayedProgress.length"
        :empty="t('education.noTrainingResults')"
      />
      <AppDisclosure
        v-for="student in displayedProgress"
        :key="student.studentId"
        :label="student.name"
      >
        <p>
          <RouterLink
            :to="`/students/${student.studentId}`"
            class="app-compact-link"
          >
            {{ t('education.student') }}
          </RouterLink>
        </p>
        <ActivityProgressPanel
          :progress="student"
          show-achievements
        />
      </AppDisclosure>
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
      <AppDataTable
        v-if="results.data.value"
        :rows="displayedResults"
        :columns="attemptColumns"
        :pagination="
          results.data.value
            ? {
                offset,
                limit: 50,
                total: null,
                nextOffset: results.data.value.nextOffset,
                label: t('education.trainingHistory'),
              }
            : undefined
        "
        @update:offset="offset = $event"
        :label="t('education.trainingHistory')"
        :empty="t('education.noTrainingResults')"
        row-key="id"
        mobile-layout="list"
      >
        <template #cell-name="{ row: attempt }">
          <RouterLink
            :to="`/students/${attempt.studentId}`"
            class="app-compact-link"
          >
            {{ attempt.name ?? attempt.studentId }}
          </RouterLink>
        </template>
        <template #cell-startedAt="{ row: attempt }">
          {{ formatDateTime(attempt.startedAt, locale, workspace.header?.timezone) }}
        </template>
        <template #cell-status="{ row: attempt }">
          <span v-if="attempt.wpm !== null && attempt.wpm !== undefined">
            {{ formatNumber(attempt.wpm, locale) }} {{ actT('typingWpm') }} ·
            {{ formatPercent(attempt.accuracy, locale) }}
          </span>
          <span v-else-if="attempt.score !== null && attempt.score !== undefined">
            {{ formatNumber(attempt.correctAnswers, locale) }} /
            {{ formatNumber(attempt.totalRounds, locale) }} ·
            {{ formatPercent(attempt.accuracy, locale) }} ·
            {{ attempt.score }}
          </span>
          <span v-else>{{ t(`education.attempt_${attempt.status}`) }}</span>
        </template>
        <template #actions="{ row: attempt }">
          <AppButton
            type="button"
            :disabled="revocation.busy.value || revocation.uncertain.value"
            variant="danger"
            @click="askRevoke(attempt)"
          >
            {{ t('education.revokeActivityAttempt') }}
          </AppButton>
        </template>
      </AppDataTable>
    </AppPageSection>
  </template>
  <AppConfirmDialog
    v-model="revokeOpen"
    :title="t('education.revokeActivityAttempt')"
    :description="t('education.revokeActivityAttemptConfirm', { name: pendingRevoke?.name ?? '' })"
    :confirm-label="t('education.confirm')"
    :cancel-label="t('education.cancel')"
    :busy="revocation.busy.value"
    danger
    @confirm="revocation.uncertain.value ? reconcileRevoke() : revoke()"
  >
    <p
      v-if="revocation.error.value"
      class="app-feedback-error"
      role="alert"
    >
      {{ revocation.uncertain.value ? t('education.uncertain') : issue(revocation.error.value) }}
    </p>
  </AppConfirmDialog>
</template>
