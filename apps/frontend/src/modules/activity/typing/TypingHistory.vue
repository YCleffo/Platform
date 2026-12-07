<script setup lang="ts">
import { actT } from '../activityI18n';
import type { TypingHistoryRow } from './typingEngine';

const props = defineProps<{
  rows: TypingHistoryRow[];
  dimmed: boolean;
}>();
</script>

<template>
  <div
    class="uact-arena__history"
    :class="{ 'uact-arena__history--dimmed': props.dimmed }"
  >
    <h3>{{ actT('typingHistoryTitle') }}</h3>
    <div class="uact-arena__history-list">
      <div
        v-for="row in props.rows"
        :key="row.id"
        class="uact-arena__history-row"
      >
        <strong>{{ row.wpm }} {{ actT('typingWpm') }}</strong>
        <span>{{ row.accuracy }}%</span>
        <span>{{ row.cpm }} {{ actT('typingCpm') }}</span>
        <span class="uact-arena__history-meta">{{ row.language }} · {{ row.submode }}</span>
        <span class="uact-arena__history-meta">
          {{ row.completedAt }}
        </span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.uact-arena__history {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.uact-arena__history--dimmed {
  opacity: 0.25;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}

.uact-arena__history h3 {
  margin: 0;
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
}

.uact-arena__history-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.uact-arena__history-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: 1px solid var(--border);
  font-variant-numeric: tabular-nums;
}

.uact-arena__history-meta {
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}
</style>
