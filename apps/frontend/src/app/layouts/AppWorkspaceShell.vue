<script setup lang="ts">
import {
  computed,
  inject,
  nextTick,
  onBeforeUnmount,
  provide,
  ref,
  shallowRef,
  useId,
  watch,
  type Ref,
} from 'vue';
import {
  matchedRouteKey,
  useRoute,
  useRouter,
  type RouteLocationRaw,
  type RouteRecordNormalized,
} from 'vue-router';
import { useI18n } from 'vue-i18n';
import { setAccountInterfacePolicy, useAppearance } from '@/app/appearance';
import AppScrollOverflow from '@/shared/ui/surfaces/AppScrollOverflow.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';
import { registerOverlay, type ReleaseOverlay } from '@/shared/ui/overlays/overlayStack';
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
import AppBrandLink from './AppBrandLink.vue';
import AppWorkspaceSidebar, { type WorkspaceSidebar } from './AppWorkspaceSidebar.vue';
import { registerPageHeading, shellPageLabel } from '@/shared/ui/pages/pageHeading';
import { provideHeaderSearch } from '@/shared/navigation/headerSearch';
import { publishShellPageTitle } from '@/app/pageMetadata';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useCoreAccountSettings } from '@/core/admin/accountSettingsStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppNavLink from '@/shared/ui/navigation/AppNavLink.vue';
import AppNavRail from '@/shared/ui/navigation/AppNavRail.vue';
import { navigationLocation } from '@/shared/navigation/activeRoute';
import { startsOnPageSurface } from '@/shared/navigation/pageSwipe';
import AppBottomNav, {
  type BottomNavItem,
  type NavigationScrub,
} from '@/shared/ui/navigation/AppBottomNav.vue';
import AppMobileMenu from './AppMobileMenu.vue';
import AppShellPreferences from './AppShellPreferences.vue';
import AppShellProfile, { type WorkspaceProfileMenu } from './AppShellProfile.vue';
import type { MenuGroup, MenuLink } from './appNavigationLinks';
import { provideBottomNavigation } from './bottomNavigation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import SiteContextMenu from './SiteContextMenu.vue';

