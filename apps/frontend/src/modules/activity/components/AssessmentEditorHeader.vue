<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useI18n } from 'vue-i18n';
import { actT, activityStatusLabel } from '@/modules/activity/activityI18n';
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

const { t } = useI18n();
</script>

<template>
  <AppPageHeader
    class="edu-editor-bar"
    :title="currentId ? actT('editAssessment') : actT('createAssessment')"
    :heading-level="headingLevel"
    size="m"
  >
    <template #status>
      <AppBadge
        :variant="status === 'PUBLISHED' ? 'success' : 'neutral'"
        size="s"
      >
        {{ activityStatusLabel(status) }} · v{{ versionNumber }}
      </AppBadge>
      <AppBadge
        v-if="isDirty"
        variant="neutral"
        size="s"
      >
        {{ actT('unsavedChangesBadge') }}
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
            size="var(--icon-s)"
          />
          {{ actT('backToList') }}
        </AppButton>
        <AppButton
          type="button"
          @click="emit('togglePreview')"
          variant="secondary"
          size="s"
        >
          {{ previewMode ? actT('exitPreview') : actT('assessmentPreview') }}
        </AppButton>
        <AppButton
          v-if="currentId"
          type="button"
          @click="emit('toggleVersions')"
          variant="secondary"
          size="s"
        >
          {{ actT('versionHistory') }}
        </AppButton>
        <AppButton
          v-if="!isReadOnly && status !== 'PUBLISHED'"
          type="button"
          :disabled="saving || publishing || loading"
          @click="emit('saveDraft')"
          variant="secondary"
        >
          {{ saving ? t('common.saving') : actT('saveDraft') }}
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
              ? actT('publishingLabel')
              : editingNewVersion
                ? actT('publishNewVersion')
                : actT('publishAssessment')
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
