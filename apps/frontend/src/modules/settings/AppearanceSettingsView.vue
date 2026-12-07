<script setup lang="ts">
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  DEFAULT_APPEARANCE,
  useAppearance,
  type AppearancePreset,
  type Density,
} from '@/app/appearance';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppearanceThemeSection from './AppearanceThemeSection.vue';
import AppearanceColorSection from './AppearanceColorSection.vue';
import AppearanceMotionSection from './AppearanceMotionSection.vue';
import AppearancePreview from './AppearancePreview.vue';

const { locale } = useI18n();
const {
  appearance,
  updateAppearance,
  systemReduced,
  applyPreset,
  activePreset,
  beginEdit,
  endEdit,
} = useAppearance();
const { theme, resolved, setTheme } = useTheme();
const densities: Density[] = ['compact', 'comfortable', 'spacious'];
const presets: AppearancePreset[] = ['default', 'compact', 'reading'];
const advancedOpen = ref(true);
const numeric = [
  { key: 'fontScale', id: 'font-scale', min: 0.9, max: 1.4, step: 0.05, unit: '%' },
  { key: 'spacingScale', id: 'spacing-scale', min: 0.75, max: 1.25, step: 0.05, unit: '%' },
  { key: 'buttonPaddingX', id: 'button-x', min: 8, max: 32, step: 1, unit: 'px' },
  { key: 'buttonPaddingY', id: 'button-y', min: 6, max: 16, step: 1, unit: 'px' },
  { key: 'radiusScale', id: 'radius-scale', min: 0, max: 1.5, step: 0.1, unit: '%' },
] as const;
</script>

<template>
  <div class="appearance-view">
    <div class="appearance-view__controls">
      <AppearanceThemeSection
        :theme="theme"
        :locale="locale"
        @update:theme="setTheme"
        @update:locale="setLocale"
      />

      <AppearanceColorSection
        :appearance="appearance"
        :resolved-theme="resolved"
        @update="updateAppearance"
      />

      <AppCard>
        <h2 class="appearance-section-title">{{ $t('appearance.sizes') }}</h2>
        <h3 class="appearance-view__presets-title">{{ $t('appearance.presets') }}</h3>
        <p class="appearance-view__note">{{ $t('appearance.presetsHint') }}</p>
        <div
          class="appearance-view__presets"
          role="group"
          :aria-label="$t('appearance.presets')"
        >
          <button
            v-for="preset in presets"
            :id="`appearance-preset-${preset}`"
            :key="preset"
            type="button"
            class="appearance-preset"
            :aria-pressed="activePreset === preset"
            @click="applyPreset(preset)"
          >
            <strong>{{ $t(`appearance.preset_${preset}`) }}</strong>
            <span>{{ $t(`appearance.preset_${preset}_hint`) }}</span>
          </button>
        </div>
        <fieldset class="appearance-view__fieldset">
          <legend>{{ $t('appearance.density') }}</legend>
          <div class="appearance-view__choices">
            <label
              v-for="density in densities"
              :key="density"
              class="appearance-choice"
              :class="{ 'appearance-choice--selected': appearance.density === density }"
            >
              <input
                type="radio"
                name="appearance-density"
                :value="density"
                :checked="appearance.density === density"
                @change="updateAppearance({ density })"
              />
              <span>{{ $t(`appearance.density_${density}`) }}</span>
            </label>
          </div>
        </fieldset>
        <AppRange
          v-for="control in numeric.slice(0, 1)"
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
        <AppDisclosure
          id="appearance-advanced"
          v-model="advancedOpen"
          class="appearance-view__advanced"
          :label="$t('appearance.advanced')"
        >
          <AppRange
            v-for="control in numeric.slice(1)"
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
      </AppCard>

      <AppearanceMotionSection
        :appearance="appearance"
        :system-reduced="systemReduced"
        @update="updateAppearance"
        @begin-edit="beginEdit"
        @end-edit="endEdit"
      />
    </div>

    <AppearancePreview :density="appearance.density" />
  </div>
</template>

<style scoped>
.appearance-view {
  display: grid;
  gap: var(--space-24);
  align-items: start;
  min-width: 0;
}
.appearance-view__controls {
  display: grid;
  gap: var(--space-20);
  min-width: 0;
}
.appearance-section-title {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin-bottom: var(--space-16);
}
.appearance-view__advanced {
  border-top: 1px solid var(--border);
  padding-top: var(--space-12);
  transition: var(--theme-transition);
}
.appearance-view__advanced summary {
  cursor: pointer;
  color: var(--accent-text);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  padding: var(--space-8) 0;
  transition: var(--theme-transition);
}
.appearance-view__presets-title {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  margin-bottom: var(--space-8);
}
.appearance-view__presets {
  display: grid;
  gap: var(--gap-s);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 120px), 1fr));
  margin: var(--space-16) 0 var(--space-24);
}
.appearance-preset {
  display: grid;
  gap: var(--space-6);
  align-content: start;
  padding: var(--space-12);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  text-align: left;
  color: var(--text-1);
  transition: var(--theme-transition);
}
.appearance-preset strong {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  overflow-wrap: anywhere;
}
.appearance-preset span {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.appearance-preset:hover {
  background: var(--surface-hover);
  transition: var(--theme-transition);
}
.appearance-preset[aria-pressed='true'] {
  border-color: var(--accent);
  background: var(--accent-soft);
  transition: var(--theme-transition);
}
.appearance-preset[aria-pressed='true'] strong {
  color: var(--accent-text);
  transition: var(--theme-transition);
}
.appearance-view__fieldset {
  border: 0;
  padding: 0;
  margin: 0 0 var(--space-20);
  min-width: 0;
}
.appearance-view__fieldset legend {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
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
.appearance-view__note {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
@media (min-width: 1024px) {
  .appearance-view {
    grid-template-columns: minmax(0, 1fr) minmax(280px, 0.65fr);
  }
  .appearance-view__preview {
    position: sticky;
    top: calc(var(--control-h-l) + var(--space-24));
  }
}
</style>
