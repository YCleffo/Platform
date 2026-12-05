<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref, useId, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { actT } from '../activityI18n';

interface BreakdownRow {
  correct?: boolean;
  expected?: string;
  explanation?: string;
}

interface Round {
  id: string;
  prompt: string;
  options: string[];
}

const props = defineProps<{
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
  evaluation?: Record<string, unknown> | null;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
}>();

const groupId = useId();
function isRound(value: unknown): value is Round {
  return (
    typeof value === 'object' &&
    value !== null &&
    'id' in value &&
    typeof value.id === 'string' &&
    'prompt' in value &&
    typeof value.prompt === 'string' &&
    'options' in value &&
    Array.isArray(value.options) &&
    value.options.every((option: unknown) => typeof option === 'string')
  );
}

const rounds = computed<Round[]>(() =>
  Array.isArray(props.exercise.rounds) ? props.exercise.rounds.filter(isRound) : [],
);
const answers = ref<Record<string, unknown>>({ ...props.initialAnswers });
watch(
  () => props.initialAnswers,
  (value) => {
    answers.value = { ...value };
  },
);

const breakdownByRound = computed(() => {
  const raw = props.evaluation?.breakdown;
  const map = new Map<string, BreakdownRow>();
  if (!Array.isArray(raw)) return map;
  for (const row of raw as unknown[]) {
    if (row && typeof row === 'object' && 'itemId' in row && typeof row.itemId === 'string') {
      map.set(row.itemId, {
        correct: 'correct' in row && typeof row.correct === 'boolean' ? row.correct : undefined,
        expected: 'expected' in row && typeof row.expected === 'string' ? row.expected : undefined,
        explanation:
          'explanation' in row && typeof row.explanation === 'string' ? row.explanation : undefined,
      });
    }
  }
  return map;
});

function selectAnswer(id: string, option: string): void {
  answers.value = { ...answers.value, [id]: option };
  emit('update:submission', { answers: answers.value }, {});
}
</script>

<template>
  <div class="uact-logic">
    <fieldset
      v-for="(r, idx) in rounds"
      :key="r.id"
      class="uact-logic__card"
      :class="{
        'is-correct': readonly && breakdownByRound.get(r.id)?.correct === true,
        'is-wrong': readonly && breakdownByRound.get(r.id)?.correct === false,
      }"
    >
      <legend>{{ idx + 1 }}. {{ r.prompt }}</legend>
      <div class="uact-logic__opts">
        <label
          v-for="opt in r.options"
          :key="opt"
          class="uact-logic__opt"
        >
          <input
            type="radio"
            :name="`logic-${groupId}-${r.id}`"
            :value="opt"
            :checked="answers[r.id] === opt"
            :disabled="readonly"
            @change="selectAnswer(r.id, opt)"
          />
          <span>{{ opt }}</span>
        </label>
      </div>
      <div
        v-if="readonly && breakdownByRound.get(r.id)"
        class="uact-logic__feedback"
      >
        <p class="uact-logic__verdict">
          <AppIcon
            :name="breakdownByRound.get(r.id)?.correct ? 'check' : 'close'"
            :size="16"
          />
          <span>
            {{
              breakdownByRound.get(r.id)?.correct ? actT('correctLabel') : actT('incorrectLabel')
            }}
          </span>
          <span v-if="!breakdownByRound.get(r.id)?.correct && breakdownByRound.get(r.id)?.expected">
            ({{ breakdownByRound.get(r.id)?.expected }})
          </span>
        </p>
        <p
          v-if="breakdownByRound.get(r.id)?.explanation"
          class="uact-logic__explanation"
        >
          {{ breakdownByRound.get(r.id)?.explanation }}
        </p>
      </div>
    </fieldset>
    <AppButton
      v-if="!readonly"
      variant="primary"
      @click="emit('submit', { answers }, {})"
    >
      {{ actT('submit') }}
    </AppButton>
  </div>
</template>

<style scoped>
.uact-logic {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}
.uact-logic__card {
  min-inline-size: 0;
  margin: 0;
  padding: var(--space-12);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--border);
  background: var(--card);
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}
.uact-logic__card.is-correct {
  border-color: var(--success);
}
.uact-logic__card.is-wrong {
  border-color: var(--danger);
}
.uact-logic__opts {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-10);
}
.uact-logic__opt {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  padding: var(--space-6) var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  cursor: pointer;
}
.uact-logic__feedback {
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
  color: var(--text-2);
}
.uact-logic__feedback p {
  margin: var(--space-2) 0;
}
.uact-logic__verdict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}
</style>
