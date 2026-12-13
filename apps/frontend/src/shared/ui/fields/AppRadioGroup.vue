<script setup lang="ts">
import { computed, useId, type Component } from 'vue';

export interface RadioOption {
  value: string;
  label: string;
  id?: string;
  description?: string;
  disabled?: boolean;
  icon?: Component;
}

const props = withDefaults(
  defineProps<{
    name: string;
    label: string;
    modelValue: string;
    options: readonly RadioOption[];
    disabled?: boolean;
    hideLabel?: boolean;
    inline?: boolean;
    variant?: 'standard' | 'cards' | 'segmented';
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

const uid = useId();
const selectedIndex = computed(() =>
  props.options.findIndex((option) => option.value === props.modelValue),
);
const segmentGeometry = computed(() => ({
  '--app-radio-segment-count': props.options.length || 1,
  '--app-radio-segment-index': Math.max(0, selectedIndex.value),
}));

function optionId(option: RadioOption, part: 'label' | 'description'): string {
  return `${uid}-${encodeURIComponent(option.value)}-${part}`;
}

function change(event: Event): void {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}
</script>

<template>
  <fieldset
    class="app-radio-group"
    :class="[`app-radio-group--${variant}`, { 'app-radio-group--inline': inline }]"
  >
    <legend :class="{ 'visually-hidden': hideLabel }">{{ label }}</legend>
    <div
      class="app-radio-group__options"
      :class="{ 'app-segmented-track': variant === 'segmented' }"
      :style="variant === 'segmented' ? segmentGeometry : undefined"
    >
      <span
        v-if="variant === 'segmented'"
        class="app-segmented-indicator app-radio-group__indicator"
        :class="{ 'app-radio-group__indicator--muted': selectedIndex < 0 }"
        aria-hidden="true"
      />
      <label
        v-for="option in options"
        :id="option.id"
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
          :aria-labelledby="optionId(option, 'label')"
          :aria-describedby="option.description ? optionId(option, 'description') : undefined"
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
          size="var(--icon-m)"
          aria-hidden="true"
        />
        <span class="app-radio__copy">
          <span
            :id="optionId(option, 'label')"
            class="app-radio__label"
          >
            {{ option.label }}
          </span>
          <span
            v-if="option.description"
            :id="optionId(option, 'description')"
            class="app-radio__description"
          >
            {{ option.description }}
          </span>
        </span>
      </label>
    </div>
  </fieldset>
</template>

<style scoped>
.app-radio-group {
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}

.app-radio-group__options {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  min-width: 0;
}

.app-radio-group--inline .app-radio-group__options {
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
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: var(--space-8);
  min-height: var(--control-size-s);
  color: var(--text-1);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-radio__copy {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}

.app-radio__label,
.app-radio__description {
  overflow-wrap: anywhere;
}

.app-radio__description {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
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
  width: var(--icon-control);
  height: var(--icon-control);
  border: calc(1.5 * var(--control-stroke)) solid var(--border-strong);
  border-radius: var(--radius-circle);
  background: var(--surface);
  transition: var(--theme-transition);
  flex: 0 0 auto;
}

.app-radio__control::after {
  content: '';
  width: var(--space-8);
  height: var(--space-8);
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
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}

.app-radio:hover:not(.app-radio--disabled) .app-radio__control {
  border-color: var(--accent);
}

.app-radio--disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.app-radio-group--cards .app-radio-group__options {
  display: grid;
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(88px * var(--ui-font-scale))), 1fr)
  );
  gap: var(--gap-s);
}

.app-radio-group--cards.app-radio-group--inline .app-radio-group__options {
  display: flex;
}

.app-radio-group--cards .app-radio-group__options:has(.app-radio__description) {
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(12rem * var(--ui-font-scale))), 1fr)
  );
}

.app-radio-group:is(.app-radio-group--cards, .app-radio-group--segmented) legend {
  margin-bottom: var(--space-12);
  color: var(--text-1);
}

.app-radio-group:is(.app-radio-group--cards, .app-radio-group--segmented) .app-radio {
  position: relative;
  flex-direction: column;
  justify-content: center;
  min-width: 0;
  min-height: var(--action-touch-min);
  padding: var(--space-12) var(--space-8);
  border-width: var(--control-stroke);
  border-style: solid;
  border-radius: var(--radius-control-m);
  color: var(--text-2);
  text-align: center;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-radio-group--cards .app-radio {
  border-color: var(--border-strong);
  background: var(--surface);
}

.app-radio-group--cards.app-radio-group--inline .app-radio {
  flex: 1 1 max-content;
  min-height: var(--control-size-m);
  padding-block: var(--pad-input-m-vertical);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  letter-spacing: var(--type-body-medium-tracking);
  font-weight: var(--type-body-medium-weight);
}

.app-radio-group--cards.app-radio-group--inline legend {
  margin-bottom: var(--space-6);
  color: var(--text-2);
}

.app-radio-group--cards.app-radio-group--inline .app-radio-group__options {
  gap: var(--space-8);
}

@media (max-width: 767px) {
  .app-radio-group--cards.app-radio-group--inline {
    container-type: inline-size;
  }
}

@container (max-width: 24em) {
  .app-radio-group--cards.app-radio-group--inline
    .app-radio-group__options:has(> :nth-child(4):last-child) {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.app-radio-group:is(.app-radio-group--cards, .app-radio-group--segmented) .app-radio input {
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

.app-radio-group--cards .app-radio:not(.app-radio--disabled, :has(input:checked)):hover {
  background: var(--surface-hover);
}

.app-radio-group:is(.app-radio-group--cards, .app-radio-group--segmented)
  .app-radio:has(:focus-visible) {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-radio-group--segmented .app-radio-group__options {
  --app-radio-segment-count: 1;
  --app-radio-segment-index: 0;
  --app-radio-segment-width: calc((100% - var(--space-8)) / var(--app-radio-segment-count));
  position: relative;
  isolation: isolate;
  display: grid;
  grid-template-columns: repeat(var(--app-radio-segment-count), minmax(0, 1fr));
  gap: 0;
}

.app-radio-group--segmented .app-radio {
  border-color: transparent;
  min-height: var(--control-size-m);
  padding: var(--space-8) var(--space-4);
}

.app-radio-group--segmented .app-radio:has(input:checked) {
  color: var(--accent-text);
}

.app-radio-group--segmented .app-radio:hover:not(.app-radio--disabled, :has(input:checked)) {
  color: var(--text-1);
}

.app-radio-group__indicator {
  --app-radio-segment-direction: 1;
  z-index: -1;
  inset-block: var(--space-4);
  inset-inline-start: var(--space-4);
  inline-size: var(--app-radio-segment-width);
  transform: translate3d(
    calc(var(--app-radio-segment-index) * var(--app-radio-segment-direction) * 100%),
    0,
    0
  );
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-segment-ease),
    opacity var(--motion-fast-duration) var(--motion-ease);
}

.app-radio-group__indicator:dir(rtl) {
  --app-radio-segment-direction: -1;
}

.app-radio-group__indicator--muted {
  opacity: 0;
}
</style>
