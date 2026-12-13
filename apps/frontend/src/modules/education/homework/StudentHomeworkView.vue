<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { actT } from '@/modules/activity/activityI18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatPercent } from '@/shared/formatting/number';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { ActivityFinishedResult } from '@/modules/activity/activityApi';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import { studentRunnerContext, studentSession } from '../student/session';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkActivitySummary from './HomeworkActivitySummary.vue';
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import { homeworkApi } from './api';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
const route = useRoute(),
  { t, locale } = useEducationI18n(),
  { issue, stateError } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? '')),
  org = () => studentSession.organizationId;
const { data, loading, error, refresh } = useOrganizationResource(
  org,
  (organization, signal) => homeworkApi.studentDetail(organization, id.value, signal),
  [id],
);
const { busy, error: actionError, uncertain, run } = useOrganizationMutation(org, () => id.value);
const text = ref(''),
  saved = ref(false),
  confirm = ref(false);
const submitKeys = new Map<string, string>();
const runningActivity = ref(false);
watch(data, (value) => {
  if (value) text.value = value.submission.text;
});
watch(
  [id, org],
  () => {
    text.value = '';
    saved.value = false;
    confirm.value = false;
    runningActivity.value = false;
    submitKeys.clear();
  },
  { flush: 'sync' },
);
const activity = computed(
  () => data.value && ['typing', 'activity'].includes(data.value.assignment.type),
);
const trainerPath = computed(() => {
  const assignment = data.value?.assignment;
  if (assignment?.activityCode === 'platform-logic') return '/student/logic/platform-logic';
  if (assignment?.type === 'typing' || assignment?.activityCode === 'platform-typing') {
    return '/student/typing/platform-typing';
  }
  return null;
});
const editable = computed(
  () =>
    !!data.value &&
    data.value.assignment.status === 'PUBLISHED' &&
    ['NOT_STARTED', 'IN_PROGRESS', 'RETURNED'].includes(data.value.submission.state),
);
const dirty = computed(() => text.value !== (data.value?.submission.text ?? ''));
const overdue = computed(
  () =>
    !!data.value?.assignment.dueAt &&
    Date.parse(data.value.assignment.dueAt) < Date.parse(data.value.now),
);
const canSubmit = computed(
  () =>
    editable.value &&
    !dirty.value &&
    !!data.value?.submission.id &&
    (!overdue.value || data.value.assignment.allowLate) &&
    (activity.value
      ? !!data.value.submission.activityResult &&
        data.value.submission.activityResult.passed !== false
      : data.value.assignment.type === 'files'
        ? data.value.submission.files.length > 0
        : !!text.value.trim() || data.value.submission.files.length > 0),
);

