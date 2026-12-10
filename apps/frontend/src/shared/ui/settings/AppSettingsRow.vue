<script setup lang="ts">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import AppHelpButton from '@/shared/ui/actions/AppHelpButton.vue';

interface Props {
  label: string;
  description?: string;
  labelFor?: string;
  help?: string;
  error?: string | null;
  disabled?: boolean;
  saving?: boolean;
  status?: string;
  controlWidth?: 'auto' | 'full';
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  labelFor: undefined,
  help: undefined,
  error: null,
  disabled: false,
  saving: false,
  status: undefined,
  controlWidth: 'auto',
});

const uid = useId();
const { t } = useI18n();
const labelId = `${uid}-label`;
const descriptionId = `${uid}-description`;
const helpId = `${uid}-help`;
const errorId = `${uid}-error`;
const describedBy = computed(
  () =>
    [props.description ? descriptionId : '', props.help ? helpId : '', props.error ? errorId : '']
      .filter(Boolean)
      .join(' ') || undefined,
);
</script>

<template>
  <div
    class="app-settings-row"
    :class="{
      'app-settings-row--disabled': props.disabled,
      'app-settings-row--full': props.controlWidth === 'full',
    }"
  >
    <div
      v-if="$slots.icon"
      class="app-settings-row__icon"
    >
      <slot name="icon" />
    </div>
    <div class="app-settings-row__copy">
      <div class="app-settings-row__label-line">
        <component
          :is="props.labelFor ? 'label' : 'span'"
          :id="labelId"
          :for="props.labelFor"
          class="app-settings-row__label"
        >
          {{ props.label }}
        </component>
        <AppHelpButton
          v-if="props.help"
          :text="props.help"
          :context="props.label"
        />
      </div>
      <p
        v-if="props.description"
        :id="descriptionId"
        class="app-settings-row__description"
      >
        {{ props.description }}
      </p>
      <p
        v-if="props.status || $slots.status"
        class="app-settings-row__status"
        role="status"
      >
        <slot name="status">{{ props.status }}</slot>
      </p>
      <p
        v-if="props.help"
        :id="helpId"
        class="visually-hidden"
      >
        {{ props.help }}
      </p>
      <p
        v-if="props.saving"
        class="app-settings-row__saving"
        role="status"
      >
        {{ t('common.saving') }}
      </p>
      <p
        v-if="props.error"
        :id="errorId"
        class="app-settings-row__error"
        role="alert"
      >
        {{ props.error }}
      </p>
    </div>
    <div
      class="app-settings-row__control"
      :class="`app-settings-row__control--${props.controlWidth}`"
    >
      <slot
        :help-id="helpId"
        :description-id="descriptionId"
        :label-id="labelId"
        :error-id="errorId"
        :described-by="describedBy"
      />
    </div>
  </div>
</template>

<style scoped>
.app-settings-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8) var(--space-20);
  min-width: 0;
  padding-block: var(--space-16);
}

.app-settings-row:first-child {
  padding-top: 0;
}

.app-settings-row:last-child {
  padding-bottom: 0;
}

.app-settings-row__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: var(--control-h-m);
  height: var(--control-h-m);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-settings-row__copy {
  display: grid;
  gap: var(--space-4);
  flex: 1 1 260px;
  min-width: 0;
}

.app-settings-row__label {
  justify-self: start;
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}
.app-settings-row__label-line {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
}

.app-settings-row__description,
.app-settings-row__status {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-settings-row__saving {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  letter-spacing: var(--type-body-caption-tracking);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  transition: var(--theme-transition);
}

.app-settings-row__error {
  margin: 0;
  color: var(--danger-text);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-settings-row__control {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-settings-row__control--auto {
  flex: 0 1 auto;
  max-width: 100%;
  margin-inline-start: auto;
}

.app-settings-row--full {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
}

.app-settings-row--full:has(> .app-settings-row__icon) {
  grid-template-columns: auto minmax(0, 1fr);
}

.app-settings-row__control--full {
  grid-column: 1 / -1;
  width: 100%;
}

.app-settings-row--disabled {
  opacity: 0.6;
}

@media (max-width: 767px) {
  .app-settings-row {
    padding-block: var(--space-12);
  }

  .app-settings-row__copy {
    flex-basis: min(100%, 10rem);
  }
}
</style>
