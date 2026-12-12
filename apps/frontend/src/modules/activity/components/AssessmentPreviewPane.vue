<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { actT } from '@/modules/activity/activityI18n';
import AssessmentRunnerPlugin from '../plugins/AssessmentRunnerPlugin.vue';

defineProps<{
  title: string;
  description: string;
  instructions: string;
  exercise: Record<string, unknown>;
}>();
</script>

<template>
  <section class="edu-preview-shell">
    <div class="app-notice app-notice--info app-notice--flush">
      {{ actT('previewBanner') }}
    </div>
    <AppCard stacked>
      <h2>{{ title || actT('createAssessment') }}</h2>
      <p v-if="description">{{ description }}</p>
      <p
        v-if="instructions"
        class="edu-preview-instructions"
      >
        {{ instructions }}
      </p>
      <AssessmentRunnerPlugin
        :exercise="exercise"
        :readonly="false"
      />
    </AppCard>
  </section>
</template>

<style scoped>
.edu-preview-shell {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}
</style>
