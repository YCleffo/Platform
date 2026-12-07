<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '@/modules/education/i18n';
import type { AssessmentStatus } from '../composables/useAssessmentEditorModel';

defineProps<{
  currentId?: string;
  status: AssessmentStatus;
  versionNumber: number;
  isDirty: boolean;
  isReadOnly: boolean;
  isPublishedLocked: boolean;
  previewMode: boolean;
  saving: boolean;
  publishing: boolean;
  loading: boolean;
  editingNewVersion: boolean;
  showBackButton: boolean;
}>();

const emit = defineEmits<{
  back: [];
  togglePreview: [];
  toggleVersions: [];
  saveDraft: [];
  publish: [];
}>();

const { t } = useEducationI18n();
</script>

<template>
  <header class="edu-editor-bar">
    <div class="edu-editor-bar__left">
      <AppButton
        v-if="showBackButton"
        type="button"
        @click="emit('back')"
        variant="secondary"
        size="s"
      >
        <AppIcon
          name="arrow-left"
          :size="16"
        />
        {{ t('education.backToList') }}
      </AppButton>
      <div class="edu-editor-bar__title-wrap">
        <h1 class="edu-editor-bar__title">
          {{ currentId ? t('education.editAssessment') : t('education.createAssessment') }}
        </h1>
        <div class="edu-editor-bar__badges">
          <AppBadge
            :variant="status === 'PUBLISHED' ? 'success' : 'neutral'"
            size="s"
          >
            {{ t(`education.status${status}`) }} · v{{ versionNumber }}
          </AppBadge>
          <AppBadge
            v-if="isDirty"
            variant="neutral"
            size="s"
          >
            {{ t('education.unsavedChangesBadge') }}
          </AppBadge>
        </div>
      </div>
    </div>

    <div class="edu-editor-bar__actions">
      <AppButton
        type="button"
        @click="emit('togglePreview')"
        variant="secondary"
        size="s"
      >
        {{ previewMode ? t('education.exitPreview') : t('education.assessmentPreview') }}
      </AppButton>
      <AppButton
        v-if="currentId"
        type="button"
        @click="emit('toggleVersions')"
        variant="secondary"
        size="s"
      >
        {{ t('education.versionHistory') }}
      </AppButton>
      <AppButton
        v-if="!isReadOnly && status !== 'PUBLISHED'"
        type="button"
        :disabled="saving || publishing || loading"
        @click="emit('saveDraft')"
        variant="secondary"
      >
        {{ saving ? t('education.savingLabel') : t('education.saveDraft') }}
      </AppButton>
      <AppButton
        v-if="!isPublishedLocked"
        type="button"
        :disabled="saving || publishing || loading"
        @click="emit('publish')"
        variant="primary"
      >
        {{
          publishing
            ? t('education.publishingLabel')
            : editingNewVersion
              ? t('education.publishNewVersion')
              : t('education.publishAssessment')
        }}
      </AppButton>
    </div>
  </header>
</template>

<style scoped>
.edu-editor-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12) var(--space-16);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-l);
}

.edu-editor-bar__left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
}

.edu-editor-bar__title {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  margin: 0;
}

.edu-editor-bar__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-4);
}

.edu-editor-bar__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
