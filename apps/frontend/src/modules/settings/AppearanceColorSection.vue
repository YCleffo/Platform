<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { type Appearance, type ColorMode, type FontFamilyKey } from '@/app/appearance';
import {
  PALETTE_PRESETS,
  accentControlColors,
  contrastRatio,
  normalizeHex,
  type PalettePreset,
} from '@/app/theme/palette';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';

const props = defineProps<{
  appearance: Readonly<Appearance>;
  resolvedTheme: 'light' | 'dark';
}>();
const emit = defineEmits<{ update: [patch: Partial<Appearance>] }>();
const { t } = useI18n();

const colorModes: ColorMode[] = ['default', 'accent', 'custom', 'monochrome'];
const fontFamilies: FontFamilyKey[] = ['inter', 'roboto', 'mono', 'system', 'serif'];
const fontOptions = computed(() =>
  fontFamilies.map((font) => ({ value: font, label: t(`appearance.font_${font}`) })),
);

const liveContrast = computed(() => {
  const { text, fill, hover, pressed } = accentControlColors(
    props.appearance.accentColor,
    props.resolvedTheme === 'dark',
  );
  const ratio = Math.min(
    contrastRatio(text, fill),
    contrastRatio(text, hover),
    contrastRatio(text, pressed),
  );
  return {
    ratio: ratio.toFixed(1),
    level: ratio >= 7 ? 'AAA' : 'AA',
  };
});

function isColorPresetActive(preset: PalettePreset): boolean {
  if (props.appearance.colorMode !== preset.mode) return false;
  if (preset.mode === 'default') return true;
  return props.appearance.accentColor.toUpperCase() === preset.accent.toUpperCase();
}

function applyColorPreset(preset: PalettePreset): void {
  const patch: Partial<Appearance> = {
    colorMode: preset.mode,
    accentColor: preset.accent,
  };
  if (preset.background) patch.backgroundColor = preset.background;
  emit('update', patch);
}

function onNativeColor(key: 'accentColor' | 'backgroundColor', event: Event): void {
  const value = (event.target as HTMLInputElement).value.toUpperCase();
  emit('update', key === 'accentColor' ? { accentColor: value } : { backgroundColor: value });
}

function commitHex(key: 'accentColor' | 'backgroundColor', event: Event): void {
  const input = event.target as HTMLInputElement;
  const value = normalizeHex(input.value, props.appearance[key]);
  input.value = value;
  emit('update', key === 'accentColor' ? { accentColor: value } : { backgroundColor: value });
}

function fontChange(value: string | string[]): void {
  if (typeof value === 'string' && fontFamilies.includes(value as FontFamilyKey)) {
    emit('update', { fontFamily: value as FontFamilyKey });
  }
}
</script>

<template>
  <AppCard>
    <h2 class="appearance-section-title">{{ $t('appearance.colorSection') }}</h2>
    <h3 class="appearance-view__presets-title">{{ $t('appearance.colorPresets') }}</h3>
    <div
      class="appearance-palettes"
      role="group"
      :aria-label="$t('appearance.colorPresets')"
    >
      <button
        v-for="preset in PALETTE_PRESETS"
        :key="preset.id"
        type="button"
        class="appearance-palette-chip"
        :aria-pressed="isColorPresetActive(preset)"
        @click="applyColorPreset(preset)"
      >
        <span
          class="appearance-palette-chip__swatch"
          :style="{ backgroundColor: preset.accent }"
          aria-hidden="true"
        />
        <span class="appearance-palette-chip__label">
          {{ $t(`appearance.presetPalette_${preset.id}`) }}
        </span>
      </button>
    </div>

    <fieldset class="appearance-view__fieldset">
      <legend>{{ $t('appearance.colorMode') }}</legend>
      <div class="appearance-view__choices appearance-view__choices--color-mode">
        <label
          v-for="mode in colorModes"
          :key="mode"
          class="appearance-choice"
          :class="{ 'appearance-choice--selected': appearance.colorMode === mode }"
        >
          <input
            type="radio"
            name="appearance-color-mode"
            :value="mode"
            :checked="appearance.colorMode === mode"
            @change="emit('update', { colorMode: mode })"
          />
          <span>{{ $t(`appearance.colorMode_${mode}`) }}</span>
        </label>
      </div>
      <p class="appearance-view__note appearance-view__mode-hint">
        {{ $t('appearance.colorModeHint') }}
      </p>
    </fieldset>

    <div
      v-if="appearance.colorMode !== 'default'"
      class="appearance-color-pickers"
    >
      <div class="appearance-color-field">
        <label
          for="appearance-accent-picker"
          class="appearance-view__select-label"
        >
          {{ $t('appearance.accentColor') }}
        </label>
        <div class="appearance-color-row">
          <input
            id="appearance-accent-picker"
            type="color"
            class="appearance-color-native"
            :value="appearance.accentColor"
            @input="onNativeColor('accentColor', $event)"
          />
          <AppInput
            id="appearance-accent-hex"
            :model-value="appearance.accentColor"
            :label="$t('appearance.accentColor')"
            maxlength="7"
            @change="commitHex('accentColor', $event)"
          />
        </div>
      </div>

      <div
        v-if="appearance.colorMode === 'custom'"
        class="appearance-color-field"
      >
        <label
          for="appearance-bg-picker"
          class="appearance-view__select-label"
        >
          {{ $t('appearance.backgroundColor') }}
        </label>
        <div class="appearance-color-row">
          <input
            id="appearance-bg-picker"
            type="color"
            class="appearance-color-native"
            :value="appearance.backgroundColor"
            @input="onNativeColor('backgroundColor', $event)"
          />
          <AppInput
            id="appearance-bg-hex"
            :model-value="appearance.backgroundColor"
            :label="$t('appearance.backgroundColor')"
            maxlength="7"
            @change="commitHex('backgroundColor', $event)"
          />
        </div>
      </div>
    </div>

    <p
      v-if="appearance.colorMode !== 'default'"
      class="appearance-view__note appearance-contrast-badge"
    >
      <AppBadge variant="neutral">
        {{ $t('appearance.contrastBadge', liveContrast) }}
      </AppBadge>
    </p>

    <label
      class="appearance-view__select-label"
      for="appearance-font-family"
    >
      {{ $t('appearance.fontFamily') }}
    </label>
    <AppDropdown
      id="appearance-font-family"
      :model-value="appearance.fontFamily"
      :label="$t('appearance.fontFamily')"
      :options="fontOptions"
      @update:model-value="fontChange"
    />
  </AppCard>
