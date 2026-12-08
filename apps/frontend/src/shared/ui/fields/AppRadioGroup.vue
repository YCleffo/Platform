<script setup lang="ts">
import type { Component } from 'vue';

export interface RadioOption {
  value: string;
  label: string;
  disabled?: boolean;
  icon?: Component;
}

withDefaults(
  defineProps<{
    name: string;
    label: string;
    modelValue: string;
    options: readonly RadioOption[];
    disabled?: boolean;
    hideLabel?: boolean;
    inline?: boolean;
    variant?: 'standard' | 'cards';
  }>(),
  {
    disabled: false,
    hideLabel: false,
    inline: false,
    variant: 'standard',
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
}>();

function change(event: Event): void {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}
</script>

<template>
  <fieldset
    class="app-radio-group"
    :class="{ 'app-radio-group--inline': inline, 'app-radio-group--cards': variant === 'cards' }"
  >
    <legend :class="{ 'visually-hidden': hideLabel }">{{ label }}</legend>
    <label
      v-for="option in options"
      :key="option.value"
      class="app-radio"
      :class="{ 'app-radio--disabled': disabled || option.disabled }"
    >
      <input
        type="radio"
        :name="name"
        :value="option.value"
        :checked="modelValue === option.value"
        :disabled="disabled || option.disabled"
        @change="change"
      />
      <span
        v-if="variant === 'standard'"
        class="app-radio__control"
        aria-hidden="true"
      />
      <component
        v-if="option.icon"
        :is="option.icon"
        :size="20"
        aria-hidden="true"
      />
      <span class="app-radio__label">{{ option.label }}</span>
    </label>
  </fieldset>
</template>

<style scoped>
.app-radio-group {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}

.app-radio-group--inline {
  flex-direction: row;
  flex-wrap: wrap;
  gap: var(--space-16);
}

.app-radio-group legend {
  margin-bottom: var(--space-8);
  padding: 0;
  color: var(--text-2);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}

.app-radio {
  display: inline-flex;
  align-items: center;
  gap: var(--space-8);
  min-height: var(--control-h-s);
  color: var(--text-1);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-radio input {
  position: absolute;
  opacity: 0;
  pointer-events: none;
}

.app-radio__control {
  position: relative;
  display: inline-grid;
  place-items: center;
  width: 18px;
  height: 18px;
  border: 1.5px solid var(--border);
  border-radius: var(--radius-circle);
  background: var(--surface);
  transition: var(--theme-transition);
  flex: 0 0 auto;
}

.app-radio__control::after {
  content: '';
  width: 8px;
  height: 8px;
  border-radius: var(--radius-circle);
  background: var(--on-accent);
  transform: scale(0);
  transition:
    transform var(--motion-fast-duration) var(--motion-ease),
    var(--theme-transition);
}

.app-radio input:checked + .app-radio__control {
  border-color: var(--accent);
  background: var(--accent);
}

.app-radio input:checked + .app-radio__control::after {
  transform: scale(1);
}

.app-radio input:focus-visible + .app-radio__control {
  outline: 2px solid var(--focus-border);
  outline-offset: 2px;
}

.app-radio:hover .app-radio__control {
  border-color: var(--accent);
}

.app-radio--disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.app-radio-group--cards {
  display: grid;
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(88px * var(--ui-font-scale))), 1fr)
  );
  gap: var(--gap-s);
}

.app-radio-group--cards.app-radio-group--inline {
  display: flex;
}

.app-radio-group--cards legend {
  margin-bottom: var(--space-12);
  color: var(--text-1);
}

.app-radio-group--cards .app-radio {
  position: relative;
  flex-direction: column;
  justify-content: center;
  min-width: 0;
  min-height: var(--action-touch-min);
  padding: var(--space-12) var(--space-8);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  color: var(--text-2);
  text-align: center;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}

.app-radio-group--cards.app-radio-group--inline .app-radio {
  flex: 1 1 max-content;
}

.app-radio-group--cards .app-radio input {
  inset: 0;
  width: 100%;
  height: 100%;
  margin: 0;
  pointer-events: auto;
  cursor: inherit;
}

.app-radio-group--cards .app-radio:has(input:checked) {
  border-color: var(--accent);
  background: var(--accent-soft);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-radio-group--cards .app-radio:has(:focus-visible) {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

@media (pointer: coarse) {
  .app-radio {
    min-height: 44px;
  }
}
</style>
