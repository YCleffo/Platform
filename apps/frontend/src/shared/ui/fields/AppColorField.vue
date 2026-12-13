<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppInput from './AppInput.vue';
import AppDialog from '../overlays/AppDialog.vue';
import { vTooltip } from '../overlays/tooltip';
import {
  hexToRgb,
  hsvToRgb,
  normalizeHex,
  parseColor,
  rgbToHex,
  rgbToHsv,
  type Hsv,
  type Rgb,
} from '@/shared/formatting/color';

const props = defineProps<{ id: string; label: string }>();
const model = defineModel<string>({ required: true });
const emit = defineEmits<{ start: []; end: [] }>();
const { t } = useI18n();
const open = ref(false);
const text = ref(model.value);
const invalid = ref(false);
const hsv = reactive<Hsv>(rgbToHsv(hexToRgb(normalizeHex(model.value, '#2260FF'))));
const rgb = computed(() => hexToRgb(model.value));
const displayRgb = computed(() => `rgb(${rgb.value.r}, ${rgb.value.g}, ${rgb.value.b})`);
const channels = ['r', 'g', 'b'] as const;
const sliders = [
  { key: 'h', label: 'colorPicker.hue', max: 360 },
  { key: 's', label: 'colorPicker.saturation', max: 100 },
  { key: 'v', label: 'colorPicker.brightness', max: 100 },
] as const;
let pointer: { id: number; kind: 'plane' | 'wheel' } | undefined;

const planeColumns = 16;
const planeRows = 10;
const planeSwatches = computed(() =>
  Array.from({ length: planeColumns * planeRows }, (_, index) =>
    rgbToHex(
      hsvToRgb({
        h: hsv.h,
        s: (index % planeColumns) / (planeColumns - 1),
        v: 1 - Math.floor(index / planeColumns) / (planeRows - 1),
      }),
    ),
  ),
);
function wheelPosition(hue: number) {
  const angle = (hue * Math.PI) / 180;
  return { left: `${50 + Math.cos(angle) * 40}%`, top: `${50 + Math.sin(angle) * 40}%` };
}
const wheelSwatches = Array.from({ length: 12 }, (_, index) => {
  const h = index * 30;
  return { ...wheelPosition(h), backgroundColor: rgbToHex(hsvToRgb({ h, s: 1, v: 1 })) };
});
const base = computed(() => rgbToHex(hsvToRgb({ h: hsv.h, s: 1, v: 1 })));
const grades = computed(() => {
  const wheelPoint = wheelPosition(hsv.h);
  return {
    '--picker-hue': base.value,
    '--picker-color': model.value,
    '--picker-x': `${hsv.s * 100}%`,
    '--picker-y': `${(1 - hsv.v) * 100}%`,
    '--picker-wheel-x': wheelPoint.left,
    '--picker-wheel-y': wheelPoint.top,
  };
});
watch(model, (value) => {
  if (rgbToHex(hsvToRgb(hsv)) !== value) {
    const next = rgbToHsv(hexToRgb(normalizeHex(value, '#2260FF')));
    if (!next.s) next.h = hsv.h;
    Object.assign(hsv, next);
  }
  text.value = value;
  invalid.value = false;
});
watch(open, (value) => {
  pointer = undefined;
  if (value) emit('start');
  else emit('end');
});

onBeforeUnmount(() => {
  if (open.value) emit('end');
});

function editText(value: string | number): void {
  text.value = String(value);
  invalid.value = false;
}

function commitText(): void {
  const value = parseColor(text.value);
  invalid.value = !value;
  if (!value) return;
  text.value = value;
  model.value = value;
}
function update(patch: Partial<Hsv>): void {
  Object.assign(hsv, patch);
  const value = rgbToHex(hsvToRgb(hsv));
  model.value = value;
  text.value = value;
  invalid.value = false;
}
function updateChannel(channel: keyof Rgb, event: Event): void {
  const el = event.currentTarget as HTMLInputElement;
  const raw = el.valueAsNumber;
  if (!Number.isFinite(raw)) {
    el.value = String(rgb.value[channel]);
    return;
  }
  const value = Math.min(255, Math.max(0, Math.round(raw)));
  el.value = String(value);
  model.value = rgbToHex({ ...rgb.value, [channel]: value });
}
function movePointer(event: PointerEvent): void {
  const area = event.currentTarget;
  if (pointer?.id !== event.pointerId || !(area instanceof HTMLElement)) return;
  const rect = area.getBoundingClientRect();
  if (!rect.width || !rect.height) return;
  const x = (event.clientX - rect.left) / rect.width;
  const y = (event.clientY - rect.top) / rect.height;
  if (pointer.kind === 'wheel') {
    if (Math.hypot(x - 0.5, y - 0.5) < 0.1) return;
    update({ h: ((Math.atan2(y - 0.5, x - 0.5) * 180) / Math.PI + 360) % 360 });
  } else {
    update({ s: Math.min(1, Math.max(0, x)), v: 1 - Math.min(1, Math.max(0, y)) });
  }
}
function startPointer(kind: 'plane' | 'wheel', event: PointerEvent): void {
  const area = event.currentTarget;
  if (!event.isPrimary || event.button !== 0 || !(area instanceof HTMLElement)) return;
  pointer = { id: event.pointerId, kind };
  area.setPointerCapture(event.pointerId);
  movePointer(event);
}
function endPointer(event: PointerEvent): void {
  if (event.pointerId === pointer?.id) pointer = undefined;
}
</script>

