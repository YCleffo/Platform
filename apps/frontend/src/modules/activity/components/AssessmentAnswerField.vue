<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import { actT } from '../activityI18n';
import type { AssessmentQuestionView } from '../assessmentTypes';

const props = defineProps<{ question: AssessmentQuestionView; readonly?: boolean }>();
const answer = defineModel<unknown>();
const orderList = ref<HTMLElement>();
const orderedItems = computed(() => {
  const { question } = props;
  if (question.questionType !== 'ordering') return [];

  return Array.isArray(answer.value) ? (answer.value as string[]) : (question.content.items ?? []);
});

function normalizeOption(opt: string | { id?: string; value?: string; label?: string }): {
  value: string;
  label: string;
} {
  if (typeof opt === 'string') return { value: opt, label: opt };
  const val = String(opt.value ?? opt.id ?? opt.label ?? '');
  const lbl = String(opt.label ?? opt.value ?? opt.id ?? '');
  return { value: val, label: lbl };
}

const options = computed(() =>
  (
    props.question.content.options ??
    (props.question.questionType === 'true_false'
      ? [
          { value: 'true', label: actT('trueLabel') },
          { value: 'false', label: actT('falseLabel') },
        ]
      : [])
  ).map(normalizeOption),
);

function toggleMulti(val: string): void {
  if (props.readonly) return;
  const cur = Array.isArray(answer.value) ? [...(answer.value as string[])] : [];
  const idx = cur.indexOf(val);
  if (idx >= 0) cur.splice(idx, 1);
  else cur.push(val);
  answer.value = cur;
}

function setMatch(leftKey: string, rightVal: string): void {
  if (props.readonly) return;
  const cur =
    typeof answer.value === 'object' && answer.value !== null
      ? { ...(answer.value as Record<string, string>) }
      : {};
  cur[leftKey] = rightVal;
  answer.value = cur;
}

async function moveOrdering(idx: number, dir: -1 | 1): Promise<void> {
  if (props.readonly) return;
  const list = [...orderedItems.value];
  const nextIdx = idx + dir;
  if (nextIdx < 0 || nextIdx >= list.length) return;
  const tmp = list[idx]!;
  list[idx] = list[nextIdx]!;
  list[nextIdx] = tmp;
  answer.value = list;
  // Reordering replaces the row. Keep keyboard focus on the item, including at either edge.
  await nextTick();
  const row = orderList.value?.children[nextIdx];
  const direction = nextIdx === 0 ? 1 : nextIdx === list.length - 1 ? -1 : dir;
  const target = row?.querySelector<HTMLButtonElement>(`[data-move="${direction}"]`);
  target?.focus();
}
</script>
<template>
  <!-- Single Choice / True-False -->
  <AppRadioGroup
    v-if="question.questionType === 'single_choice' || question.questionType === 'true_false'"
    :name="`q-${question.id}`"
    :label="question.content.prompt || actT('studentAnswerLabel')"
    :model-value="String(answer ?? '')"
    :options="options"
    :disabled="readonly"
    hide-label
    @update:model-value="answer = $event"
  />

  <!-- Multi Choice -->
  <div
    v-else-if="question.questionType === 'multi_choice'"
    class="uact-assess__opts"
  >
    <AppCheckbox
      v-for="opt in options"
      :key="opt.value"
      :id="`q-${question.id}-${encodeURIComponent(opt.value)}`"
      :label="opt.label"
      :model-value="Array.isArray(answer) && (answer as string[]).includes(opt.value)"
      :disabled="readonly"
      @update:model-value="toggleMulti(opt.value)"
    />
  </div>

  <!-- Short Text / Numeric -->
  <AppInput
    v-else-if="question.questionType === 'short_text' || question.questionType === 'numeric'"
    :id="`assessment-answer-${question.id}`"
    :model-value="(answer as string | number | undefined) ?? ''"
    class="uact-assess__input"
    :label="question.content.prompt || actT('studentAnswerLabel')"
    hide-label
    :type="question.questionType === 'numeric' ? 'number' : 'text'"
    :disabled="readonly"
    @update:model-value="answer = $event"
  />

  <!-- Long Text -->
  <AppInput
    v-else-if="question.questionType === 'long_text'"
    :id="`assessment-answer-${question.id}`"
    :model-value="(answer as string | undefined) ?? ''"
    class="uact-assess__input"
    :label="question.content.prompt || actT('studentAnswerLabel')"
    hide-label
    multiline
    :rows="4"
    :disabled="readonly"
    @update:model-value="answer = String($event)"
  />

  <!-- Matching -->
  <div
    v-else-if="question.questionType === 'matching'"
    class="uact-assess__opts"
  >
    <div
      v-for="pair in question.content.pairs || []"
      :key="pair.left"
      class="uact-assess__pair"
    >
      <span>{{ pair.left }}</span>
      <AppInput
        :id="`assessment-match-${question.id}-${pair.left}`"
        class="uact-assess__input uact-assess__pair-input"
        :label="pair.left"
        hide-label
        :model-value="(answer as Record<string, string> | undefined)?.[pair.left] ?? ''"
        :disabled="readonly"
        @update:model-value="setMatch(pair.left, String($event))"
      />
    </div>
  </div>

  <!-- Ordering -->
  <div
    v-else-if="question.questionType === 'ordering'"
    ref="orderList"
    class="uact-assess__opts"
  >
    <div
      v-for="(item, oi) in orderedItems"
      :key="`${item}-${oi}`"
      class="uact-assess__pair"
    >
      <span>{{ oi + 1 }}. {{ item }}</span>
      <div
        v-if="!readonly"
        class="uact-assess__order-btns"
        role="group"
        :aria-label="item"
      >
        <AppButton
          icon="arrow-up"
          size="s"
          variant="secondary"
          data-move="-1"
          :label="actT('moveUp')"
          :disabled="oi === 0"
          @click="moveOrdering(oi, -1)"
        />
        <AppButton
          icon="arrow-down"
          size="s"
          variant="secondary"
          data-move="1"
          :label="actT('moveDown')"
          :disabled="oi === orderedItems.length - 1"
          @click="moveOrdering(oi, 1)"
        />
      </div>
    </div>
  </div>
</template>
<style scoped>
.uact-assess__opts {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}
.uact-assess__pair {
  display: flex;
  overflow-wrap: anywhere;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-s);
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
}
.uact-assess__input {
  width: 100%;
}
.uact-assess__pair-input {
  max-width: 260px;
}
.uact-assess__order-btns {
  display: flex;
  gap: var(--space-6);
}

@media (max-width: 600px) {
  .uact-assess__pair {
    flex-direction: column;
    align-items: stretch;
  }
  .uact-assess__pair-input {
    max-width: none;
  }
}
</style>
