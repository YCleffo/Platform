<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { useEducationI18n } from './i18n';

defineProps<{ idPrefix: string; busy: boolean; uncertain: boolean }>();
const name = defineModel<string>('name', { required: true });
const description = defineModel<string>('description', { required: true });
const position = defineModel<number>('position', { required: true });
const emit = defineEmits<{ save: []; archive: [] }>();
const { t } = useEducationI18n();
</script>

<template>
  <AppFormPage
    width="full"
    :submit-disabled="busy || uncertain"
    @submit="emit('save')"
  >
    <AppInput
      :id="`${idPrefix}-name`"
      v-model="name"
      :label="t('education.name')"
      :disabled="busy || uncertain"
      required
      :maxlength="160"
    />
    <AppInput
      :id="`${idPrefix}-description`"
      v-model="description"
      :label="t('common.description')"
      :disabled="busy || uncertain"
      :maxlength="8000"
    />
    <AppInput
      :id="`${idPrefix}-position`"
      v-model.number="position"
      :label="t('education.position')"
      type="number"
      min="0"
      :disabled="busy || uncertain"
      required
    />
    <template #actions>
      <AppButton
        leading-icon="check"
        type="submit"
        :disabled="busy || uncertain"
        variant="soft"
      >
        {{ t('education.save') }}
      </AppButton>
      <AppButton
        type="button"
        :disabled="busy || uncertain"
        variant="danger"
        @click="emit('archive')"
      >
        {{ t('education.archive') }}
      </AppButton>
    </template>
  </AppFormPage>
</template>
