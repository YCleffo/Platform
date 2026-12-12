<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';

const props = defineProps<{
  title: string;
  editable: boolean;
  deleting: boolean;
  recordKey: string;
  busy: boolean;
  disabled: boolean;
  uncertain: boolean;
  validationError: boolean;
  actionError: unknown;
  confirmation?: { id: string; label: string };
}>();
const open = defineModel<boolean>({ required: true });
const acknowledged = defineModel<boolean>('acknowledged', { required: true });
const emit = defineEmits<{ submit: [] }>();
const { t } = useI18n();
const formError = computed(() => {
  if (props.validationError || props.actionError instanceof TypeError) {
    return t('configuration.valueInvalid');
  }
  return props.actionError ? resolveErrorMessage(props.actionError) : null;
});
</script>

<template>
  <AppDialog
    v-model="open"
    :title="title"
    :persistent="busy"
    size="l"
  >
    <AppFormPage
      width="full"
      :action-error="formError"
      :submitting="busy"
      :submit-disabled="!editable || disabled || uncertain || (!!confirmation && !acknowledged)"
      :submit-label="t(deleting ? 'configuration.delete' : 'configuration.save')"
      :submit-icon="deleting ? 'trash' : 'check'"
      :submit-variant="deleting ? 'danger' : 'primary'"
      @submit="emit('submit')"
      @cancel="open = false"
    >
      <p
        v-if="deleting"
        class="config-note"
      >
        {{ t('configuration.deleteHint', { key: recordKey }) }}
      </p>
      <slot />
      <AppCheckbox
        v-if="editable && confirmation"
        :id="confirmation.id"
        v-model="acknowledged"
        :label="confirmation.label"
        :disabled="busy || uncertain"
      />
      <p
        v-if="uncertain"
        role="alert"
        class="app-notice app-notice--warning"
      >
        {{ t('configuration.uncertain') }}
      </p>
      <template
        v-if="!editable"
        #actions
      >
        <AppButton
          variant="secondary"
          @click="open = false"
        >
          {{ t('common.close') }}
        </AppButton>
      </template>
    </AppFormPage>
  </AppDialog>
</template>
