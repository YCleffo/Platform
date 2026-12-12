<script setup lang="ts">
import { ref, watch } from 'vue';
import type { MenuGroup, MenuLink } from './appNavigationLinks';
import { useShellPreferences } from './useShellPreferences';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppMobileMenuPreferences from './AppMobileMenuPreferences.vue';
import AppMobileMenuSection from './AppMobileMenuSection.vue';

const props = defineProps<{
  open: boolean;
  primaryLinks: MenuLink[];
  activePrimaryRoute: string;
  groups?: MenuGroup[];
  showWorkspaceActions?: boolean;
}>();
const emit = defineEmits<{ select: []; command: []; operations: [] }>();
const scroll = ref<InstanceType<typeof AppScrollArea> | null>(null);
watch(
  () => props.open,
  (open) => {
    if (open && scroll.value?.viewport) scroll.value.viewport.scrollTop = 0;
  },
);
const { isDark, toggleTheme, localeLabel, toggleLocale } = useShellPreferences();
const close = () => emit('select');
</script>

<template>
  <div class="mobile-menu">
    <div class="mobile-menu__heading">
      <h2 class="mobile-menu__title">{{ $t('nav.menuTitle') }}</h2>
    </div>
    <AppScrollArea
      ref="scroll"
      v-slot="{ viewport }"
      :label="$t('nav.menuTitle')"
      :rail="open"
      compact
    >
      <div
        v-bind="viewport"
        class="mobile-menu__scroll"
      >
        <div class="mobile-menu__content">
          <AppMobileMenuSection
            v-if="primaryLinks.length"
            :label="$t('nav.primary')"
            :links="primaryLinks"
            :active-route="activePrimaryRoute"
            @select="close"
          />
          <slot
            name="account"
            :close="close"
          />
          <div
            v-for="group in groups"
            :key="group.key"
            class="mobile-menu__section"
          >
            <p class="mobile-menu__section-title">{{ group.title }}</p>
            <AppMobileMenuSection
              :links="group.links"
              :label="group.title"
              :active-route="group.activeRoute ?? activePrimaryRoute"
              @select="close"
            />
          </div>
          <AppMobileMenuPreferences
            class="mobile-menu__preference-dock"
            :is-dark="isDark"
            :locale-label="localeLabel"
            :show-workspace-actions="!!showWorkspaceActions"
            @toggle-theme="toggleTheme"
            @toggle-locale="toggleLocale"
            @select="close"
            @command-palette="
              close();
              emit('command');
            "
            @operations="
              close();
              emit('operations');
            "
          />
        </div>
      </div>
    </AppScrollArea>
    <div
      v-if="$slots.footer"
      class="mobile-menu__footer"
    >
      <div class="mobile-menu__actions">
        <slot
          name="footer"
          :close="close"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.mobile-menu {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr) auto;
  border-block-end: var(--control-stroke) solid var(--border);
  background: var(--surface);
  transition: var(--theme-transition);
}

.mobile-menu__scroll {
  min-block-size: 0;
  overflow: hidden auto;
  overscroll-behavior: contain;
  scroll-padding-block: var(--space-8);
  padding-inline-start: max(var(--pad-page-mobile-horizontal), env(safe-area-inset-left));
  padding-inline-end: max(var(--pad-page-mobile-horizontal), env(safe-area-inset-right));
}

.mobile-menu__content {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
  min-block-size: 100%;
  max-inline-size: 40rem;
  margin-inline: auto;
  padding-block-start: var(--space-4);
  padding-block-end: var(--space-16);
  min-width: 0;
}

.mobile-menu__heading {
  inline-size: 100%;
  max-inline-size: calc(40rem + 2 * var(--pad-page-mobile-horizontal));
  margin-inline: auto;
  display: flex;
  align-items: center;
  min-block-size: var(--app-layout-header-height);
  padding-block: calc(var(--space-8) + env(safe-area-inset-top)) var(--space-8);
  padding-inline-start: max(var(--pad-page-mobile-horizontal), env(safe-area-inset-left));
  padding-inline-end: calc(
    var(--control-size-m) + var(--space-8) +
      max(var(--pad-page-mobile-horizontal), env(safe-area-inset-right))
  );
}

.mobile-menu__title {
  margin: 0;
  color: var(--text-1);
  font-size: var(--type-display-size);
  font-weight: var(--type-display-weight);
  line-height: var(--type-display-line);
  letter-spacing: var(--type-display-tracking);
  transition: var(--theme-transition);
}

.mobile-menu__section {
  display: grid;
  gap: var(--space-4);
}

.mobile-menu__section + .mobile-menu__section {
  border-block-start: var(--control-stroke) solid var(--border);
  padding-block-start: var(--space-8);
}

.mobile-menu__section-title {
  margin: 0;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  letter-spacing: var(--type-body-caption-tracking);
  color: var(--text-2);
}

.mobile-menu__preference-dock {
  margin-block-start: auto;
}

.mobile-menu__footer {
  border-block-start: var(--control-stroke) solid var(--border);
  padding-block: var(--space-12);
  padding-inline-start: max(var(--pad-page-mobile-horizontal), env(safe-area-inset-left));
  padding-inline-end: max(var(--pad-page-mobile-horizontal), env(safe-area-inset-right));
  background: var(--surface);
  transition: var(--theme-transition);
}

.mobile-menu__actions {
  max-inline-size: 40rem;
  margin-inline: auto;
}
@media (max-height: 32rem) {
  .mobile-menu__content {
    gap: var(--space-12);
  }
}
</style>