<template>
  <div class="app-color-field">
    <label :for="`${props.id}-hex`">{{ props.label }}</label>
    <div class="app-color-field__row">
      <button
        v-tooltip="true"
        :id="`${props.id}-picker`"
        class="app-color-field__swatch"
        :style="{ '--picker-color': model }"
        :aria-label="t('colorPicker.edit', { label: props.label })"
        aria-haspopup="dialog"
        :aria-expanded="open"
        type="button"
        @click="open = true"
      />
      <AppInput
        :id="`${props.id}-hex`"
        :model-value="text"
        :label="props.label"
        :error="invalid ? t('colorPicker.invalid') : undefined"
        spellcheck="false"
        autocomplete="off"
        hide-label
        @update:model-value="editText"
        @change="commitText"
        @keydown.enter.prevent="commitText"
      />
    </div>
    <AppDialog
      v-model="open"
      :title="props.label"
      size="s"
    >
      <div
        class="app-color-editor"
        :style="grades"
      >
        <div
          class="app-color-editor__paint"
          aria-hidden="true"
        >
          <div
            class="app-color-editor__plane"
            :style="{ gridTemplateColumns: `repeat(${planeColumns}, minmax(0, 1fr))` }"
            @pointerdown="startPointer('plane', $event)"
            @pointermove="movePointer"
            @pointerup="endPointer"
            @pointercancel="endPointer"
            @lostpointercapture="endPointer"
          >
            <span
              v-for="(color, index) in planeSwatches"
              :key="index"
              class="app-color-editor__swatch"
              :style="{ backgroundColor: color }"
            />
            <span class="app-color-editor__point" />
          </div>
          <div
            class="app-color-editor__wheel"
            @pointerdown="startPointer('wheel', $event)"
            @pointermove="movePointer"
            @pointerup="endPointer"
            @pointercancel="endPointer"
            @lostpointercapture="endPointer"
          >
            <span
              v-for="(swatch, index) in wheelSwatches"
              :key="index"
              class="app-color-editor__wheel-swatch"
              :style="swatch"
            />
            <span class="app-color-editor__point" />
          </div>
        </div>
        <div
          v-for="{ key, label: control, max } in sliders"
          :key="key"
          class="app-color-editor__line"
        >
          <label :for="`${props.id}-${key}`">{{ t(control) }}</label>
          <output
            :for="`${props.id}-${key}`"
            aria-hidden="true"
          >
            {{ Math.round(hsv[key] * (key === 'h' ? 1 : 100)) }}{{ key === 'h' ? '\u00b0' : '%' }}
          </output>
          <input
            :id="`${props.id}-${key}`"
            type="range"
            min="0"
            :max="max"
            :aria-valuetext="`${Math.round(hsv[key] * (key === 'h' ? 1 : 100))}${key === 'h' ? '\u00b0' : '%'}`"
            :value="Math.round(hsv[key] * (key === 'h' ? 1 : 100))"
            @input="
              update({
                [key]: ($event.target as HTMLInputElement).valueAsNumber / (key === 'h' ? 1 : 100),
              })
            "
          />
        </div>
        <div class="app-color-editor__channels">
          <AppInput
            v-for="channel in channels"
            :id="`${props.id}-${channel}`"
            :key="channel"
            :label="t(`colorPicker.${channel}`)"
            :model-value="rgb[channel]"
            type="number"
            min="0"
            max="255"
            @change="updateChannel(channel, $event)"
          />
        </div>
        <AppInput
          :id="`${props.id}-editor-hex`"
          :model-value="text"
          :label="t('colorPicker.hex')"
          :error="invalid ? t('colorPicker.invalid') : undefined"
          spellcheck="false"
          autocomplete="off"
          @update:model-value="editText"
          @change="commitText"
          @keydown.enter.prevent="commitText"
        />
        <div class="app-color-editor__readout">
          <span
            class="app-color-editor__sample"
            aria-hidden="true"
          />
          <code>{{ displayRgb }}</code>
        </div>
      </div>
    </AppDialog>
  </div>
</template>

