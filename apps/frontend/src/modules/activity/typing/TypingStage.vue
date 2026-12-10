<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { TEXT_LIMITS } from '@/shared/validation/textLimits';
import { actT } from '../activityI18n';
import {
  characterStateClass,
  type TypingCharacterState,
  type TypingLanguage,
  type TypingPromptWord,
} from './typingEngine';

const props = defineProps<{
  typedText: string;
  promptWords: TypingPromptWord[];
  characterStates: TypingCharacterState[];
  cursorIndex: number;
  readonly?: boolean;
  isZen: boolean;
  language: TypingLanguage;
  hasStartedTyping: boolean;
  sessionEpoch: number;
}>();

const emit = defineEmits<{
  input: [event: InputEvent];
  'composition-start': [];
  'composition-update': [event: CompositionEvent];
  'composition-end': [event: CompositionEvent];
  keydown: [event: KeyboardEvent];
}>();

const inputId = useId();
const inputRef = ref<HTMLTextAreaElement | null>(null);
const viewportRef = ref<HTMLElement | null>(null);
const focused = ref(false);
const caretPos = ref({ x: 0, y: 0, height: 26 });
let resizeObserver: ResizeObserver | null = null;

function updateCaretPosition(): void {
  const viewport = viewportRef.value;
  if (!viewport) return;
  const targetEl =
    viewport.querySelector<HTMLElement>(`[data-idx="${props.cursorIndex}"]`) ??
    viewport.querySelector<HTMLElement>('[data-idx="end"]');
  if (!targetEl) return;

  const x = targetEl.offsetLeft;
  const y = targetEl.offsetTop;
  const height = targetEl.offsetHeight || 26;
  caretPos.value = { x, y, height };

  const lineH = height + 8;
  if (y < viewport.scrollTop + 4) {
    viewport.scrollTo({ top: Math.max(0, y - 8), behavior: 'smooth' });
  } else if (y + lineH > viewport.scrollTop + viewport.clientHeight - 4) {
    viewport.scrollTo({ top: Math.max(0, y - lineH), behavior: 'smooth' });
  }
}

function focusInput(): void {
  if (!props.readonly) {
    inputRef.value?.focus();
  }
}

function onInput(event: Event): void {
  emit('input', event as InputEvent);
}

function onCompositionUpdate(event: CompositionEvent): void {
  emit('composition-update', event);
}

function onCompositionEnd(event: CompositionEvent): void {
  emit('composition-end', event);
}

function onKeyDown(event: KeyboardEvent): void {
  emit('keydown', event);
}

watch(
  () => [props.typedText, props.cursorIndex],
  () => {
    void nextTick(updateCaretPosition);
  },
);

watch(
  () => props.sessionEpoch,
  () => {
    if (viewportRef.value) viewportRef.value.scrollTop = 0;
    void nextTick(() => {
      updateCaretPosition();
      focusInput();
    });
  },
);

onMounted(() => {
  if (typeof ResizeObserver !== 'undefined' && viewportRef.value) {
    resizeObserver = new ResizeObserver(() => updateCaretPosition());
    resizeObserver.observe(viewportRef.value);
  }
  void nextTick(() => {
    updateCaretPosition();
    focusInput();
  });
});

onBeforeUnmount(() => {
  resizeObserver?.disconnect();
});

defineExpose({ focusInput, updateCaretPosition });
</script>

