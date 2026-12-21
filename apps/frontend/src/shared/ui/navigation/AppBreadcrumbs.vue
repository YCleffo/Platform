<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ChevronRight } from '@/shared/ui/icons';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';
type BreadcrumbItem = Breadcrumb & { action?: () => void };
const props = defineProps<{ items: BreadcrumbItem[]; label?: string; location?: boolean }>();
const { t } = useI18n();
const router = useRouter();
const open = ref(false);
const anchor = ref<HTMLButtonElement | null>(null);
const navigation = ref<HTMLElement | null>(null);
const compact = ref(typeof window !== 'undefined' && window.innerWidth < 768);
let observer: ResizeObserver | undefined;
onMounted(() => {
  if (typeof ResizeObserver !== 'undefined' && navigation.value) {
    observer = new ResizeObserver(([entry]) => {
      if (entry) compact.value = entry.contentRect.width < 180;
    });
    observer.observe(navigation.value);
  }
});
onBeforeUnmount(() => observer?.disconnect());
const hidden = computed(() =>
  props.items.length > 1 ? props.items.slice(compact.value ? 0 : 1, -1) : [],
);
const options = computed<MenuItem[]>(() =>
  hidden.value.map((item, index) => ({
    id: String(index),
    label: item.label,
    disabled: !item.to && !item.action,
  })),
);
function choose(item: MenuItem): void {
  const breadcrumb = hidden.value[Number(item.id)];
  if (breadcrumb?.action) breadcrumb.action();
  else if (breadcrumb?.to) void router.push(breadcrumb.to);
}
</script>
<template>
  <nav
    ref="navigation"
    v-if="items.length"
    class="app-breadcrumbs"
    :aria-label="label ?? t('navigation.path')"
  >
    <ol>
      <li
        v-if="items.length > 1 && !compact"
        class="app-breadcrumbs__root"
      >
        <RouterLink
          v-if="items[0]?.to"
          :to="items[0].to"
          :title="items[0].label"
        >
          {{ items[0].label }}
        </RouterLink>
        <button
          v-else-if="items[0]?.action"
          type="button"
          :title="items[0].label"
          @click="items[0].action()"
        >
          {{ items[0].label }}
        </button>
        <span v-else>{{ items[0]?.label }}</span>
      </li>
      <li
        v-if="hidden.length"
        class="app-breadcrumbs__overflow"
      >
        <ChevronRight
          v-if="!compact"
          size="var(--icon-xxs)"
          aria-hidden="true"
        />
        <button
          v-tooltip="true"
          ref="anchor"
          type="button"
          :aria-label="t('navigation.hidden')"
          aria-haspopup="menu"
          :aria-expanded="open"
          @click="open = !open"
          @keydown.down.prevent="open = true"
        >
          …
        </button>
        <AppMenu
          v-model="open"
          :items="options"
          :anchor="anchor"
          :label="t('navigation.hidden')"
          size="s"
          @select="choose"
        />
      </li>
      <li
        v-if="items.length > 1 && !compact"
        class="app-breadcrumbs__separator"
      >
        <ChevronRight
          size="var(--icon-xxs)"
          aria-hidden="true"
        />
      </li>
      <li
        class="app-breadcrumbs__current"
        :aria-current="location ? 'location' : 'page'"
        :title="items.at(-1)?.label"
      >
        {{ items.at(-1)?.label }}
      </li>
    </ol>
  </nav>
</template>
<style scoped>
.app-breadcrumbs {
  width: 100%;
  transition: var(--theme-transition);
  min-width: 0;
  max-width: 100%;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-breadcrumbs ol {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  min-width: 0;
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-breadcrumbs li {
  display: flex;
  align-items: center;
  min-width: 0;
}
.app-breadcrumbs__root {
  flex: 0 1 auto;
  max-width: 6rem;
}
.app-breadcrumbs__root a,
.app-breadcrumbs__root button,
.app-breadcrumbs__root span {
  color: inherit;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.app-breadcrumbs__root button {
  text-align: start;
  padding: 0;
  min-height: var(--control-h-s);
}
.app-breadcrumbs__root button:hover {
  text-decoration: underline;
}
.app-breadcrumbs__overflow {
  gap: var(--space-4);
  flex: none;
}
.app-breadcrumbs__overflow button {
  transition: var(--theme-transition);
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: max(24px, var(--control-h-s));
  height: max(24px, var(--control-h-s));
  border: 0;
  border-radius: var(--radius-control-s);
  color: var(--text-1);
  background: transparent;
  cursor: pointer;
}
.app-breadcrumbs__overflow button:hover {
  background: var(--surface-hover);
}
.app-breadcrumbs__overflow button:focus-visible {
  outline: var(--focus-outline);
  outline-offset: 0;
}
.app-breadcrumbs .app-breadcrumbs__separator {
  flex: none;
}
.app-breadcrumbs .app-breadcrumbs__current {
  display: block;
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--text-1);
}
</style>
