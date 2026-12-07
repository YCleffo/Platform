<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '@/modules/education/i18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();

const { t } = useEducationI18n();
</script>

<template>
  <div class="edu-q-options">
    <div
      v-for="(opt, oi) in question.options || []"
      :key="opt.id"
      class="edu-q-option-row"
    >
      <input
        v-if="question.type === 'single_choice'"
        :model-value="question.answerKey as string"
        type="radio"
        :name="`ans-${question.id}`"
        :value="opt.id"
        :disabled="isReadOnly"
        :aria-label="t('education.correctOption')"
      />
      <input
        v-else
        type="checkbox"
        :checked="
          Array.isArray(question.answerKey) && (question.answerKey as string[]).includes(opt.id)
        "
        :disabled="isReadOnly"
        :aria-label="t('education.correctOption')"
        @change="actions.toggleMultiOption(question, opt.id)"
      />
      <AppInput
        :id="`asm-option-${question.id}-${opt.id}`"
        v-model="opt.label"
        :label="t('education.quizOptionPlaceholder')"
        hide-label
        :disabled="isReadOnly"
        :placeholder="`${t('education.quizOptionPlaceholder')} ${oi + 1}`"
      />
      <AppButton
        :label="t('education.removeOption')"
        v-if="!isReadOnly && (question.options?.length ?? 0) > 2"
        type="button"
        @click="actions.removeOption(question, oi)"
        variant="secondary"
        size="xs"
        tooltip
      >
        <AppIcon
          name="close"
          :size="18"
        />
      </AppButton>
    </div>
    <AppButton
      v-if="!isReadOnly"
      type="button"
      @click="actions.addOption(question)"
      variant="secondary"
      size="s"
    >
      + {{ t('education.addOption') }}
    </AppButton>
  </div>
</template>

<style scoped>
.edu-q-options {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.edu-q-option-row {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}
</style>