const props = withDefaults(
  defineProps<{
    items: BottomNavItem[];
    navigationOwner?: string;
    navigationGroups?: MenuGroup[];
    activeRoute: string;
    parentRoute?: string;
    mainId?: string;
    groups?: MenuGroup[];
    showWorkspaceActions?: boolean;
    sidebar?: WorkspaceSidebar;
    pageLabel?: string;
    wrapActions?: boolean;
    compactContent?: boolean;
    fillPage?: boolean;
    sessionAction?: { kind: 'signOut'; label?: string } | { kind: 'signIn'; to: RouteLocationRaw };
    showCoreProfile?: boolean;
    profileMenu?: WorkspaceProfileMenu;
  }>(),
  { mainId: 'main-content' },
);
const emit = defineEmits<{
  command: [];
  operations: [];
  prefetch: [link: MenuLink];
  signOut: [];
}>();
const router = useRouter();
const route = useRoute();
const { t } = useI18n();
const { appearance, reducedMotion } = useAppearance();
const menuOpen = ref(false);
const menuId = `mobile-navigation-${useId()}`;
const desktop = useMediaQuery('(min-width: 768px)');
const adminAuth = useAdminAuthStore();
const { items: bottomItems, names: bottomNames } = provideBottomNavigation(
  () =>
    `${route.meta.interfaceScope ?? 'site'}.${props.navigationOwner ?? (props.showCoreProfile ? adminAuth.identity?.account.id : null) ?? 'guest'}`,
  () => props.items,
  () => (props.navigationGroups ?? props.groups ?? []).flatMap((group) => group.links),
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
  opened: searchOpen,
  close: closeSearch,
} = provideHeaderSearch(
  route,
  () => adminAuth.isAuthenticated,
  () => !desktop.value,
);
const shellRecord = inject(matchedRouteKey, undefined)?.value;
type PageHeading = {
  title: Readonly<Ref<string>>;
  record?: RouteRecordNormalized;
  path: string;
};
const pageHeadings = shallowRef<readonly PageHeading[]>([]);
provide(registerPageHeading, (title, record) => {
  const heading = { title, record, path: route.path };
  pageHeadings.value = [...pageHeadings.value, heading];
  return () => {
    pageHeadings.value = pageHeadings.value.filter((entry) => entry !== heading);
  };
});
const pageTitle = computed(() => {
  if (shellRecord && !route.matched.some((record) => record === shellRecord)) return '';
  if (props.pageLabel) return props.pageLabel;
  const headings = pageHeadings.value.filter(({ title }) => title.value.trim());
  for (const record of [...route.matched].reverse()) {
    const heading = headings.filter((entry) => entry.record === record).at(-1);
    if (heading) return heading.title.value.trim();
  }
  return (
    headings
      .filter((entry) => !entry.record && entry.path === route.path)
      .at(-1)
      ?.title.value.trim() ?? ''
  );
});
watch(
  [() => route.path, pageTitle],
  ([path, label], _previous, cleanup) => {
    if (label) cleanup(publishShellPageTitle(path, label));
  },
  { immediate: true },
);
const sidebarCollapsed = ref(false);
const sidebarStorageKey = computed(() =>
  props.sidebar ? `platform.${props.sidebar.id}.sidebar.collapsed` : undefined,
);
provide(
  shellPageLabel,
  computed(() => (desktop.value ? (props.pageLabel ?? '') : '')),
);
watch(
  sidebarStorageKey,
  (key) => {
    try {
      sidebarCollapsed.value = !!key && localStorage.getItem(key) === '1';
    } catch {
      sidebarCollapsed.value = false;
    }
  },
  { immediate: true },
);
function toggleSidebar(): void {
  sidebarCollapsed.value = !sidebarCollapsed.value;
  try {
    if (sidebarStorageKey.value)
      localStorage.setItem(sidebarStorageKey.value, sidebarCollapsed.value ? '1' : '0');
  } catch {
    // Keep the current view usable when browser storage is disabled.
  }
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
    cancelPageGesture();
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

const pageTransition = ref<
  'page-slide-left' | 'page-slide-right' | 'page-scrub-left' | 'page-scrub-right'
>('page-slide-left');
const pageTransitioning = ref(false);
const pageScroll = ref<HTMLElement | null>(null);
const pageContent = ref<HTMLElement | null>(null);
const bottomNavigation = shallowRef<InstanceType<typeof AppBottomNav> | null>(null);
const pageOverflow = ref(false);
const offset = ref(0);
const scrubbing = ref(false);
const preview = ref<NavigationScrub>();
let committing = false;
let operation = 0;

function settle(): void {
  scrubbing.value = false;
  offset.value = 0;
  preview.value = undefined;
}
function beforePageEnter(): void {
  if (pageScroll.value) pageScroll.value.scrollTop = 0;
  committing = false;
  settle();
  pageTransitioning.value = !reducedMotion.value;
}
watch(bottomActive, (to, from) => {
  const fromIndex = bottomNames.value.indexOf(from);
  const toIndex = bottomNames.value.indexOf(to);
  const next = toIndex > fromIndex;
  pageTransition.value = committing
    ? next
      ? 'page-scrub-left'
      : 'page-scrub-right'
    : next
      ? 'page-slide-left'
      : 'page-slide-right';
});
function scrub(value: NavigationScrub): void {
  if (
    !appearance.mobilePageSwipe ||
    desktop.value ||
    menuOpen.value ||
    pageTransitioning.value ||
    committing
  )
    return;
  scrubbing.value = true;
  preview.value = value.progress ? value : undefined;
  const width = pageScroll.value?.clientWidth || window.innerWidth;
  offset.value = reducedMotion.value
    ? 0
    : -Math.sign(value.progress) * Math.min(0.86, Math.abs(value.progress)) * width;
}
async function endScrub(item: BottomNavItem | null, done?: () => void): Promise<void> {
  if (committing) {
    done?.();
    return;
  }
  if (!appearance.mobilePageSwipe || !item || menuOpen.value || desktop.value) {
    settle();
    done?.();
    return;
  }
  const original = props.activeRoute;
  const token = ++operation;
  committing = true;
  try {
    await router.push(navigationLocation(item));
    await nextTick();
  } finally {
    done?.();
    if (token === operation && props.activeRoute === original) {
      committing = false;
      settle();
    }
  }
}

let touch: { id: number; x: number; y: number; route: string; locked: boolean } | undefined;
let suppressClickUntil = 0;
function cancelPageGesture(): void {
  touch = undefined;
  if (!committing) settle();
}
watch(() => bottomNames.value.join('/'), cancelPageGesture);
watch(
  () => appearance.mobilePageSwipe,
  (enabled) => {
    if (!enabled) cancelPageGesture();
  },
);
function onTouchStart(event: TouchEvent): void {
  const point = event.touches[0];
  const page = event.currentTarget;
  if (
    !appearance.mobilePageSwipe ||
    desktop.value ||
    menuOpen.value ||
    event.touches.length !== 1 ||
    !point ||
    point.clientX < 24 ||
    point.clientX > window.innerWidth - 24 ||
    !(page instanceof Element) ||
    !startsOnPageSurface(event.target, page)
  ) {
    if (touch) cancelPageGesture();
    return;
  }
  suppressClickUntil = 0;
  touch = {
    id: point.identifier,
    x: point.clientX,
    y: point.clientY,
    route: route.fullPath,
    locked: false,
  };
}
function candidate(delta: number): BottomNavItem | undefined {
  const index = bottomNames.value.indexOf(bottomActive.value);
  return index < 0 ? undefined : bottomItems.value[index + (delta < 0 ? 1 : -1)];
}
function onTouchMove(event: TouchEvent): void {
  const state = touch;
  const point = event.touches[0];
  if (!state || event.touches.length !== 1 || point?.identifier !== state.id) {
    if (state) cancelPageGesture();
    return;
  }
  const dx = point.clientX - state.x;
  const dy = point.clientY - state.y;
  if (!state.locked) {
    if (Math.abs(dy) > 10 && Math.abs(dy) >= Math.abs(dx)) {
      cancelPageGesture();
      return;
    }
    if (Math.abs(dx) < 10 || Math.abs(dx) <= Math.abs(dy) * 1.4) return;
    state.locked = true;
  }
  if (event.cancelable) event.preventDefault();
  const item = candidate(dx);
  if (item) scrub({ item, progress: -dx / (pageScroll.value?.clientWidth || window.innerWidth) });
  else settle();
}
function onTouchEnd(event: TouchEvent): void {
  const state = touch;
  touch = undefined;
  const point = event.changedTouches[0];
  if (
    !state ||
    point?.identifier !== state.id ||
    state.route !== route.fullPath ||
    menuOpen.value
  ) {
    if (state) settle();
    return;
  }
  const dx = point.clientX - state.x;
  const dy = point.clientY - state.y;
  const item = Math.abs(dx) >= 45 && Math.abs(dx) > Math.abs(dy) * 1.4 ? candidate(dx) : undefined;
  if (item || state.locked) suppressClickUntil = performance.now() + 300;
  void endScrub(item ?? null);
}
function onPageClick(event: MouseEvent): void {
  if (event.detail > 0 && performance.now() < suppressClickUntil) {
    suppressClickUntil = 0;
    event.preventDefault();
    event.stopPropagation();
  }
}
watch(desktop, (value) => {
  if (value) cancelPageGesture();
});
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
        'app-layout--compact-content': compactContent,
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
              v-if="$slots['menu-account']"
              #account
            >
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
          :wrap-actions="desktop && wrapActions"
          :panel-open="searchOpen"
        >
          <template
            v-if="!sidebar || !desktop"
            #leading
          >
            <div :inert="menuOpen || undefined">
              <slot
                name="brand"
                :desktop="desktop"
              >
                <AppBrandLink />
              </slot>
            </div>
          </template>

          <template #center>
            <slot
              name="header-context"
              :desktop="desktop"
            >
              <div
                v-if="pageLabel && (desktop || $slots['header-meta'])"
                class="app-layout__title-group"
              >
                <span
                  v-if="desktop"
                  class="app-layout__section-title"
                  aria-hidden="true"
                >
                  {{ pageLabel }}
                </span>
                <slot
                  name="header-meta"
                  :desktop="desktop"
                />
              </div>
              <AppNavRail
                v-else-if="!pageLabel"
                class="app-layout__nav"
                :label="$t('nav.primary')"
                :active-key="activeRoute"
                orientation="horizontal"
              >
                <AppNavLink
                  v-for="item in items"
                  :key="item.routeName"
                  class="app-layout__nav-link"
                  :class="{ 'app-layout__nav-link--active': activeRoute === item.routeName }"
                  :to="navigationLocation(item)"
                  :current="activeRoute === item.routeName"
                >
                  {{ item.label }}
                </AppNavLink>
              </AppNavRail>
            </slot>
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
                <AppShellPreferences show-appearance />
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
                  variant="soft"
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
              :class="{ 'app-layout__header-search--open': searchOpen }"
              :inert="!searchOpen || undefined"
              :aria-hidden="!searchOpen || undefined"
              role="search"
              @keydown.esc.stop.prevent="closeSearch"
            >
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
                  :size="20"
                />
              </AppIconButton>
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
          :data-scroll-bottom-nav="!desktop && bottomItems.length ? '' : undefined"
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
            :fixed-end-control="!desktop && bottomItems.length ? bottomNavigation?.$el : null"
          />
          <div
            ref="pageContent"
            class="app-layout__page"
            :data-app-page-transition="pageTransitioning || offset !== 0 ? '' : undefined"
            :class="{
              'app-layout__page--transitioning': pageTransitioning || offset !== 0,
              'app-layout__page--fill': fillPage,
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
                  :size="24"
                />
                <span>{{ preview.item.label }}</span>
              </div>
            </div>
            <Transition
              :name="reducedMotion ? 'page-static' : pageTransition"
              mode="out-in"
              @before-enter="beforePageEnter"
              @after-enter="pageTransitioning = false"
              @enter-cancelled="pageTransitioning = false"
              @before-leave="pageTransitioning = !reducedMotion"
            >
              <div
                :key="activeRoute"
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
          @scrub="scrub"
          @scrub-end="endScrub"
          :block-offset="menuOpen ? `calc(100dvh - ${headerHeight}px)` : undefined"
          :inert="menuOpen || undefined"
        />
      </Teleport>
    </div>
  </div>
</template>

<style scoped>
.app-workspace-shell {
  --workspace-sidebar-width: 0px;
  --app-layout-header-height: 0px;
  --workspace-main-width: calc(var(--app-shell-max-width) - var(--workspace-sidebar-width));
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  transition:
    var(--theme-transition),
    grid-template-columns var(--motion-control-duration) var(--motion-ease);
}
.app-workspace-shell--has-sidebar {
  --workspace-sidebar-width: 14rem;
  --app-header-content-width: var(--workspace-main-width);
  --app-header-content-start: 0px;
  grid-template-columns:
    max(0px, (100% - var(--app-shell-max-width)) / 2) var(--workspace-sidebar-width)
    minmax(0, 1fr);
}
.app-workspace-shell--sidebar-collapsed {
  --workspace-sidebar-width: var(--app-layout-header-height);
}
.app-workspace-shell--has-sidebar::before {
  /* The space to the left of the centered workspace continues the header band. */
  content: '';
  grid-area: 1 / 1;
  block-size: var(--app-layout-header-height);
  background: var(--surface);
  border-block-end: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}
.app-workspace-shell--has-sidebar .app-layout {
  grid-area: 1 / 3;
}
.app-workspace-shell--has-sidebar .app-layout__main {
  align-self: flex-start;
}
.app-workspace-shell__aside {
  grid-area: 1 / 2;
  min-width: 0;
}
.app-layout {
  grid-column: 1;
  min-width: 0;
  block-size: 100dvh;
  display: flex;
  flex-direction: column;
  overflow: clip;
}

:global(html:has(.app-layout)) {
  overflow: hidden;
}

.app-layout__nav {
  display: none;
}

.app-layout__controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
  min-width: 0;
}

