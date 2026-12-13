<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  DEFAULT_APPEARANCE,
  type Appearance,
  type ColorMode,
  type FontFamilyKey,
} from '@/app/appearance';
import {
  PALETTE_PRESETS,
  SURFACE_CONTRAST,
  palettePresetById,
  type PalettePreset,
} from '@/app/theme/palette';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppColorField from '@/shared/ui/fields/AppColorField.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';

const props = defineProps<{
  appearance: Readonly<Appearance>;
  showReset: boolean;
}>();
const emit = defineEmits<{
  update: [patch: Partial<Appearance>];
  palettePreset: [preset: PalettePreset];
  palettePreview: [id?: string];
  reset: [];
  beginEdit: [];
  endEdit: [];
}>();
const { t } = useI18n();

const colorModes: ColorMode[] = ['monochrome', 'custom'];
const colorModeOptions = computed(() =>
  colorModes.map((mode) => ({ value: mode, label: t(`appearance.colorMode_${mode}`) })),
);
function selectColorMode(value: string): void {
  const colorMode = colorModes.find((mode) => mode === value);
  if (colorMode) emit('update', { colorMode });
}
const fontFamilies: FontFamilyKey[] = ['inter', 'roboto', 'mono', 'system', 'serif'];
const fontOptions = computed(() =>
  fontFamilies.map((font) => ({ value: font, label: t(`appearance.font_${font}`) })),
);

const colorFields = computed(() => {
  const fields = [
    { key: 'accentColor', id: 'accent' },
    { key: 'backgroundColor', id: 'bg' },
  ] as const;
  return props.appearance.colorMode === 'custom' ? fields : fields.slice(0, 1);
});

const paletteField = ref<HTMLElement>();
const paletteOptions = computed(() =>
  PALETTE_PRESETS.map(({ id }) => ({ value: id, label: t(`appearance.presetPalette_${id}`) })),
);

function choosePalette(value: string | string[]): void {
  const preset = palettePresetById(value);
  if (preset) emit('palettePreset', preset);
}

function swatch(value: string): Record<string, string> {
  const preset = palettePresetById(value);
  return preset
    ? {
        '--palette-swatch-accent': preset.accent,
        '--palette-swatch-background': preset.background ?? preset.accent,
      }
    : {};
}

async function resetColors(): Promise<void> {
  emit('reset');
  await nextTick();
  paletteField.value
    ?.querySelector<HTMLButtonElement>('#appearance-palette')
    ?.focus({ preventScroll: true });
}

function updateColor(key: 'accentColor' | 'backgroundColor', color: string): void {
  emit('update', {
    [key]: color,
    colorMode: props.appearance.colorMode === 'default' ? 'monochrome' : props.appearance.colorMode,
  });
}

function fontChange(value: string | string[]): void {
  if (typeof value === 'string' && fontFamilies.includes(value as FontFamilyKey)) {
    emit('update', { fontFamily: value as FontFamilyKey });
  }
}
</script>

<template>
  <AppSettingsSection
    :title="$t('appearance.colorSection')"
    :help="$t('appearance.colorModeHint')"
  >
    <template #actions>
      <AppButton
        id="appearance-reset-colors"
        :class="{ 'layout-hidden': !showReset }"
        :aria-hidden="!showReset || undefined"
        :disabled="!showReset"
        variant="ghost"
        icon="restart"
        :label="$t('appearance.resetColors')"
        size="xs"
        @click="resetColors"
      />
    </template>
    <div
      ref="paletteField"
      class="appearance-palette"
    >
      <AppDropdown
        id="appearance-palette"
        :label="$t('appearance.colorPresets')"
        :placeholder="$t('appearance.customPalette')"
        :model-value="appearance.palettePresetId ?? ''"
        :options="paletteOptions"
        :visible-rows="7"
        preview-after-scroll
        searchable
        @update:model-value="choosePalette"
        @option-hover="emit('palettePreview', $event ?? undefined)"
      >
        <template #option-leading="{ value }">
          <span
            class="appearance-palette__swatch"
            :style="swatch(value)"
            aria-hidden="true"
          />
        </template>
      </AppDropdown>
    </div>

    <AppRadioGroup
      class="appearance-color-mode"
      name="appearance-color-mode"
      variant="segmented"
      hide-label
      :label="$t('appearance.colorMode')"
      :model-value="appearance.colorMode"
      :options="colorModeOptions"
      @update:model-value="selectColorMode"
    />

    <div class="appearance-color-pickers">
      <AppColorField
        v-for="{ key, id } in colorFields"
        :id="`appearance-${id}`"
        :key="key"
        :label="$t(`appearance.${key}`)"
        :model-value="appearance[key]"
        @update:model-value="updateColor(key, $event)"
        @start="emit('beginEdit')"
        @end="emit('endEdit')"
      />
    </div>
    <AppDisclosure
      id="appearance-contrast-controls"
      :label="$t('appearance.contrastControls')"
      divided
    >
      <AppRange
        id="appearance-surface-contrast"
        :label="$t('appearance.surfaceContrast')"
        :model-value="appearance.surfaceContrast"
        :min="SURFACE_CONTRAST.min"
        :max="SURFACE_CONTRAST.max"
        :step="SURFACE_CONTRAST.step"
        :default-value="DEFAULT_APPEARANCE.surfaceContrast"
        suffix="%"
        @update:model-value="emit('update', { surfaceContrast: $event })"
        @start="emit('beginEdit')"
        @end="emit('endEdit')"
      />
    </AppDisclosure>
    <AppSettingsRow
      :label="$t('appearance.fontFamily')"
      label-for="appearance-font-family"
      control-width="full"
    >
      <AppDropdown
        id="appearance-font-family"
        :model-value="appearance.fontFamily"
        :label="$t('appearance.fontFamily')"
        :options="fontOptions"
        @update:model-value="fontChange"
      />
    </AppSettingsRow>
  </AppSettingsSection>
</template>

<style scoped>
.appearance-palette {
  margin-bottom: var(--space-12);
}
.appearance-palette__swatch {
  --palette-swatch-accent: var(--accent);
  --palette-swatch-background: var(--accent);
  display: inline-block;
  background: var(--palette-swatch-accent);
  inline-size: var(--space-16);
  block-size: var(--space-16);
  flex-shrink: 0;
  border-radius: var(--radius-circle);
  border: var(--control-stroke) solid var(--border-strong);
  overflow: clip;
}
.appearance-palette__swatch::after {
  content: '';
  display: block;
  height: 100%;
  background: var(--palette-swatch-background);
  clip-path: polygon(100% 0, 100% 100%, 0 100%);
}
.appearance-color-mode {
  margin-bottom: var(--space-12);
}
.appearance-color-pickers {
  display: grid;
  gap: var(--space-16);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  margin-bottom: var(--space-12);
}
</style>
