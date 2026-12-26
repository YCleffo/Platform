<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { ref, watch } from 'vue';
import QuestionBankDrawer from './components/QuestionBankDrawer.vue';
import type { ActivityItem } from './activityApi';
import type { AssessmentPluginCode } from './assessmentTypes';
import { actT } from './activityI18n';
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
    initialActivity?: ActivityItem;
    organizationId: string;
    showBackButton?: boolean;
    headingLevel?: 1 | 2;
    pluginCode?: AssessmentPluginCode;
    suspended?: boolean;
  }>(),
  {
    initialActivity: undefined,
    showBackButton: true,
    headingLevel: 1,
    pluginCode: 'platform-assessment',
  },
);

const emit = defineEmits<{
  saved: [item: ActivityItem];
  published: [item: ActivityItem];
  duplicated: [id: string];
  cancel: [];
}>();

const showVersions = ref(false);

const model = useAssessmentEditorModel({
  assessmentId: props.initialActivity?.id,
  pluginCode: props.pluginCode,
});
const questionActions = useAssessmentQuestions(model.questions, model.isReadOnly, model.quiz);
const { quiz } = model;
const persistence = useAssessmentPersistence({
  organizationId: props.organizationId,
  initialActivity: props.initialActivity,
  model,
  questionActions,
  emit,
});
const { discardOpen, confirmDiscard, requestDiscard } = useUnsavedChangesGuard(model.isDirty);
defineExpose({ requestDiscard, busy: persistence.busy });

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
  editingNewVersion,
  isReadOnly,
  isDirty,
  totalPoints,
} = model;

const {
  saving,
  busy,
  publishing,
  previewMode,
  showBankDrawer,
  toastMessage,
  errorMessage,
  invalidQuestionId,
  saveDraft,
  publishTest,
  duplicateAsDraft,
  previewExercise,
  importFromBank,
  saveToBank,
} = persistence;
watch(
  () => props.suspended,
  (suspended) => {
    if (!suspended) return;
    showVersions.value = false;
    showBankDrawer.value = false;
  },
);
</script>

<template>
  <AppPage
    v-if="!props.suspended"
    width="full"
    :embedded="props.headingLevel === 2"
  >
    <template #header>
      <AssessmentEditorHeader
        :quiz="quiz"
        :heading-level="props.headingLevel"
        :current-id="currentId"
        :status="status"
        :version-number="versionNumber"
        :is-dirty="isDirty"
        :is-read-only="isReadOnly"
        :preview-mode="previewMode"
        :saving="saving"
        :publishing="publishing"
        :busy="busy"
        :editing-new-version="editingNewVersion"
        :show-back-button="props.showBackButton"
        @back="emit('cancel')"
        @toggle-preview="previewMode = !previewMode"
        @toggle-versions="showVersions = !showVersions"
        @save-draft="saveDraft"
        @publish="publishTest"
      />
    </template>

    <div
      v-if="toastMessage"
      class="app-notice app-notice--success app-notice--flush"
      role="status"
    >
      {{ toastMessage }}
    </div>
    <AppContentState
      v-if="errorMessage"
      :error="errorMessage"
      compact
    />

    <AssessmentPublishBanner
      v-if="status === 'PUBLISHED'"
      :editing-new-version="editingNewVersion"
      :busy="busy"
      @duplicate="duplicateAsDraft"
      @edit-new-version="editingNewVersion = true"
    />

    <AssessmentVersionPanel
      v-if="showVersions && currentId"
      :organization-id="organizationId"
      :activity-id="currentId"
      @close="showVersions = false"
    />

    <AssessmentPreviewPane
      v-if="previewMode"
      :quiz="quiz"
      :title="title"
      :description="description"
      :instructions="instructions"
      :exercise="previewExercise"
    />

    <div
      v-else
      class="edu-editor-layout"
      :class="{ 'edu-editor-layout--quiz': quiz }"
    >
      <div class="edu-editor-main">
        <AssessmentMetadataForm
          :quiz="quiz"
          v-model:title="title"
          v-model:description="description"
          v-model:instructions="instructions"
          :is-read-only="isReadOnly || busy"
        />

        <AssessmentQuestionList
          :quiz="quiz"
          :invalid-question-id="invalidQuestionId"
          :questions="questions"
          :is-read-only="isReadOnly || busy"
          :total-points="totalPoints"
          :actions="questionActions"
          :on-save-to-bank="saveToBank"
          @open-bank="showBankDrawer = true"
        />
      </div>

      <component
        :is="quiz ? AppDisclosure : 'aside'"
        class="edu-editor-sidebar"
        v-bind="quiz ? { label: actT('quizSettings') } : {}"
      >
        <AssessmentSettingsPanel
          :quiz="quiz"
          v-model:passing-score-percent="passingScorePercent"
          v-model:time-limit-minutes="timeLimitMinutes"
          v-model:max-attempts="maxAttempts"
          v-model:grading-policy="gradingPolicy"
          v-model:reveal-answers-policy="revealAnswersPolicy"
          v-model:shuffle-questions="shuffleQuestions"
          v-model:shuffle-options="shuffleOptions"
          v-model:open-practice="openPractice"
          :is-read-only="isReadOnly || busy"
        />
      </component>
    </div>

    <QuestionBankDrawer
      :question-type="quiz ? 'single_choice' : undefined"
      :open="showBankDrawer"
      :organization-id="props.organizationId"
      @close="showBankDrawer = false"
      @select="importFromBank"
    />
  </AppPage>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    @discard="confirmDiscard"
  />
</template>

<style scoped>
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

.edu-editor-layout--quiz {
  grid-template-columns: minmax(0, 1fr);
}

@media (max-width: 900px) {
  .edu-editor-layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
