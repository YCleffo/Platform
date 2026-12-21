<script setup lang="ts">
import { computed } from 'vue';
import { actT } from '../activityI18n';
import type { TypingLanguage } from './typingEngine';
import { typingKeyboardRows, typingKeyHint } from './typingKeyboard';

const props = defineProps<{
  language: TypingLanguage;
  expected: string;
  pressed: readonly string[];
  capsLock: boolean;
}>();
const rows = computed(() => typingKeyboardRows(props.language, actT('typingSpaceKey')));
const hint = computed(() => typingKeyHint(rows.value, props.expected, props.capsLock));
const compactLabels: Record<string, string> = {
  Tab: '⇥',
  CapsLock: '⇪',
  Enter: '↵',
  ShiftLeft: '⇧',
  ShiftRight: '⇧',
  MetaLeft: '⊞',
  MetaRight: '⊞',
};
</script>

<template>
  <section
    class="typing-keyboard"
    :aria-label="actT('typingKeyboard')"
  >
    <p
      v-if="hint.capsWarning"
      class="typing-keyboard__hint"
      role="status"
    >
      {{ actT('typingCapsWarning') }}
    </p>
    <p
      v-else-if="hint.shift"
      class="typing-keyboard__hint"
    >
      {{ actT('typingShiftHint') }}
    </p>
    <div
      class="typing-keyboard__rows"
      aria-hidden="true"
    >
      <div
        v-for="(row, index) in rows"
        :key="index"
        class="typing-keyboard__row"
      >
        <span
          v-for="key in row"
          :key="key.code"
          :data-key-code="key.code"
          class="typing-keyboard__key"
          :class="{
            'typing-keyboard__key--next':
              hint.code === key.code || (hint.shift && key.code.startsWith('Shift')),
            'typing-keyboard__key--pressed':
              pressed.includes(key.code) || (capsLock && key.code === 'CapsLock'),
            'typing-keyboard__key--warning': hint.capsWarning && key.code === 'CapsLock',
          }"
          :style="{ flexGrow: key.width }"
        >
          <span
            v-if="key.shifted && key.shifted !== key.label"
            class="typing-keyboard__shift"
          >
            {{ key.shifted }}
          </span>
          <span :class="{ 'typing-keyboard__label--wide': compactLabels[key.code] }">
            {{ key.label }}
          </span>
          <span
            v-if="compactLabels[key.code]"
            class="typing-keyboard__label--compact"
          >
            {{ compactLabels[key.code] }}
          </span>
        </span>
      </div>
    </div>
  </section>
</template>

<style scoped>
.typing-keyboard {
  display: grid;
  gap: var(--space-8);
  min-inline-size: 0;
}
.typing-keyboard__hint {
  color: var(--text-2);
  margin: 0;
}
.typing-keyboard__rows {
  display: grid;
  gap: var(--space-4);
  min-inline-size: 0;
  max-inline-size: 60rem;
  margin-inline: auto;
  inline-size: 100%;
}
.typing-keyboard__row {
  display: flex;
  gap: var(--space-4);
  min-inline-size: 0;
}
.typing-keyboard__key {
  display: grid;
  align-content: center;
  justify-items: center;
  text-align: center;
  flex-basis: 0;
  min-inline-size: 0;
  min-block-size: var(--control-size-l);
  overflow: hidden;
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}
.typing-keyboard__key > span {
  min-inline-size: 0;
  max-inline-size: 100%;
  overflow-wrap: anywhere;
}
.typing-keyboard__label--compact {
  display: none;
}
@media (max-width: 479px) {
  .typing-keyboard__label--wide {
    display: none;
  }
  .typing-keyboard__label--compact {
    display: block;
  }
}
.typing-keyboard__shift {
  color: var(--text-2);
}
.typing-keyboard__key--next {
  background: var(--accent-soft);
  color: var(--accent-text);
  border-color: var(--accent);
}
.typing-keyboard__key--pressed {
  background: var(--accent);
  color: var(--on-accent);
}
.typing-keyboard__key--pressed .typing-keyboard__shift {
  color: inherit;
}
.typing-keyboard__key--warning {
  border-color: var(--danger);
  color: var(--danger-text);
  background: var(--surface);
}
@media (max-width: 767px) {
  .typing-keyboard__row {
    gap: var(--space-2);
  }
  .typing-keyboard__key {
    font-size: var(--type-body-caption-size);
    line-height: var(--type-body-caption-line);
    font-weight: var(--type-body-caption-weight);
    min-block-size: var(--control-size-m);
  }
}
</style>
