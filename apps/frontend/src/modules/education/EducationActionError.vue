<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationError } from './resources';
import { useEducationI18n } from './i18n';

defineProps<{
  error: unknown;
  uncertain?: boolean;
}>();
defineEmits<{ retry: [] }>();

const { t } = useEducationI18n();
const issue = useEducationError();
</script>
<template>
  <div
    v-if="error || uncertain"
    class="edu-inline-alert"
  >
    <p
      class="edu-error"
      role="alert"
    >
      {{ uncertain ? t('education.uncertain') : issue(error) }}
    </p>
    <AppButton
      v-if="uncertain"
      type="button"
      variant="soft"
      size="s"
      :label="t('education.checkList')"
      @click="$emit('retry')"
    >
      <AppIcon
        name="restart"
        :size="18"
      />
      {{ t('education.checkList') }}
    </AppButton>
  </div>
</template>
