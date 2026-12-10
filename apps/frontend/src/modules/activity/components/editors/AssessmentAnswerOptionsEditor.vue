<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { computed } from 'vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

const props = defineProps<QuestionEditorProps>();

const { t } = useEducationI18n();
const selectedOptions = computed(() =>
  Array.isArray(props.question.answerKey) ? props.question.answerKey : [],
);
const answerOptions = computed(() =>
  (props.question.options ?? []).map((option, index) => ({
    value: option.id,
    label: option.label || `${t('education.quizOptionPlaceholder')} ${index + 1}`,
  })),
);
</script>

<template>
  <div class="edu-q-options">
    <div
      v-for="(opt, oi) in question.options || []"
      :key="opt.id"
      class="edu-q-option-row"
    >
      <AppCheckbox
        v-if="question.type !== 'single_choice'"
        :id="`asm-correct-${question.id}-${opt.id}`"
        :label="`${t('education.correctOption')} ${oi + 1}`"
        :model-value="selectedOptions.includes(opt.id)"
        :disabled="isReadOnly || (selectedOptions.length === 1 && selectedOptions.includes(opt.id))"
        hide-label
        @update:model-value="actions.toggleMultiOption(question, opt.id)"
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
        v-if="!isReadOnly && (question.options?.length ?? 0) > 2"
        :label="t('education.removeOption')"
        icon="close"
        type="button"
        @click="actions.removeOption(question, oi)"
        variant="secondary"
        size="xs"
      />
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
    <AppDropdown
      v-if="question.type === 'single_choice'"
      :id="`asm-correct-${question.id}`"
      :label="t('education.correctOption')"
      :model-value="typeof question.answerKey === 'string' ? question.answerKey : ''"
      :options="answerOptions"
      :disabled="isReadOnly"
      @update:model-value="question.answerKey = String($event)"
    />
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
