<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { ChevronRight } from '@/shared/ui/icons';
import type { MenuLink } from './appNavigationLinks';

defineProps<{
  links: MenuLink[];
  activeRoute: string;
}>();

const emit = defineEmits<{
  select: [];
}>();
</script>

<template>
  <div class="mobile-menu__card">
    <RouterLink
      v-for="link in links"
      :key="link.routeName"
      class="mobile-menu__link"
      :class="{ 'mobile-menu__link--active': activeRoute === link.routeName }"
      :to="link.to"
      :aria-current="activeRoute === link.routeName ? 'page' : undefined"
      @click="emit('select')"
    >
      <span
        class="mobile-menu__link-icon"
        aria-hidden="true"
      >
        <component
          :is="link.icon"
          :size="18"
        />
      </span>
      <span class="mobile-menu__link-label">{{ link.label }}</span>
      <ChevronRight
        class="mobile-menu__link-arrow"
        :size="16"
        aria-hidden="true"
      />
    </RouterLink>
  </div>
</template>

<style scoped>
.mobile-menu__card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  overflow: hidden;
  box-shadow: var(--shadow-soft);
  transition: var(--theme-transition);
}

.mobile-menu__link {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  min-height: 52px;
  padding: var(--space-10) var(--space-12);
  color: var(--text-1);
  text-decoration: none;
  border-bottom: 1px solid var(--border);
  transition:
    var(--theme-transition),
    background-color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__link:last-child {
  border-bottom: none;
}

.mobile-menu__link:hover {
  background: var(--surface-hover);
}

.mobile-menu__link:active {
  opacity: 0.85;
}

.mobile-menu__link--active {
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.mobile-menu__link-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  color: var(--text-2);
  flex: 0 0 auto;
  transition: var(--theme-transition);
}

.mobile-menu__link--active .mobile-menu__link-icon {
  background: var(--accent);
  color: var(--on-accent);
  box-shadow: 0 2px 8px color-mix(in srgb, var(--accent) 28%, transparent);
}

.mobile-menu__link-label {
  flex: 1;
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  letter-spacing: var(--type-body-medium-tracking);
}

.mobile-menu__link-arrow {
  color: var(--text-3);
  opacity: 0.6;
  flex-shrink: 0;
  transition:
    var(--theme-transition),
    color var(--motion-fast-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__link:hover .mobile-menu__link-arrow {
  opacity: 1;
  color: var(--accent);
}
</style>
