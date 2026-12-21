<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { CoreDiskCapacity, ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCapacityMeter from '@/shared/ui/data/AppCapacityMeter.vue';
import { AppIcon } from '@/shared/ui/icons';

const props = defineProps<{
  items: readonly ServiceHealthItem[];
  diskCapacity: CoreDiskCapacity | null;
}>();
const { locale } = useI18n();

const checkLabels = {
  live: 'platformAdmin.healthLive',
  ready: 'platformAdmin.healthReady',
  storage: 'platformAdmin.healthStorage',
} as const;

const statusPresentation = {
  unhealthy: { label: 'platformAdmin.unhealthy', variant: 'danger' },
  unknown: { label: 'platformAdmin.healthUnknown', variant: 'neutral' },
} as const;

const diskUsage = computed(() => {
  if (!props.diskCapacity) return null;
  const { freeBytes, totalBytes } = props.diskCapacity;
  const used = ((totalBytes - freeBytes) / totalBytes) * 100;
  return {
    used,
    percent: formatPercent(used, locale.value),
    free: formatFileSize(freeBytes, locale.value),
    total: formatFileSize(totalBytes, locale.value),
  };
});
</script>

<template>
  <div class="health-grid">
    <ul
      class="health-grid__checks"
      role="list"
    >
      <li
        v-for="svc in items"
        :key="svc.check"
        class="health-grid__check"
      >
        <strong>{{ $t(checkLabels[svc.check]) }}</strong>
        <div class="health-grid__reading">
          <span
            v-if="svc.status === 'healthy'"
            class="health-grid__ok"
            role="img"
            :aria-label="$t('platformAdmin.healthy')"
          >
            <AppIcon
              name="check"
              size="var(--icon-control)"
            />
          </span>
          <AppBadge
            v-else
            :variant="statusPresentation[svc.status].variant"
            size="s"
            dot
          >
            {{ $t(statusPresentation[svc.status].label) }}
          </AppBadge>
          <span
            v-if="svc.latencyMs !== null"
            class="health-grid__latency"
          >
            <span class="visually-hidden">{{ $t('platformAdmin.latency') }}</span>
            {{
              formatNumber(svc.latencyMs, locale, {
                style: 'unit',
                unit: 'millisecond',
                unitDisplay: 'short',
              })
            }}
          </span>
        </div>
      </li>
    </ul>

    <div
      class="health-grid__disk"
      data-testid="platform-disk"
    >
      <h3>{{ $t('platformAdmin.healthDisk') }}</h3>
      <AppCapacityMeter
        v-if="diskUsage"
        layout="ring"
        :label="$t('platformAdmin.diskUsed')"
        :value="diskUsage.used"
        :max="100"
        :value-text="diskUsage.percent"
        :description="
          $t('platformAdmin.diskFreeOfTotal', { free: diskUsage.free, total: diskUsage.total })
        "
      >
        <template #icon><AppIcon name="folder-open" /></template>
      </AppCapacityMeter>
      <p
        v-else
        class="app-caption"
      >
        {{ $t('platformAdmin.diskUnavailable') }}
      </p>
    </div>
  </div>
</template>

<style scoped>
.health-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  overflow-wrap: anywhere;
}

.health-grid__checks {
  display: grid;
  grid-auto-rows: 1fr;
  margin: 0;
  padding: 0;
  list-style: none;
}

.health-grid__check {
  display: grid;
  grid-template-columns: minmax(0, 1fr) fit-content(52%);
  align-items: center;
  gap: var(--space-12);
  padding-block: var(--space-8);
  border-block-start: var(--control-stroke) solid transparent;
}

.health-grid__check + .health-grid__check {
  border-block-start-color: var(--border);
  transition: var(--theme-transition);
}

.health-grid__reading {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-4) var(--space-6);
  min-inline-size: 0;
}

.health-grid__ok {
  display: inline-flex;
  color: var(--success-text);
  transition: var(--theme-transition);
}

.health-grid__latency {
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
  text-align: end;
  transition: var(--theme-transition);
}

.health-grid__disk {
  display: grid;
  align-content: center;
  gap: var(--space-8);
  padding: var(--pad-card-compact);
  border-radius: var(--radius-card-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}
@container platform-health (min-width: 44rem) {
  .health-grid {
    grid-template-columns: minmax(0, 1.75fr) minmax(0, 1fr);
  }
}
</style>
