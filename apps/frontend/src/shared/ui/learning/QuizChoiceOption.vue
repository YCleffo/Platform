<script setup lang="ts">
defineProps<{
  optionText: string;
  control: 'radio' | 'checkbox';
  selected: boolean;
  correct: boolean;
  wrong: boolean;
  disabled: boolean;
}>();
const emit = defineEmits<{ select: [] }>();
</script>

<template>
  <button
    type="button"
    class="app-quiz__option"
    :class="{
      'app-quiz__option--selected': selected,
      'app-quiz__option--correct': correct,
      'app-quiz__option--wrong': wrong,
    }"
    :disabled="disabled"
    :role="control"
    :aria-checked="selected"
    @click="emit('select')"
  >
    <span
      class="app-quiz__indicator"
      :class="{ 'app-quiz__checkbox-indicator': control === 'checkbox' }"
    ></span>
    <span class="app-quiz__opt-text">{{ optionText }}</span>
  </button>
</template>

<style scoped>
.app-quiz__option {
  display: flex;
  align-items: center;
  gap: var(--space-10);
  padding: var(--space-8) var(--space-12);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
  color: var(--text-1);
  cursor: pointer;
  text-align: left;
  transition:
    background-color var(--theme-transition),
    border-color var(--theme-transition);
}

.app-quiz__option:hover:not(:disabled) {
  background: var(--surface-2);
  border-color: var(--accent);
}

.app-quiz__option--selected {
  border-color: var(--accent);
  background: var(--surface-2);
}

.app-quiz__option.app-quiz__option--correct,
.app-quiz__option.app-quiz__option--correct:not(:disabled) {
  border-color: var(--success);
  background: var(--surface-2);
}

.app-quiz__option.app-quiz__option--wrong,
.app-quiz__option.app-quiz__option--wrong:not(:disabled) {
  border-color: var(--danger);
  background: var(--surface-2);
}

.app-quiz__indicator {
  width: 14px;
  height: 14px;
  border-radius: 50%;
  border: 2px solid var(--border);
  flex-shrink: 0;
  transition: border-color var(--theme-transition);
}

.app-quiz__checkbox-indicator {
  border-radius: 3px;
}

.app-quiz__option--selected .app-quiz__indicator {
  border-color: var(--accent);
  background-color: var(--accent);
}

.app-quiz__opt-text {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  flex: 1;
  color: var(--text-1);
}
</style>
