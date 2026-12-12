<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import type { CoreDiskCapacity, ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';

defineProps<{ items: readonly ServiceHealthItem[]; diskCapacity: CoreDiskCapacity | null }>();
const { locale } = useI18n();
const auth = useAdminAuthStore();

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
  <ul
    class="app-card-grid platform-health__grid"
    role="list"
  >
    <AppCard
      v-for="svc in items"
      :key="svc.check"
      as="li"
      padding="compact"
      stacked
    >
      <div class="app-inline-actions platform-health__details">
        <h3>
          {{ $t(checkLabels[svc.check]) }}
        </h3>
        <AppBadge
          :variant="statusPresentation[svc.status].variant"
          size="s"
        >
          {{ $t(statusPresentation[svc.status].label) }}
        </AppBadge>
      </div>
      <div class="app-inline-actions app-caption platform-health__details">
        <span v-if="svc.latencyMs !== null">
          {{ $t('platformAdmin.latency', { ms: $n(svc.latencyMs) }) }}
        </span>
        <time :datetime="svc.lastCheckedAt">
          {{
            $t('platformAdmin.checkedAt', {
              date: formatDateTime(svc.lastCheckedAt, locale, auth.identity?.timezone ?? undefined),
            })
          }}
        </time>
      </div>
    </AppCard>
    <AppCard
      as="li"
      padding="compact"
      stacked
      data-testid="platform-disk"
    >
      <h3>{{ $t('platformAdmin.healthDisk') }}</h3>
      <AppMetadataList
        v-if="diskCapacity"
        :items="[
          {
            label: $t('platformAdmin.diskFree'),
            value: formatFileSize(diskCapacity.freeBytes, locale),
          },
          {
            label: $t('platformAdmin.diskTotal'),
            value: formatFileSize(diskCapacity.totalBytes, locale),
          },
        ]"
      />
      <p
        v-else
        class="app-caption"
      >
        {{ $t('platformAdmin.diskUnavailable') }}
      </p>
    </AppCard>
  </ul>
</template>

<style scoped>
.platform-health__grid {
  margin-block: 0;
}

.platform-health__details {
  justify-content: space-between;
  overflow-wrap: anywhere;
}
</style>