.app-layout__top {
  flex: none;
  background: var(--surface);
  transition:
    var(--theme-transition),
    padding-block-end var(--motion-control-duration) var(--motion-ease);
}

.app-layout__menu-track {
  display: none;
}

.app-layout__concealed-controls {
  visibility: hidden;
}

.app-layout__menu-slot {
  inline-size: var(--control-size-m);
  block-size: var(--control-size-m);
}

.app-layout__menu-toggle {
  position: fixed;
  inset-block-start: calc((var(--app-layout-header-height) + env(safe-area-inset-top)) / 2);
  inset-inline-end: max(var(--app-shell-gutter), env(safe-area-inset-right));
  translate: 0 -50%;
}

.app-layout__burger {
  --burger-step: 5px;
  position: relative;
  display: grid;
  place-items: center;
  inline-size: 20px;
  block-size: 20px;
}

.app-layout__burger-bar {
  position: absolute;
  inline-size: 18px;
  block-size: 2px;
  border-radius: var(--radius-badge-pill);
  background: currentColor;
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease);
}

.app-layout__burger-bar:first-child {
  transform: translateY(calc(-1 * var(--burger-step)));
}
.app-layout__burger-bar:last-child {
  transform: translateY(var(--burger-step));
}
.app-layout__menu-button[aria-expanded='true'] .app-layout__burger-bar:first-child {
  transform: rotate(45deg);
}
.app-layout__menu-button[aria-expanded='true'] .app-layout__burger-bar:nth-child(2) {
  opacity: 0;
  transform: scaleX(0);
}
.app-layout__menu-button[aria-expanded='true'] .app-layout__burger-bar:last-child {
  transform: rotate(-45deg);
}

