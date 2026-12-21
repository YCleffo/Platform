<script setup lang="ts">
import { nextTick } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppErrorState, { type AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppFormActions from './AppFormActions.vue';

export interface AppFormProps {
  id?: string;
  actionError?: string | null;
  actionErrorKind?: AppErrorKind;
  actionRetry?: boolean;
  actionRetryLabel?: string;
  success?: string | null;
  uncertain?: string | null;
  submitting?: boolean;
  submitDisabled?: boolean;
  nativeValidation?: boolean;
  unsaved?: boolean;
  submitLabel?: string;
  submitIcon?: string;
  submitVariant?: 'primary' | 'danger';
  cancelLabel?: string;
  cancelTo?: RouteLocationRaw;
  showActions?: boolean;
  showCancel?: boolean;
  compact?: boolean;
}

const props = withDefaults(defineProps<AppFormProps>(), {
  nativeValidation: true,
  showActions: true,
  showCancel: true,
});
const emit = defineEmits<{ submit: []; cancel: []; 'retry-action': [] }>();
const { t } = useI18n();
let dispatched = false;
function submit(): void {
  if (props.submitting || props.submitDisabled || dispatched) return;
  dispatched = true;
  emit('submit');
  void nextTick(() => {
    dispatched = false;
  });
}
</script>

<template>
  <form
    :id="id"
    class="app-form"
    :class="{ 'app-form--compact': compact }"
    :novalidate="!nativeValidation"
    :aria-busy="submitting || undefined"
    @submit.prevent="submit"
  >
    <p
      v-if="unsaved"
      class="app-form__unsaved"
      role="status"
    >
      {{ t('common.unsavedChanges') }}
    </p>
    <AppErrorState
      v-if="actionError || actionErrorKind"
      :message="actionError ?? undefined"
      :kind="actionErrorKind"
      :retry="actionRetry && !submitting"
      :retry-label="actionRetryLabel"
      inline
      @retry="emit('retry-action')"
    />
    <p
      v-if="uncertain"
      class="app-notice app-notice--warning app-notice--flush"
      role="alert"
    >
      {{ uncertain }}
    </p>
    <p
      v-if="success"
      class="app-notice app-notice--success app-notice--flush"
      role="status"
    >
      {{ success }}
    </p>
    <div class="app-form__content">
      <slot />
    </div>
    <AppFormActions
      v-if="showActions"
      divided
      :submitting="submitting"
      :submit-disabled="submitDisabled"
      :submit-label="submitLabel"
      :submit-icon="submitIcon"
      :submit-variant="submitVariant"
      :cancel-label="cancelLabel"
      :cancel-to="cancelTo"
      :show-cancel="showCancel"
      @cancel="emit('cancel')"
    >
      <template
        v-if="$slots.actions"
        #default
      >
        <slot name="actions" />
      </template>
    </AppFormActions>
  </form>
</template>

<style scoped>
.app-form,
.app-form__content {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  min-width: 0;
}
.app-form--compact,
.app-form--compact .app-form__content {
  gap: var(--space-16);
}
.app-form__unsaved {
  margin: 0;
  color: var(--warning-text);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
