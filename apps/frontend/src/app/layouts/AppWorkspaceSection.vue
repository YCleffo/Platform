<script lang="ts">
import {
  inject,
  onBeforeUnmount,
  onBeforeUpdate,
  provide,
  shallowRef,
  triggerRef,
  type InjectionKey,
  type ShallowRef,
  type Slots,
} from 'vue';
import type { WorkspaceSidebar } from './AppWorkspaceSidebar.vue';
import type { MenuGroup, MenuLink } from './appNavigationLinks';

interface SectionProps {
  mainId: string;
  activeRoute: string;
  parentRoute?: string;
  items: MenuLink[];
  groups: MenuGroup[];
  sidebar: WorkspaceSidebar;
  pageLabel?: string;
  deferSidebarPreference?: boolean;
}

interface Section {
  id: symbol;
  props: Readonly<SectionProps>;
  slots: Slots;
  prefetch: (link: MenuLink) => void;
}

const sectionKey: InjectionKey<ShallowRef<Section | null>> = Symbol('workspaceSection');

export function provideWorkspaceSection() {
  const section = shallowRef<Section | null>(null);
  provide(sectionKey, section);
  return section;
}
</script>

<script setup lang="ts">
import { useSlots } from 'vue';

defineOptions({ inheritAttrs: false });
const props = defineProps<SectionProps>();
const emit = defineEmits<{ prefetch: [link: MenuLink] }>();
const current = inject(sectionKey);
if (!current) throw new Error('Workspace section requires AppLayout');

// Only the current section contributes contextual actions. The surrounding
// navigation, account, header and viewport live for the whole workspace.
const section: Section = {
  id: Symbol('workspaceSectionInstance'),
  props,
  slots: useSlots(),
  prefetch: (link) => emit('prefetch', link),
};
current.value = section;
// Vue mutates $slots in place. Notify the parent only when a conditional
// contribution appears or disappears, never on a normal content update.
let slotNames = Object.keys(section.slots).join();
onBeforeUpdate(() => {
  const next = Object.keys(section.slots).join();
  if (next === slotNames) return;
  slotNames = next;
  if (current.value === section) triggerRef(current);
});
onBeforeUnmount(() => {
  if (current.value === section) current.value = null;
});
</script>

<template>
  <slot />
</template>
