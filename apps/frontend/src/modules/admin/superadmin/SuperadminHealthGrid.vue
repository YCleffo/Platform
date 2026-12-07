<script setup lang="ts">
import type { ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

defineProps<{ items: ServiceHealthItem[] }>();

function statusVariant(status: ServiceHealthItem['status']): 'success' | 'warning' | 'danger' {
  return status === 'healthy' ? 'success' : status === 'degraded' ? 'warning' : 'danger';
}
</script>

<template>
  <div class="superadmin__health-grid">
    <AppCard
      v-for="svc in items"
      :key="svc.name"
      class="superadmin__health-card"
    >
      <div class="superadmin__health-header">
        <h3 class="superadmin__health-title">
          {{ svc.name }}
        </h3>
        <AppBadge
          :variant="statusVariant(svc.status)"
          size="s"
        >
          {{
            svc.status === 'healthy'
              ? $t('platformAdmin.healthy')
              : svc.status === 'degraded'
                ? $t('platformAdmin.degraded')
                : $t('platformAdmin.unhealthy')
          }}
        </AppBadge>
      </div>
      <p
        v-if="svc.details"
        class="superadmin__health-desc"
      >
        {{ svc.details }}
      </p>
      <div class="superadmin__health-footer">
        <span class="superadmin__latency-tag">
          {{ $t('platformAdmin.latency', { ms: svc.latencyMs }) }}
        </span>
        <span class="superadmin__muted-cell">
          {{ $t('platformAdmin.checkedAt', { date: formatDateTime(svc.lastCheckedAt) }) }}
        </span>
      </div>
    </AppCard>
  </div>
</template>
