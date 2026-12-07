<script setup lang="ts">
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();

const { t } = useEducationI18n();
</script>

<template>
  <AppInput
    :id="`asm-answer-${question.id}`"
    :model-value="question.answerKey as string"
    :label="t('education.correctOption')"
    @update:model-value="question.answerKey = String($event)"
    :disabled="isReadOnly"
  />
</template>
