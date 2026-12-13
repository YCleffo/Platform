<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { AppIcon } from '@/shared/ui/icons';
import DeviceDetailsPanel from './DeviceDetailsPanel.vue';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import type { DeviceAction, DeviceDetail, DeviceEnrollment } from './api';

defineProps<{
  open: boolean;
  device: DeviceDetail | null;
  loading: boolean;
  error: string;
  actionError: string;
  busy: boolean;
  enrollment?: DeviceEnrollment;
}>();
const emit = defineEmits<{
  close: [];
  refresh: [];
  action: [action: DeviceAction];
}>();
const { t } = useEducationI18n();
const workspace = useEducationWorkspace();
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.deviceDetails')"
    size="l"
    @update:model-value="emit('close')"
  >
    <div class="edu-dialog-stack">
      <p
        v-if="loading && !device"
        class="app-secondary-text"
      >
        {{ t('education.loading') }}
      </p>
      <p
        v-if="error"
        class="app-feedback-error"
        role="alert"
      >
        {{ error }}
      </p>
      <p
        v-if="actionError"
        class="app-feedback-error"
        role="alert"
      >
        {{ actionError }}
      </p>
      <DeviceDetailsPanel
        v-if="device"
        :device="device"
        :busy="busy"
        :enrollment="enrollment"
        :timezone="workspace.header?.timezone"
        @action="emit('action', $event)"
      />
      <div class="app-inline-actions">
        <AppButton
          :label="t('education.refresh')"
          type="button"
          :disabled="loading"
          @click="emit('refresh')"
          variant="soft"
          tooltip
        >
          <AppIcon
            name="restart"
            size="var(--icon-control)"
          />
        </AppButton>
        <AppButton
          type="button"
          @click="emit('close')"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
      </div>
    </div>
  </AppDialog>
</template>

<style scoped>
.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
