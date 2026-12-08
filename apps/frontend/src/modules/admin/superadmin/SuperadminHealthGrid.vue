<script setup lang="ts">
import type { ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

defineProps<{ items: ServiceHealthItem[] }>();

const checkLabels = {
  live: 'platformAdmin.healthLive',
  ready: 'platformAdmin.healthReady',
  storage: 'platformAdmin.healthStorage',
} as const;

const statusPresentation = {
  healthy: { label: 'platformAdmin.healthy', variant: 'success' },
  unhealthy: { label: 'platformAdmin.unhealthy', variant: 'danger' },
  unknown: { label: 'platformAdmin.healthUnknown', variant: 'neutral' },
} as const;
</script>

<template>
  <div class="superadmin__health-grid">
    <AppCard
      v-for="svc in items"
      :key="svc.check"
      class="superadmin__health-card"
    >
      <div class="superadmin__health-header">
        <h3 class="superadmin__health-title">
          {{ $t(checkLabels[svc.check]) }}
        </h3>
        <AppBadge
          :variant="statusPresentation[svc.status].variant"
          size="s"
        >
          {{ $t(statusPresentation[svc.status].label) }}
        </AppBadge>
      </div>
      <div class="superadmin__health-footer">
        <span
          v-if="svc.latencyMs !== null"
          class="superadmin__latency-tag"
        >
          {{ $t('platformAdmin.latency', { ms: $n(svc.latencyMs) }) }}
        </span>
        <span class="superadmin__muted-cell">
          {{ $t('platformAdmin.checkedAt', { date: formatDateTime(svc.lastCheckedAt) }) }}
        </span>
      </div>
    </AppCard>
  </div>
</template>
