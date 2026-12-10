<script setup lang="ts">
import { computed } from 'vue';
import type { ActivityAttempt } from './activityApi';
import { activityRunnerPlugin } from './activityRunnerPlugins';

const props = defineProps<{
  attempt: ActivityAttempt;
  initialAnswers: Record<string, unknown>;
  readonly: boolean;
  saveState: 'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error';
  isOnline: boolean;
  submitting: boolean;
  typingHistory: Array<Record<string, unknown>>;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission?: Record<string, unknown>, telemetry?: Record<string, unknown>];
  restart: [config: Record<string, unknown>];
  'retry-sync': [];
}>();

const plugin = computed(() => activityRunnerPlugin(props.attempt.pluginCode));

const pluginProps = computed(() => {
  const shared = {
    exercise: props.attempt.exercise,
    initialAnswers: props.initialAnswers,
    readonly: props.readonly,
  };
  if (props.attempt.pluginCode === 'platform-typing') {
    return {
      ...shared,
      config: props.attempt.config,
      attempt: props.attempt,
      assigned: Boolean(props.attempt.assignmentId),
      history: props.typingHistory,
      submitting: props.submitting,
    };
  }
  if (props.attempt.pluginCode === 'platform-assessment') {
    return {
      ...shared,
      saveState: props.saveState,
      isOnline: props.isOnline,
      submitting: props.submitting,
      evaluation: props.attempt.evaluation,
    };
  }
  if (props.attempt.pluginCode === 'platform-logic') {
    return { ...shared, evaluation: props.attempt.evaluation };
  }
  return shared;
});
</script>

<template>
  <component
    :is="plugin"
    v-if="plugin"
    v-bind="pluginProps"
    @update:submission="
      (submission: Record<string, unknown>, telemetry: Record<string, unknown>) =>
        emit('update:submission', submission, telemetry)
    "
    @submit="
      (submission?: Record<string, unknown>, telemetry?: Record<string, unknown>) =>
        emit('submit', submission, telemetry)
    "
    @restart="(config: Record<string, unknown>) => emit('restart', config)"
    @retry-sync="emit('retry-sync')"
  />
</template>
