<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { Bell, Trash2 } from '@/shared/ui/icons';
import type { PushSubscriptionInfo } from '@/shared/api/notificationsApi';
import { pushDeviceLabel } from './notificationI18n';
import type { PushEffectiveState } from './usePushSubscription';

defineProps<{
  state: {
    status: PushEffectiveState;
    badgeVariant: 'success' | 'danger' | 'warning' | 'neutral';
    label: string;
  };
  changing: boolean;
  hasSubscription: boolean;
  devices: PushSubscriptionInfo[];
  currentId: string | null;
}>();

const emit = defineEmits<{
  enable: [];
  disable: [];
  revoke: [id: string];
}>();

const { t } = useI18n();
</script>

<template>
  <div
    class="unotif__push-panel"
    data-testid="push-status-panel"
  >
    <div class="unotif__push-copy">
      <Bell
        size="var(--icon-s)"
        aria-hidden="true"
      />
      <span class="unotif__push-title">{{ t('workspace.notificationsPushTitle') }}</span>
      <AppBadge :variant="state.badgeVariant">
        {{ state.label }}
      </AppBadge>
      <AppButton
        v-if="state.status === 'unsubscribed'"
        size="s"
        variant="secondary"
        :loading="changing"
        @click="emit('enable')"
      >
        {{ t('workspace.notificationsPushEnable') }}
      </AppButton>
      <AppButton
        v-if="hasSubscription"
        size="s"
        variant="ghost"
        :loading="changing"
        @click="emit('disable')"
      >
        {{ t('workspace.notificationsPushDisable') }}
      </AppButton>
    </div>
    <p
      v-if="state.status === 'permission_denied'"
      class="unotif__push-hint"
    >
      {{ t('workspace.notificationsPushDeniedHint') }}
    </p>
    <p
      v-else-if="state.status === 'install_required'"
      class="unotif__push-hint"
    >
      {{ t('workspace.notificationsPushInstallHint') }}
    </p>
    <div
      v-if="devices.length > 0"
      class="unotif__push-devices"
    >
      <span class="unotif__push-devices-title">
        {{ t('workspace.notificationsPushDevices') }}
      </span>
      <ul>
        <li
          v-for="device in devices"
          :key="device.id"
          class="unotif__push-device"
        >
          <span>{{ pushDeviceLabel(device.deviceLabel) }}</span>
          <AppBadge
            v-if="device.id === currentId"
            variant="success"
          >
            {{ t('workspace.notificationsPushThisDevice') }}
          </AppBadge>
          <AppIconButton
            :label="t('workspace.notificationsPushRevokeDevice')"
            size="s"
            :disabled="changing"
            @click="emit('revoke', device.id)"
          >
            <Trash2 size="var(--icon-xs)" />
          </AppIconButton>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.unotif__push-panel {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
}

.unotif__push-copy {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.unotif__push-title {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.unotif__push-hint {
  margin: 0;
  color: var(--text-2);
  font-family: var(--type-body-small-family);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.unotif__push-devices {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  border-top: var(--control-stroke) solid var(--border);
  padding-top: var(--space-8);
}

.unotif__push-devices-title {
  color: var(--text-2);
  font-family: var(--type-body-small-family);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.unotif__push-devices ul {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  margin: 0;
  padding: 0;
  list-style: none;
}

.unotif__push-device {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-height: var(--control-size-s);
  min-width: 0;
  color: var(--text-2);
  font-family: var(--type-body-small-family);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.unotif__push-device > span {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
