<script setup lang="ts">
import { computed } from 'vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { AppIcon, Check, ChevronLeft, ChevronRight, X } from '@/shared/ui/icons';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { shortcutAria, shortcutLabel } from '@/shared/navigation/shortcuts';
import type { MenuItem, MenuLevel } from './types';

const props = defineProps<{
  menuId: string;
  level: MenuLevel;
  quickActions: readonly MenuItem[];
  contextMenu: boolean;
  isModal: boolean;
  drill: boolean;
  searchable: boolean;
  searchMaxLength?: number;
  size: 's' | 'm';
  shortcutHints: boolean;
  expandedId?: string;
}>();
const query = defineModel<string>('query', { required: true });
const focusedItemId = defineModel<string>('focusedItemId', { required: true });
const emit = defineEmits<{
  activate: [item: MenuItem, depth: number, event: MouseEvent | KeyboardEvent];
  hover: [item: MenuItem, depth: number, event: PointerEvent];
  back: [depth: number];
  clear: [];
  leavePreview: [event: PointerEvent];
  scrollPreview: [event: Event];
}>();
const showSearch = computed(() => props.searchable && (!props.level.depth || props.drill));
const nestedId = computed(() => `${props.menuId}-${props.level.depth + 1}`);
</script>

<template>
  <section
    class="app-menu__panel"
    :class="{
      'app-menu__panel--s': size === 's',
      'app-menu__panel--modal': isModal,
      'app-menu__panel--context': contextMenu,
    }"
    :data-menu-depth="level.depth"
  >
    <div
      v-if="!level.depth && quickActions.length"
      class="app-menu__quick-actions"
      role="group"
      :aria-label="$t('menus.quickActions')"
    >
      <AppIconButton
        v-for="action in quickActions"
        :key="action.id"
        :label="action.label"
        :aria-pressed="action.checked"
        :disabled="action.disabled"
        :data-menu-action="action.id"
        :variant="action.checked ? 'soft' : 'secondary'"
        @click="emit('activate', action, level.depth, $event)"
      >
        <component
          :is="typeof action.icon === 'string' ? AppIcon : action.icon"
          v-bind="typeof action.icon === 'string' ? { name: action.icon } : {}"
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </AppIconButton>
    </div>
    <div class="app-menu__surface">
      <div
        v-if="!level.depth && $slots.heading"
        class="app-menu__heading"
      >
        <slot name="heading" />
      </div>
      <header
        v-if="(level.depth && drill) || showSearch"
        class="app-menu__header"
        :class="{ 'app-menu__header--nested': level.depth }"
      >
        <button
          v-if="level.depth && drill"
          type="button"
          class="app-menu__back"
          @click="emit('back', level.depth)"
        >
          <ChevronLeft
            size="var(--icon-control)"
            aria-hidden="true"
          />
          <span>
            {{ $t('menus.back') }}
            <small>{{ level.label }}</small>
          </span>
        </button>
        <AppInput
          v-if="showSearch"
          class="app-menu__search"
          :id="`${menuId}-search-${level.depth}`"
          v-model="query"
          type="search"
          :maxlength="searchMaxLength"
          :label="$t('menus.search')"
          :placeholder="$t('menus.search')"
          autocomplete="off"
          size="s"
          hide-label
        >
          <template #trailing>
            <AppIconButton
              :class="{ 'layout-hidden': !query }"
              :disabled="!query"
              :aria-hidden="!query || undefined"
              :label="$t('menus.clearSearch')"
              size="xs"
              @click="emit('clear')"
            >
              <X size="var(--icon-s)" />
            </AppIconButton>
          </template>
        </AppInput>
      </header>
      <AppScrollArea
        v-slot="{ viewport }"
        :viewport-id="!level.depth || drill ? menuId : `${menuId}-${level.depth}`"
        :label="level.label"
        :rail="!isModal"
        overlay
      >
        <component
          :is="level.choices ? AppNavRail : 'ul'"
          v-bind="
            level.choices
              ? {
                  ...viewport,
                  menu: true,
                  hoverPreview: true,
                  label: level.label,
                  markerSize: size,
                }
              : { ...viewport, 'aria-label': level.label }
          "
          role="menu"
          class="app-menu__list"
          @pointerleave="emit('leavePreview', $event)"
          @scroll.passive="emit('scrollPreview', $event)"
        >
          <li
            v-for="item in level.items"
            :key="item.id"
            :role="item.kind === 'separator' ? 'separator' : 'none'"
            :class="{
              'app-menu__separator': item.kind === 'separator',
              'app-menu__group-row': item.kind === 'group',
            }"
          >
            <span
              v-if="item.kind === 'group'"
              class="app-menu__group"
            >
              {{ item.label }}
            </span>
            <component
              v-else-if="item.kind !== 'separator'"
              :is="level.links.has(item.id) ? 'a' : 'button'"
              v-tooltip.right.delayed="
                shortcutHints
                  ? item.shortcutAction
                    ? shortcutLabel(item.shortcutAction)
                    : item.shortcut
                  : undefined
              "
              :type="level.links.has(item.id) ? undefined : 'button'"
              :href="level.links.get(item.id)"
              :aria-current="level.currentId === item.id ? 'page' : undefined"
              :target="item.newTab ? '_blank' : undefined"
              :rel="item.newTab ? 'noopener noreferrer' : undefined"
              :data-menu-id="item.id"
              :tabindex="isModal && focusedItemId === item.id ? 0 : -1"
              :role="item.checkType ? `menuitem${item.checkType}` : 'menuitem'"
              :aria-checked="item.checkType ? !!item.checked : undefined"
              :aria-disabled="item.disabled || undefined"
              :aria-keyshortcuts="
                !item.disabled && item.shortcutAction
                  ? shortcutAria(item.shortcutAction)
                  : undefined
              "
              :aria-haspopup="item.children?.length ? 'menu' : undefined"
              :aria-expanded="item.children?.length ? expandedId === item.id : undefined"
              :aria-controls="
                item.children?.length && expandedId === item.id ? nestedId : undefined
              "
              :aria-owns="
                item.children?.length && expandedId === item.id && !drill ? nestedId : undefined
              "
              class="app-menu__item"
              :class="{ 'app-menu__item--danger': item.danger }"
              @click="emit('activate', item, level.depth, $event)"
              @keydown.space="
                level.links.has(item.id) && emit('activate', item, level.depth, $event)
              "
              @pointermove="emit('hover', item, level.depth, $event)"
              @focus="focusedItemId = item.id"
            >
              <slot
                name="item-leading"
                :item="item"
              >
                <component
                  :is="typeof item.icon === 'string' ? AppIcon : item.icon"
                  v-if="item.icon"
                  v-bind="typeof item.icon === 'string' ? { name: item.icon } : {}"
                  size="var(--icon-control)"
                  aria-hidden="true"
                />
              </slot>
              <span class="app-menu__text">
                <span class="app-menu__label">{{ item.label }}</span>
                <small v-if="item.description">{{ item.description }}</small>
              </span>
              <Check
                v-if="item.checked"
                class="app-menu__check"
                size="var(--icon-control)"
                aria-hidden="true"
              />
              <ChevronRight
                v-if="item.children?.length"
                size="var(--icon-control)"
                aria-hidden="true"
              />
            </component>
          </li>
        </component>
      </AppScrollArea>
      <p
        v-if="!level.items.length"
        class="app-menu__empty"
        role="status"
      >
        {{ $t('menus.noResults') }}
      </p>
      <slot name="footer" />
    </div>
  </section>