<style scoped>
.app-color-field,
.app-color-editor,
.app-color-editor__line {
  display: grid;
  gap: var(--space-6);
  min-width: 0;
}
.app-color-field,
.app-color-editor {
  --picker-color: var(--accent);
}
.app-color-field label,
.app-color-editor__line {
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-tracking);
}
.app-color-field__row {
  display: grid;
  grid-template-columns: var(--control-size-m) minmax(0, 1fr);
  gap: var(--space-8);
  align-items: start;
}
.app-color-field__swatch {
  width: var(--control-size-m);
  min-height: var(--control-size-m);
  background: var(--picker-color);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
}
.app-color-field__swatch:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}
.app-color-editor {
  --picker-hue: var(--accent);
  --picker-x: 0%;
  --picker-y: 0%;
  --picker-wheel-x: 93%;
  --picker-wheel-y: 50%;
  --picker-wheel-size: clamp(44px, 15vw, 64px);
  --picker-thumb: var(--icon-s);
  --picker-rail: calc(var(--picker-thumb) / 2);
  gap: var(--space-12);
}
.app-color-editor__paint {
  display: grid;
  grid-template-columns: minmax(0, 1fr) var(--picker-wheel-size);
  align-items: center;
  gap: var(--space-12);
}
.app-color-editor__wheel {
  position: relative;
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  touch-action: none;
  cursor: crosshair;
}
.app-color-editor__wheel-swatch {
  position: absolute;
  inline-size: 17%;
  aspect-ratio: 1;
  translate: -50% -50%;
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-circle);
  pointer-events: none;
}
.app-color-editor__wheel .app-color-editor__point {
  inset-inline-start: var(--picker-wheel-x);
  inset-block-start: var(--picker-wheel-y);
  background: var(--picker-hue);
}
.app-color-editor__plane {
  position: relative;
  display: grid;
  grid-auto-rows: minmax(0, 1fr);
  min-width: 0;
  width: 100%;
  min-height: 112px;
  aspect-ratio: 2;
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  overflow: hidden;
  touch-action: none;
  cursor: crosshair;
}
.app-color-editor__swatch {
  pointer-events: none;
}
.app-color-editor__point {
  /* The two-tone marker must remain visible over any color being edited. */
  --picker-marker-ring: var(--color-white);
  --picker-marker-edge: var(--color-black);
  position: absolute;
  inset-inline-start: clamp(
    calc(var(--picker-thumb) / 2),
    var(--picker-x),
    calc(100% - var(--picker-thumb) / 2)
  );
  inset-block-start: clamp(
    calc(var(--picker-thumb) / 2),
    var(--picker-y),
    calc(100% - var(--picker-thumb) / 2)
  );
  translate: -50% -50%;
  width: var(--picker-thumb);
  height: var(--picker-thumb);
  border: calc(2 * var(--control-stroke)) solid var(--picker-marker-ring);
  border-radius: var(--radius-circle);
  background: var(--picker-color);
  box-shadow: 0 0 0 var(--control-stroke) var(--picker-marker-edge);
  pointer-events: none;
}
.app-color-editor__line {
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--space-2) var(--space-8);
}
.app-color-editor__line output {
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.app-color-editor__line input {
  grid-column: 1 / -1;
  appearance: none;
  width: 100%;
  height: var(--control-h-s);
  margin: 0;
  border-radius: var(--radius-circle);
  background: transparent;
  cursor: pointer;
}
.app-color-editor__line input::-webkit-slider-runnable-track {
  height: var(--picker-rail);
  border-radius: var(--radius-circle);
  background: var(--border-strong);
}
.app-color-editor__line input::-moz-range-track {
  height: var(--picker-rail);
  border-radius: var(--radius-circle);
  background: var(--border-strong);
}
.app-color-editor__line input::-webkit-slider-thumb {
  appearance: none;
  margin-top: calc((var(--picker-rail) - var(--picker-thumb)) / 2);
  width: var(--picker-thumb);
  height: var(--picker-thumb);
  border: var(--control-stroke-strong) solid var(--focus-border);
  border-radius: var(--radius-circle);
  background: var(--surface);
}
.app-color-editor__line input::-moz-range-thumb {
  width: calc(var(--picker-thumb) - 2 * var(--control-stroke-strong));
  height: calc(var(--picker-thumb) - 2 * var(--control-stroke-strong));
  border: var(--control-stroke-strong) solid var(--focus-border);
  border-radius: var(--radius-circle);
  background: var(--surface);
}
.app-color-editor__channels {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--space-8);
}
.app-color-editor__readout {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  color: var(--text-2);
}
.app-color-editor__sample {
  width: var(--icon-m);
  height: var(--icon-m);
  flex: none;
  border-radius: var(--radius-circle);
  border: var(--control-stroke) solid var(--border-strong);
  background: var(--picker-color);
}
@media (forced-colors: active) {
  .app-color-editor__plane,
  .app-color-editor__wheel,
  .app-color-editor__sample,
  .app-color-field__swatch {
    forced-color-adjust: none;
  }
  .app-color-editor__line input {
    appearance: auto;
  }
}
</style>
