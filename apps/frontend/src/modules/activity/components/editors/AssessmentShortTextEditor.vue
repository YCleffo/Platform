<script setup lang="ts">
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { actT } from '@/modules/activity/activityI18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();
</script>

<template>
  <AppInput
    :id="`asm-answer-${question.id}`"
    :model-value="question.answerKey as string"
    :label="actT('correctAnswerLabel')"
    @update:model-value="question.answerKey = String($event)"
    :disabled="isReadOnly"
  />
</template>
