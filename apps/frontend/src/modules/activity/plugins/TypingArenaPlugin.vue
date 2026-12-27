<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { ActivityAnalytics, ActivityAttempt } from '../activityApi';
import { actT } from '../activityI18n';
import TypingConfigToolbar from '../typing/TypingConfigToolbar.vue';
import TypingHistory from '../typing/TypingHistory.vue';
import TypingMetrics from '../typing/TypingMetrics.vue';
import TypingResults from '../typing/TypingResults.vue';
import TypingStage from '../typing/TypingStage.vue';
import TypingKeyboard from '../typing/TypingKeyboard.vue';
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
  summary?: ActivityAnalytics['summary'] | null;
  historyLoading?: boolean;
  historyError?: boolean;
  submitting?: boolean;
  typingClockBusy?: boolean;
  isOnline?: boolean;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  restart: [config: TypingArenaConfig];
  repeat: [];
  'typing-clock': [action: 'pause' | 'resume'];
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
  paused,
  inputLocked,
  chartSamples,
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
const activeTab = ref('practice');
const tabs = computed(() => [
  { value: 'practice', label: actT('typingPracticeTab') },
  { value: 'records', label: actT('typingRecordsTab') },
]);
const keyboardVisible = ref(true);
try {
  keyboardVisible.value = localStorage.getItem('platform.typing.keyboard.v1') !== 'off';
} catch {
  /* Device storage may be unavailable. */
}
function toggleKeyboard(): void {
  keyboardVisible.value = !keyboardVisible.value;
  try {
    localStorage.setItem('platform.typing.keyboard.v1', keyboardVisible.value ? 'on' : 'off');
  } catch {
    /* The current session retains the choice. */
  }
}
const pressed = ref<string[]>([]);
const capsLock = ref(false);
const expected = computed(() => expectedGraphemes.value[cursorIndex.value] ?? '');
function trackKey(event: KeyboardEvent, down: boolean): void {
  if (down && event.code && !pressed.value.includes(event.code))
    pressed.value = [...pressed.value, event.code];
  else if (!down) pressed.value = pressed.value.filter((code) => code !== event.code);
  capsLock.value = event.getModifierState('CapsLock');
}
function clearPressed(): void {
  pressed.value = [];
}
watch([activeTab, sessionEpoch, submittedLocally], clearPressed);
</script>

<template>
  <div
    class="uact-arena"
    :class="{ 'uact-arena--zen-focus': dimmed }"
  >
    <AppTabs
      :model-value="activeTab"
      :items="tabs"
      :label="actT('typingRecordsLabel')"
      size="s"
      @update:model-value="activeTab = $event"
    >
      <template #panel="{ value }">
        <div
          v-if="value === 'practice'"
          class="uact-arena__practice"
        >
          <TypingConfigToolbar
            v-if="!isEvaluated && !submittedLocally && (!readonly || assigned)"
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
          >
            <template #actions>
              <AppIconButton
                v-if="!readonly"
                icon="keyboard"
                variant="secondary"
                size="s"
                :label="actT(keyboardVisible ? 'typingHideKeyboard' : 'typingShowKeyboard')"
                :aria-pressed="keyboardVisible"
                @click="toggleKeyboard"
              />
            </template>
          </TypingConfigToolbar>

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
              :readonly="inputLocked || submittedLocally"
              :is-zen="isZen"
              :language="language"
              :has-started-typing="hasStartedTyping"
              :session-epoch="sessionEpoch"
              @input="onInput"
              @composition-start="onCompositionStart"
              @composition-update="onCompositionUpdate"
              @composition-end="onCompositionEnd"
              @keydown="trackKey($event, true)"
              @keyup="trackKey($event, false)"
              @blur="clearPressed"
            />

            <TypingKeyboard
              v-if="keyboardVisible && !readonly && !submittedLocally"
              :language="language"
              :expected="expected"
              :pressed="pressed"
              :caps-lock="capsLock"
            />

            <div class="uact-arena__footer">
              <div class="uact-arena__actions">
                <AppButton
                  v-if="
                    !readonly &&
                    !submittedLocally &&
                    (paused || attempt?.typingClock?.state === 'running')
                  "
                  variant="secondary"
                  size="s"
                  :disabled="typingClockBusy || submitting || isOnline === false || isComposing"
                  @click="emit('typing-clock', paused ? 'resume' : 'pause')"
                >
                  {{ actT(paused ? 'typingResume' : 'typingPause') }}
                </AppButton>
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
                  @click="emit('repeat')"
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
            :chart-samples="chartSamples"
            @restart="triggerRestart"
            @repeat="emit('repeat')"
          />
          <p
            v-else
            role="status"
            class="uact-arena__hint"
          >
            {{ actT('typingPendingResult') }}
          </p>
        </div>
        <TypingHistory
          v-else
          :rows="historyRows"
          :summary="summary"
          :loading="Boolean(historyLoading)"
          :error="Boolean(historyError)"
        />
      </template>
    </AppTabs>
  </div>
</template>

<style scoped>
.uact-arena {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  min-inline-size: 0;
}
.uact-arena__practice {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  min-inline-size: 0;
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
