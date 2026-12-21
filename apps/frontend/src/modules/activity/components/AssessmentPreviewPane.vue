<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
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
  <AppPage embedded>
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
  </AppPage>
</template>