.app-layout__main {
  --app-layout-scroll-edge: var(--pad-page-mobile-vertical);
  --app-layout-scroll-start: var(--app-layout-scroll-edge);
  --app-layout-scroll-end: var(--app-layout-scroll-edge);
  --app-layout-bottom-inset: 0px;
  --app-layout-content-block-size: calc(
    100dvh - var(--app-layout-header-height) - var(--app-layout-scroll-start) -
      var(--app-layout-scroll-edge) - var(--app-layout-bottom-inset)
  );
  flex: 1;
  width: 100%;
  max-inline-size: var(--workspace-main-width);
  align-self: center;
  min-block-size: 0;
  overflow: hidden auto;
  overscroll-behavior-y: contain;
  scroll-padding-block: var(--app-layout-scroll-start) var(--app-layout-scroll-end);
  padding: var(--app-layout-scroll-start) var(--app-layout-content-gutter, var(--app-shell-gutter))
    var(--app-layout-scroll-end);
}

.app-layout__main[data-scroll-bottom-nav] {
  --app-layout-bottom-inset: calc(var(--bottom-nav-h) + env(safe-area-inset-bottom));
}

.app-layout__main[data-scroll-overflow][data-scroll-bottom-nav] {
  --app-layout-scroll-end: calc(var(--app-layout-bottom-inset) + var(--space-24));
}

