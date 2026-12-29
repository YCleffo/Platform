<script setup lang="ts">
import { computed, ref, useId, watch, type Component } from 'vue';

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
const track = ref<HTMLElement>();
const sample = ref<HTMLElement>();
const fits = ref(true);
const layout = computed(() =>
  props.variant === 'segmented' && !fits.value ? 'standard' : props.variant,
);

// Measure equal-width segments independently of the active layout, including font changes.
watch(
  [track, sample],
  ([available, required], _, cleanup) => {
    if (!available || !required) return;
    const measure = () => {
      if (available.clientWidth)
        fits.value = required.getBoundingClientRect().width <= available.clientWidth;
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(available);
    observer.observe(required);
    cleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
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
    ref="track"
    class="app-radio-group"
    :class="[
      `app-radio-group--${layout}`,
      { 'app-radio-group--inline': inline && variant !== 'segmented' },
    ]"
  >
    <legend :class="{ 'visually-hidden': hideLabel }">{{ label }}</legend>
    <div
      class="app-radio-group__options"
      :class="{ 'app-segmented-track': layout === 'segmented' }"
      :style="layout === 'segmented' ? segmentGeometry : undefined"
    >
      <span
        v-if="layout === 'segmented'"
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
          v-if="layout === 'standard'"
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
    <div
      v-if="variant === 'segmented'"
      class="app-radio-group__measure"
      aria-hidden="true"
    >
      <div
        ref="sample"
        class="app-radio-group__sample app-segmented-track"
      >
        <span
          v-for="option in options"
          :key="option.value"
          class="app-radio-group__sample-label"
        >
          {{ option.label }}
        </span>
      </div>
    </div>
  </fieldset>
</template>

<style scoped>
.app-radio-group {
  position: relative;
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
  min-height: max(var(--control-size-s), var(--action-touch-min));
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
  overflow-wrap: break-word;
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
  flex-flow: row wrap;
  gap: var(--gap-s);
}

.app-radio-group--cards .app-radio {
  flex: 1 1 min(100%, calc(88px * var(--ui-font-scale)));
}

.app-radio-group--cards .app-radio-group__options:has(.app-radio__description) .app-radio {
  flex-basis: min(100%, calc(12rem * var(--ui-font-scale)));
}

.app-radio-group:is(.app-radio-group--cards, .app-radio-group--segmented) legend {
  margin-bottom: var(--space-12);
  color: var(--text-1);
}

.app-radio-group__measure {
  position: absolute;
  inset: 0;
  visibility: hidden;
  overflow: clip;
  pointer-events: none;
}

.app-radio-group__sample {
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: 1fr;
  width: max-content;
  white-space: nowrap;
}

.app-radio-group__sample-label,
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

.app-radio-group--cards.app-radio-group--inline {
  container-type: inline-size;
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

.app-radio-group__sample-label,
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