async function onActivityComplete(result: ActivityFinishedResult): Promise<void> {
  if (result.state === 'PENDING_REVIEW') return;
  const organization = org();
  const homework = id.value;
  await run(
    () => homeworkApi.attachActivity(organization, homework, result.attemptId),
    (answer) => {
      data.value = answer;
      runningActivity.value = false;
    },
  );
}
async function save(): Promise<void> {
  if (!data.value || !editable.value) return;
  const version = data.value.submission.version;
  await run(
    () => homeworkApi.draft(org(), id.value, version, text.value),
    (result) => {
      data.value = result;
      saved.value = true;
    },
  );
}
async function submit(): Promise<void> {
  if (!data.value || !canSubmit.value) return;
  const version = data.value.submission.version,
    key = `${id.value}:${version}`;
  if (!submitKeys.has(key)) submitKeys.set(key, crypto.randomUUID());
  await run(
    () => homeworkApi.submit(org(), id.value, version, submitKeys.get(key)!),
    (result) => {
      data.value = result;
      confirm.value = false;
      saved.value = false;
    },
  );
}
async function reconcile(): Promise<void> {
  await refresh();
  if (data.value && !error.value) {
    uncertain.value = false;
    actionError.value = null;
  }
}
</script>
<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="data?.assignment.title ?? t('education.myHomework')"
        :back-to="'/student/homework'"
      />
    </template>
    <AppContentState
      :loading="loading"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <template v-if="data">
      <AppPageSection>
        <div class="app-inline-actions">
          <AppBadge
            size="s"
            :variant="educationStatusVariant(data.submission.state)"
          >
            {{ t(`education.homework${data.submission.state}`) }}
          </AppBadge>
          <span>{{ t(`education.homework${data.assignment.status}`) }}</span>
        </div>
        <p class="app-multiline">{{ data.assignment.description }}</p>
        <h2>{{ t('common.instructions') }}</h2>
        <p class="app-multiline">{{ data.assignment.instructions }}</p>
        <p>
          {{ t('education.homeworkDue') }}:
          {{
            data.assignment.dueAt
              ? formatDateTime(data.assignment.dueAt, locale, studentSession.timezone)
              : t('education.homeworkNoDue')
          }}
          <strong
            v-if="overdue"
            class="app-feedback-error"
          >
            · {{ t('education.homeworkOverdue') }}
          </strong>
          <span v-if="data.assignment.allowLate">· {{ t('education.homeworkLateAllowed') }}</span>
        </p>
        <RouterLink
          v-if="data.assignment.lessonId"
          :to="`/student/diary/${data.assignment.lessonId}`"
          class="app-compact-link"
        >
          {{ t('education.lesson') }}
        </RouterLink>
        <HomeworkFiles
          :organization-id="org()"
          :assignment-id="id"
          :files="data.assignment.files ?? []"
          :title="t('education.homeworkMaterials')"
        />
      </AppPageSection>
      <AppPageSection :title="t('education.homeworkAnswer')">
        <template v-if="activity">
          <HomeworkActivitySummary :assignment="data.assignment" />
          <AppButton
            v-if="editable && trainerPath"
            :to="{ path: trainerPath, query: { homework: id } }"
            variant="primary"
          >
            {{ t('education.homeworkRunActivity') }}
          </AppButton>
          <template
            v-else-if="editable && data.recipient.activityId && data.recipient.activityAssignmentId"
          >
            <AppButton
              v-if="!runningActivity"
              @click="runningActivity = true"
            >
              {{
                t(
                  data.assignment.activityCode === 'platform-assessment'
                    ? 'education.takeAssessment'
                    : 'education.homeworkRunActivity',
                )
              }}
            </AppButton>
            <ActivityRunnerView
              v-else
              v-bind="studentRunnerContext"
              :activity-id="data.recipient.activityId"
              :assignment-id="data.recipient.activityAssignmentId"
              show-close
              @finished="onActivityComplete"
              @close="runningActivity = false"
            />
          </template>
          <p
            v-else-if="editable"
            role="status"
          >
            {{ t('education.learningAssignmentUnavailable') }}
          </p>
          <p v-if="data.submission.activityResult">
            <strong>
              {{ t('education.homeworkActivityResult') }}:
              {{
                data.submission.activityResult.wpm !== undefined
                  ? `${data.submission.activityResult.wpm} ${actT('typingWpm')}`
                  : `${data.submission.activityResult.score} ${actT('score')}`
              }}
            </strong>
            · {{ formatPercent(data.submission.activityResult.accuracy, locale) }} ·
            {{ data.submission.activityResult.errors }} {{ t('education.errors') }}
          </p>
          <p
            v-if="data.submission.activityResult?.passed === false"
            class="app-feedback-error"
            role="status"
          >
            {{ t('education.activityTargetNotReached') }}
          </p>
          <p
            v-else-if="!data.submission.activityResult"
            class="app-secondary-text"
          >
            {{ t('education.homeworkActivityMissing') }}
          </p>
        </template>
        <template v-else>
          <AppInput
            id="student-homework-text"
            v-model="text"
            :label="t('education.homeworkText')"
            multiline
            :rows="9"
            maxlength="20000"
            :disabled="!editable || busy || uncertain"
            @update:model-value="saved = false"
          />
          <HomeworkFiles
            :organization-id="org()"
            :assignment-id="id"
            :files="data.submission.files"
            :editable="editable"
            :disabled="dirty || busy || uncertain"
            student
            :title="t('education.homeworkAttachments')"
            @changed="refresh"
          />
          <p
            v-if="dirty"
            class="app-secondary-text"
            role="status"
          >
            {{ t('education.homeworkUnsaved') }}
          </p>
        </template>
        <p
          v-if="saved"
          role="status"
        >
          {{ t('education.homeworkSaved') }}
        </p>
        <p
          v-if="!editable"
          class="app-secondary-text"
        >
          {{ t('education.homeworkLocked') }}
        </p>
        <p
          v-if="editable"
          class="app-secondary-text"
        >
          {{ t('education.homeworkSubmitHint') }}
        </p>
        <div
          v-if="editable"
          class="app-inline-actions"
        >
          <AppButton
            v-if="!activity"
            variant="secondary"
            :loading="busy"
            :disabled="uncertain"
            @click="save"
          >
            {{ t('education.homeworkSaveDraft') }}
          </AppButton>
          <AppButton
            :disabled="!canSubmit || busy || uncertain"
            @click="confirm = true"
          >
            {{ t('education.homeworkSubmit') }}
          </AppButton>
        </div>
      </AppPageSection>
      <HomeworkAnswerHistory
        :timezone="studentSession.timezone"
        :submission="data.submission"
        :organization-id="org()"
        :assignment-id="id"
      />
    </template>
    <p
      v-if="actionError"
      class="app-feedback-error"
      role="alert"
    >
      {{ issue(actionError) }}
    </p>
    <p
      v-if="uncertain"
      role="alert"
    >
      {{ t('education.homeworkUncertain') }}
    </p>
    <AppButton
      icon="restart"
      :label="t('education.homeworkReload')"
      v-if="actionError || uncertain"
      variant="secondary"
      @click="reconcile"
    />
    <AppConfirmDialog
      v-model="confirm"
      :title="t('education.homeworkSubmit')"
      :description="t('education.homeworkSubmitConfirm')"
      :confirm-label="t('education.homeworkSubmit')"
      :busy="busy"
      @confirm="submit"
    />
  </AppPage>
</template>
