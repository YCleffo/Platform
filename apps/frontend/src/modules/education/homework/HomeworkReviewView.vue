<script setup lang="ts">
import { ApiError } from '@/shared/api/errors';
import { directoryPersonLabel } from '@/shared/formatting/person';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { resultStatusKey } from '../journal';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkAttemptResult from './HomeworkAttemptResult.vue';
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import { homeworkApi } from './api';
import { useHomeworkAnswer } from './useHomeworkAnswer';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const workspace = useEducationWorkspace(),
  route = useRoute(),
  { t } = useEducationI18n(),
  { issue, actionFailure } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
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
  revalidate,
  identity,
} = useHomeworkAnswer(
  id,
  () => workspace.organizationId,
  () => workspace.context?.personId,
  homeworkApi.answer,
);
const recipientName = computed(() =>
  directoryPersonLabel(
    { id: data.value?.recipient.studentId, displayName: data.value?.recipient.name },
    true,
  ),
);
const staleReview = ref(false);
const comment = ref(''),
  resultStatus = ref(''),
  localError = ref(''),
  decision = ref<'accepted' | 'returned'>('accepted');
const keys = new Map<string, string>();
const reviewable = computed(
  () => data.value && ['SUBMITTED', 'RESUBMITTED'].includes(data.value.submission.state),
);
const dirty = computed(() => !!(comment.value || resultStatus.value));
function resetFeedback() {
  comment.value = '';
  resultStatus.value = '';
  localError.value = '';
  confirm.value = false;
  staleReview.value = false;
  keys.clear();
}
watch([identity, () => workspace.revision], resetFeedback, { flush: 'sync' });
watch(
  data,
  (value, previous) => {
    if (!value) resetFeedback();
    else if (
      dirty.value &&
      previous &&
      (value.submission.version !== previous.submission.version ||
        value.submission.state !== previous.submission.state)
    )
      staleReview.value = true;
  },
  { flush: 'sync' },
);
watch(actionError, (failure) => {
  if (failure instanceof ApiError && failure.status === 409) void reconcile();
});
function propose(value: 'accepted' | 'returned'): void {
  if (!reviewable.value || blocked.value || staleReview.value) return;
  localError.value = '';
  if (value === 'returned' && !comment.value.trim()) {
    localError.value = t('education.homeworkReturnComment');
    return;
  }
  decision.value = value;
  confirm.value = true;
}
async function review(): Promise<void> {
  if (!data.value || !reviewable.value || blocked.value || staleReview.value || !confirm.value)
    return;
  const version = data.value.submission.version,
    key = JSON.stringify([
      id.value,
      version,
      decision.value,
      comment.value.trim(),
      resultStatus.value,
    ]);
  if (!keys.has(key)) keys.set(key, crypto.randomUUID());
  await run(
    () =>
      homeworkApi.review(workspace.organizationId, id.value, {
        version,
        idempotencyKey: keys.get(key)!,
        decision: decision.value,
        comment: comment.value.trim(),
        resultStatus: decision.value === 'accepted' ? resultStatus.value || null : null,
      }),
    async (reviewed) => {
      resetFeedback();
      data.value = reviewed;
      await revalidate();
      void workspace.refreshHeader();
    },
  );
}
</script>
<template>
  <AppEntityPage
    :title="t('education.homeworkReview')"
    :back-to="data ? `/homework/${data.assignment.id}` : '/homework'"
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
    </template>
    <template
      v-if="data"
      #meta
    >
      {{ recipientName }}
    </template>
    <template v-if="data">
      <AppPageSection :title="data.assignment.title">
        <p class="app-multiline">{{ data.assignment.instructions }}</p>
        <h3>{{ t('education.homeworkAnswer') }}</h3>
        <p class="app-multiline">
          {{ data.submission.currentVersion?.text || t('education.homeworkNoAnswer') }}
        </p>
        <p
          v-if="data.submission.currentVersion?.late"
          class="app-feedback-error"
        >
          {{ t('education.homeworkLate') }}
        </p>
        <HomeworkFiles
          :organization-id="workspace.organizationId"
          :assignment-id="data.assignment.id"
          :files="data.submission.currentVersion?.files ?? []"
          :title="t('education.homeworkAttachments')"
        />
        <HomeworkAttemptResult
          v-if="data.submission.activityResult"
          :result="data.submission.activityResult"
        />
      </AppPageSection>
      <AppPageSection v-if="reviewable || dirty">
        <div
          v-if="staleReview"
          role="alert"
          class="app-notice app-notice--warning"
        >
          <p>{{ t('education.homeworkStaleReview') }}</p>
          <AppButton
            variant="secondary"
            :disabled="busy"
            @click="resetFeedback"
          >
            {{ t('education.homeworkDiscardFeedback') }}
          </AppButton>
        </div>
        <AppFormPage
          :unsaved="dirty"
          guard-unsaved
          width="full"
          :submitting="busy"
          :submit-disabled="blocked || staleReview"
          @submit="propose('accepted')"
        >
          <AppInput
            id="homework-review-comment"
            v-model="comment"
            :label="t('education.homeworkReviewComment')"
            multiline
            :rows="5"
            maxlength="5000"
            :disabled="busy || uncertain"
            :readonly="staleReview"
            :error="localError || undefined"
            @update:model-value="localError = ''"
          />
          <AppDropdown
            id="homework-review-result"
            v-model="resultStatus"
            :label="t('education.results')"
            show-label
            clearable
            :options="
              (['mastered', 'developing', 'needs_support'] as const).map((value) => ({
                value,
                label: t(`education.${resultStatusKey(value)}`),
              }))
            "
            :disabled="busy || uncertain || staleReview"
          />
          <template #actions>
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="blocked || staleReview"
            >
              {{ t('education.homeworkAccept') }}
            </AppButton>
            <AppButton
              variant="secondary"
              :disabled="blocked || staleReview"
              @click="propose('returned')"
            >
              {{ t('education.homeworkReturn') }}
            </AppButton>
          </template>
        </AppFormPage>
      </AppPageSection>
      <HomeworkAnswerHistory
        :timezone="workspace.header?.timezone ?? 'UTC'"
        :submission="data.submission"
        :organization-id="workspace.organizationId"
        :assignment-id="data.assignment.id"
      />
    </template>
    <AppErrorState
      inline
      v-if="!confirm"
      v-bind="actionFailure(actionError, uncertain)"
      @retry="reconcile"
    />
    <AppConfirmDialog
      v-model="confirm"
      :title="t(decision === 'accepted' ? 'education.homeworkAccept' : 'education.homeworkReturn')"
      :confirm-label="
        t(decision === 'accepted' ? 'education.homeworkAccept' : 'education.homeworkReturn')
      "
      :busy="busy"
      :description="
        data
          ? t('education.homeworkReviewFor', { name: recipientName, title: data.assignment.title })
          : ''
      "
      :confirm-disabled="blocked || !reviewable || staleReview"
      @confirm="review"
    >
      <AppErrorState
        inline
        v-bind="actionFailure(actionError, uncertain)"
        @retry="reconcile"
      />
    </AppConfirmDialog>
  </AppEntityPage>
</template>
