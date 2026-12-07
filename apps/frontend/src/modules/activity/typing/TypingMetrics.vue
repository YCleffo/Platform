<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { actT } from '../activityI18n';
import type { TypingLiveStats } from './typingEngine';

const props = defineProps<{
  remainingSeconds: number | null;
  isZen: boolean;
  elapsedMs: number;
  typedCount: number;
  expectedCount: number;
  stats: TypingLiveStats;
  isComposing: boolean;
  composingText: string;
}>();
</script>

<template>
  <div
    class="uact-arena__metrics"
    aria-live="off"
  >
    <span class="uact-arena__timer">
      <template v-if="props.remainingSeconds !== null">{{ props.remainingSeconds }}s</template>
      <template v-else-if="!props.isZen">
        {{ props.typedCount }} / {{ props.expectedCount }}
      </template>
      <template v-else>{{ Math.floor(props.elapsedMs / 1000) }}s</template>
    </span>
    <span class="uact-arena__stat">
      <strong>{{ props.stats.wpm }}</strong>
      {{ actT('typingWpm') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ props.stats.rawWpm }}</strong>
      {{ actT('typingRaw') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ props.stats.cpm }}</strong>
      {{ actT('typingCpm') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ props.stats.accuracy }}%</strong>
      {{ actT('typingAccuracy') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ props.stats.errors }}</strong>
      {{ actT('typingErrors') }}
    </span>
    <AppBadge
      v-if="props.isComposing"
      variant="warning"
    >
      {{ actT('typingComposing') }}: {{ props.composingText }}
    </AppBadge>
  </div>
</template>

<style scoped>
.uact-arena__metrics {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-16);
  min-height: 44px;
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: 1px solid var(--border);
  font-variant-numeric: tabular-nums;
}

.uact-arena__timer {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  color: var(--accent);
  min-width: 56px;
}

.uact-arena__stat {
  color: var(--text-2);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}

.uact-arena__stat strong {
  color: var(--text-1);
}
</style>