.app-layout__main:focus {
  outline: none;
}

.app-layout__page {
  --page-scrub-offset: 0px;
  --page-scrub-translate: none;
  position: relative;
  width: 100%;
  min-width: 0;
}

/* Page slide transforms briefly extend past the viewport; clip only while the
   route transition is running so the document never gains horizontal scroll. */
.app-layout__page--transitioning {
  overflow-x: hidden;
  overflow-x: clip;
}

.app-layout__route {
  translate: var(--page-scrub-translate);
  transition:
    var(--theme-transition),
    translate var(--motion-control-duration) var(--motion-ease);
}
.app-layout__page--fill {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-block-size: 100%;
}
.app-layout__page--fill > .app-layout__route {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}
.app-layout__route--scrubbing {
  transition: none;
}
.app-layout__page-preview {
  position: absolute;
  inset: 0;
  min-block-size: 100%;
  background: var(--surface);
  color: var(--accent-text);
  pointer-events: none;
}
.app-layout__page-preview-label {
  position: sticky;
  inset-block-start: var(--pad-page-mobile-vertical);
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-16);
}
.app-layout__page-preview--from-start .app-layout__page-preview-label {
  justify-content: flex-end;
}
.page-scrub-left-enter-active,
.page-scrub-right-enter-active,
.page-scrub-left-leave-active,
.page-scrub-right-leave-active {
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease);
}
.page-scrub-left-enter-from {
  transform: translateX(100%);
}
.page-scrub-right-enter-from {
  transform: translateX(-100%);
}
.page-scrub-left-leave-to {
  transform: translateX(calc(-100% - var(--page-scrub-offset)));
}
.page-scrub-right-leave-to {
  transform: translateX(calc(100% - var(--page-scrub-offset)));
}

