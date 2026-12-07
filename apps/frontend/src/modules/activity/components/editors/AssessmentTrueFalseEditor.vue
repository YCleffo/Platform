<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();

const { t } = useEducationI18n();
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
      {{ t('education.trueLabel') }}
    </AppButton>
    <AppButton
      type="button"
      :variant="question.answerKey === false ? 'primary' : 'secondary'"
      :disabled="isReadOnly"
      @click="question.answerKey = false"
      size="s"
    >
      {{ t('education.falseLabel') }}
    </AppButton>
  </div>
</template>

<style scoped>
.edu-q-tf {
  display: flex;
  gap: var(--space-8);
}
</style>
