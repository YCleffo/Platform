<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { actT } from '../activityI18n';

interface MemoryRound {
  id: string;
  sequence?: number;
  gridSize: number;
  previewMs: number;
  pattern: number[];
}

const props = defineProps<{
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
}>();

const rounds = computed(() =>
  Array.isArray(props.exercise.rounds) ? (props.exercise.rounds as MemoryRound[]) : [],
);
const roundIdx = ref(0);
const phase = ref<'preview' | 'recall'>('preview');
const answers = ref<Record<string, number[]>>({});
watch(
  () => props.initialAnswers,
  (value) => {
    answers.value = { ...(value as Record<string, number[]>) };
  },
  { immediate: true },
);
const currentRound = computed(() => rounds.value[roundIdx.value] ?? null);
const previewIndex = ref(0);
const highlighted = computed(() => {
  const round = currentRound.value;
  if (!round) return [];
  if (phase.value === 'recall') return answers.value[round.id] ?? [];
  return round.sequence ? [round.pattern[previewIndex.value]] : round.pattern;
});
watch(
  [currentRound, () => props.readonly],
  ([round, readonly], _, onCleanup) => {
    if (!round || readonly) {
      phase.value = 'recall';
      return;
    }
    phase.value = 'preview';
    previewIndex.value = 0;
    const steps = round.sequence ? Math.max(1, round.pattern.length) : 1;
    const timer = setInterval(
      () => {
        if (++previewIndex.value >= steps) {
          clearInterval(timer);
          phase.value = 'recall';
        }
      },
      (round.previewMs || 1800) / steps,
    );
    onCleanup(() => clearInterval(timer));
  },
  { immediate: true },
);

function toggleCell(idx: number): void {
  if (!currentRound.value || phase.value !== 'recall' || props.readonly) return;
  const rid = currentRound.value.id;
  const list = [...(answers.value[rid] ?? [])];
  const pos = list.indexOf(idx);
  if (pos >= 0) list.splice(pos, 1);
  else list.push(idx);
  answers.value = { ...answers.value, [rid]: list };
  emit('update:submission', { answers: answers.value }, {});
}

function nextRoundOrFinish(): void {
  if (roundIdx.value + 1 < rounds.value.length) {
    roundIdx.value += 1;
  } else {
    emit('submit', { answers: answers.value }, {});
  }
}
</script>

<template>
  <div
    v-if="currentRound"
    class="uact-mem"
  >
    <header class="uact-mem__top">
      <strong v-if="currentRound.sequence">
        {{ actT('memoryRound', { number: currentRound.sequence }) }}
      </strong>
      <strong v-else>{{ roundIdx + 1 }} / {{ rounds.length }}</strong>
      <span>{{ phase === 'preview' ? actT('memorizeHint') : actT('recallHint') }}</span>
    </header>

    <div
      class="uact-mem__grid"
      :style="{
        gridTemplateColumns: `repeat(${currentRound.gridSize}, minmax(0, var(--control-size-l)))`,
      }"
    >
      <AppButton
        v-for="idx in currentRound.gridSize * currentRound.gridSize"
        :key="idx - 1"
        size="xs"
        touch-target="compact"
        block
        class="uact-mem__cell"
        :label="
          actT('memoryCell', {
            row: Math.floor((idx - 1) / currentRound.gridSize) + 1,
            column: ((idx - 1) % currentRound.gridSize) + 1,
          })
        "
        :aria-pressed="phase === 'recall' && !!answers[currentRound.id]?.includes(idx - 1)"
        :variant="highlighted.includes(idx - 1) ? 'primary' : 'secondary'"
        :disabled="phase === 'preview' || readonly"
        @click="toggleCell(idx - 1)"
      />
    </div>

    <AppButton
      v-if="!readonly && phase === 'recall'"
      variant="primary"
      @click="nextRoundOrFinish"
    >
      {{ roundIdx + 1 < rounds.length ? actT('checkRound') : actT('submit') }}
    </AppButton>
  </div>
</template>

<style scoped>
.uact-mem {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-12);
}
.uact-mem__top {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: center;
}
.uact-mem__grid {
  display: grid;
  inline-size: 100%;
  gap: var(--space-6);
}
.uact-mem__cell {
  aspect-ratio: 1;
}
</style>
