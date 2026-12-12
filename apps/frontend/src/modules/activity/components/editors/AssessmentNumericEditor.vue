<script setup lang="ts">
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { actT } from '@/modules/activity/activityI18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();
</script>

<template>
  <div class="edu-q-numeric">
    <AppInput
      :id="`asm-numeric-answer-${question.id}`"
      :model-value="question.answerKey as number"
      @update:model-value="question.answerKey = Number($event)"
      :label="actT('correctAnswerLabel')"
      type="number"
      step="any"
      :disabled="isReadOnly"
    />
    <AppInput
      :id="`asm-numeric-tolerance-${question.id}`"
      v-model.number="question.tolerance"
      :label="`${actT('toleranceLabel')} (±)`"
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
