<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { useRoute, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { setAccountInterfacePolicy, useAppearance } from '@/app/appearance';
import { useWorkspaceViewport } from './useWorkspaceViewport';
import AppScrollOverflow from '@/shared/ui/surfaces/AppScrollOverflow.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';
import { registerOverlay, type ReleaseOverlay } from '@/shared/ui/overlays/overlayStack';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
import AppBrandLink from './AppBrandLink.vue';
import AppWorkspaceSidebar, { type WorkspaceSidebar } from './AppWorkspaceSidebar.vue';
import { provideHeaderSearch } from '@/shared/navigation/headerSearch';
import { useGlobalSearchAccess } from '@/modules/workspace/workspaceNavigation';
import { provideShellPageTitle } from '@/app/pageMetadata';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useCoreAccountSettings } from '@/core/admin/accountSettingsStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppBottomNav, { type BottomNavItem } from '@/shared/ui/navigation/AppBottomNav.vue';
import AppMobileMenu from './AppMobileMenu.vue';
import AppShellPreferences from './AppShellPreferences.vue';
import AppShellProfile, { type WorkspaceProfileMenu } from './AppShellProfile.vue';
import { useInterfaceSettingsLink, type MenuGroup, type MenuLink } from './appNavigationLinks';
import { provideBottomNavigation } from './bottomNavigation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import SiteContextMenu from './SiteContextMenu.vue';

const props = withDefaults(
  defineProps<{
    items: BottomNavItem[];
    bottomDefaults?: string[];
    navigationOwner?: string;
    navigationScope?: string;
    pageKey?: string;
    navigationGroups?: MenuGroup[];
    activeRoute: string;
    parentRoute?: string;
    mainId?: string;
    groups?: MenuGroup[];
    showWorkspaceActions?: boolean;
    sidebar?: WorkspaceSidebar;
    sidebarCollapsed?: boolean;
    deferSidebarPreference?: boolean;
    pageLabel?: string;
    fillPage?: boolean;
    sessionAction?: { kind: 'signOut'; label?: string } | { kind: 'signIn'; to: RouteLocationRaw };
    showCoreProfile?: boolean;
    profileMenu?: WorkspaceProfileMenu;
  }>(),
  { mainId: 'main-content', sidebarCollapsed: undefined },
);
const emit = defineEmits<{
  command: [];
  operations: [];
  prefetch: [link: MenuLink];
  signOut: [];
  'update:sidebarCollapsed': [value: boolean];
}>();
const route = useRoute();
const { t } = useI18n();
const { appearance } = useAppearance();
const appearanceLink = useInterfaceSettingsLink();
const menuOpen = ref(false);
const menuId = `mobile-navigation-${useId()}`;
const desktop = useMediaQuery('(min-width: 768px)');
const narrowPhone = useMediaQuery('(max-width: 479px)');
const concealBottomNavigation = computed(() => route.meta.hideMobileBottomNavigation === true);
const adminAuth = useAdminAuthStore();
const canSearchGlobally = useGlobalSearchAccess();
const { items: bottomItems, names: bottomNames } = provideBottomNavigation(
  () =>
    `${props.navigationScope ?? route.meta.interfaceScope ?? 'site'}.${props.navigationOwner ?? (props.showCoreProfile ? adminAuth.identity?.account.id : null) ?? 'guest'}`,
  () => props.items,
  () => (props.navigationGroups ?? props.groups ?? []).flatMap((group) => group.links),
  () => props.bottomDefaults ?? [],
);
const bottomActive = computed(() => {
  const exact = String(route.name ?? '');
  if (bottomNames.value.includes(exact)) return exact;
  if (bottomNames.value.includes(props.activeRoute)) return props.activeRoute;
  return props.parentRoute ?? props.activeRoute;
});
const accountSettings = useCoreAccountSettings();
const hasCoreAccount = computed(() => !!props.showCoreProfile && adminAuth.isAuthenticated);
watch(
  [hasCoreAccount, coreAdminSessionEpoch],
  ([active]) => {
    if (active) void accountSettings.load().catch(() => undefined);
  },
  { immediate: true },
);
watch(
  () => (hasCoreAccount.value ? accountSettings.value?.settings.interface : null),
  (policy) => setAccountInterfacePolicy(policy ?? null),
  { immediate: true, flush: 'sync' },
);
onBeforeUnmount(() => setAccountInterfacePolicy(null));

