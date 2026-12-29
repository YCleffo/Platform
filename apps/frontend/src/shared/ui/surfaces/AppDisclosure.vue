<script setup lang="ts">
import { ref, useId } from 'vue';
import { ChevronDown } from '@/shared/ui/icons';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';

defineProps<{
  label: string;
  disabled?: boolean;
  loading?: boolean;
  divided?: boolean;
  variant?: 'inline' | 'row';
  contextual?: boolean;
}>();
const open = defineModel<boolean>({ default: false });
const id = `disclosure-${useId()}`;
const trigger = ref<HTMLButtonElement>();

function onEscape(event: KeyboardEvent) {
  if (!open.value || event.defaultPrevented || event.isComposing) return;
  event.preventDefault();
  event.stopPropagation();
  open.value = false;
  trigger.value?.focus({ preventScroll: true });
}
</script>

<template>
  <section
    class="app-disclosure"
    :class="{
      'app-disclosure--open': open,
      'app-disclosure--row': variant === 'row',
      'app-disclosure--divided': divided,
      'app-disclosure--with-actions': $slots.actions,
    }"
    :aria-hidden="loading || undefined"
    @keydown.esc="onEscape"
  >
    <div
      v-if="loading"
      class="app-disclosure__trigger app-disclosure__placeholder"
    >
      <AppSkeleton
        variant="line"
        class="app-disclosure__placeholder-label"
      />
      <AppSkeleton
        variant="line"
        class="app-disclosure__placeholder-icon"
      />
    </div>
    <button
      v-else
      ref="trigger"
      :id="`${id}-trigger`"
      type="button"
      class="app-disclosure__trigger"
      :aria-expanded="open"
      :aria-controls="`${id}-content`"
      :data-context-long-press="contextual ? '' : undefined"
      :disabled="disabled"
      @click="open = !open"
    >
      <span class="app-disclosure__label">{{ label }}</span>
      <span
        v-if="$slots.summary"
        class="app-disclosure__summary"
      >
        <slot name="summary" />
      </span>
      <ChevronDown
        class="app-disclosure__icon"
        size="var(--icon-control)"
        aria-hidden="true"
      />
    </button>
    <div
      v-if="$slots.actions"
      class="app-disclosure__actions"
    >
      <slot name="actions" />
    </div>
    <Transition
      v-if="!loading"
      name="disclosure"
    >
      <div
        v-show="open"
        :id="`${id}-content`"
        class="app-disclosure__content"
        role="region"
        :inert="!open"
        :aria-hidden="!open"
        :aria-labelledby="`${id}-trigger`"
      >
        <div class="app-disclosure__inner"><slot /></div>
      </div>
    </Transition>
  </section>
</template>

<style scoped>
.app-disclosure {
  min-width: 0;
}
.app-disclosure--with-actions {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: stretch;
}
.app-disclosure__actions {
  display: flex;
  align-items: center;
  padding-inline-end: var(--space-8);
  transition: var(--theme-transition);
}
.app-disclosure--row.app-disclosure--open > .app-disclosure__actions {
  background: var(--accent-soft);
}
.app-disclosure--with-actions > .app-disclosure__content {
  grid-column: 1 / -1;
}
.app-disclosure--divided {
  border-top: var(--control-stroke) solid var(--border);
  padding-block: var(--space-8);
  transition: var(--theme-transition);
}
.app-disclosure__trigger {
  transition: var(--theme-transition);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  width: 100%;
  min-height: var(--control-h-s);
  padding: var(--space-4) 0;
  border: 0;
  background: transparent;
  color: inherit;
  text-align: start;
  cursor: pointer;
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}
.app-disclosure__label {
  min-width: 0;
  overflow-wrap: break-word;
}
.app-disclosure__summary {
  margin-inline-start: auto;
  flex: none;
  max-inline-size: 50%;
}
.app-disclosure__trigger:has(.app-disclosure__summary) {
  gap: var(--space-6);
}
.app-disclosure__trigger:disabled {
  cursor: default;
  opacity: 0.55;
}
.app-disclosure__trigger:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-4);
  border-radius: var(--radius-control-s);
}
.app-disclosure--row > .app-disclosure__trigger {
  min-height: var(--action-touch-min);
  padding: var(--space-8) var(--space-12);
  overflow-wrap: anywhere;
}
.app-disclosure--row > .app-disclosure__trigger:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}
.app-disclosure--row > button.app-disclosure__trigger:hover:not(:disabled) {
  background: var(--surface-hover);
}
.app-disclosure__placeholder {
  cursor: default;
}
.app-disclosure__placeholder-label {
  inline-size: 65%;
  max-inline-size: 16em;
}
.app-disclosure__placeholder-icon {
  flex: none;
  inline-size: var(--icon-control);
}
.app-disclosure--row.app-disclosure--open > .app-disclosure__trigger {
  background: var(--accent-soft);
  color: var(--accent-text);
}
.app-disclosure__icon {
  flex: none;
  color: var(--text-2);
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease);
}
.app-disclosure--open > .app-disclosure__trigger .app-disclosure__icon {
  transform: rotate(180deg);
}
.app-disclosure__content {
  display: grid;
  grid-template-rows: 1fr;
}
.app-disclosure__inner {
  min-height: 0;
  overflow: hidden;
}
.disclosure-enter-active,
.disclosure-leave-active {
  transition:
    var(--theme-transition),
    grid-template-rows var(--motion-control-duration) var(--motion-ease),
    opacity var(--motion-control-duration) var(--motion-ease);
}
.disclosure-enter-from,
.disclosure-leave-to {
  grid-template-rows: 0fr;
  opacity: 0;
}
@media (pointer: coarse) {
  .app-disclosure__trigger {
    min-height: var(--control-size-m);
  }
}
</style>
