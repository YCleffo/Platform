<script setup lang="ts">
import { onMounted, watch } from 'vue';
import { useEducationI18n } from '@/modules/education/i18n';
import QuestionBankDrawer from '@/modules/education/assessment/QuestionBankDrawer.vue';
import type { ActivityItem } from './activityApi';
import { useAssessmentEditorModel } from './composables/useAssessmentEditorModel';
import { useAssessmentQuestions } from './composables/useAssessmentQuestions';
import { useAssessmentPersistence } from './composables/useAssessmentPersistence';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AssessmentEditorHeader from './components/AssessmentEditorHeader.vue';
import AssessmentPublishBanner from './components/AssessmentPublishBanner.vue';
import AssessmentVersionPanel from './components/AssessmentVersionPanel.vue';
import AssessmentMetadataForm from './components/AssessmentMetadataForm.vue';
import AssessmentSettingsPanel from './components/AssessmentSettingsPanel.vue';
import AssessmentQuestionList from './components/AssessmentQuestionList.vue';
import AssessmentPreviewPane from './components/AssessmentPreviewPane.vue';

const props = withDefaults(
  defineProps<{
    assessmentId?: string;
    organizationId: string;
    showBackButton?: boolean;
    headingLevel?: 1 | 2;
  }>(),
  {
    assessmentId: undefined,
    showBackButton: true,
    headingLevel: 1,
  },
);

const emit = defineEmits<{
  saved: [item: ActivityItem];
  published: [item: ActivityItem];
  duplicated: [id: string];
  cancel: [];
}>();

const { t } = useEducationI18n();

const model = useAssessmentEditorModel({ assessmentId: props.assessmentId });
const questionActions = useAssessmentQuestions(model.questions, model.isReadOnly);
const persistence = useAssessmentPersistence({
  organizationId: props.organizationId,
  model,
  questionActions,
  emit,
  t,
});
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(model.isDirty);

const {
  currentId,
  title,
  description,
  instructions,
  status,
  versionNumber,
  openPractice,
  passingScorePercent,
  timeLimitMinutes,
  maxAttempts,
  shuffleQuestions,
  shuffleOptions,
  revealAnswersPolicy,
  gradingPolicy,
  questions,
  loading,
  editingNewVersion,
  isPublishedLocked,
  isReadOnly,
  isDirty,
  totalPoints,
} = model;

const {
  saving,
  publishing,
  previewMode,
  showBankDrawer,
  showVersions,
  versions,
  toastMessage,
  errorMessage,
  loadAssessment,
  saveDraft,
  publishTest,
  duplicateAsDraft,
  toggleVersionHistory,
  previewExercise,
  importFromBank,
  saveToBank,
} = persistence;

watch(
  () => props.assessmentId,
  (newId) => {
    if (newId !== currentId.value) {
      currentId.value = newId;
      void loadAssessment();
    }
  },
);

onMounted(() => {
  void loadAssessment();
});
</script>

<template>
  <div class="edu-assessment-editor">
    <AssessmentEditorHeader
      :heading-level="props.headingLevel"
      :current-id="currentId"
      :status="status"
      :version-number="versionNumber"
      :is-dirty="isDirty"
      :is-read-only="isReadOnly"
      :is-published-locked="isPublishedLocked"
      :preview-mode="previewMode"
      :saving="saving"
      :publishing="publishing"
      :loading="loading"
      :editing-new-version="editingNewVersion"
      :show-back-button="props.showBackButton"
      @back="emit('cancel')"
      @toggle-preview="previewMode = !previewMode"
      @toggle-versions="toggleVersionHistory"
      @save-draft="saveDraft"
      @publish="publishTest"
    />

    <div
      v-if="toastMessage"
      class="edu-notice edu-notice--success"
      role="status"
    >
      {{ toastMessage }}
    </div>
    <div
      v-if="errorMessage"
      class="edu-notice edu-notice--error"
      role="alert"
    >
      {{ errorMessage }}
    </div>

    <AssessmentPublishBanner
      v-if="status === 'PUBLISHED'"
      :editing-new-version="editingNewVersion"
      :saving="saving"
      :publishing="publishing"
      @duplicate="duplicateAsDraft"
      @edit-new-version="editingNewVersion = true"
    />

    <AssessmentVersionPanel
      v-if="showVersions"
      :versions="versions"
      @close="showVersions = false"
    />

    <div
      v-if="loading"
      class="edu-loading-state"
    >
      {{ t('education.loadingLabel') }}
    </div>

    <AssessmentPreviewPane
      v-else-if="previewMode"
      :title="title"
      :description="description"
      :instructions="instructions"
      :exercise="previewExercise"
    />

    <div
      v-else
      class="edu-editor-layout"
    >
      <div class="edu-editor-main">
        <AssessmentMetadataForm
          v-model:title="title"
          v-model:description="description"
          v-model:instructions="instructions"
          :is-read-only="isReadOnly"
        />

        <AssessmentQuestionList
          :questions="questions"
          :is-read-only="isReadOnly"
          :total-points="totalPoints"
          :actions="questionActions"
          :on-save-to-bank="saveToBank"
          @open-bank="showBankDrawer = true"
        />
      </div>

      <aside class="edu-editor-sidebar">
        <AssessmentSettingsPanel
          v-model:passing-score-percent="passingScorePercent"
          v-model:time-limit-minutes="timeLimitMinutes"
          v-model:max-attempts="maxAttempts"
          v-model:grading-policy="gradingPolicy"
          v-model:reveal-answers-policy="revealAnswersPolicy"
          v-model:shuffle-questions="shuffleQuestions"
          v-model:shuffle-options="shuffleOptions"
          v-model:open-practice="openPractice"
          :is-read-only="isReadOnly"
        />
      </aside>
    </div>

    <QuestionBankDrawer
      :open="showBankDrawer"
      :organization-id="props.organizationId"
      @close="showBankDrawer = false"
      @select="importFromBank"
    />
  </div>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    @discard="confirmDiscard"
  />
</template>

<style scoped>
.edu-assessment-editor {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  color: var(--text-1);
}

.edu-editor-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: var(--space-16);
  align-items: start;
}

.edu-editor-main {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.edu-notice {
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
}

.edu-notice--success {
  background: var(--success-soft);
  border-color: var(--success);
}

.edu-notice--error {
  background: var(--danger-soft);
  border-color: var(--danger);
}

@media (max-width: 900px) {
  .edu-editor-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
