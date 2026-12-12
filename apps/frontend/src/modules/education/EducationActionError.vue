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
      class="app-feedback-error"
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

<style scoped>
.edu-inline-alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8) var(--space-12);
  padding: var(--space-10) var(--space-12);
  border: 1px solid var(--danger);
  border-radius: var(--radius-control-m);
  background: var(--danger-soft);
  color: var(--danger-text);
  overflow-wrap: anywhere;
}
.edu-inline-alert .app-feedback-error {
  margin: 0;
}
</style>
