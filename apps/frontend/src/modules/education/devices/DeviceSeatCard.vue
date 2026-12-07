<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '../i18n';
import type { EducationBadgeVariant } from '../status';
import type { Device, DeviceEnrollment, DeviceStatus } from './api';

defineProps<{ device: Device; enrollment?: DeviceEnrollment }>();
const emit = defineEmits<{ details: [device: Device]; history: [device: Device] }>();
const { t, locale } = useEducationI18n();

function statusVariant(status: DeviceStatus): EducationBadgeVariant {
  switch (status) {
    case 'AVAILABLE':
      return 'success';
    case 'ACTIVE':
      return 'primary';
    case 'SYNCING_IN':
    case 'SYNCING_OUT':
    case 'CLEANUP':
      return 'info';
    case 'PREPARING':
    case 'RESERVED':
      return 'warning';
    case 'RECOVERY_REQUIRED':
    case 'ERROR':
      return 'danger';
    case 'OFFLINE':
    default:
      return 'neutral';
  }
}

function formatDate(iso: string | null): string {
  if (!iso) return '—';
  try {
    return new Date(iso).toLocaleString(locale.value, {
      hour: '2-digit',
      minute: '2-digit',
      day: '2-digit',
      month: '2-digit',
    });
  } catch {
    return iso;
  }
}
</script>

<template>
  <AppCard
    as="article"
    padding="compact"
    class="edu-seat-card"
  >
    <header class="edu-seat-card__header">
      <span class="edu-seat-number">
        {{ device.number }}
      </span>
      <AppBadge
        :variant="statusVariant(device.status)"
        size="s"
      >
        {{ t(`education.device_${device.status.toLowerCase()}`) }}
      </AppBadge>
    </header>

    <div class="edu-seat-card__body">
      <h4 class="edu-seat-name">
        {{ device.name || t('education.computerNumber', { number: device.number }) }}
      </h4>
      <p class="edu-subtle">
        {{ device.classroomName || t('education.noClassroom') }}
      </p>

      <div
        v-if="device.lastSeenAt"
        class="edu-seat-meta"
      >
        <span>{{ t('education.lastSeen') }}:</span>
        <strong>{{ formatDate(device.lastSeenAt) }}</strong>
      </div>

      <div
        v-if="enrollment"
        class="edu-invite-pill"
      >
        <span>{{ t('education.generateEnrollment') }}:</span>
        <code>{{ enrollment.code }}</code>
      </div>

      <div
        v-if="device.status === 'RECOVERY_REQUIRED' || device.status === 'ERROR'"
        class="edu-error-badge"
      >
        <AppIcon
          name="alert-triangle"
          :size="16"
        />
        {{ t('education.syncProblem') }}
      </div>
    </div>

    <footer class="edu-seat-card__actions">
      <AppButton
        :label="t('education.deviceDetails')"
        type="button"
        @click="emit('details', device)"
        variant="primary"
        size="s"
        tooltip
      >
        <AppIcon
          name="info"
          :size="18"
        />
      </AppButton>
      <AppButton
        :label="t('education.deviceHistory')"
        type="button"
        @click="emit('history', device)"
        variant="soft"
        size="s"
        tooltip
      >
        <AppIcon
          name="history"
          :size="18"
        />
      </AppButton>
    </footer>
  </AppCard>
</template>

<style scoped>
.edu-seat-card {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: var(--space-12);
  min-width: 0;
}

.edu-seat-card__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.edu-seat-number {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--accent-text);
}

.edu-seat-name {
  margin: 0;
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-emphasis-weight);
}

.edu-seat-meta {
  display: flex;
  gap: var(--space-8);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  margin-top: var(--space-4);
}

.edu-invite-pill {
  margin-top: var(--space-8);
  padding: var(--space-4) var(--space-8);
  background: var(--surface-2);
  border-radius: var(--radius-control-s);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-4);
}

.edu-error-badge {
  display: flex;
  align-items: flex-start;
  gap: var(--space-6);
  margin-top: var(--space-8);
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.edu-error-badge > svg {
  flex: none;
}

.edu-seat-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-6);
  border-top: 1px solid var(--border);
  padding-top: var(--space-12);
}
</style>
