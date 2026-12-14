<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { CoreDiskCapacity, ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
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
      <div
        v-if="diskUsage"
        class="health-grid__capacity"
      >
        <div
          class="health-grid__gauge"
          role="meter"
          :aria-label="$t('platformAdmin.diskUsed')"
          aria-valuemin="0"
          aria-valuemax="100"
          :aria-valuenow="diskUsage.used"
          :aria-valuetext="diskUsage.percent"
          :style="{ '--platform-disk-value': `${diskUsage.used * 3.6}deg` }"
        >
          <span
            class="health-grid__arc health-grid__arc--start"
            aria-hidden="true"
          />
          <span
            class="health-grid__arc health-grid__arc--end"
            aria-hidden="true"
          />
          <AppIcon name="folder-open" />
        </div>
        <div class="health-grid__capacity-text">
          <div
            class="health-grid__usage"
            aria-hidden="true"
          >
            <strong>{{ diskUsage.percent }}</strong>
            <span class="app-caption">{{ $t('platformAdmin.diskUsed') }}</span>
          </div>
          <p class="app-caption">
            {{
              $t('platformAdmin.diskFreeOfTotal', { free: diskUsage.free, total: diskUsage.total })
            }}
          </p>
        </div>
      </div>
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
@property --platform-disk-fill {
  syntax: '<angle>';
  inherits: true;
  initial-value: 0deg;
}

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

.health-grid__capacity {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8) var(--space-12);
}

.health-grid__gauge {
  --platform-disk-value: 0deg;
  --platform-disk-fill: var(--platform-disk-value);
  position: relative;
  display: grid;
  place-items: center;
  flex: none;
  inline-size: var(--space-48);
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  box-shadow: inset 0 0 0 var(--space-4) var(--border);
  color: var(--accent-text);
  transition:
    --platform-disk-fill var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}

/* Each rotating semicircle fills one half of the disk gauge. */
.health-grid__arc,
.health-grid__arc::before {
  position: absolute;
  inset: 0;
}

.health-grid__arc::before {
  content: '';
  border: var(--space-4) solid var(--accent);
  border-radius: var(--radius-circle);
  clip-path: inset(0 50% 0 0);
}

.health-grid__arc--start {
  clip-path: inset(0 0 0 50%);
}

.health-grid__arc--start::before {
  transform: rotate(min(var(--platform-disk-fill), 180deg));
}

.health-grid__arc--end {
  clip-path: inset(0 50% 0 0);
}

.health-grid__arc--end::before {
  transform: rotate(max(var(--platform-disk-fill), 180deg));
}

@starting-style {
  .health-grid__gauge {
    --platform-disk-fill: 0deg;
  }
}

.health-grid__capacity-text {
  flex: 1 1 8rem;
  min-inline-size: 0;
}

.health-grid__usage {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: var(--space-2) var(--space-6);
}

.health-grid__usage strong {
  font-size: var(--type-metric-number-size);
  font-weight: var(--type-metric-number-weight);
  line-height: var(--type-metric-number-line);
  letter-spacing: var(--type-metric-number-tracking);
  font-variant-numeric: tabular-nums;
}

@container platform-health (min-width: 44rem) {
  .health-grid {
    grid-template-columns: minmax(0, 1.75fr) minmax(0, 1fr);
  }
}
</style>
