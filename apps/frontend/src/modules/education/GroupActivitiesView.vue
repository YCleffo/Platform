<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { actT, activityCount } from '@/modules/activity/activityI18n';
import EducationStudentPicker from './EducationStudentPicker.vue';
import RevokeAssignmentButton from '@/modules/activity/components/RevokeAssignmentButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { addCalendarDays, zonedDay } from '@/shared/formatting/calendar';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type { GroupActivityAttempt, ActivityAssignment } from './educationTypes';
import { educationApi } from './api';
import { activityApi } from './activityApi';
import { activityLabelKey, defaultActivityConfig, type ActivityConfig } from './activityTypes';
import { useTeacherActivityCatalog } from './activityCatalog';
import { useEducationWorkspace } from './workspace';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import { useEducationFeedback, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import ActivityConfigFields from './ActivityConfigFields.vue';
import ActivityProgressPanel from './ActivityProgressPanel.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { issue, stateError } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
const offset = ref(0);
const catalog = useTeacherActivityCatalog(true);
const activity = ref('');
const config = ref<ActivityConfig>({});
const activityOptions = computed(() =>
  catalog.practice.value.map((item) => ({
    value: item.code,
    label: item.name ?? t(activityLabelKey(item.code)),
  })),
);
const activityOrganization = () => (catalog.has(activity.value) ? workspace.organizationId : '');
const assignmentOffset = ref(0);
const assignmentsOpen = ref(false);
const recipientId = ref('');
const historyStudentId = ref('');
const progressOffset = ref(0);
watch(
  historyStudentId,
  () => {
    progressOffset.value = 0;
    offset.value = 0;
  },
  { flush: 'sync' },
);
const today = zonedDay(new Date().toISOString(), workspace.header?.timezone ?? 'UTC');
const from = ref(addCalendarDays(today, -29));
const to = ref(today);
const period = ref({ from: from.value, to: to.value });
const assigned = ref(false);
const periodValid = computed(() => !!from.value && !!to.value && from.value <= to.value);
watch(
  activity,
  (code) => {
    config.value = code ? { ...defaultActivityConfig(code), maxAttempts: 5 } : {};
    offset.value = 0;
    progressOffset.value = 0;
    assigned.value = false;
  },
  { flush: 'sync' },
);
watch(
  activityOptions,
  (options) => {
    if (!options.some((item) => item.value === activity.value))
      activity.value = options[0]?.value ?? '';
  },
  { immediate: true, flush: 'sync' },
);
watch(
  [id, () => workspace.organizationId, coreAdminSessionEpoch],
  () => {
    offset.value = 0;
    assignmentOffset.value = 0;
    progressOffset.value = 0;
    assignmentsOpen.value = false;
    recipientId.value = '';
    historyStudentId.value = '';
    assigned.value = false;
  },
  { flush: 'sync' },
);
const organization = () => workspace.organizationId;
const assignments = useEducationResource(
  (org, signal) => educationApi.activityAssignments(org, assignmentOffset.value, signal, id.value),
  [id, assignmentOffset, catalog.changes],
  () => assignmentsOpen.value,
);
const assignmentColumns = computed<AppDataTableColumn<ActivityAssignment>[]>(() => [
  { key: 'activityName', label: t('education.activity'), mobile: 'primary' },
  { key: 'studentName', label: t('education.homeworkRecipients') },
  { key: 'completion', label: t('education.results') },
  { key: 'actions', label: t('common.actions') },
]);
const results = useOrganizationResource(
  activityOrganization,
  (org, signal) =>
    educationApi.groupActivityResults(
      org,
      id.value,
      activity.value,
      offset.value,
      signal,
      historyStudentId.value
        ? { ...period.value, studentId: historyStudentId.value }
        : period.value,
    ),
  [id, activity, offset, period, historyStudentId],
);
const analytics = useOrganizationResource(
  activityOrganization,
  (org, signal) =>
    activityApi.groupProgress(
      org,
      id.value,
      period.value.from,
      period.value.to,
      activity.value,
      signal,
      progressOffset.value,
      historyStudentId.value || undefined,
    ),
  [id, activity, period, progressOffset, historyStudentId],
);
const displayedProgress = computed(
  () =>
    analytics.data.value?.items.filter(
      (s) => !historyStudentId.value || historyStudentId.value === s.studentId,
    ) ?? [],
);
const historyStudents = computed(() => [
  ...(analytics.data.value?.items ?? []).map((student) => ({
    id: student.studentId,
    name: student.name,
  })),
  ...(results.data.value?.items ?? []).map((attempt) => ({
    id: attempt.studentId,
    name: attempt.name ?? '',
  })),
]);
const canFilterHistory = computed(() =>
  Boolean(
    historyStudentId.value ||
    historyStudents.value.length ||
    progressOffset.value ||
    analytics.data.value?.nextOffset != null ||
    results.data.value?.nextOffset != null ||
    offset.value,
  ),
);
const attemptColumns = computed<AppDataTableColumn<GroupActivityAttempt>[]>(() => [
  {
    key: 'name',
    label: t('education.students'),
    mobile: 'primary',
    value: (row) => personLabel(row.name),
  },
  { key: 'startedAt', label: t('education.date') },
  { key: 'status', label: t('education.results') },
]);
const mutation = useOrganizationMutation(
  organization,
  () => `${id.value}:${activity.value}:${recipientId.value}`,
);
const { busy, error: actionError, uncertain } = mutation;
const revocation = useOrganizationMutation(
  organization,
  () =>
    `${id.value}:${activity.value}:${period.value.from}:${period.value.to}:${historyStudentId.value}`,
);
const pendingRevoke = ref<GroupActivityAttempt | null>(null);
const revokeOpen = ref(false);
const revokeSuccess = ref(false);
watch(
  [id, activity, period, historyStudentId, organization, coreAdminSessionEpoch],
  () => {
    pendingRevoke.value = null;
    revokeOpen.value = false;
    revokeSuccess.value = false;
  },
  { flush: 'sync' },
);
function attemptMenu(attempt: GroupActivityAttempt): ContextMenuItem[] {
  if (attempt.status === 'revoked') return [];
  return [
    {
      id: 'revoke',
      icon: 'close',
      label: t('education.revokeActivityAttempt'),
      danger: true,
      disabled: revocation.busy.value || revocation.uncertain.value,
    },
  ];
}

function askRevoke({ id }: MenuItem, attempt: GroupActivityAttempt): void {
  if (!attemptMenu(attempt).some((item) => item.id === id && !item.disabled)) return;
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
  if (!activityOrganization()) return;
  assigned.value = false;
  await mutation.run(
    () =>
      educationApi.assignActivity(workspace.organizationId, activity.value, {
        ...(recipientId.value ? { studentId: recipientId.value } : { groupId: id.value }),
        config: { ...config.value },
      }),
    async () => {
      assigned.value = true;
      if (assignmentOffset.value) assignmentOffset.value = 0;
      else if (assignmentsOpen.value) await assignments.refresh();
    },
  );
}
function applyPeriod(): void {
  if (periodValid.value) {
    period.value = { from: from.value, to: to.value };
    progressOffset.value = 0;
    offset.value = 0;
  }
}
</script>
<template>
  <AppPage embedded>
    <AppContentState
      :loading="catalog.loading.value && !catalog.items.value"
      v-bind="stateError(catalog.error.value)"
      :empty="catalog.items.value && !activityOptions.length ? t('education.noActivities') : null"
      retry
      @retry="catalog.refresh"
    />
    <template v-if="activityOptions.length">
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
            <EducationStudentPicker
              id="group-activity-student"
              v-model="recipientId"
              :label="t('education.homeworkRecipients')"
              :group-id="id"
              :all-label="t('education.wholeGroup')"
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
      <AppDisclosure
        v-model="assignmentsOpen"
        :label="t('education.activityAssignments')"
      >
        <AppContentState
          :loading="assignments.loading.value && !assignments.data.value"
          v-bind="stateError(assignments.error.value)"
          retry
          @retry="assignments.refresh"
        />
        <AppDataTable
          v-if="assignments.data.value"
          :rows="assignments.data.value.items"
          :columns="assignmentColumns"
          :pagination="{
            offset: assignmentOffset,
            limit: assignments.data.value.limit,
            total: null,
            nextOffset: assignments.data.value.nextOffset,
            label: t('education.activityAssignments'),
          }"
          :label="t('education.activityAssignments')"
          :refreshable="{ loading: assignments.loading.value }"
          :empty="t('education.noGroupAssignments')"
          row-key="id"
          mobile-layout="list"
          @update:offset="assignmentOffset = $event"
          @retry="assignments.refresh"
        >
          <template #cell-studentName="{ row }">
            {{ row.studentId ? personLabel(row.studentName) : t('education.wholeGroup') }}
          </template>
          <template #cell-completion="{ row }">
            {{ t(row.completion ? 'education.completedAssignments' : 'education.attempt_running') }}
          </template>
          <template #cell-actions="{ row }">
            <RevokeAssignmentButton
              v-if="row.canRevoke"
              :organization-id="workspace.organizationId"
              :assignment-id="row.id"
              @revoked="assignments.refresh"
            />
          </template>
        </AppDataTable>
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
        <EducationStudentPicker
          v-if="canFilterHistory"
          id="group-activity-history-student"
          v-model="historyStudentId"
          :label="t('education.activityHistoryStudent')"
          :group-id="id"
          :all-label="t('education.wholeGroup')"
          :historical="historyStudents"
          :disabled="revocation.busy.value"
        />
        <p class="app-caption">
          {{ formatDate(period.from, locale, 'UTC') }} – {{ formatDate(period.to, locale, 'UTC') }}
        </p>
        <AppContentState
          :loading="analytics.loading.value"
          v-bind="stateError(analytics.error.value)"
          retry
          @retry="analytics.refresh"
        />
        <AppContentState
          v-if="analytics.data.value && !displayedProgress.length"
          :empty="t(historyStudentId ? 'education.noSearchResults' : 'education.noTrainingResults')"
        />
        <AppDisclosure
          v-for="student in displayedProgress"
          :key="student.studentId"
          :label="personLabel(student.name)"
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
        <AppPagination
          v-if="analytics.data.value"
          mode="offset"
          :label="t('education.activityAnalytics')"
          :offset="progressOffset"
          :limit="analytics.data.value.limit"
          :next-offset="analytics.data.value.nextOffset"
          :loading="analytics.loading.value"
          @update:offset="progressOffset = $event"
        />
      </AppPageSection>
      <AppPageSection :title="t('education.trainingHistory')">
        <p
          v-if="revokeSuccess"
          role="status"
        >
          {{ t('education.activityAttemptRevoked') }}
        </p>
        <AppContentState
          v-if="!revokeOpen"
          v-bind="stateError(revocation.error.value)"
          retry
          @retry="reconcileRevoke"
        />
        <AppContentState
          :loading="results.loading.value"
          v-bind="stateError(results.error.value)"
          retry
          @retry="results.refresh"
        />
        <AppDataTable
          v-if="results.data.value"
          :refreshable="{ loading: results.loading.value }"
          @retry="results.refresh"
          :rows="results.data.value.items"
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
          :row-menu="attemptMenu"
          @row-command="askRevoke"
          :label="t('education.trainingHistory')"
          :empty="t('education.noTrainingResults')"
          :search-active="Boolean(historyStudentId)"
          :search-empty="t('education.noSearchResults')"
          @clear-search="historyStudentId = ''"
          row-key="id"
          mobile-layout="list"
        >
          <template #cell-name="{ row: attempt }">
            <RouterLink
              :to="`/students/${attempt.studentId}`"
              class="app-compact-link"
            >
              {{ personLabel(attempt.name) }}
            </RouterLink>
          </template>
          <template #cell-startedAt="{ row: attempt }">
            {{ formatDateTime(attempt.startedAt, locale, workspace.header?.timezone) }}
          </template>
          <template #cell-status="{ row: attempt }">
            <span v-if="attempt.status === 'revoked'">{{ t('education.attempt_revoked') }}</span>
            <span v-else-if="attempt.wpm !== null && attempt.wpm !== undefined">
              {{ formatNumber(attempt.wpm, locale) }} {{ actT('typingWpm') }} ·
              {{ formatPercent(attempt.accuracy, locale) }}
            </span>
            <span v-else-if="attempt.score !== null && attempt.score !== undefined">
              <template v-if="attempt.correctAnswers != null && attempt.totalRounds != null">
                {{ formatNumber(attempt.correctAnswers, locale) }} /
                {{ formatNumber(attempt.totalRounds, locale) }} ·
              </template>
              <template v-if="attempt.accuracy != null">
                {{ formatPercent(attempt.accuracy, locale) }} ·
              </template>
              {{ activityCount('points', attempt.score) }}
            </span>
            <span v-else>{{ t(`education.attempt_${attempt.status}`) }}</span>
          </template>
        </AppDataTable>
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="revokeOpen"
      :title="t('education.revokeActivityAttempt')"
      :description="
        t('education.revokeActivityAttemptConfirm', { name: personLabel(pendingRevoke?.name) })
      "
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
  </AppPage>
</template>
