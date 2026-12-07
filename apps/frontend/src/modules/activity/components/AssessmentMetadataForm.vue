<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { useEducationI18n } from '@/modules/education/i18n';

defineProps<{
  isReadOnly: boolean;
}>();

const title = defineModel<string>('title', { required: true });
const description = defineModel<string>('description', { required: true });
const instructions = defineModel<string>('instructions', { required: true });

const { t } = useEducationI18n();
</script>

<template>
  <AppCard
    class="edu-meta-card edu-assessment-stack"
    as="section"
  >
    <AppInput
      id="asm-title"
      v-model="title"
      :label="t('education.quizTitlePlaceholder')"
      required
      :disabled="isReadOnly"
      :placeholder="t('education.quizTitlePlaceholder')"
    />

    <AppInput
      id="asm-desc"
      v-model="description"
      :label="t('education.description')"
      multiline
      :rows="2"
      :disabled="isReadOnly"
    />

    <AppInput
      id="asm-inst"
      v-model="instructions"
      :label="t('education.homeworkInstructions')"
      multiline
      :rows="2"
      :disabled="isReadOnly"
    />
  </AppCard>
</template>

<style scoped>
.edu-assessment-stack {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}
</style>
