<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import AssessmentRunnerPlugin from '../plugins/AssessmentRunnerPlugin.vue';

defineProps<{
  title: string;
  description: string;
  instructions: string;
  exercise: Record<string, unknown>;
}>();

const { t } = useEducationI18n();
</script>

<template>
  <section class="edu-preview-shell">
    <div class="edu-notice edu-notice--info">
      {{ t('education.previewBanner') }}
    </div>
    <AppCard class="edu-assessment-stack">
      <h2>{{ title || t('education.createAssessment') }}</h2>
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

.edu-assessment-stack {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}

.edu-notice {
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
}

.edu-notice--info {
  background: color-mix(in srgb, var(--accent) 10%, var(--surface));
  border-color: var(--accent);
}
</style>
