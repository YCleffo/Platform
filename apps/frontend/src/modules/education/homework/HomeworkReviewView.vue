<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { useEducationError } from '../resources';
import EducationState from '../EducationState.vue';
import HomeworkFiles from './HomeworkFiles.vue';
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import { homeworkApi } from './api';
import { useHomeworkMutation, useHomeworkResource } from './resources';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const workspace = useEducationWorkspace(),
  route = useRoute(),
  { t } = useEducationI18n(),
  issue = useEducationError();
const id = computed(() => String(route.params.id ?? ''));
const { data, loading, error, refresh } = useHomeworkResource(
  () => workspace.organizationId,
  (org, signal) => homeworkApi.answer(org, id.value, signal),
  [id],
);
const {
  busy,
  error: actionError,
  uncertain,
  run,
} = useHomeworkMutation(
  () => workspace.organizationId,
  () => id.value,
);
const comment = ref(''),
  resultStatus = ref(''),
  localError = ref(''),
  confirm = ref(false),
  decision = ref<'accepted' | 'returned'>('accepted');
const keys = new Map<string, string>();
const reviewable = computed(
  () => data.value && ['SUBMITTED', 'RESUBMITTED'].includes(data.value.submission.state),
);
watch(id, () => {
  comment.value = '';
  resultStatus.value = '';
  localError.value = '';
  confirm.value = false;
  keys.clear();
});
function propose(value: 'accepted' | 'returned'): void {
  localError.value = '';
  if (value === 'returned' && !comment.value.trim()) {
    localError.value = t('education.homeworkReturnComment');
    return;
  }
  decision.value = value;
  confirm.value = true;
}
async function review(): Promise<void> {
  if (!data.value || !reviewable.value) return;
  const version = data.value.submission.version,
    key = `${id.value}:${version}:${decision.value}`;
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
    async () => {
      confirm.value = false;
      comment.value = '';
      await refresh();
      void workspace.refreshHeader();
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
        :title="t('education.homeworkReview')"
        :back-to="data ? `/homework/${data.assignment.id}` : '/homework'"
      />
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="data">
      <AppPageSection :title="data.assignment.title">
        <p>{{ data.recipient.name }} · {{ t(`education.homework${data.submission.state}`) }}</p>
        <p class="edu-homework-prose">{{ data.assignment.instructions }}</p>
        <h3>{{ t('education.homeworkAnswer') }}</h3>
        <p class="edu-homework-prose">
          {{ data.submission.currentVersion?.text || t('education.homeworkNoAnswer') }}
        </p>
        <p
          v-if="data.submission.currentVersion?.late"
          class="edu-error"
        >
          {{ t('education.homeworkLate') }}
        </p>
        <HomeworkFiles
          :organization-id="workspace.organizationId"
          :assignment-id="data.assignment.id"
          :files="data.submission.currentVersion?.files ?? []"
          :title="t('education.homeworkAttachments')"
        />
        <p v-if="data.submission.activityResult">
          <strong>
            {{ t('education.homeworkActivityResult') }}: {{ data.submission.activityResult.wpm }}
            {{ t('education.wpm') }}
          </strong>
          · {{ data.submission.activityResult.accuracy }}% ·
          {{ data.submission.activityResult.errors }} {{ t('education.errors') }}
        </p>
      </AppPageSection>
      <AppPageSection v-if="reviewable">
        <form
          class="edu-form"
          @submit.prevent="propose('accepted')"
        >
          <AppInput
            id="homework-review-comment"
            v-model="comment"
            :label="t('education.homeworkReviewComment')"
            multiline
            :rows="5"
            maxlength="5000"
            :disabled="busy || uncertain"
          />
          <AppDropdown
            id="homework-review-result"
            v-model="resultStatus"
            :label="t('education.results')"
            clearable
            :options="
              (['mastered', 'developing', 'needs_support'] as const).map((value) => ({
                value,
                label: t(`education.${value === 'needs_support' ? 'needsSupport' : value}`),
              }))
            "
            :disabled="busy || uncertain"
          />
          <p
            v-if="localError"
            class="edu-error"
            role="alert"
          >
            {{ localError }}
          </p>
          <div class="edu-form-actions">
            <AppButton
              leading-icon="check"
              type="submit"
              :disabled="busy || uncertain"
            >
              {{ t('education.homeworkAccept') }}
            </AppButton>
            <AppButton
              variant="secondary"
              :disabled="busy || uncertain"
              @click="propose('returned')"
            >
              {{ t('education.homeworkReturn') }}
            </AppButton>
          </div>
        </form>
      </AppPageSection>
      <HomeworkAnswerHistory
        :submission="data.submission"
        :organization-id="workspace.organizationId"
        :assignment-id="data.assignment.id"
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
      <AppButton
        icon="restart"
        :label="t('education.homeworkReload')"
        variant="secondary"
        @click="reconcile"
      />
    </p>
    <AppConfirmDialog
      v-model="confirm"
      :title="t(decision === 'accepted' ? 'education.homeworkAccept' : 'education.homeworkReturn')"
      :confirm-label="
        t(decision === 'accepted' ? 'education.homeworkAccept' : 'education.homeworkReturn')
      "
      :busy="busy"
      @confirm="review"
    />
  </AppPage>
</template>
