<script setup lang="ts">
import type { AdminSection } from './adminNavigation';
import AdminNavigationItem from './AdminNavigationItem.vue';
import { LayoutGrid } from '@/shared/ui/icons';

defineProps<{
  sections: readonly AdminSection[];
  activeRoute: string;
  collapsed?: boolean;
  touch?: boolean;
  resizing?: boolean;
}>();

defineEmits<{ select: [] }>();
</script>

<template>
  <nav
    class="admin-navigation-list"
    :class="{ 'admin-navigation-list--collapsed': collapsed }"
    :aria-label="$t('admin.navigation')"
  >
    <div
      v-for="section in sections"
      :key="section.key"
      class="admin-navigation-list__section"
    >
      <p
        v-if="!collapsed"
        class="admin-navigation-list__title"
      >
        {{ section.title }}
      </p>
      <AdminNavigationItem
        v-for="item in section.items"
        :key="item.name"
        :name="item.name"
        :label="item.label"
        :icon="item.icon"
        :active="activeRoute === item.name"
        :collapsed="collapsed"
        :touch="touch"
        :resizing="resizing"
        @select="$emit('select')"
      />
    </div>
    <div class="admin-navigation-list__footer">
      <AdminNavigationItem
        name="catalog"
        :label="$t('admin.customerSite')"
        :icon="LayoutGrid"
        :collapsed="collapsed"
        :touch="touch"
        @select="$emit('select')"
      />
    </div>
  </nav>
</template>

<style scoped>
.admin-navigation-list,
.admin-navigation-list__section {
  display: grid;
  min-width: 0;
}

.admin-navigation-list {
  gap: var(--space-16);
}

.admin-navigation-list__section {
  gap: var(--space-2);
}

.admin-navigation-list--collapsed,
.admin-navigation-list--collapsed .admin-navigation-list__section {
  gap: 0;
}

.admin-navigation-list__title {
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: var(--type-body-small-emphasis-tracking);
  text-transform: uppercase;
  overflow-wrap: anywhere;
  color: var(--text-3);
}

.admin-navigation-list__footer {
  border-top: 1px solid var(--border);
  padding-top: var(--space-8);
}
</style>