.app-layout--mobile {
  --app-layout-menu-height: max(
    0px,
    calc(100dvh - var(--app-layout-header-height) - env(safe-area-inset-bottom))
  );
}

.app-layout--mobile.app-layout--menu-open .app-layout__top {
  padding-block-end: env(safe-area-inset-bottom);
}

.app-layout--mobile .app-layout__menu-track {
  position: relative;
  display: block;
  block-size: 0;
  overflow: clip;
  transition:
    var(--theme-transition),
    block-size var(--motion-control-duration) var(--motion-ease);
}

.app-layout--mobile.app-layout--menu-open .app-layout__menu-track {
  block-size: var(--app-layout-menu-height);
}

.app-layout--mobile .app-layout__mobile-menu {
  position: absolute;
  inset-inline: 0;
  inset-block-end: 0;
  block-size: var(--app-layout-menu-height);
}

/* Keep the route viewport the same size as its position changes. */
.app-layout--mobile .app-layout__main {
  flex: none;
  block-size: calc(100% - var(--app-layout-header-height));
}
.app-layout--desktop .app-layout__menu-slot {
  display: none;
}

.app-layout--desktop .app-layout__nav {
  display: flex;
  flex-wrap: wrap;
  min-width: 0;
  align-items: center;
  gap: var(--gap-s);
}

.app-layout--desktop .app-layout__nav-link {
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-layout--desktop .app-layout__nav-link:hover {
  background: var(--surface-hover);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-layout--desktop .app-layout__nav-link--active {
  color: var(--accent-text);
  transition: var(--theme-transition);
}
.app-layout__title-group {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: var(--space-4) var(--space-12);
  min-inline-size: 0;
}

.app-layout--mobile .app-layout__title-group {
  inline-size: 100%;
  justify-content: center;
}

.app-layout__header-search {
  position: absolute;
  inset: 0 var(--app-shell-gutter);
  display: flex;
  align-items: center;
  gap: var(--space-4);
  opacity: 0;
  clip-path: inset(0 0 0 100%);
  pointer-events: none;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease),
    clip-path var(--motion-control-duration) var(--motion-ease);
}

.app-layout__header-search--open {
  opacity: 1;
  clip-path: inset(0);
  pointer-events: auto;
}

.app-layout__search-field {
  flex: 1;
  min-inline-size: 0;
}

.app-layout__section-title {
  display: block;
  min-inline-size: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.app-layout--desktop .app-layout__main {
  --app-layout-scroll-edge: var(--space-24);
  --app-layout-scroll-start: var(--space-12);
}

.app-layout--desktop .app-layout__main:not(:has([data-app-contained-body])) {
  scrollbar-gutter: stable both-edges;
}

.app-layout--compact-content .app-layout__main {
  --app-layout-content-gutter: var(--space-12);
  --app-layout-scroll-edge: var(--app-layout-content-gutter);
  --app-layout-scroll-start: var(--app-layout-scroll-edge);
}
</style>
