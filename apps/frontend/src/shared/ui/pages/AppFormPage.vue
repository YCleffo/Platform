<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { computed } from 'vue';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppForm, { type AppFormProps } from '@/shared/ui/surfaces/AppForm.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props extends AppFormProps {
  title?: string;
  width?: AppPageWidth;
  backTo?: RouteLocationRaw;
  backLabel?: string;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  error?: string | null;
  errorKind?: AppErrorKind;
  guardUnsaved?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
  width: 'narrow',
  backTo: undefined,
  backLabel: undefined,
  breadcrumbs: undefined,
  loading: false,
  error: null,
  errorKind: undefined,
  actionError: null,
  submitting: false,
  submitDisabled: false,
  nativeValidation: true,
  unsaved: false,
  submitLabel: undefined,
  submitIcon: 'check',
  submitVariant: 'primary',
  cancelLabel: undefined,
  cancelTo: undefined,
  showActions: true,
  showCancel: true,
});

const emit = defineEmits<{ submit: []; cancel: []; retry: []; 'retry-action': [] }>();
const guard = props.guardUnsaved ? useUnsavedChangesGuard(computed(() => props.unsaved)) : null;

async function cancel() {
  if (!guard || (await guard.requestDiscard())) emit('cancel');
}
</script>

<template>
  <AppPage
    class="app-form-page"
    :width="props.width"
    :embedded="!props.title"
    :loading="props.loading"
    :loading-lines="5"
    :error="props.error"
    :error-kind="props.errorKind"
    @retry="emit('retry')"
  >
    <template
      v-if="props.title"
      #header="{ blocked }"
    >
      <AppPageHeader
        :title="props.title"
        :back-to="props.backTo"
        :back-label="props.backLabel"
        :breadcrumbs="props.breadcrumbs"
      >
        <template
          v-if="$slots.description && !blocked"
          #description
        >
          <slot name="description" />
        </template>
        <template
          v-if="$slots.status && !blocked"
          #status
        >
          <slot name="status" />
        </template>
        <template
          v-if="$slots.meta && !blocked"
          #meta
        >
          <slot name="meta" />
        </template>
        <template
          v-if="$slots['header-actions'] && !blocked"
          #actions
        >
          <slot name="header-actions" />
        </template>
      </AppPageHeader>
    </template>

    <template
      v-if="$slots.loading"
      #loading
    >
      <slot name="loading" />
    </template>
    <AppForm
      :id="props.id"
      :action-error="props.actionError"
      :action-error-kind="props.actionErrorKind"
      :action-retry="props.actionRetry"
      :action-retry-label="props.actionRetryLabel"
      :success="props.success"
      :uncertain="props.uncertain"
      :submitting="props.submitting"
      :submit-disabled="props.submitDisabled"
      :native-validation="props.nativeValidation"
      :unsaved="props.unsaved"
      :submit-label="props.submitLabel"
      :submit-icon="props.submitIcon"
      :submit-variant="props.submitVariant"
      :cancel-label="props.cancelLabel"
      :cancel-to="props.cancelTo"
      :show-actions="props.showActions"
      :show-cancel="props.showCancel"
      :compact="props.compact"
      @submit="emit('submit')"
      @cancel="cancel"
      @retry-action="emit('retry-action')"
    >
      <slot />
      <template
        v-if="$slots.actions"
        #actions
      >
        <slot name="actions" />
      </template>
    </AppForm>
    <template
      v-if="guard && guard.discardOpen.value"
      #overlays
    >
      <AppUnsavedChangesDialog
        v-model="guard.discardOpen.value"
        @discard="guard.confirmDiscard"
      />
    </template>
  </AppPage>
</template>
