<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { actT } from '@/modules/activity/activityI18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();
</script>

<template>
  <div class="edu-q-tf">
    <AppButton
      type="button"
      :variant="question.answerKey === true ? 'primary' : 'secondary'"
      :disabled="isReadOnly"
      @click="question.answerKey = true"
      size="s"
    >
      {{ actT('trueLabel') }}
    </AppButton>
    <AppButton
      type="button"
      :variant="question.answerKey === false ? 'primary' : 'secondary'"
      :disabled="isReadOnly"
      @click="question.answerKey = false"
      size="s"
    >
      {{ actT('falseLabel') }}
    </AppButton>
  </div>
</template>

<style scoped>
.edu-q-tf {
  display: flex;
  gap: var(--space-8);
}
</style>
