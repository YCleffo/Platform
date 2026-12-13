<script setup lang="ts">
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { useEducationI18n } from './i18n';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import type { ProgramProgress } from './educationTypes';

defineProps<{ programs: readonly ProgramProgress[] }>();
const { locale } = useEducationI18n();
</script>

<template>
  <div class="curriculum-progress-list">
    <div
      v-for="program in programs"
      :key="program.assignmentId"
      class="curriculum-progress"
    >
      <strong>{{ program.name }}</strong>
      <div class="curriculum-progress__value">
        <AppProgress
          class="curriculum-progress__bar"
          :value="program.completedLessons"
          :max="program.totalLessons || 1"
          :label="program.name"
        />
        <span>
          {{ formatNumber(program.completedLessons, locale) }} /
          {{ formatNumber(program.totalLessons, locale) }} ·
          {{ formatPercent(program.percent, locale) }}
        </span>
      </div>
      <ul class="curriculum-progress__lessons">
        <li
          v-for="m in program.modules"
          :key="m.id ?? m.name"
        >
          <div>
            <strong>{{ m.name }}</strong>
            <p class="app-secondary-text">
              {{ formatNumber(m.completedLessons, locale) }} /
              {{ formatNumber(m.totalLessons, locale) }} · {{ formatPercent(m.percent, locale) }}
            </p>
          </div>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.curriculum-progress-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
}

.curriculum-progress {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
  min-width: 0;
  overflow-wrap: anywhere;
}

.curriculum-progress__value {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
}

.curriculum-progress__bar {
  flex: 1;
  min-inline-size: min(100%, 100px);
}

.curriculum-progress__lessons {
  list-style: none;
  margin: 0;
  padding: 0;
}

.curriculum-progress__lessons > li {
  border-block-start: var(--control-stroke) solid var(--border);
  padding-block: var(--space-12);
}
</style>
