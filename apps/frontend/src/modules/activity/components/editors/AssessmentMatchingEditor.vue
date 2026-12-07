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
  <div class="edu-q-matching">
    <div
      v-for="(pair, pi) in question.pairs || []"
      :key="pi"
      class="edu-q-pair-row"
    >
      <AppInput
        :id="`asm-pair-left-${question.id}-${pi}`"
        v-model="pair.left"
        :label="t('education.pairLeftPlaceholder')"
        hide-label
        :disabled="isReadOnly"
        :placeholder="t('education.pairLeftPlaceholder')"
        @update:model-value="actions.syncMatchingAnswerKey(question)"
      />
      <AppIcon
        name="transfer-horizontal"
        :size="16"
      />
      <AppInput
        :id="`asm-pair-right-${question.id}-${pi}`"
        v-model="pair.right"
        :label="t('education.pairRightPlaceholder')"
        hide-label
        :disabled="isReadOnly"
        :placeholder="t('education.pairRightPlaceholder')"
        @update:model-value="actions.syncMatchingAnswerKey(question)"
      />
      <AppButton
        :label="t('education.removePair')"
        v-if="!isReadOnly && (question.pairs?.length ?? 0) > 2"
        type="button"
        @click="actions.removePair(question, pi)"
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
      @click="actions.addPair(question)"
      variant="secondary"
      size="s"
    >
      + {{ t('education.addPair') }}
    </AppButton>
  </div>
</template>

<style scoped>
.edu-q-matching {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.edu-q-pair-row {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

@media (max-width: 600px) {
  .edu-q-pair-row {
    flex-wrap: wrap;
  }
}
</style>
