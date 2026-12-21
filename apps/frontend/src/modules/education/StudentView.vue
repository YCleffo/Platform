<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import { formatNumber } from '@/shared/formatting/number';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from './status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import {
  addCalendarDays,
  formatCalendarDate,
  formatZonedTime,
  zonedDay,
} from '@/shared/formatting/calendar';
import type { StudentAttendanceEntry, StudentResultEntry } from './educationTypes';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationFeedback, useEducationMutation, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import { useEducationNavigation } from './secondaryNavigation';
import { resultStatusKey, resultStatusTone } from './journal';
import StudentCurriculumProgress from './StudentCurriculumProgress.vue';
import HomeworkSummary from './homework/HomeworkSummary.vue';
import StudentFamilyPanel from './parent/StudentFamilyPanel.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const route = useRoute();
const auth = useAdminAuthStore();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { canOpen } = useEducationNavigation();
const { issue, actionFailure } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
const attendanceOffset = ref(0);
const resultsOffset = ref(0);
const from = ref(addCalendarDays(workspace.header!.date, -30));
const to = ref(workspace.header!.date);
const periodInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
const period = computed(() => ({ from: from.value, to: to.value }));
const {
  data: resource,
  loading,
  error,
  refresh,
} = useEducationResource(
  async (org, signal) => {
    const [card, results, attendance, progress] = await Promise.all([
      educationApi.student(org, id.value, signal),
      educationApi.studentResults(org, id.value, resultsOffset.value, signal),
      from.value && to.value && !periodInvalid.value
        ? educationApi.studentAttendance(
            org,
            id.value,
            from.value,
            to.value,
            attendanceOffset.value,
            signal,
          )
        : null,
      from.value && to.value && !periodInvalid.value
        ? educationApi.studentProgress(org, id.value, from.value, to.value, signal)
        : null,
    ]);
    return { card, results, attendance, progress };
  },
  [id, attendanceOffset, resultsOffset, period],
);
const data = computed(() => (resource.value?.card.id === id.value ? resource.value : null));
const attendanceColumns = computed<AppDataTableColumn<StudentAttendanceEntry>[]>(() => [
  { key: 'title', label: t('education.lesson'), mobile: 'primary' },
  { key: 'attendance', label: t('education.attendance') },
]);
const resultsColumns = computed<AppDataTableColumn<StudentResultEntry>[]>(() => [
  { key: 'lessonTitle', label: t('education.lesson'), mobile: 'primary' },
  { key: 'status', label: t('education.results') },
]);
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function date(value: string): string {
  return formatCalendarDate(zonedDay(value, workspace.header!.timezone), locale.value, {
    dateStyle: 'medium',
  });
}
function statusLabel(status: string): string {
  return t(`education.${resultStatusKey(status)}`);
}
const inviteCode = ref('');
const confirmRevoke = ref(false);
const mutation = useEducationMutation(id);
const { busy, error: actionError, uncertain } = mutation;
watch(
  [id, () => workspace.revision],
  () => {
    inviteCode.value = '';
    confirmRevoke.value = false;
    attendanceOffset.value = 0;
    resultsOffset.value = 0;
  },
  { flush: 'sync' },
);
async function invite(): Promise<void> {
  await mutation.run(
    () => educationApi.inviteStudent(workspace.organizationId, id.value),
    (result) => {
      inviteCode.value = result.code;
    },
  );
}
async function revoke(): Promise<void> {
  await mutation.run(
    () => educationApi.revokeStudentAccount(workspace.organizationId, id.value),
    async () => {
      inviteCode.value = '';
      confirmRevoke.value = false;
      await refresh();
    },
  );
}
async function reconcileAccount(): Promise<void> {
  await refresh();
  if (error.value) return;
  inviteCode.value = '';
  confirmRevoke.value = false;
  actionError.value = null;
  uncertain.value = false;
}
</script>
<template>
  <AppEntityPage
    width="wide"
    :title="data ? personLabel(data.card.name) : t('education.studentCard')"
    :back-to="'/people'"
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="refresh"
  >
    <template
      v-if="data && canOpen('education-create-message')"
      #actions
    >
      <AppButton
        :to="{ name: 'education-create-message', query: { recipient: data?.card.personId } }"
        variant="secondary"
      >
        {{ t('education.writeMessage') }}
      </AppButton>
    </template>

    <template v-if="data">
      <AppPageSection :title="t('education.groups')">
        <template
          v-if="auth.can('education.people.manage')"
          #actions
        >
          <AppButton
            :to="{ name: 'education-enroll-student', query: { student: id } }"
            variant="soft"
            size="s"
          >
            {{ t('education.addToAnotherGroup') }}
          </AppButton>
        </template>
        <AppItemList flush>
          <li
            v-for="group in data.card.groups"
            :key="group.id"
            class="app-item-list__row"
          >
            <RouterLink
              :to="`/groups/${group.id}`"
              class="app-item-list__main"
            >
              <strong>{{ group.name }}</strong>
              <p
                v-if="group.archivedAt"
                class="app-secondary-text"
              >
                {{ t('education.archived') }}
              </p>
            </RouterLink>
            <AppButton
              :to="`/groups/${group.id}/journal`"
              variant="soft"
            >
              {{ t('education.journal') }}
            </AppButton>
          </li>
        </AppItemList>
      </AppPageSection>
      <StudentFamilyPanel :student-id="id" />
      <AppPageSection :title="t('education.studentCabinet')">
        <p v-if="data.card.account && !data.card.account.revokedAt">
          {{ t('education.accountActive') }}
        </p>
        <p
          v-else
          class="app-secondary-text"
        >
          {{ t('education.accountPending') }}
        </p>
        <p
          v-if="!data.card.account || data.card.account.revokedAt"
          class="app-secondary-text"
        >
          {{ t('education.studentInviteTeacherHint') }}
        </p>
        <div class="app-inline-actions">
          <AppButton
            type="button"
            :disabled="busy || uncertain"
            @click="invite"
            variant="soft"
          >
            {{ t('education.inviteStudent') }}
          </AppButton>
          <AppButton
            v-if="data.card.account && !data.card.account.revokedAt"
            type="button"
            :disabled="busy || uncertain"
            @click="confirmRevoke = true"
            variant="soft"
          >
            {{ t('education.revokeAccount') }}
          </AppButton>
        </div>
        <p
          v-if="inviteCode"
          class="app-secondary-text"
        >
          {{ t('education.generatedInvite') }}:
          <strong>{{ inviteCode }}</strong>
        </p>
        <AppErrorState
          inline
          v-if="!confirmRevoke"
          v-bind="actionFailure(actionError, uncertain)"
          @retry="reconcileAccount"
        />
      </AppPageSection>
      <AppConfirmDialog
        v-model="confirmRevoke"
        :title="t('education.revokeAccount')"
        :description="t('education.revokeStudentAccountConfirm')"
        :confirm-label="t(uncertain ? 'education.refresh' : 'education.revokeAccount')"
        :busy="busy"
        danger
        @confirm="uncertain ? reconcileAccount() : revoke()"
      >
        <AppErrorState
          inline
          v-bind="actionFailure(actionError, uncertain)"
          @retry="reconcileAccount"
        />
      </AppConfirmDialog>
      <AppPageSection
        :title="t('education.progress')"
        padding="compact"
      >
        <AppFormPage
          width="full"
          :show-actions="false"
          :submit-disabled="periodInvalid"
          @submit="refresh"
        >
          <AppToolbar :label="t('education.progress')">
            <template #filters>
              <AppDateRangeField
                id="education-student"
                v-model:from="from"
                v-model:to="to"
                :from-label="t('education.periodFrom')"
                :to-label="t('education.periodTo')"
                :invalid="periodInvalid"
              />
            </template>
            <template #actions>
              <AppButton
                leading-icon="restart"
                type="submit"
                :disabled="periodInvalid"
                variant="secondary"
              >
                {{ t('education.refresh') }}
              </AppButton>
            </template>
          </AppToolbar>
        </AppFormPage>
        <template v-if="data.progress">
          <p class="app-secondary-text">
            {{ date(`${data.progress.from}T00:00:00Z`) }} –
            {{ date(`${data.progress.to}T00:00:00Z`) }}
          </p>
          <AppMetricGrid density="compact">
            <AppMetricCard
              :label="t('education.mastered')"
              :value="formatNumber(data.progress.results.mastered, locale)"
            />
            <AppMetricCard
              :label="t('education.developing')"
              :value="formatNumber(data.progress.results.developing, locale)"
            />
            <AppMetricCard
              :label="t('education.needsSupport')"
              :value="formatNumber(data.progress.results.needs_support, locale)"
            />
            <AppMetricCard
              :label="t('education.present')"
              :value="formatNumber(data.progress.attendance.present, locale)"
            />
            <AppMetricCard
              :label="t('education.absentStatus')"
              :value="formatNumber(data.progress.attendance.absent, locale)"
            />
          </AppMetricGrid>
        </template>
      </AppPageSection>
      <AppPageSection
        :title="t('education.attendanceHistory')"
        padding="compact"
      >
        <AppDataTable
          :columns="attendanceColumns"
          :pagination="
            data.attendance
              ? {
                  offset: attendanceOffset,
                  limit: 50,
                  total: null,
                  nextOffset: data.attendance.nextOffset,
                  label: t('education.attendanceHistory'),
                }
              : undefined
          "
          @update:offset="attendanceOffset = $event"
          :rows="data.attendance?.items ?? []"
          :label="t('education.attendanceHistory')"
          :empty="t('education.noAttendance')"
          row-key="lessonId"
          mobile-layout="list"
        >
          <template #cell-title="{ row: entry }">
            <strong>{{ entry.title }}</strong>
            <p class="app-secondary-text">
              {{ date(entry.startsAt) }} · {{ time(entry.startsAt) }}
            </p>
            <RouterLink
              v-if="entry.groupId && entry.groupName"
              :to="`/groups/${entry.groupId}`"
              class="app-compact-link"
            >
              {{ entry.groupName }}
            </RouterLink>
          </template>
          <template #cell-attendance="{ row: entry }">
            <AppBadge
              size="s"
              :variant="
                educationStatusVariant(
                  entry.status === 'cancelled' ? entry.status : entry.attendance,
                )
              "
            >
              {{
                t(
                  `education.${entry.status === 'cancelled' ? 'cancelled' : entry.attendance === 'absent' ? 'absentStatus' : entry.attendance}`,
                )
              }}
            </AppBadge>
          </template>
        </AppDataTable>
      </AppPageSection>
      <AppPageSection
        :title="t('education.resultsHistory')"
        padding="compact"
      >
        <AppDataTable
          :columns="resultsColumns"
          :pagination="{
            offset: resultsOffset,
            limit: 50,
            total: null,
            nextOffset: data.results.nextOffset,
            label: t('education.resultsHistory'),
          }"
          @update:offset="resultsOffset = $event"
          :rows="data.results.items"
          :label="t('education.resultsHistory')"
          :empty="t('education.noStudentResults')"
          row-key="id"
          mobile-layout="list"
        >
          <template #cell-lessonTitle="{ row: entry }">
            <strong>{{ entry.lessonTitle }}</strong>
            <p class="app-secondary-text">
              {{ date(entry.startsAt) }} · {{ time(entry.startsAt) }}
            </p>
            <RouterLink
              v-if="entry.groupId && entry.groupName"
              :to="`/groups/${entry.groupId}`"
              class="app-compact-link"
            >
              {{ entry.groupName }}
            </RouterLink>
            <p v-if="entry.comment">{{ entry.comment }}</p>
          </template>
          <template #cell-status="{ row: entry }">
            <AppBadge
              size="s"
              :variant="educationStatusVariant(resultStatusTone(entry.status))"
            >
              {{ statusLabel(entry.status) }}
            </AppBadge>
          </template>
        </AppDataTable>
      </AppPageSection>
      <StudentCurriculumProgress :student-id="id" />
      <HomeworkSummary
        :student-id="id"
        compact
      />
    </template>
  </AppEntityPage>
</template>
