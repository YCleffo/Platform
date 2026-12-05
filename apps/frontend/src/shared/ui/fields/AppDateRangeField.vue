<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppInput from './AppInput.vue';

const props = withDefaults(
  defineProps<{
    id: string;
    label?: string;
    fromLabel?: string;
    toLabel?: string;
    min?: string;
    max?: string;
    disabled?: boolean;
    required?: boolean;
    invalid?: boolean;
    error?: string;
    size?: 's' | 'm' | 'l';
  }>(),
  {
    label: undefined,
    fromLabel: undefined,
    toLabel: undefined,
    min: undefined,
    max: undefined,
    disabled: false,
    required: false,
    invalid: false,
    error: undefined,
    size: 'l',
  },
);
const from = defineModel<string>('from', { default: '' });
const to = defineModel<string>('to', { default: '' });
const { t } = useI18n();
const rangeInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
const invalid = computed(() => props.invalid || rangeInvalid.value);
const message = computed(() => props.error || (rangeInvalid.value ? t('picker.rangeInvalid') : ''));
const describedBy = computed(() => (message.value ? `${props.id}-error` : undefined));
</script>
<template>
  <fieldset
    class="app-range-field"
    :aria-describedby="describedBy"
  >
    <legend
      v-if="label"
      class="app-range-field__legend"
    >
      {{ label }}
    </legend>
    <div class="app-range-field__fields">
      <div class="app-range-field__item">
        <AppInput
          :id="`${id}-from`"
          :model-value="from"
          :label="fromLabel ?? t('picker.rangeStart')"
          :min="min"
          :max="max"
          :disabled="disabled"
          :required="required"
          :invalid="invalid"
          :size="size"
          :aria-describedby="describedBy"
          type="date"
          @update:model-value="from = String($event)"
        />
      </div>
      <span
        class="app-range-field__separator"
        aria-hidden="true"
      >
        –
      </span>
      <div class="app-range-field__item">
        <AppInput
          :id="`${id}-to`"
          :model-value="to"
          :label="toLabel ?? t('picker.rangeEnd')"
          :min="min"
          :max="max"
          :disabled="disabled"
          :required="required"
          :invalid="invalid"
          :size="size"
          :aria-describedby="describedBy"
          type="date"
          @update:model-value="to = String($event)"
        />
      </div>
    </div>
    <p
      v-if="message"
      :id="`${id}-error`"
      class="app-range-field__message"
      role="alert"
    >
      {{ message }}
    </p>
  </fieldset>
</template>
<style scoped>
.app-range-field {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}
.app-range-field__legend {
  padding: 0;
  margin-bottom: var(--space-4);
  color: var(--text-2);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}
.app-range-field__fields {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: var(--space-8);
  min-width: 0;
}
.app-range-field__item {
  flex: 1 1 9rem;
  min-width: 0;
}
.app-range-field__separator {
  align-self: center;
  color: var(--text-2);
}
.app-range-field__message {
  margin: 0;
  color: var(--danger-text);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}

@media (max-width: 420px) {
  .app-range-field__fields {
    flex-direction: column;
    align-items: stretch;
  }

  .app-range-field__item {
    flex-basis: auto;
  }

  .app-range-field__separator {
    display: none;
  }
}
</style>
