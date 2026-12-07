<script setup lang="ts">
import { computed } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { AssessmentQuestion } from '@/modules/education/activityTypes';
import type { AssessmentQuestionActions } from '../composables/useAssessmentQuestions';

defineProps<{
  question: AssessmentQuestion;
  isReadOnly: boolean;
  actions: AssessmentQuestionActions;
}>();

const { t } = useEducationI18n();

const mediaOptions = computed(() => [
  { value: '', label: t('media.noMedia') },
  { value: 'audio', label: t('media.audio') },
  { value: 'video', label: t('media.video') },
]);
</script>

<template>
  <div class="edu-q-media">
    <AppDropdown
      :id="`asm-media-${question.id}`"
      :model-value="question.media?.kind ?? ''"
      :label="t('media.questionMedia')"
      :options="mediaOptions"
      show-label
      :disabled="isReadOnly"
      @update:model-value="actions.setQuestionMedia(question, String($event))"
    />
    <AppInput
      v-if="question.media"
      :id="`asm-media-url-${question.id}`"
      :model-value="question.media.url"
      :label="t('media.httpsUrl')"
      type="url"
      :disabled="isReadOnly"
      @update:model-value="actions.updateQuestionMediaUrl(question, $event)"
    />
  </div>
</template>

<style scoped>
.edu-q-media {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}
</style>
