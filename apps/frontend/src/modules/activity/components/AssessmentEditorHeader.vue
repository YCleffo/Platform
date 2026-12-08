<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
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
  headingLevel: 1 | 2;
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
  <AppPageHeader
    class="edu-editor-bar"
    :title="currentId ? t('education.editAssessment') : t('education.createAssessment')"
    :heading-level="headingLevel"
    size="m"
  >
    <template #status>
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
    </template>

    <template #actions>
      <div class="edu-editor-bar__actions">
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
    </template>
  </AppPageHeader>
</template>

<style scoped>
.edu-editor-bar__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
