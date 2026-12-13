<script setup lang="ts">
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { RotateCw } from '@/shared/ui/icons';
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppStepButton from './AppStepButton.vue';

const props = withDefaults(
  defineProps<{
    id?: string;
    label: string;
    min: number;
    max: number;
    step?: number;
    defaultValue?: number;
    compact?: boolean;
    valueText?: string;
    bufferedRatio?: number;
    multiplier?: number;
    suffix?: string;
    disabled?: boolean;
    description?: string;
  }>(),
  { step: 1, multiplier: 1, suffix: '', disabled: false, description: undefined },
);
const model = defineModel<number>({ required: true });
const uid = useId();
const id = computed(() => props.id ?? `range-${uid}`);
const emit = defineEmits<{ start: []; end: [] }>();
const { locale } = useI18n();
const formatted = computed(() => {
  if (props.valueText !== undefined) return props.valueText;
  const value = model.value * props.multiplier;
  return props.suffix === '%'
    ? formatPercent(value, locale.value)
    : `${formatNumber(value, locale.value)}${props.suffix}`;
});
const pressed = ref(false);
const input = ref<HTMLInputElement>();
const progress = computed(() =>
  props.max > props.min
    ? Math.max(0, Math.min(100, ((model.value - props.min) / (props.max - props.min)) * 100))
    : 0,
);
const editingKeys = new Set([
  'ArrowLeft',
  'ArrowRight',
  'ArrowUp',
  'ArrowDown',
  'Home',
  'End',
  'PageUp',
  'PageDown',
]);
function start(): void {
  if (props.disabled || pressed.value) return;
  pressed.value = true;
  emit('start');
}
function end(): void {
  if (!pressed.value) return;
  pressed.value = false;
  emit('end');
}
watch(
  () => props.disabled,
  (value) => {
    if (value) end();
  },
);
function reset(): void {
  if (props.disabled || props.defaultValue === undefined) return;
  model.value = props.defaultValue;
  input.value?.focus({ preventScroll: true });
}
function change(delta: number): void {
  if (props.disabled) return;
  model.value = Math.max(
    props.min,
    Math.min(props.max, Number((model.value + props.step * delta).toFixed(6))),
  );
}
</script>

<template>
  <div
    class="app-range"
    :class="{
      'app-range--compact': compact,
      'app-range--disabled': disabled,
      'app-range--pressed': pressed && !disabled,
    }"
    :style="{ '--range-progress': `${progress}%` }"
    :role="compact ? undefined : 'group'"
    :aria-labelledby="compact ? undefined : `${id}-label`"
  >
    <div
      v-if="!compact"
      class="app-range__heading"
    >
      <label
        :id="`${id}-label`"
        :for="id"
      >
        {{ label }}
      </label>
      <AppIconButton
        v-if="defaultValue !== undefined"
        size="xs"
        :class="{ 'layout-hidden': model === defaultValue }"
        :aria-hidden="model === defaultValue || undefined"
        :label="$t('appearance.resetControl', { label })"
        :disabled="disabled || model === defaultValue"
        @click="reset"
      >
        <RotateCw size="var(--icon-s)" />
      </AppIconButton>
    </div>
    <div class="app-range__track">
      <AppStepButton
        v-if="!compact"
        class="app-range__step"
        direction="down"
        :field-label="label"
        :disabled="disabled || model <= min"
        @click="change(-1)"
      />
      <div class="app-range__slider">
        <span
          class="app-range__rail"
          aria-hidden="true"
        >
          <span
            v-if="bufferedRatio !== undefined"
            class="app-range__buffer"
            :style="{ width: `${Math.min(100, Math.max(0, bufferedRatio * 100))}%` }"
          />
        </span>
        <input
          :id="id"
          ref="input"
          type="range"
          :aria-label="compact ? label : undefined"
          :min="min"
          :max="max"
          :step="step"
          :value="model"
          :disabled="disabled"
          :aria-valuetext="formatted"
          :aria-describedby="description ? `${id}-hint` : undefined"
          @pointerdown="$event.button === 0 && start()"
          @keydown="editingKeys.has($event.key) && start()"
          @input="!disabled && (model = ($event.target as HTMLInputElement).valueAsNumber)"
          @change="end"
          @pointerup="end"
          @lostpointercapture="end"
          @keyup="editingKeys.has($event.key) && end()"
          @blur="end"
          @pointercancel="end"
        />
        <span
          class="app-range__value-track"
          aria-hidden="true"
        >
          <span class="app-range__thumb" />
          <output
            v-if="!compact"
            class="app-range__value"
            :for="id"
          >
            {{ formatted }}
          </output>
        </span>
      </div>
      <AppStepButton
        v-if="!compact"
        class="app-range__step"
        direction="up"
        :field-label="label"
        :disabled="disabled || model >= max"
        @click="change(1)"
      />
    </div>
    <p
      v-if="description"
      :id="`${id}-hint`"
      class="app-range__hint"
    >
      {{ description }}
    </p>
  </div>
</template>

