<script setup lang="ts">
import { ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { actT } from '@/modules/activity/activityI18n';
import AssessmentRunnerPlugin from '../plugins/AssessmentRunnerPlugin.vue';
import QuizRunnerPlugin from '../plugins/QuizRunnerPlugin.vue';

const finished = ref(false);
defineProps<{
  quiz?: boolean;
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
      <h2>{{ title || actT(quiz ? 'newQuiz' : 'createAssessment') }}</h2>
      <p v-if="description">{{ description }}</p>
      <p
        v-if="instructions"
        class="edu-preview-instructions"
      >
        {{ instructions }}
      </p>
      <QuizRunnerPlugin
        v-if="quiz"
        :exercise="exercise"
        preview
      />
      <template v-else-if="finished">
        <p role="status">{{ actT('previewComplete') }}</p>
        <AppButton @click="finished = false">{{ actT('previewRestart') }}</AppButton>
      </template>
      <AssessmentRunnerPlugin
        v-else
        :exercise="exercise"
        preview
        @submit="finished = true"
      />
    </AppCard>
  </AppPage>
</template>
