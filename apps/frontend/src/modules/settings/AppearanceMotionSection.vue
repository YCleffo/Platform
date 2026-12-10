<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { Appearance, Shadows } from '@/app/appearance';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';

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
  <AppSettingsSection
    :title="$t('appearance.motionShadows')"
    :help="$t('appearance.motionNote')"
  >
    <AppSettingsRow
      :label="$t('appearance.animations')"
      :help="systemReduced ? $t('appearance.systemReduced') : undefined"
      label-for="appearance-animations"
    >
      <template #default="{ describedBy }">
        <AppSwitch
          id="appearance-animations"
          :model-value="appearance.animations"
          :label="$t('appearance.animations')"
          :show-label="false"
          :aria-describedby="describedBy"
          @update:model-value="emit('update', { animations: $event })"
        />
      </template>
    </AppSettingsRow>
    <AppDisclosure
      id="appearance-motion-controls"
      :label="$t('appearance.motionControls')"
      divided
    >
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
    </AppDisclosure>
    <AppSettingsRow
      :label="$t('appearance.shadows')"
      label-for="appearance-shadows"
      control-width="full"
    >
      <AppDropdown
        id="appearance-shadows"
        :model-value="appearance.shadows"
        :label="$t('appearance.shadows')"
        :options="shadowOptions"
        @update:model-value="shadowChange"
      />
    </AppSettingsRow>
  </AppSettingsSection>
</template>
