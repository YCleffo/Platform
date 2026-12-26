<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { useI18n } from 'vue-i18n';
import { actT } from '@/modules/activity/activityI18n';

defineProps<{
  quiz?: boolean;
  isReadOnly: boolean;
}>();

const title = defineModel<string>('title', { required: true });
const description = defineModel<string>('description', { required: true });
const instructions = defineModel<string>('instructions', { required: true });

const { t } = useI18n();
</script>

<template>
  <AppCard
    as="section"
    stacked
  >
    <AppInput
      id="asm-title"
      v-model="title"
      :label="actT(quiz ? 'quizTitle' : 'quizTitlePlaceholder')"
      required
      :disabled="isReadOnly"
      :placeholder="actT('quizTitlePlaceholder')"
    />

    <component
      :is="quiz ? AppDisclosure : 'div'"
      v-bind="quiz ? { label: t('common.description') } : {}"
      class="app-field-stack"
    >
      <AppInput
        id="asm-desc"
        v-model="description"
        :label="t('common.description')"
        multiline
        :rows="2"
        :disabled="isReadOnly"
      />
      <AppInput
        id="asm-inst"
        v-model="instructions"
        :label="t('common.instructions')"
        multiline
        :rows="2"
        :disabled="isReadOnly"
      />
    </component>
  </AppCard>
</template>
