<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useAttrs, watch, watchEffect } from 'vue';
import AppTemporalPicker from './AppTemporalPicker.vue';
import AppStepButton from './AppStepButton.vue';
import type { TemporalMode } from '@/shared/formatting/temporal';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';
import { defaultTextLimit } from '@/shared/validation/textLimits';
import { useAppearance } from '@/app/appearance';
import { useFieldAutofocus } from '@/shared/composables/useFieldAutofocus';

defineOptions({ inheritAttrs: false });

interface Props {
  id: string;
  label?: string;
  type?: string;
  placeholder?: string;
  autocomplete?: string;
  autofocus?: boolean;
  inputmode?: 'text' | 'numeric' | 'decimal' | 'email' | 'tel';
  hint?: string;
  error?: string;
  invalid?: boolean;
  required?: boolean;
  disabled?: boolean;
  readonly?: boolean;
  size?: 's' | 'm' | 'l';
  min?: number | string;
  max?: number | string;
  step?: number | string;
  stepper?: boolean;
  align?: 'start' | 'center';
  multiline?: boolean;
  ruled?: boolean;
  maxlength?: number | string;
  rows?: number;
  autoGrow?: boolean;
  maxRows?: number;
  hideLabel?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  label: undefined,
  type: 'text',
  placeholder: undefined,
  autocomplete: undefined,
  autofocus: false,
  inputmode: undefined,
  hint: undefined,
  error: undefined,
  invalid: false,
  required: false,
  disabled: false,
  readonly: false,
  size: 'm',
  min: undefined,
  max: undefined,
  step: undefined,
  stepper: false,
  align: 'start',
  multiline: false,
  ruled: false,
  maxlength: undefined,
  rows: 3,
  autoGrow: false,
  maxRows: 6,
  hideLabel: false,
});

const [model, modifiers] = defineModel<string | number>({ default: '' });
const attrs = useAttrs();
const { appearance } = useAppearance();
const showRules = computed(() => props.multiline && props.ruled && appearance.noteRules);
const textLimit = computed(() => props.maxlength ?? defaultTextLimit(props.type, props.multiline));
const inputEl = ref<HTMLInputElement | null>(null);
const textareaEl = ref<HTMLTextAreaElement | null>(null);
const ruleMetric = ref<HTMLElement | null>(null);
const ruleHeight = ref(0);
const ruleCount = ref(0);
const ruleOffset = ref(0);
const picker = ref<InstanceType<typeof AppTemporalPicker> | null>(null);
const focused = ref(false);
const editText = ref('');
const temporal = computed<TemporalMode | null>(() =>
  !props.multiline && ['date', 'time', 'datetime-local'].includes(props.type)
    ? (props.type as TemporalMode)
    : null,
);
const controlEl = computed<HTMLInputElement | HTMLTextAreaElement | null>(() =>
  props.multiline ? textareaEl.value : inputEl.value,
);
if (props.autofocus) {
  useFieldAutofocus(() => (props.autofocus && !props.disabled ? controlEl.value : null));
}
const showStepper = computed(
  () => props.stepper && !props.multiline && props.type === 'number' && props.step !== 'any',
);

function atLimit(direction: 'down' | 'up', value: number): boolean {
  const limit = direction === 'down' ? props.min : props.max;
  if (limit === undefined || limit === '' || !Number.isFinite(value)) return false;
  return direction === 'down' ? value <= Number(limit) : value >= Number(limit);
}

function stepDisabled(direction: 'down' | 'up'): boolean {
  return (
    props.disabled ||
    props.readonly ||
    atLimit(direction, model.value === '' ? NaN : Number(model.value))
  );
}

function stepNumber(direction: 'down' | 'up', event: MouseEvent): void {
  const element = inputEl.value;
  if (!element || stepDisabled(direction) || !showStepper.value) return;
  const previous = element.value;
  if (direction === 'down') element.stepDown();
  else element.stepUp();
  if (element.value === previous) return;
  element.dispatchEvent(new Event('input', { bubbles: true }));
  element.dispatchEvent(new Event('change', { bubbles: true }));
  if (event.currentTarget === document.activeElement && atLimit(direction, element.valueAsNumber)) {
    element.focus({ preventScroll: true });
  }
}

function syncRules(): void {
  if (ruleHeight.value && textareaEl.value) {
    ruleOffset.value = -(textareaEl.value.scrollTop % ruleHeight.value);
  }
}