<style scoped>
.app-range {
  --range-progress: 0%;
  --range-rail-size: var(--space-4);
  --range-thumb-size: var(--icon-s);
  --range-thumb-inset: calc(var(--range-thumb-size) / 2);
  --range-thumb-stroke: var(--control-stroke-strong);
  --range-height: var(--control-h-s);
  display: grid;
  gap: var(--space-2);
  margin: var(--space-8) 0;
  min-width: 0;
}
.app-range--compact {
  margin: 0;
}
.app-range__heading {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-4) var(--space-8);
}
.app-range label {
  flex: 1;
  min-width: min(100%, 8ch);
  overflow-wrap: anywhere;
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.app-range__value-track {
  --range-thumb-scale: 1;
  --range-value-scale: 1;
  --range-value-visibility: hidden;
  --range-value-opacity: 0;
  position: absolute;
  z-index: 1;
  inset: 50% var(--range-thumb-inset) auto;
  pointer-events: none;
}
.app-range__thumb {
  position: absolute;
  left: var(--range-progress);
  inline-size: var(--range-thumb-size);
  block-size: var(--range-thumb-size);
  translate: -50% -50%;
  scale: var(--range-thumb-scale);
  border: var(--range-thumb-stroke) solid var(--focus-border);
  border-radius: var(--radius-circle);
  background: var(--surface);
  transition:
    var(--theme-transition),
    scale var(--motion-fast-duration) var(--motion-ease);
}
.app-range__value {
  position: absolute;
  left: var(--range-progress);
  bottom: calc(var(--range-thumb-inset) + var(--space-4));
  translate: -50% 0;
  scale: var(--range-value-scale);
  transform-origin: center bottom;
  visibility: var(--range-value-visibility);
  opacity: var(--range-value-opacity);
  padding: var(--space-4) var(--space-6);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-s);
  box-shadow: var(--shadow-soft);
  font-size: var(--type-body-small-emphasis-size);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  font-variant-numeric: tabular-nums;
  color: var(--text-1);
  white-space: nowrap;
  transition:
    var(--theme-transition),
    scale var(--motion-fast-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease),
    visibility var(--motion-fast-duration) var(--motion-ease);
}
@media (hover: hover) {
  :where(.app-range__slider:hover:has(input:enabled)) .app-range__value-track {
    --range-thumb-scale: 1.16;
    --range-value-scale: 1.07;
    --range-value-visibility: visible;
    --range-value-opacity: 1;
  }
}
.app-range--pressed .app-range__value-track,
.app-range__slider:has(input:enabled:is(:focus-visible, :active)) .app-range__value-track {
  --range-thumb-scale: 1.3;
  --range-value-scale: 1.15;
  --range-value-visibility: visible;
  --range-value-opacity: 1;
}
.app-range__track {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}
.app-range__slider {
  flex: 1;
  position: relative;
  min-width: 0;
  height: var(--range-height);
}
.app-range__rail {
  position: absolute;
  inset: 50% var(--range-thumb-inset) auto;
  height: var(--range-rail-size);
  transform: translateY(-50%);
  border-radius: var(--radius-circle);
  background: var(--border-strong);
  pointer-events: none;
}
.app-range__rail::before {
  position: relative;
  z-index: 1;
  content: '';
  display: block;
  width: var(--range-progress);
  height: 100%;
  border-radius: inherit;
  background: var(--focus-border);
}
.app-range__buffer {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 0;
  background: var(--media-buffer-track);
  border-radius: inherit;
}
.app-range input {
  position: relative;
  appearance: none;
  width: 100%;
  min-width: 0;
  height: var(--range-height);
  margin: 0;
  padding: 0;
  background: transparent;
  border-radius: var(--radius-circle);
  cursor: grab;
  outline: none;
  box-shadow: none;
  direction: ltr;
}
.app-range input::-webkit-slider-runnable-track {
  height: var(--range-rail-size);
  background: transparent;
}
.app-range input::-moz-range-track {
  height: var(--range-rail-size);
  background: transparent;
}
.app-range input::-moz-range-progress {
  background: transparent;
}
.app-range input::-webkit-slider-thumb {
  appearance: none;
  width: var(--range-thumb-size);
  height: var(--range-thumb-size);
  margin-top: calc((var(--range-rail-size) - var(--range-thumb-size)) / 2);
  border: 0;
  background: transparent;
}
.app-range input::-moz-range-thumb {
  width: var(--range-thumb-size);
  height: var(--range-thumb-size);
  border: 0;
  background: transparent;
}
.app-range input:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}
.app-range--pressed input:enabled,
.app-range input:active:enabled {
  cursor: grabbing;
}
.app-range--disabled .app-range__slider {
  opacity: 0.45;
}
.app-range--disabled input {
  cursor: not-allowed;
}
.app-range__hint {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
@media (pointer: coarse) {
  .app-range {
    --range-height: var(--action-touch-min);
  }
}
@media (forced-colors: active) {
  .app-range__rail,
  .app-range__thumb {
    display: none;
  }
  .app-range input {
    appearance: auto;
    accent-color: Highlight;
  }
}
</style>
