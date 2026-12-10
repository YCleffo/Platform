<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  BLOCK_GAP,
  DEFAULT_APPEARANCE,
  useAppearance,
  type AppearancePreset,
  type Density,
} from '@/app/appearance';
import { resetLocale, setLocale, useLocalePreference } from '@/shared/i18n';
import { useTheme } from '@/app/theme';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppearanceThemeSection from './AppearanceThemeSection.vue';
import AppearanceColorSection from './AppearanceColorSection.vue';
import AppearanceMotionSection from './AppearanceMotionSection.vue';

const { t, locale } = useI18n();
const {
  appearance,
  updateAppearance,
  systemReduced,
  transparencyRestricted,
  applyPreset,
  activePreset,
  beginEdit,
  endEdit,
  isDefault,
  hasPaletteColorOverrides,
  resetPalette,
  applyPalettePreset,
  previewPalettePreset,
  resetAppearance,
} = useAppearance();

const { theme, setTheme } = useTheme();
const { isDeviceLocale } = useLocalePreference();
const controls = ref<HTMLElement>();
onBeforeUnmount(() => previewPalettePreset());
const confirmReset = ref(false);
const showResetAll = computed(
  () => !isDefault.value || theme.value !== 'system' || !isDeviceLocale.value,
);

async function resetAll(): Promise<void> {
  confirmReset.value = false;
  resetAppearance();
  setTheme('system');
  resetLocale();
  await nextTick();
  controls.value?.querySelector<HTMLButtonElement>('#appearance-language')?.focus();
}
const densities: Density[] = ['compact', 'comfortable', 'spacious'];
const densityOptions = computed(() =>
  densities.map((density) => ({ value: density, label: t(`appearance.density_${density}`) })),
);
function selectDensity(value: string): void {
  const density = densities.find((option) => option === value);
  if (density) updateAppearance({ density });
}
const presets: AppearancePreset[] = ['default', 'compact', 'reading'];
const presetOptions = computed(() =>
  presets.map((value) => ({
    id: `appearance-preset-${value}`,
    value,
    label: t(`appearance.preset_${value}`),
  })),
);
function selectPreset(value: string): void {
  const preset = presets.find((option) => option === value);
  if (preset) applyPreset(preset);
}
const sizingGroups = [
  {
    id: 'appearance-sizing-controls',
    label: 'appearance.sizingControls',
    ranges: [
      { key: 'fontScale', id: 'font-scale', min: 0.9, max: 1.4, step: 0.05, unit: '%' },
      { key: 'radiusScale', id: 'radius-scale', min: 0, max: 1.5, step: 0.1, unit: '%' },
    ],
  },
  {
    id: 'appearance-advanced',
    label: 'appearance.advanced',
    ranges: [
      { key: 'blockGap', id: 'block-gap', ...BLOCK_GAP, unit: 'px' },
      { key: 'spacingScale', id: 'spacing-scale', min: 0.75, max: 1.25, step: 0.05, unit: '%' },
      { key: 'buttonPaddingX', id: 'button-x', min: 8, max: 32, step: 1, unit: 'px' },
      { key: 'buttonPaddingY', id: 'button-y', min: 6, max: 16, step: 1, unit: 'px' },
    ],
  },
] as const;
</script>

<template>
  <div
    ref="controls"
    class="appearance-view"
  >
    <AppearanceThemeSection
      :locale="locale"
      @update:locale="setLocale"
    />

    <AppearanceColorSection
      :appearance="appearance"
      :show-reset="hasPaletteColorOverrides"
      @update="updateAppearance"
      @palette-preset="applyPalettePreset"
      @palette-preview="previewPalettePreset"
      @reset="resetPalette"
      @begin-edit="beginEdit"
      @end-edit="endEdit"
    />

    <AppSettingsSection
      :title="$t('appearance.sizes')"
      :help="$t('appearance.presetsHint')"
    >
      <AppRadioGroup
        class="appearance-view__sizing-choice"
        name="appearance-preset"
        variant="segmented"
        hide-label
        :label="$t('appearance.presets')"
        :model-value="activePreset ?? ''"
        :options="presetOptions"
        @update:model-value="selectPreset"
      />
      <AppRadioGroup
        class="appearance-view__sizing-choice"
        name="appearance-density"
        variant="segmented"
        :label="$t('appearance.density')"
        :model-value="appearance.density"
        :options="densityOptions"
        @update:model-value="selectDensity"
      />
      <AppDisclosure
        v-for="group in sizingGroups"
        :id="group.id"
        :key="group.id"
        :label="$t(group.label)"
        divided
      >
        <AppRange
          v-for="control in group.ranges"
          :id="`appearance-${control.id}`"
          :key="control.key"
          :model-value="appearance[control.key]"
          :label="$t(`appearance.${control.key}`)"
          :min="control.min"
          :max="control.max"
          :step="control.step"
          :default-value="DEFAULT_APPEARANCE[control.key]"
          :multiplier="control.unit === '%' ? 100 : 1"
          :suffix="control.unit === '%' ? '%' : ` ${$t('appearance.pixels')}`"
          @update:model-value="updateAppearance({ [control.key]: $event })"
          @start="beginEdit"
          @end="endEdit"
        />
      </AppDisclosure>
    </AppSettingsSection>

    <AppearanceMotionSection
      :appearance="appearance"
      :system-reduced="systemReduced"
      @update="updateAppearance"
      @begin-edit="beginEdit"
      @end-edit="endEdit"
    />
    <AppSettingsSection :title="$t('appearance.readability')">
      <AppSettingsSwitchRow
        id="appearance-card-outlines"
        :label="$t('appearance.cardOutlines')"
        :help="$t('appearance.cardOutlinesHelp')"
        :model-value="appearance.cardOutlines"
        @update:model-value="updateAppearance({ cardOutlines: $event })"
      />
      <AppSettingsSwitchRow
        id="settings-note-rules"
        :label="$t('appearance.noteRules')"
        :help="$t('appearance.noteRulesHelp')"
        :model-value="appearance.noteRules"
        @update:model-value="updateAppearance({ noteRules: $event })"
      />
      <AppSettingsSwitchRow
        id="appearance-reduce-transparency"
        :label="$t('appearance.reduceTransparency')"
        :help="
          $t(
            transparencyRestricted
              ? 'appearance.transparencyRestricted'
              : 'appearance.reduceTransparencyHelp',
          )
        "
        :disabled="transparencyRestricted"
        :model-value="appearance.reduceTransparency || transparencyRestricted"
        @update:model-value="updateAppearance({ reduceTransparency: $event })"
      />
    </AppSettingsSection>
    <AppButton
      id="appearance-reset-all"
      :class="{ 'layout-hidden': !showResetAll }"
      :aria-hidden="!showResetAll || undefined"
      :disabled="!showResetAll"
      variant="secondary"
      scroll-edge="end"
      leading-icon="restart"
      block
      @click="confirmReset = true"
    >
      {{ $t('appearance.resetAll') }}
    </AppButton>
    <AppConfirmDialog
      v-model="confirmReset"
      :title="$t('appearance.resetAllConfirmTitle')"
      :description="$t('appearance.resetAllConfirmHint')"
      :confirm-label="$t('appearance.resetAllConfirm')"
      @confirm="resetAll"
    />
  </div>
</template>

<style scoped>
.appearance-view {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  min-width: 0;
}
.appearance-view__sizing-choice {
  margin-bottom: var(--space-12);
}
</style>