</template>
<style scoped>
.app-menu__panel {
  --menu-list-max: none;
  position: fixed;
  display: flex;
  flex-direction: column;
  max-height: calc(100dvh - var(--space-24));
  pointer-events: auto;
  gap: var(--space-6);
  transition:
    var(--theme-transition),
    transform var(--app-menu-transition-duration) var(--motion-ease);
}
.app-menu__panel:not([data-menu-depth='0']) {
  animation: menu-branch-enter var(--motion-enter-duration) var(--motion-ease);
}
.app-menu__quick-actions {
  display: flex;
  flex: 0 0 auto;
  gap: var(--space-6);
}
.app-menu__surface {
  display: flex;
  flex-direction: column;
  min-height: 0;
  padding: var(--space-6);
  color: var(--text-1);
  background: var(--overlay-surface);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-l);
  transition: var(--theme-transition);
}
.app-menu__panel--modal {
  position: static;
  max-height: none;
  pointer-events: auto;
}
.app-menu__panel--modal .app-menu__surface {
  padding: 0;
  border: 0;
  background: transparent;
}
@keyframes menu-branch-enter {
  from {
    opacity: 0;
    transform: translateY(var(--space-4));
  }
  to {
    opacity: 1;
    transform: none;
  }
}
.app-menu__heading {
  flex: none;
  padding: var(--space-12);
  margin-block-end: var(--space-8);
  border-block-end: var(--control-stroke) solid var(--border);
}