<template>
  <div
    class="uact-arena__stage"
    :class="{ 'uact-arena__stage--focused': focused }"
    @click="focusInput"
  >
    <div
      v-if="!props.isZen"
      ref="viewportRef"
      class="uact-arena__viewport"
      aria-hidden="true"
    >
      <span
        v-if="!props.readonly"
        class="uact-arena__caret"
        :class="{ 'uact-arena__caret--idle': !props.hasStartedTyping }"
        :style="{
          transform: `translate3d(${caretPos.x}px, ${caretPos.y}px, 0)`,
          height: `${caretPos.height}px`,
        }"
      />
      <span
        v-for="word in props.promptWords"
        :key="word.startIndex"
        class="uact-arena__word"
      >
        <span
          v-for="item in word.chars"
          :key="item.index"
          :data-idx="item.index"
          class="uact-char"
          :class="characterStateClass(props.characterStates[item.index])"
        >
          {{ item.char === ' ' ? '\u00A0' : item.char }}
        </span>
      </span>
      <span
        data-idx="end"
        class="uact-char uact-char--end"
      >
        &nbsp;
      </span>
    </div>

    <div
      v-else
      class="uact-arena__zen-view"
    >
      <p class="uact-arena__zen-hint">{{ actT('typingZenHint') }}</p>
      <div class="uact-arena__zen-text">
        {{ props.typedText || actT('typingPlaceholder') }}
      </div>
    </div>

    <div
      v-if="!focused && !props.readonly"
      class="uact-arena__blur-overlay"
    >
      <span>{{ actT('typingClickToFocus') }}</span>
    </div>

    <textarea
      :id="inputId"
      ref="inputRef"
      class="uact-arena__input"
      :value="props.typedText"
      :disabled="props.readonly"
      :aria-label="actT('typingPlaceholder')"
      rows="3"
      :maxlength="TEXT_LIMITS.multiline"
      spellcheck="false"
      autocapitalize="off"
      autocomplete="off"
      autocorrect="off"
      :lang="props.language"
      @input="onInput"
      @keydown="onKeyDown"
      @compositionstart="emit('composition-start')"
      @compositionupdate="onCompositionUpdate"
      @compositionend="onCompositionEnd"
      @focus="focused = true"
      @blur="focused = false"
    />
  </div>
</template>

<style scoped>
.uact-arena__stage {
  position: relative;
  border-radius: var(--radius-control-m);
  background: var(--card);
  border: 1px solid var(--border);
  padding: var(--space-16) var(--space-20);
  cursor: text;
  transition: var(--theme-transition);
}

.uact-arena__stage--focused {
  border-color: var(--focus-border, var(--accent));
}

.uact-arena__viewport {
  position: relative;
  height: calc(3 * 2.1em + 12px);
  overflow: hidden;
  font-family: var(--font-mono);
  font-size: var(--type-h1-size);
  font-weight: var(--type-h1-weight);
  line-height: calc(var(--type-h1-line) + var(--space-12));
  letter-spacing: 0.01em;
  user-select: none;
  display: flex;
  flex-wrap: wrap;
  align-content: flex-start;
}

.uact-arena__word {
  display: inline-flex;
  white-space: pre;
}

.uact-char {
  color: var(--text-2);
  transition: var(--theme-transition);
}

.uact-char--ok {
  color: var(--text-1);
}

.uact-char--err {
  color: var(--danger);
  text-decoration: underline;
  text-decoration-thickness: 2px;
}

.uact-char--end {
  width: 0.5ch;
}

.uact-arena__caret {
  position: absolute;
  top: 0;
  left: 0;
  width: 2.5px;
  border-radius: var(--radius-detail-s);
  background: var(--accent);
  pointer-events: none;
  transition:
    var(--theme-transition),
    transform var(--motion-fast-duration) var(--motion-ease);
  will-change: transform;
}

.uact-arena__caret--idle {
  animation: uact-blink var(--motion-caret-duration) steps(2, start) infinite;
}

@keyframes uact-blink {
  to {
    opacity: 0.15;
  }
}

.uact-arena__zen-view {
  min-height: 120px;
  font-family: var(--font-mono);
  font-size: var(--type-h2-size);
  font-weight: var(--type-h2-weight);
  line-height: var(--type-h2-line);
}

.uact-arena__zen-hint {
  margin: 0 0 var(--space-8);
  font-family: inherit;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}

.uact-arena__zen-text {
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--text-1);
}

.uact-arena__blur-overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: color-mix(in srgb, var(--card) 72%, transparent);
  backdrop-filter: blur(3px);
  border-radius: var(--radius-control-m);
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
  pointer-events: none;
}

.uact-arena__input {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
  resize: none;
  border: none;
  padding: 0;
  margin: 0;
  cursor: text;
}
</style>
