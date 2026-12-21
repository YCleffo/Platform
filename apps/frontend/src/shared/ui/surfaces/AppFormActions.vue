<script setup lang="ts">
import { nextTick } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const props = withDefaults(
  defineProps<{
    submitting?: boolean;
    submitDisabled?: boolean;
    submitLabel?: string;
    submitIcon?: string;
    submitVariant?: 'primary' | 'danger';
    cancelLabel?: string;
    cancelTo?: RouteLocationRaw;
    showCancel?: boolean;
    form?: string;
    submitType?: 'submit' | 'button';
    divided?: boolean;
  }>(),
  {
    submitIcon: 'check',
    submitVariant: 'primary',
    showCancel: true,
    submitType: 'submit',
  },
);
const emit = defineEmits<{ submit: []; cancel: [] }>();
const { t } = useI18n();
let dispatched = false;
function confirm(): void {
  if (props.submitType !== 'button' || props.submitting || props.submitDisabled || dispatched)
    return;
  dispatched = true;
  emit('submit');
  void nextTick(() => {
    dispatched = false;
  });
}
</script>

<template>
  <div
    class="app-form-actions"
    :class="{ 'app-form-actions--divided': divided }"
  >
    <slot>
      <AppButton
        v-if="showCancel && cancelTo"
        variant="secondary"
        :to="cancelTo"
        :disabled="submitting"
      >
        {{ cancelLabel ?? t('common.cancel') }}
      </AppButton>
      <AppButton
        v-else-if="showCancel"
        type="button"
        variant="secondary"
        :disabled="submitting"
        @click="emit('cancel')"
      >
        {{ cancelLabel ?? t('common.cancel') }}
      </AppButton>
      <AppButton
        :type="submitType"
        :form="form"
        :leading-icon="submitIcon"
        :variant="submitVariant"
        :loading="submitting"
        :disabled="submitting || submitDisabled"
        @click="confirm"
      >
        {{ submitLabel ?? t('common.save') }}
      </AppButton>
    </slot>
  </div>
</template>

<style scoped>
.app-form-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  align-items: center;
  gap: var(--space-8);
  inline-size: 100%;
  min-inline-size: 0;
}
.app-form-actions--divided {
  padding-block-start: var(--space-16);
  border-top: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}
@media (max-width: 767px) {
  .app-form-actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  }
  .app-form-actions > .app-button,
  .app-form-actions > :slotted(.app-button) {
    width: 100%;
  }
}
</style>
