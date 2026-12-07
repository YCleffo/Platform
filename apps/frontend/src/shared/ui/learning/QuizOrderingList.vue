<script setup lang="ts">
import { computed, ref } from 'vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import type { QuizOption } from './types';
import { useQuizTranslate } from './quizI18n';

const props = defineProps<{
  items: string[];
  options: QuizOption[];
  correctAnswer: string | string[];
  checked: boolean;
  disabled: boolean;
}>();
const emit = defineEmits<{
  move: [index: number, direction: 'up' | 'down'];
  reorder: [from: number, to: number];
}>();
const t = useQuizTranslate();
const draggedIndex = ref<number | null>(null);

const correctList = computed(() => (Array.isArray(props.correctAnswer) ? props.correctAnswer : []));
function optionText(id: string): string {
  return props.options.find((option) => option.id === id)?.text ?? id;
}

function onDragStart(index: number, event: DragEvent): void {
  if (props.checked || props.disabled) return;
  draggedIndex.value = index;
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', String(index));
  }
}
function onDragOver(event: DragEvent): void {
  event.preventDefault();
  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = 'move';
  }
}
function onDrop(targetIndex: number): void {
  const from = draggedIndex.value;
  draggedIndex.value = null;
  if (props.checked || props.disabled || from === null || from === targetIndex) return;
  emit('reorder', from, targetIndex);
}
</script>

<template>
  <div class="app-quiz__ordering-list">
    <div
      v-for="(optId, optIndex) in items"
      :key="optId"
      class="app-quiz__order-item"
      :class="{
        'app-quiz__order-item--correct': checked && correctList[optIndex] === optId,
        'app-quiz__order-item--wrong': checked && correctList[optIndex] !== optId,
      }"
      :draggable="!checked && !disabled"
      @dragstart="onDragStart(optIndex, $event)"
      @dragover="onDragOver"
      @drop="onDrop(optIndex)"
    >
      <span class="app-quiz__order-pos">{{ optIndex + 1 }}</span>
      <span
        class="app-quiz__order-handle"
        aria-hidden="true"
      >
        <AppIcon
          name="reorder"
          :size="18"
        />
      </span>
      <span class="app-quiz__opt-text">{{ optionText(optId) }}</span>

      <div
        v-if="!checked && !disabled"
        class="app-quiz__order-actions"
      >
        <button
          v-tooltip="true"
          type="button"
          class="app-quiz__arrow-btn"
          :disabled="optIndex === 0"
          :aria-label="t('education.moveUp')"
          @click="emit('move', optIndex, 'up')"
        >
          <AppIcon
            name="arrow-up"
            :size="18"
          />
        </button>
        <button
          v-tooltip="true"
          type="button"
          class="app-quiz__arrow-btn"
          :disabled="optIndex === items.length - 1"
          :aria-label="t('education.moveDown')"
          @click="emit('move', optIndex, 'down')"
        >
          <AppIcon
            name="arrow-down"
            :size="18"
          />
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.app-quiz__ordering-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.app-quiz__order-item {
  display: flex;
  align-items: center;
  gap: var(--space-10);
  padding: var(--space-8) var(--space-12);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
  color: var(--text-1);
  cursor: grab;
  user-select: none;
  -webkit-user-select: none;
  transition:
    background-color var(--theme-transition),
    border-color var(--theme-transition);
}

.app-quiz__order-item:active {
  cursor: grabbing;
}

.app-quiz__order-item--correct {
  border-color: var(--success);
}

.app-quiz__order-item--wrong {
  border-color: var(--danger);
}

.app-quiz__order-pos {
  width: 20px;
  height: 20px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--surface-2);
  color: var(--text-1);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.app-quiz__order-handle {
  display: inline-flex;
  align-items: center;
  color: var(--text-2);
}

.app-quiz__order-actions {
  display: flex;
  gap: var(--space-4);
}

.app-quiz__arrow-btn {
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
  color: var(--text-1);
  cursor: pointer;
  padding: var(--space-2) var(--space-6);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  transition: background-color var(--theme-transition);
}

.app-quiz__arrow-btn:hover:not(:disabled) {
  background: var(--surface);
}

.app-quiz__arrow-btn:disabled {
  opacity: 0.3;
  cursor: not-allowed;
}

.app-quiz__opt-text {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  flex: 1;
  color: var(--text-1);
}
</style>