</template>

<style scoped>
.appearance-section-title {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin-bottom: var(--space-16);
}
.appearance-view__presets-title {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  margin-bottom: var(--space-8);
}
.appearance-palettes {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 138px), 1fr));
  gap: var(--gap-s);
  margin: var(--space-12) 0 var(--space-20);
}
.appearance-palette-chip {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-8) var(--space-10);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  color: var(--text-1);
  cursor: pointer;
  min-width: 0;
  text-align: left;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}
.appearance-palette-chip:hover {
  background: var(--surface-hover);
}
.appearance-palette-chip[aria-pressed='true'] {
  border-color: var(--accent);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: var(--type-body-small-emphasis-weight);
}
.appearance-palette-chip__swatch {
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  border-radius: var(--radius-circle);
  border: 1px solid var(--border-strong);
}
.appearance-palette-chip__label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.appearance-view__fieldset {
  border: 0;
  padding: 0;
  margin: 0 0 var(--space-20);
  min-width: 0;
}
.appearance-view__fieldset legend,
.appearance-view__select-label {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.appearance-view__fieldset legend {
  margin-bottom: var(--space-12);
}
.appearance-view__choices {
  display: grid;
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(88px * var(--ui-font-scale))), 1fr)
  );
  gap: var(--gap-s);
}
.appearance-view__choices--color-mode {
  display: flex;
  flex-wrap: wrap;
}
.appearance-view__choices--color-mode .appearance-choice {
  flex: 1 1 max-content;
}
.appearance-choice {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--gap-s);
  padding: var(--space-12) var(--space-8);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  cursor: pointer;
  color: var(--text-2);
  min-width: 0;
  text-align: center;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  overflow-wrap: normal;
  hyphens: none;
  transition: var(--theme-transition);
}
.appearance-choice input {
  position: absolute;
  opacity: 0;
  inset: 0;
  margin: 0;
  width: 100%;
  height: 100%;
  cursor: pointer;
}
.appearance-choice:has(:focus-visible) {
  border-color: var(--focus-border);
  transition: var(--theme-transition);
}
.appearance-choice--selected {
  color: var(--accent-text);
  background: var(--accent-soft);
  border-color: var(--accent);
  transition: var(--theme-transition);
}
.appearance-view__mode-hint {
  margin-top: var(--space-8);
}
.appearance-color-pickers {
  display: grid;
  gap: var(--space-16);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  margin-bottom: var(--space-16);
}
.appearance-color-field {
  display: grid;
  gap: var(--space-6);
  min-width: 0;
}
.appearance-color-row {
  display: grid;
  grid-template-columns: 44px minmax(0, 1fr);
  gap: var(--space-8);
  align-items: end;
}
.appearance-color-native {
  width: 44px;
  height: 44px;
  padding: var(--space-2);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  cursor: pointer;
}
.appearance-contrast-badge {
  margin-bottom: var(--space-16);
}
.appearance-view__select-label {
  display: block;
  margin-bottom: var(--space-8);
}
.appearance-view__note {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
</style>
