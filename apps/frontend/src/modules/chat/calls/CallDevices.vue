<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber } from '@/shared/formatting/number';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import { chatT } from '../chatI18n';
import { useCalls } from './useCalls';

const emit = defineEmits<{ close: [] }>();
const calls = useCalls();
const { locale } = useI18n();
const labels = {
  audioinput: 'callMicrophone',
  videoinput: 'callCamera',
  audiooutput: 'callSpeaker',
} as const;
const devices = computed(() =>
  (Object.keys(labels) as MediaDeviceKind[])
    .filter((kind) => kind !== 'videoinput' || calls.canUse('video'))
    .map((kind) => {
      const label = chatT(labels[kind]);
      const entries = calls.media?.devices.filter((device) => device.kind === kind) ?? [];
      const options = entries.map((device, index) => ({
        value: device.id,
        label: device.label || label + ' ' + formatNumber(index + 1, locale.value),
      }));
      return {
        kind,
        label,
        options,
        selected: entries.find((device) => device.selected)?.id ?? entries[0]?.id ?? '',
      };
    }),
);
</script>

<template>
  <AppDialog
    :model-value="true"
    :title="chatT('callDevices')"
    @update:model-value="emit('close')"
  >
    <AppSettingsSection :surface="false">
      <AppSettingsRow
        v-for="device in devices"
        :key="device.kind"
        :label="device.label"
        control-width="full"
        :disabled="!device.options.length || calls.mediaBusy"
      >
        <AppDropdown
          :label="device.label"
          :model-value="device.selected"
          :options="device.options"
          :placeholder="chatT('callNoDevices')"
          :disabled="!device.options.length || calls.mediaBusy"
          :searchable="false"
          :data-testid="'call-device-' + device.kind"
          @update:model-value="
            (id) => typeof id === 'string' && calls.switchDevice(device.kind, id)
          "
        />
      </AppSettingsRow>
    </AppSettingsSection>
  </AppDialog>
</template>
