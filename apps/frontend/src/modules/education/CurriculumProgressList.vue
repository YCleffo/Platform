<script setup lang="ts">
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import type { ProgramProgress } from './api';

defineProps<{ programs: readonly ProgramProgress[] }>();
</script>

<template>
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
        {{ program.completedLessons }} / {{ program.totalLessons }} · {{ program.percent }}%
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
            {{ m.completedLessons }} / {{ m.totalLessons }} · {{ m.percent }}%
          </p>
        </div>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.curriculum-progress {
  margin-block-start: var(--space-16);
  min-width: 0;
  overflow-wrap: anywhere;
}

.curriculum-progress__value {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
  margin-block: var(--space-10);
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
