<script setup lang="ts">
import { computed } from 'vue';
import type { ActivityAnalytics, ActivityAttempt } from './activityApi';
import { activityRunnerPlugin, hasPracticeHistory } from './activityRunnerPlugins';

const props = defineProps<{
  attempt: ActivityAttempt;
  initialAnswers: Record<string, unknown>;
  flagged?: Record<string, boolean>;
  submitPending?: boolean;
  readonly: boolean;
  saveState: 'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error';
  isOnline: boolean;
  submitting: boolean;
  typingClockBusy?: boolean;
  practiceHistory: Array<Record<string, unknown>>;
  practiceSummary?: ActivityAnalytics['summary'] | null;
  practiceHistoryLoading?: boolean;
  practiceHistoryError?: boolean;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission?: Record<string, unknown>, telemetry?: Record<string, unknown>];
  restart: [config: Record<string, unknown>];
  repeat: [];
  'retry-sync': [];
  'typing-clock': [action: 'pause' | 'resume'];
}>();

const plugin = computed(() => activityRunnerPlugin(props.attempt.pluginCode));

const pluginProps = computed(() => {
  const shared = {
    exercise: props.attempt.exercise,
    initialAnswers: props.initialAnswers,
    readonly: props.readonly,
  };
  if (hasPracticeHistory(props.attempt.pluginCode)) {
    const practice = {
      attempt: props.attempt,
      readonly: props.readonly,
      history: props.practiceHistory,
      summary: props.practiceSummary,
      historyLoading: props.practiceHistoryLoading,
      historyError: props.practiceHistoryError,
      submitting: props.submitting,
    };
    if (props.attempt.pluginCode === 'platform-cps') {
      return { ...practice, isOnline: props.isOnline };
    }
    return {
      ...practice,
      ...shared,
      typingClockBusy: props.typingClockBusy,
      isOnline: props.isOnline,
      config: props.attempt.config,
      assigned: Boolean(props.attempt.assignmentId),
    };
  }
  if (props.attempt.pluginCode === 'platform-assessment') {
    return {
      ...shared,
      flagged: props.flagged,
      submitPending: props.submitPending,
      saveState: props.saveState,
      isOnline: props.isOnline,
      submitting: props.submitting,
      evaluation: props.attempt.evaluation,
    };
  }
  if (props.attempt.pluginCode === 'platform-quiz') {
    return {
      exercise: props.attempt.exercise,
      progress: props.attempt.quiz,
      readonly: props.readonly,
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
    @repeat="emit('repeat')"
    @retry-sync="emit('retry-sync')"
    @typing-clock="(action: 'pause' | 'resume') => emit('typing-clock', action)"
  />
</template>