const {
  target: searchTarget,
  field: headerSearchField,
  opened: searchOpen,
  close: closeSearch,
} = provideHeaderSearch(
  route,
  () => canSearchGlobally.value,
  () => !desktop.value,
);
const navigationTitle = computed(
  () =>
    props.pageLabel ??
    props.sidebar?.groups
      .flatMap((group) => group.links)
      .find((link) => link.routeName === (props.sidebar?.activeRoute ?? props.activeRoute))
      ?.label ??
    props.sidebar?.label,
);
const { sectionTitle, pageSummary, pageBack } = provideShellPageTitle(
  () => navigationTitle.value,
  desktop,
  () => props.pageLabel,
);
const { value: accountSidebarCollapsed } = useWorkspacePreference(
  () =>
    hasCoreAccount.value && props.sidebar
      ? `shell.${props.sidebar.id}.sidebar.collapsed`
      : undefined,
  (value) => value === true,
  undefined,
  () => !props.deferSidebarPreference,
);
const sidebarCollapsed = computed(() => props.sidebarCollapsed ?? accountSidebarCollapsed.value);
function toggleSidebar(): void {
  if (props.sidebarCollapsed !== undefined)
    emit('update:sidebarCollapsed', !sidebarCollapsed.value);
  else accountSidebarCollapsed.value = !sidebarCollapsed.value;
}
const menuScope = ref<HTMLElement | null>(null);
const shellHeader = ref<InstanceType<typeof AppHeader> | null>(null);
const headerHeight = ref(0);
const { activate, deactivate } = useFocusTrap(menuScope, { preventScroll: true });
let releaseMenu: ReleaseOverlay | undefined;

function closeMenu(): void {
  menuOpen.value = false;
}

function signOut(): void {
  closeMenu();
  emit('signOut');
}

function toggleMenu(event: MouseEvent): void {
  if (menuOpen.value) {
    closeMenu();
  } else {
    if (event.currentTarget instanceof HTMLElement)
      event.currentTarget.focus({ preventScroll: true });
    menuOpen.value = true;
  }
}

function releaseMenuLayer(): void {
  if (!releaseMenu) return;
  releaseMenu();
  releaseMenu = undefined;
  deactivate();
  unlockScroll();
}

