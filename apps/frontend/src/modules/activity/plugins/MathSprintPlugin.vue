<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { actT } from '../activityI18n';

const props = defineProps<{
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
}>();

const items = computed(() =>
  Array.isArray(props.exercise.items)
    ? (props.exercise.items as Array<{ id: string; prompt: string }>)
    : [],
);
const answers = ref<Record<string, string>>({});
const startedAt = Date.now();
const answerId = useId();

watch(
  () => props.initialAnswers,
  (value) => {
    answers.value = { ...(value as Record<string, string>) };
  },
  { immediate: true },
);

function setAnswer(id: string, value: string): void {
  answers.value = { ...answers.value, [id]: value };
  emit(
    'update:submission',
    { answers: answers.value },
    { elapsedSeconds: Math.max(1, (Date.now() - startedAt) / 1000) },
  );
}

function finish(): void {
  const sec = Math.max(1, (Date.now() - startedAt) / 1000);
  emit('submit', { answers: answers.value, elapsedSeconds: sec }, { elapsedSeconds: sec });
}
</script>

<template>
  <div class="uact-math">
    <div
      v-for="(item, idx) in items"
      :key="item.id"
      class="uact-math__row"
    >
      <label :for="`${answerId}-${idx}`">{{ idx + 1 }}. {{ item.prompt }} =</label>
      <AppInput
        :id="`${answerId}-${idx}`"
        :model-value="answers[item.id] ?? ''"
        class="uact-math__input"
        type="number"
        :disabled="readonly"
        @update:model-value="setAnswer(item.id, String($event))"
      />
    </div>
    <AppButton
      v-if="!readonly"
      variant="primary"
      @click="finish"
    >
      {{ actT('submit') }}
    </AppButton>
  </div>
</template>

<style scoped>
.uact-math {
  display: flex;
  flex-direction: column;
  gap: var(--space-10);
}
.uact-math__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--card);
  border: var(--control-stroke) solid var(--border);
}
.uact-math__input {
  inline-size: min(40%, 12ch);
}
</style>
