<script setup lang="ts">
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';

const props = withDefaults(
  defineProps<{
    title: string;
    description?: string | null;
    snippet?: string | null;
    query?: string;
    to?: RouteLocationRaw;
    selected?: boolean;
    disabled?: boolean;
    compact?: boolean;
  }>(),
  { selected: undefined },
);
const emit = defineEmits<{ highlight: []; select: [] }>();
const element = computed(() => (props.disabled ? 'div' : props.to ? AppNavLink : 'button'));
const matchPattern = computed(() => {
  const query = props.query?.trim();
  if (!query) return null;
  const terms = query.split(/\s+/).map((term) => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
  return new RegExp(`(${terms.join('|')})`, 'giu');
});
const textFields = computed(() =>
  [
    { key: 'title', text: props.title, tag: 'strong' },
    { key: 'description', text: props.description, tag: 'span' },
    { key: 'snippet', text: props.snippet, tag: 'span' },
  ].flatMap(({ key, text, tag }) => {
    if (!text) return [];
    const segments = matchPattern.value ? text.split(matchPattern.value) : [text];
    return [{ key, tag, segments }];
  }),
);

function highlight(): void {
  if (!props.disabled) emit('highlight');
}

function keepInputFocus(event: MouseEvent): void {
  if (props.selected !== undefined) event.preventDefault();
}

function select(): void {
  if (!props.disabled && !props.to) emit('select');
}
</script>

<template>
  <component
    :is="element"
    v-bind="to && !disabled ? { to, current: false } : { type: disabled ? undefined : 'button' }"
    class="app-search-option"
    :class="{ 'app-search-option--compact': compact }"
    :role="selected === undefined ? undefined : 'option'"
    :aria-selected="selected"
    :aria-disabled="disabled || undefined"
    :tabindex="selected === undefined || disabled ? undefined : -1"
    @mouseenter="highlight"
    @focus="highlight"
    @mousedown="keepInputFocus"
    @click="select"
  >
    <span
      v-if="$slots.icon"
      class="app-search-option__icon"
      aria-hidden="true"
    >
      <slot name="icon" />
    </span>
    <span class="app-search-option__copy">
      <component
        :is="field.tag"
        v-for="field in textFields"
        :key="field.key"
        :class="[
          field.key === 'title' ? 'app-search-option__title' : 'app-search-option__detail',
          { 'app-search-option__snippet': field.key === 'snippet' },
        ]"
      >
        <template
          v-for="(segment, index) in field.segments"
          :key="index"
        >
          <mark v-if="index % 2">{{ segment }}</mark>
          <template v-else>{{ segment }}</template>
        </template>
      </component>
    </span>
    <span
      v-if="$slots.badges"
      class="app-search-option__badges"
    >
      <slot name="badges" />
    </span>
  </component>
</template>

<style scoped>
.app-search-option {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: var(--space-8);
  width: 100%;
  min-width: 0;
  padding: var(--space-10) var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  color: var(--text-1);
  text-align: start;
  text-decoration: none;
  transition: var(--theme-transition);
}

.app-search-option:not([aria-disabled='true']):hover,
.app-search-option[aria-selected='true'] {
  background: var(--selected-surface);
  border-color: var(--selected-accent);
}

.app-search-option:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-search-option__icon {
  display: inline-flex;
  color: var(--accent-text);
}

.app-search-option__copy {
  display: grid;
  flex: 1 1 min(100%, 10rem);
  gap: var(--space-2);
  min-width: 0;
  overflow-wrap: anywhere;
}

.app-search-option__title {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.app-search-option__detail {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-search-option--compact .app-search-option__snippet {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.app-search-option mark {
  padding-inline: var(--space-2);
  border-radius: var(--radius-control-s);
  background: var(--accent-soft-2);
  color: var(--text-1);
}

.app-search-option__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}
</style>
