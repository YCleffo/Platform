<script setup lang="ts">
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppForm from './AppForm.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';

interface Props {
  title: string;
  error?: string | null;
  centered?: boolean;
  nativeValidation?: boolean;
  submitting?: boolean;
  submitDisabled?: boolean;
}

withDefaults(defineProps<Props>(), {
  error: null,
  centered: false,
  nativeValidation: false,
});
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
  <section
    class="app-form-shell"
    :class="{ 'app-form-shell--centered': centered }"
  >
    <div
      v-if="$slots.icon"
      class="app-form-shell__icon"
    >
      <slot name="icon" />
    </div>
    <AppPageHeader :title="title" />
    <AppErrorState
      v-if="error && !$slots.form"
      :message="error"
      inline
    />
    <div class="app-form-shell__body">
      <AppForm
        v-if="$slots.form"
        class="app-form-shell__form"
        :action-error="error"
        :native-validation="nativeValidation"
        :submitting="submitting"
        :submit-disabled="submitDisabled"
        :show-actions="false"
        compact
        @submit="emit('submit')"
      >
        <slot name="form" />
        <div
          v-if="$slots['form-footer']"
          class="app-form-shell__form-footer"
        >
          <slot name="form-footer" />
        </div>
      </AppForm>
      <slot v-else />
    </div>
  </section>
</template>

<style scoped>
.app-form-shell {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
}

.app-form-shell--centered {
  text-align: center;
  justify-items: center;
}

.app-form-shell__icon {
  display: flex;
  justify-content: center;
  margin-bottom: var(--space-4);
}

.app-form-shell__body {
  margin-top: var(--space-8);
  width: 100%;
}
.app-form-shell__form {
  text-align: start;
}

.app-form-shell__form-footer {
  display: grid;
  gap: var(--space-4);
  text-align: center;
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-form-shell__form-footer :slotted(a) {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-block-size: var(--control-size-s);
}

.app-form-shell__form-footer :slotted(p) {
  margin: 0;
}
</style>