.app-menu__header {
  display: grid;
  gap: var(--space-6);
  padding: var(--space-4);
  transition: var(--theme-transition);
}
.app-menu__back {
  display: flex;
  gap: var(--space-8);
  align-items: center;
  min-width: 0;
  padding: var(--space-8);
  text-align: left;
}
.app-menu__back span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.app-menu__back small {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.app-menu__list {
  max-block-size: var(--menu-list-max);
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-menu__item,
.app-menu__back {
  width: 100%;
  min-height: var(--control-size-m);
  border: 0;
  border-radius: var(--radius-control-s);
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
.app-menu__item {
  display: flex;
  align-items: center;
  gap: var(--gap-s);
  padding: var(--space-8) var(--space-12);
  text-align: left;
  text-decoration: none;
}
.app-menu__item:hover,
.app-menu__item:focus,
.app-menu__back:hover,
.app-menu__item[aria-expanded='true'] {
  background: var(--surface-hover);
  outline: none;
  transition: var(--theme-transition);
}
.app-menu__item[aria-current='page'],
.app-menu__item[aria-checked='true'] {
  color: var(--text-1);
  background: var(--accent-soft-2);
}

.app-menu__item[aria-current='page'] .app-menu__label,
.app-menu__item[aria-checked='true'] .app-menu__label {
  font-weight: var(--type-body-medium-emphasis-weight);
}

.app-menu__check {
  color: var(--selected-accent);
}

.app-menu__item--danger {
  color: var(--danger-text);
}
.app-menu__item--danger:hover,
.app-menu__item--danger:focus {
  background: var(--danger-soft);
}
.app-menu__item:focus-visible,
.app-menu__back:focus-visible {
  box-shadow: inset 0 0 0 var(--control-stroke-strong) var(--focus-border);
  transition: var(--theme-transition);
}
.app-menu__item[aria-disabled='true'] {
  opacity: 0.45;
  cursor: not-allowed;
}
.app-menu__panel--s {
  padding: var(--space-4);
  border-radius: var(--radius-control-m);
}
.app-menu__panel--s .app-menu__header {
  padding: var(--space-2);
  gap: var(--space-4);
}
.app-menu__surface .app-menu__header--nested {
  padding-block-end: var(--space-8);
  margin-block-end: var(--space-8);
  border-block-end: var(--control-stroke) solid var(--border);
}
.app-menu__panel--s .app-menu__item,
.app-menu__panel--s .app-menu__back {
  min-height: var(--control-size-s);
  padding: var(--space-4) var(--space-8);
  gap: var(--space-6);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.app-menu__panel--s .app-menu__item svg {
  width: var(--icon-s);
  height: var(--icon-s);
}
.app-menu__item > svg {
  flex: 0 0 auto;
}
.app-menu__text {
  flex: 1;
  min-width: 0;
  overflow-wrap: break-word;
}
.app-menu__text small {
  display: block;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  transition: var(--theme-transition);
}
.app-menu__panel--context .app-menu__item {
  border-radius: 0;
}
.app-menu__panel--context
  .app-menu__list
  > :is(
    li:first-child,
    :is(li[aria-hidden='true'], .app-menu__separator, .app-menu__group-row) + li
  )
  > .app-menu__item {
  border-start-start-radius: var(--radius-control-s);
  border-start-end-radius: var(--radius-control-s);
}
.app-menu__panel--context
  .app-menu__list
  > :is(li:last-child, li:has(+ :is(.app-menu__separator, .app-menu__group-row)))
  > .app-menu__item {
  border-end-start-radius: var(--radius-control-s);
  border-end-end-radius: var(--radius-control-s);
}
.app-menu__panel--context
  .app-menu__list
  > li[role='none']:not(.app-menu__group-row)
  + li[role='none']:not(.app-menu__group-row) {
  border-block-start: var(--control-stroke) solid color-mix(in srgb, var(--border) 48%, transparent);
}
.app-menu__separator {
  border-top: var(--control-stroke) solid var(--border);
  margin: var(--space-6);
  transition: var(--theme-transition);
}
.app-menu__group,
.app-menu__empty {
  display: block;
  color: var(--text-2);
  padding: var(--space-8) var(--space-12);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  transition: var(--theme-transition);
}
</style>