watch(
  [ruleMetric, textareaEl],
  ([metric, textarea], _, cleanup) => {
    if (!metric || !textarea) return;
    const measure = () => {
      ruleHeight.value = metric.getBoundingClientRect().height;
      ruleCount.value = ruleHeight.value
        ? Math.ceil(textarea.clientHeight / ruleHeight.value) + 1
        : 0;
      syncRules();
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(metric);
    observer.observe(textarea);
    cleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);

function resizeTextarea(): void {
  const element = textareaEl.value;
  if (!props.autoGrow || !element) return;
  const top = element.scrollTop;
  element.style.overflowY = 'hidden';
  element.style.height = 'auto';
  const computedStyle = getComputedStyle(element);
  const lineHeight = Number.parseFloat(computedStyle.lineHeight) || 20;
  const padding =
    (Number.parseFloat(computedStyle.paddingTop) || 0) +
    (Number.parseFloat(computedStyle.paddingBottom) || 0);
  const limit = Number.parseFloat(computedStyle.maxHeight);
  const maxHeight = Math.min(
    Math.max(lineHeight, lineHeight * props.maxRows + padding),
    Number.isFinite(limit) ? limit : Infinity,
  );
  const nextHeight = Math.min(element.scrollHeight, maxHeight);
  if (nextHeight > 0) element.style.height = `${nextHeight}px`;
  // scrollHeight is an integer even when the configured line height is fractional.
  element.style.overflowY = element.scrollHeight > Math.round(maxHeight) ? 'auto' : 'hidden';
  if (top) element.scrollTop = top;
}

function temporalShortcut(event: KeyboardEvent): void {
  if (!temporal.value || props.disabled || !matchesShortcut(event, 'datePicker')) return;
  event.preventDefault();
  picker.value?.show();
}

watch(
  [model, () => props.maxRows, () => appearance.fontScale, () => appearance.density],
  resizeTextarea,
  { flush: 'post' },
);

watch(
  [textareaEl, () => props.autoGrow],
  ([element, grow], _, cleanup) => {
    if (!element || !grow) return;
    resizeTextarea();
    if (typeof ResizeObserver === 'undefined') return;
    let frame = 0;
    let width = 0;
    let limit = '';
    const observer = new ResizeObserver(([entry]) => {
      if (!entry) return;
      const nextWidth = entry.borderBoxSize?.[0]?.inlineSize ?? entry.contentRect.width;
      const nextLimit = getComputedStyle(element).maxHeight;
      if (!nextWidth || (width === nextWidth && limit === nextLimit)) return;
      width = nextWidth;
      limit = nextLimit;
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(resizeTextarea);
    });
    observer.observe(element, { box: 'border-box' });
    cleanup(() => {
      observer.disconnect();
      cancelAnimationFrame(frame);
      element.style.removeProperty('height');
      element.style.removeProperty('overflow-y');
    });
  },
  { flush: 'post' },
);
const fieldError = computed(
  () => props.error || (!focused.value ? picker.value?.invalid : undefined),
);
const controlInvalid = computed(() => !!fieldError.value || props.invalid);
const inputModel = computed<string | number>({
  get: () =>
    temporal.value
      ? focused.value
        ? editText.value
        : (picker.value?.formatted ?? model.value)
      : model.value,
  set: (value) => {
    editText.value = String(value);
    if (temporal.value) {
      model.value = picker.value?.parse(String(value)) ?? value;
    } else if (modifiers.number) {
      const parsed = Number(value);
      model.value = value === '' || Number.isNaN(parsed) ? value : parsed;
    } else if (modifiers.trim) {
      model.value = String(value).trim();
    } else {
      model.value = value;
    }
  },
});
watchEffect(() => {
  if (temporal.value) inputEl.value?.setCustomValidity(picker.value?.invalid ?? '');
});
let form: HTMLFormElement | null = null;
let resetTimer: ReturnType<typeof setTimeout> | undefined;

const ariaDescribedBy = computed(() => {
  const ids: string[] = [];
  if (fieldError.value) {
    ids.push(`${props.id}-error`);
  } else if (props.hint !== undefined) {
    ids.push(`${props.id}-hint`);
  }
  if (typeof attrs['aria-describedby'] === 'string') {
    ids.push(attrs['aria-describedby']);
  }
  return ids.length > 0 ? ids.join(' ') : undefined;
});

function focusInput(options?: FocusOptions): void {
  if (!props.disabled) controlEl.value?.focus(options);
}

defineExpose({ focus: focusInput });

function handleControlClick(event: MouseEvent): void {
  const interactive =
    event.target instanceof Element
      ? event.target.closest('input, textarea, button, a, [tabindex], [contenteditable]')
      : null;
  if (
    event.defaultPrevented ||
    (event.currentTarget instanceof Element &&
      interactive &&
      event.currentTarget.contains(interactive))
  )
    return;
  focusInput();
}

function nativeAttrs(): Record<string, unknown> {
  return Object.fromEntries(
    Object.entries(attrs).filter(([key]) => !['class', 'style'].includes(key)),
  );
}

function separateTemporalDigits(event: InputEvent): void {
  const input = inputEl.value;
  const format = picker.value?.mask;
  if (
    !input ||
    !format ||
    event.isComposing ||
    event.inputType !== 'insertText' ||
    !event.data ||
    !/^\d$/.test(event.data) ||
    input.selectionStart !== input.value.length ||
    input.selectionEnd !== input.value.length
  )
    return;
  const digits = input.value.replace(/\D/g, '');
  if (format(digits) !== input.value) return;
  const next = format(digits + event.data);
  if (next !== input.value + event.data) {
    event.preventDefault();
    inputModel.value = next;
  }
}

function onReset(): void {
  clearTimeout(resetTimer);
  resetTimer = setTimeout(() => {
    if (controlEl.value !== null) {
      model.value = temporal.value
        ? (picker.value?.parse(controlEl.value.value) ?? controlEl.value.value)
        : controlEl.value.value;
    }
  }, 0);
}

onMounted(() => {
  form = controlEl.value?.form ?? null;
  form?.addEventListener('reset', onReset);
});

onBeforeUnmount(() => {
  clearTimeout(resetTimer);
  form?.removeEventListener('reset', onReset);
  form = null;
});
</script>

<template>
  <div
    class="app-input"
    :class="$attrs.class"
    :style="$attrs.style as import('vue').StyleValue"
  >
    <label
      v-if="label !== undefined || required"
      class="app-input__label"
      :class="{ 'visually-hidden': hideLabel }"
      :for="id"
    >
      {{ label }}
      <span
        v-if="required"
        class="app-input__required"
        aria-hidden="true"
      >
        *
      </span>
    </label>
    <div
      class="app-input__control"
      @click="handleControlClick"
      :class="[
        `app-input__control--${size}`,
        {
          'app-input__control--error': controlInvalid,
          'app-input__control--disabled': disabled,
          'app-input__control--multiline': multiline,
          'app-input__control--temporal': temporal,
          'app-input__control--ruled': showRules,
          'app-input__control--autogrow': multiline && autoGrow,
          'app-input__control--stepper': showStepper,
          'app-input__control--centered': showStepper || align === 'center',
        },
      ]"
    >
      <template v-if="showRules">
        <span
          ref="ruleMetric"
          class="app-input__rule-metric"
          aria-hidden="true"
        />
        <div
          v-if="ruleCount"
          class="app-input__rules"
          aria-hidden="true"
        >
          <div
            class="app-input__rules-grid"
            :style="{ '--app-input-rule-offset': `${ruleOffset}px` }"
          >
            <span
              v-for="rule in ruleCount"
              :key="rule"
              class="app-input__rule"
            />
          </div>
        </div>
      </template>
      <span
        v-if="$slots.leading"
        class="app-input__affix"
      >
        <slot name="leading" />
      </span>
      <AppStepButton
        v-if="showStepper"
        class="app-input__step"
        direction="down"
        variant="ghost"
        :field-label="label"
        :disabled="stepDisabled('down')"
        @click="stepNumber('down', $event)"
      />
      <input
        v-if="!multiline"
        ref="inputEl"
        v-bind="nativeAttrs()"
        :id="id"
        v-model="inputModel"
        class="app-input__native"
        :type="temporal ? 'text' : type"
        :maxlength="textLimit"
        :min="min"
        :max="max"
        :step="step"
        :placeholder="
          placeholder ??
          picker?.placeholder ??
          (type === 'email'
            ? $t('auth.emailPlaceholder')
            : type === 'url'
              ? $t('common.urlPlaceholder')
              : type === 'search'
                ? label
                : undefined)
        "
        :autocomplete="autocomplete"
        :autofocus="autofocus"
        :inputmode="inputmode ?? (temporal ? 'numeric' : undefined)"
        :required="required"
        :disabled="disabled"
        :readonly="readonly"
        :aria-invalid="controlInvalid ? 'true' : 'false'"
        :aria-describedby="ariaDescribedBy"
        @beforeinput="separateTemporalDigits"
        @focus="
          editText = picker?.formatted ?? String(model);
          focused = true;
        "
        @blur="focused = false"
        :aria-keyshortcuts="
          temporal ? shortcutAria('datePicker') : (attrs['aria-keyshortcuts'] as string | undefined)
        "
        @keydown="temporalShortcut"
      />
      <textarea
        v-else
        ref="textareaEl"
        v-bind="nativeAttrs()"
        :id="id"
        v-model="inputModel"
        class="app-input__native app-input__native--multiline"
        :class="{ 'app-input__native--autogrow': autoGrow }"
        :rows="rows"
        :maxlength="textLimit"
        :placeholder="placeholder"
        :autocomplete="autocomplete"
        :autofocus="autofocus"
        :required="required"
        :disabled="disabled"
        :readonly="readonly"
        :aria-invalid="controlInvalid ? 'true' : 'false'"
        :aria-describedby="ariaDescribedBy"
        @input="resizeTextarea"
        @scroll.passive="syncRules"
        @focus="focused = true"
        @blur="focused = false"
      />
      <AppTemporalPicker
        v-if="temporal"
        ref="picker"
        v-model="model"
        :input="inputEl"
        :mode="temporal"
        :disabled="disabled"
        :readonly="readonly"
        :min="typeof min === 'string' ? min : undefined"
        :max="typeof max === 'string' ? max : undefined"
        :step="step === undefined ? undefined : Number(step)"
      />
      <AppStepButton
        v-if="showStepper"
        class="app-input__step"
        direction="up"
        variant="ghost"
        :field-label="label"
        :disabled="stepDisabled('up')"
        @click="stepNumber('up', $event)"
      />
      <span
        v-if="$slots.trailing"
        class="app-input__affix app-input__affix--trailing"
      >
        <slot name="trailing" />
      </span>
    </div>
    <p
      v-if="fieldError"
      :id="`${id}-error`"
      class="app-input__message app-input__message--error"
    >
      {{ fieldError }}
    </p>
    <p
      v-else-if="hint"
      :id="`${id}-hint`"
      class="app-input__message"
    >
      {{ hint }}
    </p>
  </div>
</template>

<style scoped>
.app-input {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--space-6);
  width: 100%;
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.app-input__label {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-input__required {
  color: var(--danger);
  margin-left: var(--space-2);
  transition: var(--theme-transition);
}

.app-input__control {
  display: flex;
  cursor: text;
  align-items: center;
  min-width: 0;
  gap: var(--gap-s);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  font-family: var(--type-body-large-family), var(--font-sans);
  font-size: var(--type-body-large-size);
  letter-spacing: var(--type-body-large-tracking);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-weight);
  transition: var(--theme-transition);
}

.app-input__control--s {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  box-sizing: border-box;
  --app-input-padding-block: var(--pad-input-s-vertical);
  --app-input-padding-inline: var(--pad-input-s-horizontal);
  --app-input-height: var(--control-size-s);
  min-height: var(--app-input-height);
  padding-inline: var(--app-input-padding-inline);
}

.app-input__control--m {
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  box-sizing: border-box;
  --app-input-padding-block: var(--pad-input-m-vertical);
  --app-input-padding-inline: var(--pad-input-m-horizontal);
  --app-input-height: var(--control-size-m);
  min-height: var(--app-input-height);
  padding-inline: var(--app-input-padding-inline);
}

.app-input__control--l {
  box-sizing: border-box;
  --app-input-padding-block: var(--pad-input-l-vertical);
  --app-input-padding-inline: var(--pad-input-l-horizontal);
  --app-input-height: var(--control-size-l);
  min-height: var(--app-input-height);
  padding-inline: var(--app-input-padding-inline);
}

.app-input__control:not(.app-input__control--error):has(> .app-input__native:focus) {
  border-color: var(--focus-border);
}

.app-input__control:hover:not(.app-input__control--disabled, :focus-within) {
  background: var(--surface-hover);
}

.app-input__control:has(> .app-input__native:focus-visible) {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-input__control--error {
  border-color: var(--danger);
  transition: var(--theme-transition);
}

.app-input__control--multiline {
  height: auto;
  align-items: stretch;
  padding-block: var(--app-input-padding-block);
}

.app-input__control--autogrow {
  align-items: center;
  padding-block: 0;
}

.app-input__control--ruled {
  position: relative;
}

.app-input__rule-metric {
  position: absolute;
  block-size: 1lh;
  inline-size: 0;
  visibility: hidden;
  pointer-events: none;
}

.app-input__rules {
  position: absolute;
  inset-inline: var(--app-input-padding-inline);
  inset-block-start: calc(var(--app-input-padding-block) + var(--space-2));
  inline-size: calc(100% - var(--app-input-padding-inline) * 2);
  block-size: calc(100% - (var(--app-input-padding-block) + var(--space-2)) * 2);
  pointer-events: none;
  overflow: clip;
}

.app-input__rules-grid {
  --app-input-rule-offset: 0px;
  display: grid;
  grid-auto-rows: 1lh;
  transform: translateY(var(--app-input-rule-offset));
}

.app-input__control--ruled > .app-input__native {
  position: relative;
}

.app-input__rule {
  border-block-end: var(--control-stroke) solid color-mix(in srgb, var(--border) 64%, transparent);
}

.app-input__native--multiline {
  width: 100%;
  resize: vertical;
  min-height: calc(var(--control-h-l) + var(--space-16));
  padding-block: var(--space-2);
}

.app-input__native--autogrow {
  box-sizing: border-box;
  min-height: var(--app-input-height);
  max-height: max(var(--app-input-height), 23dvh);
  margin-block: calc(-1 * var(--control-stroke));
  padding-block: max(var(--space-2), (var(--app-input-height) - 1lh) / 2);
  resize: none;
}

.app-input__control--disabled {
  background: var(--disabled-surface);
  border-color: var(--disabled-border);
  transition: var(--theme-transition);
}

.app-input__native {
  flex: 1;
  min-width: 0;
  border: none;
  background: transparent;
  font: inherit;
  color: var(--text-1);
  outline: none;
  transition: var(--theme-transition);
}

input.app-input__native {
  padding: var(--app-input-padding-block) 0;
}

.app-input__control--stepper,
.app-input__control--centered:has(> .app-input__affix) {
  gap: var(--space-4);
  padding-inline: var(--space-4);
}

.app-input__control--temporal {
  /* Affix targets can extend to the outer field edge, but their paint stays inside the stroke. */
  overflow: clip;
}

.app-input__step {
  margin-block: calc(-1 * var(--control-stroke));
}

.app-input__control--centered input {
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.app-input__control--stepper input {
  appearance: textfield;
}

.app-input__control--stepper input::-webkit-inner-spin-button,
.app-input__control--stepper input::-webkit-outer-spin-button {
  appearance: none;
  margin: 0;
}

.app-input__control:has(> .app-input__affix--trailing)
  > input[type='search']::-webkit-search-cancel-button {
  display: none;
}

.app-input__control:has(> .app-input__affix--trailing) > input[type='password']::-ms-reveal,
.app-input__control:has(> .app-input__affix--trailing) > input[type='password']::-ms-clear {
  display: none;
}

.app-input__native::placeholder {
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-input__native:focus-visible {
  outline: none;
  box-shadow: none;
}
/* Style committed autofill values; Chromium owns the font of its suggestion preview. */
.app-input__native:is(:autofill, :-webkit-autofill) {
  box-shadow: 0 0 0 1000px var(--surface) inset;
  -webkit-text-fill-color: var(--text-1);
  caret-color: var(--text-1);
}
.app-input__native:disabled {
  color: var(--disabled-text);
  cursor: not-allowed;
  transition: var(--theme-transition);
}

.app-input__affix {
  display: inline-flex;
  align-items: center;
  margin-block: calc(-1 * var(--control-stroke));
  color: var(--text-3);
  transition: var(--theme-transition);
}

.app-input__affix:empty {
  display: none;
}

.app-input__message {
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-3);
  transition: var(--theme-transition);
}

.app-input__message--error {
  color: var(--danger-text);
  transition: var(--theme-transition);
}
</style>
