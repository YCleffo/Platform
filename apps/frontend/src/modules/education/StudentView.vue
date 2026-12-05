<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { addCalendarDays, formatCalendarDate, formatZonedTime } from '@/shared/formatting/calendar';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationError, useEducationMutation, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import { resultStatusKey, resultStatusTone } from './journal';
import EducationState from './EducationState.vue';
import StudentCurriculumProgress from './StudentCurriculumProgress.vue';
import HomeworkSummary from './homework/HomeworkSummary.vue';
import StudentFamilyPanel from './parent/StudentFamilyPanel.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const issue = useEducationError();
const id = computed(() => String(route.params.id ?? ''));
const attendanceOffset = ref(0);
const resultsOffset = ref(0);
const from = ref(addCalendarDays(workspace.header!.date, -30));
const to = ref(workspace.header!.date);
const periodInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
const period = computed(() => ({ from: from.value, to: to.value }));
const { data, loading, error, refresh } = useEducationResource(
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
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function date(value: string): string {
  return formatCalendarDate(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: workspace.header!.timezone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(new Date(value)),
    locale.value,
    { dateStyle: 'medium' },
  );
}
function statusLabel(status: string): string {
  return t(`education.${resultStatusKey(status)}`);
}
const inviteCode = ref('');
const confirmRevoke = ref(false);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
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
  <section>
    <header class="edu-page-title">
      <div>
        <h1>{{ data?.card.name ?? t('education.studentCard') }}</h1>
        <RouterLink
          to="/people"
          class="edu-link"
        >
          {{ t('education.students') }}
        </RouterLink>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          :to="{ name: 'education-create-message', query: { recipient: data?.card.personId } }"
          variant="soft"
        >
          {{ t('education.writeMessage') }}
        </AppButton>
      </div>
    </header>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <StudentFamilyPanel :student-id="id" />
      <AppCard
        as="article"
        class="edu-detail-card"
      >
        <h2>{{ t('education.groups') }}</h2>
        <ul class="edu-list edu-list--flush">
          <li
            v-for="group in data.card.groups"
            :key="group.id"
            class="edu-list__item"
          >
            <RouterLink
              :to="`/groups/${group.id}`"
              class="edu-list__main"
            >
              <strong>{{ group.name }}</strong>
              <p
                v-if="group.archivedAt"
                class="edu-subtle"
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
        </ul>
      </AppCard>
      <HomeworkSummary :student-id="id" />
      <StudentCurriculumProgress :student-id="id" />
      <AppCard
        as="article"
        class="edu-detail-card"
      >
        <h2>{{ t('education.studentCabinet') }}</h2>
        <p v-if="data.card.account && !data.card.account.revokedAt">
          {{ t('education.accountActive') }}
        </p>
        <p
          v-else
          class="edu-subtle"
        >
          {{ t('education.accountPending') }}
        </p>
        <p
          v-if="!data.card.account || data.card.account.revokedAt"
          class="edu-subtle"
        >
          {{ t('education.studentInviteTeacherHint') }}
        </p>
        <div class="edu-form-actions">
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
          class="edu-subtle"
        >
          {{ t('education.generatedInvite') }}:
          <strong>{{ inviteCode }}</strong>
        </p>
        <p
          v-if="actionError && !confirmRevoke"
          class="edu-error"
          role="alert"
        >
          {{ uncertain ? t('education.uncertain') : issue(actionError) }}
        </p>
        <button
          v-tooltip="true"
          :aria-label="t('education.refresh')"
          v-if="uncertain && !confirmRevoke"
          type="button"
          class="edu-link"
          @click="reconcileAccount"
        >
          <AppIcon
            name="restart"
            :size="18"
          />
        </button>
      </AppCard>
      <AppConfirmDialog
        v-model="confirmRevoke"
        :title="t('education.revokeAccount')"
        :description="t('education.revokeStudentAccountConfirm')"
        :confirm-label="t(uncertain ? 'education.refresh' : 'education.revokeAccount')"
        :busy="busy"
        danger
        @confirm="uncertain ? reconcileAccount() : revoke()"
      >
        <p
          v-if="actionError"
          class="edu-error"
          role="alert"
        >
          {{ uncertain ? t('education.uncertain') : issue(actionError) }}
        </p>
      </AppConfirmDialog>
      <AppCard
        class="edu-form"
        @submit.prevent="refresh"
        as="form"
      >
        <div class="edu-form-actions">
          <AppDateRangeField
            id="education-student"
            v-model:from="from"
            v-model:to="to"
            :from-label="t('education.periodFrom')"
            :to-label="t('education.periodTo')"
            :invalid="periodInvalid"
          />
          <AppButton
            type="submit"
            :disabled="periodInvalid"
            variant="soft"
          >
            {{ t('education.refresh') }}
          </AppButton>
        </div>
      </AppCard>
      <AppCard
        v-if="data.progress"
        as="article"
        class="edu-detail-card"
      >
        <h2>{{ t('education.progress') }}</h2>
        <p class="edu-subtle">
          {{ date(`${data.progress.from}T00:00:00Z`) }} –
          {{ date(`${data.progress.to}T00:00:00Z`) }}
        </p>
        <p>{{ t('education.masteredCount', { count: data.progress.results.mastered }) }}</p>
        <p>{{ t('education.developingCount', { count: data.progress.results.developing }) }}</p>
        <p>
          {{ t('education.needsSupportCount', { count: data.progress.results.needs_support }) }}
        </p>
        <p>{{ t('education.presentCount', { count: data.progress.attendance.present }) }}</p>
        <p>{{ t('education.absentCount', { count: data.progress.attendance.absent }) }}</p>
      </AppCard>
      <div class="edu-section-title">
        <h2>{{ t('education.attendanceHistory') }}</h2>
      </div>
      <EducationState
        v-if="!data.attendance"
        :empty="t('education.noAttendance')"
      />
      <template v-else-if="data.attendance.items.length">
        <ul class="edu-list">
          <li
            v-for="entry in data.attendance.items"
            :key="entry.lessonId"
            class="edu-list__item"
          >
            <div class="edu-list__main">
              <strong>{{ entry.title }}</strong>
              <p class="edu-subtle">{{ date(entry.startsAt) }} · {{ time(entry.startsAt) }}</p>
            </div>
            <span>
              {{
                t(`education.${entry.attendance === 'absent' ? 'absentStatus' : entry.attendance}`)
              }}
            </span>
          </li>
        </ul>
        <div class="edu-form-actions">
          <AppButton
            v-if="attendanceOffset"
            type="button"
            @click="attendanceOffset = Math.max(0, attendanceOffset - 50)"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
          <AppButton
            v-if="data.attendance.nextOffset !== null"
            type="button"
            @click="attendanceOffset = data.attendance.nextOffset ?? 0"
            variant="soft"
          >
            {{ t('education.loadMore') }}
          </AppButton>
        </div>
      </template>
      <EducationState
        v-else
        :empty="t('education.noAttendance')"
      />
      <div class="edu-section-title">
        <h2>{{ t('education.resultsHistory') }}</h2>
      </div>
      <EducationState
        v-if="!data.results.items.length"
        :empty="t('education.noStudentResults')"
      />
      <ul
        v-else
        class="edu-list"
      >
        <li
          v-for="entry in data.results.items"
          :key="entry.id"
          class="edu-list__item"
        >
          <div class="edu-list__main">
            <strong>{{ entry.lessonTitle }}</strong>
            <p class="edu-subtle">{{ date(entry.startsAt) }} · {{ time(entry.startsAt) }}</p>
            <p v-if="entry.comment">{{ entry.comment }}</p>
          </div>
          <EducationStatusBadge :status="resultStatusTone(entry.status)">
            {{ statusLabel(entry.status) }}
          </EducationStatusBadge>
        </li>
      </ul>
      <div class="edu-form-actions">
        <AppButton
          v-if="resultsOffset"
          type="button"
          @click="resultsOffset = Math.max(0, resultsOffset - 50)"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="data.results.nextOffset !== null"
          type="button"
          @click="resultsOffset = data.results.nextOffset ?? 0"
          variant="soft"
        >
          {{ t('education.loadMore') }}
        </AppButton>
      </div>
      <div class="edu-section-title">
        <h2>{{ t('education.teacherComments') }}</h2>
      </div>
      <EducationState
        v-if="!data.results.items.some((entry) => entry.comment)"
        :empty="t('education.noComments')"
      />
      <ul
        v-else
        class="edu-list"
      >
        <li
          v-for="entry in data.results.items.filter((item) => item.comment)"
          :key="entry.id"
          class="edu-list__item"
        >
          <div class="edu-list__main">
            <strong>{{ entry.lessonTitle }}</strong>
            <p class="edu-subtle">{{ date(entry.startsAt) }}</p>
            <p>{{ entry.comment }}</p>
          </div>
        </li>
      </ul>
    </template>
  </section>
</template>
