<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { actT } from '@/modules/activity/activityI18n';
import { resultStatusKey } from '../journal';
import { formatPercent } from '@/shared/formatting/number';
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
import HomeworkAnswerHistory from './HomeworkAnswerHistory.vue';
import { homeworkApi } from './api';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const workspace = useEducationWorkspace(),
  route = useRoute(),
  { t, locale } = useEducationI18n(),
  { issue, actionFailure } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
const { data, loading, error, refresh } = useOrganizationResource(
  () => workspace.organizationId,
  (org, signal) => homeworkApi.answer(org, id.value, signal),
  [id],
);
const {
  busy,
  error: actionError,
  uncertain,
  run,
} = useOrganizationMutation(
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
watch(
  [id, () => workspace.revision],
  () => {
    comment.value = '';
    resultStatus.value = '';
    localError.value = '';
    confirm.value = false;
    keys.clear();
  },
  { flush: 'sync' },
);
function propose(value: 'accepted' | 'returned'): void {
  if (!reviewable.value || busy.value || uncertain.value) return;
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
      resultStatus.value = '';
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
    if (!reviewable.value) confirm.value = false;
  }
}
</script>
<template>
  <AppEntityPage
    :title="t('education.homeworkReview')"
    :back-to="data ? `/homework/${data.assignment.id}` : '/homework'"
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="refresh"
  >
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
      {{ personLabel(data.recipient.name) }}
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
        <p v-if="data.submission.activityResult">
          <strong>
            {{ t('education.homeworkActivityResult') }}: {{ data.submission.activityResult.wpm }}
            {{ actT('typingWpm') }}
          </strong>
          · {{ formatPercent(data.submission.activityResult.accuracy, locale) }} ·
          {{ data.submission.activityResult.errors }} {{ t('education.errors') }}
        </p>
      </AppPageSection>
      <AppPageSection v-if="reviewable">
        <AppFormPage
          :unsaved="!!(comment || resultStatus)"
          guard-unsaved
          width="full"
          :submitting="busy"
          :submit-disabled="uncertain"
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
            :disabled="busy || uncertain"
          />
          <template #actions>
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
      :confirm-disabled="uncertain || !reviewable"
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
