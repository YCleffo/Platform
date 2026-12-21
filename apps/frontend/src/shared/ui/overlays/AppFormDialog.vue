<script setup lang="ts">
import { computed, useId } from 'vue';
import AppForm from '@/shared/ui/surfaces/AppForm.vue';
import type { AppFormProps } from '@/shared/ui/surfaces/AppForm.vue';
import AppFormActions from '@/shared/ui/surfaces/AppFormActions.vue';
import AppDialog from './AppDialog.vue';

interface Props extends AppFormProps {
  title: string;
  description?: string;
  size?: 's' | 'm' | 'l' | 'xl' | 'full';
  persistent?: boolean;
  confirmClose?: boolean | 'sensitive';
  centered?: boolean;
  formClass?: string;
}
const props = withDefaults(defineProps<Props>(), {
  nativeValidation: true,
  showActions: true,
  showCancel: true,
  persistent: undefined,
});
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ submit: []; 'retry-action': [] }>();
const generatedId = useId();
const formId = computed(() => props.id ?? `dialog-form-${generatedId}`);
</script>

<template>
  <AppDialog
    v-model="open"
    :title="title"
    :description="description"
    :size="size"
    :persistent="persistent ?? submitting"
    :confirm-close="confirmClose"
    :centered="centered"
  >
    <template #default="{ requestClose }">
      <div class="app-form-dialog__body">
        <slot name="before" />
        <AppForm
          :id="formId"
          :class="formClass"
          :submitting="submitting"
          :submit-disabled="submitDisabled"
          :native-validation="nativeValidation"
          :unsaved="unsaved"
          :action-error="actionError"
          :action-error-kind="actionErrorKind"
          :action-retry="actionRetry"
          :action-retry-label="actionRetryLabel"
          :success="success"
          :uncertain="uncertain"
          :compact="compact"
          :show-actions="false"
          @submit="emit('submit')"
          @retry-action="emit('retry-action')"
        >
          <slot :request-close="requestClose" />
        </AppForm>
        <slot name="after" />
      </div>
    </template>
    <template
      v-if="showActions"
      #footer="{ requestClose }"
    >
      <AppFormActions
        :form="formId"
        :submitting="submitting"
        :submit-disabled="submitDisabled"
        :submit-label="submitLabel"
        :submit-icon="submitIcon"
        :submit-variant="submitVariant"
        :show-cancel="showCancel"
        :cancel-label="cancelLabel"
        :cancel-to="cancelTo"
        @cancel="requestClose"
      >
        <template
          v-if="$slots.actions"
          #default
        >
          <slot
            name="actions"
            :request-close="requestClose"
            :form-id="formId"
          />
        </template>
      </AppFormActions>
    </template>
  </AppDialog>
</template>

<style scoped>
.app-form-dialog__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  min-width: 0;
}
</style>
