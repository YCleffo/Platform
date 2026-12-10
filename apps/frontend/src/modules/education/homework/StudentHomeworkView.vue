<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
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
import { useEducationError } from '../resources';
import { studentSession } from '../student/session';
import EducationState from '../EducationState.vue';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import StudentAssessmentRunner from '../assessment/StudentAssessmentRunner.vue';
import { homeworkApi } from './api';
import { useHomeworkMutation, useHomeworkResource } from './resources';
const route = useRoute(),
  { t, locale } = useEducationI18n(),
  issue = useEducationError();
const id = computed(() => String(route.params.id ?? '')),
  org = () => studentSession.organizationId;
const { data, loading, error, refresh } = useHomeworkResource(
  org,
  (organization, signal) => homeworkApi.studentDetail(organization, id.value, signal),
  [id],
);
const { busy, error: actionError, uncertain, run } = useHomeworkMutation(org, () => id.value);
const text = ref(''),
  saved = ref(false),
  confirm = ref(false);
const submitKeys = new Map<string, string>();
const showAssessmentModal = ref(false);
watch(data, (value) => {
  if (value) text.value = value.submission.text;
});
watch(
  [id, org],
  () => {
    text.value = '';
    saved.value = false;
    confirm.value = false;
    showAssessmentModal.value = false;
    submitKeys.clear();
  },
  { flush: 'sync' },
);
const activity = computed(
  () => data.value && ['typing', 'activity'].includes(data.value.assignment.type),
);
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
function date(value: string): string {
  return new Intl.DateTimeFormat(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: studentSession.timezone,
  }).format(new Date(value));
}

async function onAssessmentComplete(result: ActivityFinishedResult): Promise<void> {
  if (result.state === 'PENDING_REVIEW') return;
  const organization = org();
  const homework = id.value;
  await run(
    () => homeworkApi.attachActivity(organization, homework, result.attemptId),
    (answer) => {
      data.value = answer;
      showAssessmentModal.value = false;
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
        :heading-level="2"
        :back-to="'/student/homework'"
      />
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <AppPageSection>
        <div class="edu-form-actions">
          <EducationStatusBadge :status="data.submission.state">
            {{ t(`education.homework${data.submission.state}`) }}
          </EducationStatusBadge>
          <span>{{ t(`education.homework${data.assignment.status}`) }}</span>
        </div>
        <p class="edu-homework-prose">{{ data.assignment.description }}</p>
        <h2>{{ t('education.homeworkInstructions') }}</h2>
        <p class="edu-homework-prose">{{ data.assignment.instructions }}</p>
        <p>
          {{ t('education.homeworkDue') }}:
          {{ data.assignment.dueAt ? date(data.assignment.dueAt) : t('education.homeworkNoDue') }}
          <strong
            v-if="overdue"
            class="edu-error"
          >
            · {{ t('education.homeworkOverdue') }}
          </strong>
          <span v-if="data.assignment.allowLate">· {{ t('education.homeworkLateAllowed') }}</span>
        </p>
        <RouterLink
          v-if="data.assignment.lessonId"
          :to="`/student/diary/${data.assignment.lessonId}`"
          class="edu-link"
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
          <p>
            {{
              data.assignment.activityCode === 'platform-logic'
                ? 'Platform Logic'
                : data.assignment.activityCode === 'platform-assessment'
                  ? 'Platform Assessment'
                  : 'Platform Typing'
            }}
          </p>
          <template v-if="data.assignment.activityCode === 'platform-assessment'">
            <div class="edu-homework-assessment-box">
              <AppButton
                v-if="
                  !showAssessmentModal &&
                  editable &&
                  data.recipient.activityAssignmentId &&
                  data.assignment.activityConfig.assessmentId
                "
                type="button"
                @click="showAssessmentModal = true"
                variant="primary"
              >
                {{ t('education.takeAssessment') }}
              </AppButton>
              <StudentAssessmentRunner
                v-if="showAssessmentModal"
                :assessment-id="data.assignment.activityConfig?.assessmentId"
                :assignment-id="data.recipient.activityAssignmentId ?? undefined"
                show-close
                @finished="onAssessmentComplete"
                @close="showAssessmentModal = false"
              />
            </div>
          </template>
          <template v-else>
            <p>
              {{
                data.assignment.activityConfig.timeLimitSeconds
                  ? `${data.assignment.activityConfig.timeLimitSeconds} ${t('education.seconds')}`
                  : `${data.assignment.activityConfig.rounds ?? 5} ${t('education.logicRounds')}`
              }}
              · {{ data.assignment.activityConfig.language.toUpperCase() }} ·
              {{ t('education.homeworkMaxAttempts') }}: {{ data.assignment.maxAttempts }} ·
              {{
                t(
                  `education.homework${data.assignment.attemptPolicy[0]!.toUpperCase()}${data.assignment.attemptPolicy.slice(1)}`,
                )
              }}
            </p>
            <AppButton
              v-if="editable"
              :to="{
                path:
                  data.assignment.activityCode === 'platform-logic'
                    ? '/student/logic/platform-logic'
                    : '/student/typing/platform-typing',
                query: { homework: id },
              }"
              variant="primary"
            >
              {{ t('education.homeworkRunActivity') }}
            </AppButton>
          </template>
          <p v-if="data.submission.activityResult">
            <strong>
              {{ t('education.homeworkActivityResult') }}:
              {{
                data.submission.activityResult.wpm !== undefined
                  ? `${data.submission.activityResult.wpm} ${t('education.wpm')}`
                  : `${data.submission.activityResult.score} ${t('education.score')}`
              }}
            </strong>
            · {{ data.submission.activityResult.accuracy }}% ·
            {{ data.submission.activityResult.errors }} {{ t('education.errors') }}
          </p>
          <p
            v-if="data.submission.activityResult?.passed === false"
            class="edu-error"
            role="status"
          >
            {{ t('education.activityTargetNotReached') }}
          </p>
          <p
            v-else-if="!data.submission.activityResult"
            class="edu-subtle"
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
            class="edu-subtle"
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
          class="edu-subtle"
        >
          {{ t('education.homeworkLocked') }}
        </p>
        <p
          v-if="editable"
          class="edu-subtle"
        >
          {{ t('education.homeworkSubmitHint') }}
        </p>
        <div
          v-if="editable"
          class="edu-form-actions"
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
        :submission="data.submission"
        :organization-id="org()"
        :assignment-id="id"
      />
    </template>
    <p
      v-if="actionError"
      class="edu-error"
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
