<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Appearance, Shadows } from '@/app/appearance';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';

const props = defineProps<{
  appearance: Readonly<Appearance>;
  systemReduced: boolean;
}>();
const emit = defineEmits<{
  update: [patch: Partial<Appearance>];
  beginEdit: [];
  endEdit: [];
}>();
const { t } = useI18n();

const shadows: Shadows[] = ['none', 'subtle', 'normal', 'strong'];
const motionOff = computed(() => !props.appearance.animations || props.systemReduced);
const shadowOptions = computed(() =>
  shadows.map((value) => ({ value, label: t(`appearance.shadows_${value}`) })),
);

function shadowChange(value: string | string[]): void {
  if (typeof value === 'string' && shadows.includes(value as Shadows)) {
    emit('update', { shadows: value as Shadows });
  }
}
</script>

<template>
  <AppCard>
    <h2 class="appearance-section-title">{{ $t('appearance.motionShadows') }}</h2>
    <AppSwitch
      id="appearance-animations"
      :model-value="appearance.animations"
      :label="$t('appearance.animations')"
      aria-describedby="appearance-motion-note"
      @update:model-value="emit('update', { animations: $event })"
    />
    <p
      id="appearance-motion-note"
      class="appearance-view__note"
    >
      {{ systemReduced ? $t('appearance.systemReduced') : $t('appearance.motionNote') }}
    </p>
    <AppRange
      id="appearance-speed"
      :model-value="appearance.animationSpeed"
      :label="$t('appearance.animationSpeed')"
      :min="0.5"
      :max="2"
      :step="0.25"
      :default-value="1"
      suffix="×"
      :disabled="motionOff"
      @update:model-value="emit('update', { animationSpeed: $event })"
      @start="emit('beginEdit')"
      @end="emit('endEdit')"
    />
    <AppRange
      id="appearance-theme-duration"
      :model-value="appearance.themeDuration"
      :label="$t('appearance.themeDuration')"
      :min="0"
      :max="600"
      :step="20"
      :default-value="200"
      :suffix="` ${$t('appearance.milliseconds')}`"
      :disabled="motionOff"
      @update:model-value="emit('update', { themeDuration: $event })"
      @start="emit('beginEdit')"
      @end="emit('endEdit')"
    />
    <label
      for="appearance-shadows"
      class="appearance-view__select-label"
    >
      {{ $t('appearance.shadows') }}
    </label>
    <AppDropdown
      id="appearance-shadows"
      :model-value="appearance.shadows"
      :label="$t('appearance.shadows')"
      :options="shadowOptions"
      @update:model-value="shadowChange"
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
.appearance-view__note {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.appearance-view__select-label {
  display: block;
  margin-bottom: var(--space-8);
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
</style>
