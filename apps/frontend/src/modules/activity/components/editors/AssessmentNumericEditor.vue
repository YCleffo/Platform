<script setup lang="ts">
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();

const { t } = useEducationI18n();
</script>

<template>
  <div class="edu-q-numeric">
    <AppInput
      :id="`asm-numeric-answer-${question.id}`"
      :model-value="question.answerKey as number"
      @update:model-value="question.answerKey = Number($event)"
      :label="t('education.correctOption')"
      type="number"
      step="any"
      :disabled="isReadOnly"
    />
    <AppInput
      :id="`asm-numeric-tolerance-${question.id}`"
      v-model.number="question.tolerance"
      :label="`${t('education.toleranceLabel')} (±)`"
      type="number"
      min="0"
      step="any"
      :disabled="isReadOnly"
    />
  </div>
</template>

<style scoped>
.edu-q-numeric {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-12);
}

@media (max-width: 600px) {
  .edu-q-numeric {
    grid-template-columns: 1fr;
  }
}
</style>
