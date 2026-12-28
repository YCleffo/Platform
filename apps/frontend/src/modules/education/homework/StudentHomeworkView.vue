<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { educationStatusVariant } from '../status';
import { actT } from '@/modules/activity/activityI18n';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { ActivityFinishedResult } from '@/modules/activity/activityApi';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import { useStudentActivityCatalog } from '../activityCatalog';
import { homeworkActivityCode } from '../activityTypes';
import { studentRunnerContext, studentSession } from '../student/session';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkAttemptResult from './HomeworkAttemptResult.vue';
import HomeworkAssignmentDetails from './HomeworkAssignmentDetails.vue';
import HomeworkActivitySummary from './HomeworkActivitySummary.vue';
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import { homeworkApi } from './api';
import { useHomeworkAnswer } from './useHomeworkAnswer';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import { ApiError } from '@/shared/api/errors';
const route = useRoute(),
  { t } = useEducationI18n(),
  { issue } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? '')),
  org = () => studentSession.organizationId;
const catalog = useStudentActivityCatalog();
const {
  data,
  loading,
  error,
  busy,
  actionError,
  uncertain,
  run,
  blocked,
  confirm,
  reconcile,
  identity,
} = useHomeworkAnswer(id, org, () => studentSession.personId, homeworkApi.studentDetail);
const text = ref('');
const saved = ref(false);
const conflict = ref(false);
let pendingSave: string | undefined;
const submitKeys = new Map<string, string>();
const runningActivity = ref(false);
function useSavedText() {
  text.value = data.value?.submission.text ?? '';
  conflict.value = false;
  saved.value = false;
  pendingSave = undefined;
}
watch(
  data,
  (value, previous) => {
    if (!value) {
      useSavedText();
      return;
    }
    const server = value.submission;
    const accepted =
      pendingSave !== undefined && pendingSave === text.value && server.text === pendingSave.trim();
    const localChanges = previous && text.value !== previous.submission.text;
    if (accepted || !localChanges || text.value === server.text) {
      if (text.value !== server.text || conflict.value) useSavedText();
      if (accepted) saved.value = true;
    } else if (
      server.version !== previous.submission.version ||
      value.assignment.status !== previous.assignment.status
    ) {
      conflict.value = true;
    }
    pendingSave = undefined;
  },
  { flush: 'sync' },
);
watch(
  identity,
  () => {
    useSavedText();
    confirm.value = false;
    runningActivity.value = false;
    submitKeys.clear();
  },
  { flush: 'sync' },
);
const activity = computed(
  () => data.value && ['typing', 'activity'].includes(data.value.assignment.type),
);
const activityCode = computed(() =>
  data.value ? homeworkActivityCode(data.value.assignment) : null,
);
const activityAvailable = computed(() => !activity.value || catalog.has(activityCode.value ?? ''));
watch(activityAvailable, (available) => {
  if (!available) {
    runningActivity.value = false;
    confirm.value = false;
  }
});
watch(catalog.changes, (change) => {
  if (activity.value && change && (!change.code || change.code === activityCode.value)) {
    void reconcile();
  }
});
const trainerPath = computed(() => {
  if (activityCode.value === 'platform-logic') return '/student/logic/platform-logic';
  if (activityCode.value === 'platform-typing') {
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
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(dirty);
watch(dirty, (dirty) => {
  if (!dirty) conflict.value = false;
});
const overdue = computed(
  () =>
    !!data.value?.assignment.dueAt &&
    Date.parse(data.value.assignment.dueAt) < Date.parse(data.value.now),
);
const canSubmit = computed(
  () =>
    editable.value &&
    activityAvailable.value &&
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
  if (!activityAvailable.value || result.state === 'PENDING_REVIEW') return;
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
  if (!data.value || !editable.value || blocked.value || conflict.value) return;
  const version = data.value.submission.version;
  pendingSave = text.value;
  await run(
    () => homeworkApi.draft(org(), id.value, version, text.value),
    (result) => {
      data.value = result;
      useSavedText();
      saved.value = true;
    },
  );
}
async function submit(): Promise<void> {
  if (!data.value || !canSubmit.value || blocked.value) return;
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
watch(actionError, (failure) => {
  if (failure) confirm.value = false;
  if (failure instanceof ApiError && failure.status === 409) void reconcile();
});
</script>
<template>
  <AppEntityPage
    class="edu-page-title"
    :title="data?.assignment.title ?? t('education.myHomework')"
    back-to="/student/homework"
    :back-label="t('education.myHomework')"
    :loading="loading && !data"
    :error="error && !data ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="reconcile"
  >
    <template
      #actions
      v-if="data"
    >
      <AppButton
        icon="restart"
        :label="t('education.homeworkReload')"
        variant="secondary"
        :disabled="busy || loading"
        @click="reconcile"
      />
    </template>
    <p
      v-if="error && data"
      role="alert"
      class="app-feedback-error"
    >
      {{ issue(error) }}
    </p>
    <template
      v-if="data"
      #status
    >
      <AppBadge
        size="s"
        :variant="educationStatusVariant(data.submission.state)"
      >
        {{ t(`education.homework${data.submission.state}`) }}
      </AppBadge>
      <AppBadge
        size="s"
        :variant="educationStatusVariant(data.assignment.status)"
      >
        {{ t(`education.homework${data.assignment.status}`) }}
      </AppBadge>
    </template>
    <template v-if="data">
      <HomeworkAssignmentDetails
        :assignment="data.assignment"
        :timezone="studentSession.timezone"
        :overdue="overdue"
        :lesson-to="
          data.assignment.lessonId ? `/student/diary/${data.assignment.lessonId}` : undefined
        "
      >
        <HomeworkFiles
          :organization-id="org()"
          :assignment-id="id"
          :files="data.assignment.files ?? []"
          :title="t('education.homeworkMaterials')"
        />
      </HomeworkAssignmentDetails>
      <AppPageSection :title="t('education.homeworkAnswer')">
        <template v-if="activity">
          <HomeworkActivitySummary :assignment="data.assignment" />
          <AppContentState
            v-if="!activityAvailable"
            :loading="catalog.loading.value"
            :error="catalog.error.value ? issue(catalog.error.value) : null"
            :empty="
              !catalog.loading.value && !catalog.error.value ? actT('activityUnavailable') : null
            "
            compact
            retry
            @retry="catalog.refresh"
          />
          <AppButton
            v-else-if="editable && trainerPath"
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
          <HomeworkAttemptResult
            v-if="activityAvailable && data.submission.activityResult"
            :result="data.submission.activityResult"
          />
          <p
            v-if="activityAvailable && data.submission.activityResult?.passed === false"
            class="app-feedback-error"
            role="status"
          >
            {{ t('education.activityTargetNotReached') }}
          </p>
          <p
            v-else-if="activityAvailable && !data.submission.activityResult"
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
            :disabled="busy"
            :readonly="!editable || uncertain"
            @update:model-value="saved = false"
          />
          <HomeworkFiles
            :organization-id="org()"
            :assignment-id="id"
            :files="data.submission.files"
            :editable="editable"
            :disabled="dirty || blocked"
            student
            :title="t('education.homeworkAttachments')"
            @changed="reconcile"
          />
          <p
            v-if="dirty"
            class="app-secondary-text"
            role="status"
          >
            {{ t('education.homeworkUnsaved') }}
          </p>
          <div
            v-if="conflict"
            role="alert"
            class="app-notice app-notice--warning"
          >
            <p>{{ t('education.homeworkConflict') }}</p>
            <strong>{{ t('education.homeworkServerText') }}</strong>
            <p class="app-multiline">
              {{ data.submission.text || t('education.homeworkNoAnswer') }}
            </p>
            <AppButton
              v-if="editable"
              variant="secondary"
              :disabled="blocked"
              @click="conflict = false"
            >
              {{ t('education.homeworkKeepMine') }}
            </AppButton>
          </div>
          <AppButton
            v-if="dirty && !uncertain"
            variant="secondary"
            :disabled="busy || loading"
            @click="useSavedText"
          >
            {{ t('education.homeworkUseSaved') }}
          </AppButton>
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
          v-if="editable && activityAvailable"
          class="app-secondary-text"
        >
          {{ t('education.homeworkSubmitHint') }}
        </p>
        <div
          v-if="editable && activityAvailable"
          class="app-inline-actions"
        >
          <AppButton
            v-if="!activity"
            variant="secondary"
            :loading="busy"
            :disabled="blocked || conflict"
            @click="save"
          >
            {{ t('education.homeworkSaveDraft') }}
          </AppButton>
          <AppButton
            :disabled="!canSubmit || blocked"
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
    <template #overlays>
      <AppConfirmDialog
        v-model="confirm"
        :title="t('education.homeworkSubmit')"
        :description="t('education.homeworkSubmitConfirm')"
        :confirm-label="t('education.homeworkSubmit')"
        :busy="busy"
        :confirm-disabled="blocked || !canSubmit"
        @confirm="submit"
      />
      <AppUnsavedChangesDialog
        v-model="discardOpen"
        @discard="confirmDiscard"
      />
    </template>
  </AppEntityPage>
</template>
