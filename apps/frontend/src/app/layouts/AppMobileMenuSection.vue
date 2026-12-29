<script setup lang="ts">
import { ChevronRight } from '@/shared/ui/icons';
import { navigationLocation } from '@/shared/navigation/activeRoute';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import type { MenuLink } from './appNavigationLinks';

defineProps<{
  links: MenuLink[];
  activeRoute: string;
  label: string;
}>();

const emit = defineEmits<{
  select: [];
}>();
</script>

<template>
  <AppNavRail
    class="mobile-menu__links"
    :label="label"
    :active-key="activeRoute"
  >
    <AppNavLink
      v-for="link in links"
      :key="link.routeName"
      class="mobile-menu__link"
      :to="navigationLocation(link)"
      :current="activeRoute === link.routeName"
      @activate="emit('select')"
    >
      <span
        class="mobile-menu__link-icon"
        aria-hidden="true"
      >
        <component
          :is="link.icon"
          size="var(--icon-control)"
        />
      </span>
      <span class="mobile-menu__link-label">{{ link.label }}</span>
      <ChevronRight
        class="mobile-menu__link-arrow"
        size="var(--icon-s)"
        aria-hidden="true"
      />
    </AppNavLink>
  </AppNavRail>
</template>

<style scoped>
.mobile-menu__links {
  display: grid;
  min-width: 0;
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  overflow: clip;
  transition: var(--theme-transition);
}

.mobile-menu__link {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  min-height: var(--action-touch-min);
  padding: var(--space-8) var(--space-12);
  color: var(--text-1);
  text-decoration: none;
  border-block-end: var(--control-stroke) solid var(--border);
  transition:
    var(--theme-transition),
    background-color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__link:last-child {
  border-block-end: 0;
}
.mobile-menu__link:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.mobile-menu__link:is([aria-current='page'], :hover) {
  background: var(--surface-hover);
}

.mobile-menu__link:active {
  opacity: 0.85;
}

.mobile-menu__link[aria-current='page'] {
  color: var(--accent-text);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.mobile-menu__link-icon {
  display: grid;
  inline-size: var(--space-32);
  block-size: var(--space-32);
  place-items: center;
  color: var(--text-2);
  background: var(--surface-2);
  border-radius: var(--radius-control-m);
  flex: 0 0 auto;
  transition: var(--theme-transition);
}

.mobile-menu__link[aria-current='page'] .mobile-menu__link-icon {
  color: currentColor;
}

.mobile-menu__link-label {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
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
  color: var(--accent-text);
}
</style>
