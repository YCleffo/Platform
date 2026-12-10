<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { ActivityAttempt } from '../activityApi';
import { actT } from '../activityI18n';
import TypingConfigToolbar from '../typing/TypingConfigToolbar.vue';
import TypingHistory from '../typing/TypingHistory.vue';
import TypingMetrics from '../typing/TypingMetrics.vue';
import TypingResults from '../typing/TypingResults.vue';
import TypingStage from '../typing/TypingStage.vue';
import type { TypingArenaConfig } from '../typing/typingEngine';
import { useTypingSession } from '../typing/useTypingSession';

const props = defineProps<{
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
  config?: Record<string, unknown>;
  attempt?: ActivityAttempt | null;
  assigned?: boolean;
  history?: Array<Record<string, unknown>>;
  submitting?: boolean;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  restart: [config: TypingArenaConfig];
}>();

const {
  localConfig,
  showCustomEditor,
  customTextDraft,
  zenFocusMode,
  isZen,
  language,
  timeLimitSeconds,
  typedText,
  elapsedMs,
  isComposing,
  composingText,
  hasStartedTyping,
  sessionEpoch,
  expectedGraphemes,
  promptWords,
  cursorIndex,
  characterStates,
  historyRows,
  stats,
  remainingSeconds,
  isEvaluated,
  canonicalResult,
  submittedLocally,
  canSubmit,
  chartPoints,
  onInput,
  onCompositionStart,
  onCompositionUpdate,
  onCompositionEnd,
  finishTyping,
  updateConfigAndRestart,
  applyCustomText,
  triggerRestart,
} = useTypingSession(props, {
  onUpdateSubmission: (submission, telemetry) => emit('update:submission', submission, telemetry),
  onSubmit: (submission, telemetry) => emit('submit', submission, telemetry),
  onRestart: (config) => emit('restart', config),
});

const dimmed = computed(() => zenFocusMode.value && hasStartedTyping.value && !props.readonly);
</script>

<template>
  <div
    class="uact-arena"
    :class="{ 'uact-arena--zen-focus': dimmed }"
  >
    <TypingConfigToolbar
      v-if="!isEvaluated && !submittedLocally"
      :config="localConfig"
      :assigned="Boolean(assigned)"
      :language="language"
      :time-limit-seconds="timeLimitSeconds"
      :zen-focus-mode="zenFocusMode"
      :dimmed="dimmed"
      :show-custom-editor="showCustomEditor"
      v-model:custom-text-draft="customTextDraft"
      @update-config="updateConfigAndRestart"
      @apply-custom="applyCustomText"
      @toggle-focus="zenFocusMode = !zenFocusMode"
    />

    <template v-if="!isEvaluated">
      <TypingMetrics
        :remaining-seconds="remainingSeconds"
        :is-zen="isZen"
        :elapsed-ms="elapsedMs"
        :typed-count="cursorIndex"
        :expected-count="expectedGraphemes.length"
        :stats="stats"
        :is-composing="isComposing"
        :composing-text="composingText"
      />

      <TypingStage
        :typed-text="typedText"
        :prompt-words="promptWords"
        :character-states="characterStates"
        :cursor-index="cursorIndex"
        :readonly="Boolean(readonly || submittedLocally)"
        :is-zen="isZen"
        :language="language"
        :has-started-typing="hasStartedTyping"
        :session-epoch="sessionEpoch"
        @input="onInput"
        @composition-start="onCompositionStart"
        @composition-update="onCompositionUpdate"
        @composition-end="onCompositionEnd"
      />

      <div class="uact-arena__footer">
        <div class="uact-arena__actions">
          <AppButton
            v-if="!readonly"
            variant="primary"
            size="s"
            :loading="submitting"
            :disabled="!canSubmit"
            @click="finishTyping"
          >
            {{ actT(submittedLocally ? 'typingRetryResult' : 'submit') }}
          </AppButton>
          <AppButton
            v-if="!assigned && !readonly && !submittedLocally"
            variant="secondary"
            size="s"
            @click="triggerRestart"
          >
            {{ actT('typingRestart') }}
          </AppButton>
        </div>
      </div>
    </template>

    <TypingResults
      v-else-if="canonicalResult"
      :result="canonicalResult"
      :assigned="Boolean(assigned)"
      :chart-points="chartPoints"
      @restart="triggerRestart"
    />
    <p
      v-else
      role="status"
      class="uact-arena__hint"
    >
      {{ actT('typingPendingResult') }}
    </p>

    <TypingHistory
      v-if="historyRows.length > 0"
      :rows="historyRows"
      :dimmed="dimmed"
    />
  </div>
</template>

<style scoped>
.uact-arena {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.uact-arena__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
}

.uact-arena__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-10);
}

.uact-arena__hint {
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  margin: 0;
}
</style>