watch(
  shellHeader,
  (component, _, onCleanup) => {
    const header = component?.$el;
    if (!(header instanceof HTMLElement)) return;
    const measure = () => {
      headerHeight.value = header.getBoundingClientRect().height;
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(header);
    onCleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);

watch(
  menuOpen,
  (open) => {
    if (!open) {
      releaseMenuLayer();
      return;
    }
    releaseMenu = registerOverlay({
      kind: 'modal',
      content: () => menuScope.value,
      outside: closeMenu,
      escape: closeMenu,
    });
    lockScroll();
    activate();
  },
  { flush: 'post' },
);

watch(() => route.fullPath, closeMenu);
watch(desktop, (matches) => {
  if (matches) closeMenu();
});
onBeforeUnmount(releaseMenuLayer);

const bottomNavigation = shallowRef<InstanceType<typeof AppBottomNav> | null>(null);
const hasMobileBottomNavigation = computed(
  () => !desktop.value && !concealBottomNavigation.value && bottomItems.value.length > 0,
);
const {
  pageScroll,
  pageContent,
  pageOverflow,
  pageTransition,
  pageTransitioning,
  reducedMotion,
  offset,
  preview,
  scrubbing,
  scrub,
  endScrub,
  beforePageEnter,
  beforePageLeave,
  onTouchStart,
  onTouchMove,
  onTouchEnd,
  cancelPageGesture,
  onPageClick,
} = useWorkspaceViewport({
  activeRoute: () => props.activeRoute,
  bottomActive,
  menuOpen,
  navigationConcealed: concealBottomNavigation,
  desktop,
  bottomItems,
  bottomNames,
});
const swipeTransition = computed(
  () => !reducedMotion.value && pageTransition.value.startsWith('page-scrub-'),
);
</script>

<template>
  <div
    class="app-workspace-shell"
    :class="{
      'app-workspace-shell--has-sidebar': desktop && sidebar,
      'app-workspace-shell--sidebar-collapsed': desktop && sidebar && sidebarCollapsed,
    }"
    :style="{
      '--app-layout-header-height': `${headerHeight}px`,
    }"
  >
    <div
      v-if="sidebar"
      v-show="desktop"
      class="app-workspace-shell__aside"
    >
      <AppWorkspaceSidebar
        :sidebar="sidebar"
        :collapsed="sidebarCollapsed"
        :active-route="sidebar.activeRoute ?? activeRoute"
        @toggle="toggleSidebar"
        @prefetch="emit('prefetch', $event)"
      />
    </div>
    <div
      class="app-layout"
      :class="{
        'app-layout--menu-open': menuOpen,
        'app-layout--desktop': desktop,
        'app-layout--mobile': !desktop,
        'app-layout--compact-content': !!sidebar,
      }"
    >
      <AppSkipLink
        :target="mainId"
        :inert="menuOpen || undefined"
      />
      <div
        ref="menuScope"
        class="app-layout__top"
        :role="menuOpen ? 'dialog' : undefined"
        :aria-modal="menuOpen || undefined"
        :aria-label="menuOpen ? $t('nav.menuTitle') : undefined"
      >
        <div
          :id="menuId"
          class="app-layout__menu-track"
          :inert="!menuOpen || undefined"
        >
          <AppMobileMenu
            class="app-layout__mobile-menu"
            :open="menuOpen"
            :primary-links="items"
            :active-primary-route="activeRoute"
            :groups="groups"
            :show-workspace-actions="showWorkspaceActions"
            @select="closeMenu"
            @command="emit('command')"
            @operations="emit('operations')"
          >
            <template
              v-if="$slots['menu-account'] || (!desktop && $slots['header-meta'])"
              #account
            >
              <slot
                v-if="!desktop"
                name="header-meta"
                :desktop="desktop"
              />
              <slot
                name="menu-account"
                :close="closeMenu"
              />
            </template>
            <template
              v-if="sessionAction"
              #footer
            >
              <AppButton
                v-if="sessionAction.kind === 'signOut'"
                block
                variant="secondary"
                leading-icon="logout"
                @click="signOut"
              >
                {{ sessionAction.label ?? t('nav.logout') }}
              </AppButton>
              <AppButton
                v-else
                block
                leading-icon="login"
                :to="sessionAction.to"
                @click="closeMenu"
              >
                {{ t('nav.login') }}
              </AppButton>
            </template>
          </AppMobileMenu>
        </div>
        <AppHeader
          ref="shellHeader"
          :wrap-actions="desktop"
          :panel-open="searchOpen"
        >
          <template
            v-if="
              pageBack ||
              !sidebar ||
              (!desktop && !(narrowPhone && (hasCoreAccount || profileMenu) && sectionTitle))
            "
            #leading
          >
            <div :inert="menuOpen || undefined">
              <AppButton
                v-if="pageBack"
                data-page-back
                data-route-focus-preserve
                icon="arrow-left"
                :label="pageBack.label ?? t('common.back')"
                :to="pageBack.to"
                :disabled="pageBack.disabled"
                variant="ghost"
                size="s"
              />
              <slot
                v-else
                name="brand"
                :desktop="desktop"
              >
                <AppBrandLink
                  :to="sidebar?.home"
                  :compact="!desktop && !!sectionTitle"
                />
              </slot>
            </div>
          </template>

          <template #center>
            <div
              v-if="sectionTitle || (desktop && $slots['header-meta'])"
              class="app-layout__title-group"
            >
              <span
                v-if="sectionTitle"
                v-tooltip.bottom.overflow="sectionTitle"
                class="app-layout__section-title"
                aria-hidden="true"
              >
                {{ sectionTitle }}
              </span>
              <div
                v-if="pageSummary"
                class="app-layout__summary"
              >
                <component :is="pageSummary" />
              </div>
              <slot
                v-if="desktop"
                name="header-meta"
                :desktop="desktop"
              />
            </div>
          </template>

          <template #actions>
            <div
              class="app-layout__controls"
              :inert="menuOpen || undefined"
              :class="{ 'app-layout__concealed-controls': menuOpen }"
            >
              <slot
                name="header-actions"
                :desktop="desktop"
              />
              <AppShellProfile
                v-if="hasCoreAccount || profileMenu"
                :core="hasCoreAccount"
                :sign-out-label="
                  sessionAction?.kind === 'signOut'
                    ? (sessionAction.label ?? t('nav.logout'))
                    : undefined
                "
                @sign-out="signOut"
                :menu="profileMenu"
                :suspended="menuOpen"
              />
              <template v-if="desktop && !hasCoreAccount && !profileMenu">
                <AppShellPreferences :appearance="appearanceLink" />
                <AppIconButton
                  v-if="sessionAction?.kind === 'signOut'"
                  icon="logout"
                  :label="sessionAction.label ?? t('nav.logout')"
                  data-testid="logout"
                  @click="signOut"
                />
                <AppIconButton
                  v-else-if="sessionAction"
                  icon="login"
                  :label="t('nav.login')"
                  :to="sessionAction.to"
                />
              </template>
            </div>
            <div class="app-layout__menu-slot">
              <div class="app-layout__menu-toggle">
                <AppIconButton
                  class="app-layout__menu-button"
                  variant="ghost"
                  :label="menuOpen ? $t('common.close') : $t('nav.menu')"
                  aria-haspopup="dialog"
                  :aria-expanded="menuOpen"
                  :aria-controls="menuId"
                  @click="toggleMenu"
                >
                  <span
                    class="app-layout__burger"
                    aria-hidden="true"
                  >
                    <span
                      v-for="bar in 3"
                      :key="bar"
                      class="app-layout__burger-bar"
                    />
                  </span>
                </AppIconButton>
              </div>
            </div>
          </template>
          <template #panel>
            <div
              class="app-layout__header-search"
              :class="{
                'app-layout__header-search--open': searchOpen,
                'app-layout__header-search--global': headerSearchField?.mode === 'global',
              }"
              :inert="!searchOpen || undefined"
              :aria-hidden="!searchOpen || undefined"
              role="search"
              data-route-focus-preserve
              @keydown.esc.stop.prevent="closeSearch"
            >
              <div class="app-layout__search-content">
                <div
                  ref="searchTarget"
                  class="app-layout__search-field"
                />
                <AppIconButton
                  :label="$t('common.close')"
                  @click="closeSearch"
                >
                  <AppIcon
                    name="close"
                    size="var(--icon-m)"
                  />
                </AppIconButton>
              </div>
            </div>
          </template>
        </AppHeader>
      </div>

      <SiteContextMenu>
        <main
          :id="mainId"
          ref="pageScroll"
          class="app-layout__main"
          :inert="menuOpen || undefined"
          tabindex="-1"
          data-route-focus
          data-app-scroll
          :data-scroll-overflow="pageOverflow ? '' : undefined"
          :data-scroll-bottom-nav="hasMobileBottomNavigation ? '' : undefined"
          @touchstart.passive="onTouchStart"
          @touchmove="onTouchMove"
          @touchend.passive="onTouchEnd"
          @touchcancel.passive="cancelPageGesture"
          @click.capture="onPageClick"
        >
          <AppScrollOverflow
            v-model="pageOverflow"
            :viewport="pageScroll"
            :content="pageContent"
            :fixed-end-control="hasMobileBottomNavigation ? bottomNavigation?.$el : null"
          />
          <div
            ref="pageContent"
            class="app-layout__page"
            :data-app-page-transition="pageTransitioning || offset !== 0 ? '' : undefined"
            :class="{
              'app-layout__page--transitioning': pageTransitioning || offset !== 0,
              'app-layout__page--fill': fillPage,
              'app-layout__page--with-context': $slots['page-context'],
            }"
            :style="{
              '--page-scrub-offset': `${offset}px`,
              '--page-scrub-translate': offset ? `${offset}px 0` : 'none',
            }"
          >
            <div
              v-if="preview && offset && !reducedMotion"
              aria-hidden="true"
              class="app-layout__page-preview"
              :class="{ 'app-layout__page-preview--from-start': preview.progress < 0 }"
              :style="{
                translate: `calc(${preview.progress > 0 ? '100%' : '-100%'} + ${offset}px) 0`,
              }"
            >
              <div class="app-layout__page-preview-label">
                <component
                  :is="preview.item.icon"
                  size="var(--icon-l)"
                />
                <span>{{ preview.item.label }}</span>
              </div>
            </div>
            <div
              v-if="$slots['page-context']"
              class="app-layout__page-context"
            >
              <slot name="page-context" />
            </div>
            <Transition
              :name="reducedMotion ? 'page-static' : pageTransition"
              :mode="swipeTransition ? 'out-in' : undefined"
              :on-leave="swipeTransition ? undefined : (_element, done) => done()"
              @before-enter="beforePageEnter"
              @after-enter="pageTransitioning = false"
              @enter-cancelled="pageTransitioning = false"
              @before-leave="beforePageLeave"
            >
              <div
                :key="pageKey ?? activeRoute"
                class="app-layout__route"
                :class="{ 'app-layout__route--scrubbing': scrubbing }"
              >
                <slot :desktop="desktop" />
              </div>
            </Transition>
          </div>
        </main>
      </SiteContextMenu>

      <Teleport to="body">
        <AppBottomNav
          ref="bottomNavigation"
          :items="bottomItems"
          :hide-active-label="!appearance.mobileNavLabel"
          :disable-scrub="!appearance.mobilePageSwipe"
          :active-route-name="bottomActive"
          :hidden="desktop || !bottomItems.length"
          :concealed="concealBottomNavigation"
          @scrub="scrub"
          @scrub-end="endScrub"
          :block-offset="menuOpen ? `calc(100dvh - ${headerHeight}px)` : undefined"
          :inert="menuOpen || concealBottomNavigation || undefined"
        />
      </Teleport>
    </div>
  </div>
</template>

<style scoped src="./appWorkspaceShell.css"></style>
