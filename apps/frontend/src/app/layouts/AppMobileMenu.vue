<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { LogIn, LogOut } from '@/shared/ui/icons';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';
import { lockScroll, unlockScroll } from '@/shared/composables/useScrollLock';
import { useFocusTrap } from '@/shared/composables/useFocusTrap';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { useMobileMenuLinks } from './appNavigationLinks';
import AppMobileMenuAccount from './AppMobileMenuAccount.vue';
import AppMobileMenuPreferences from './AppMobileMenuPreferences.vue';
import AppMobileMenuSection from './AppMobileMenuSection.vue';

const open = defineModel<boolean>({ default: false });

const auth = useAuthStore();
const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const route = useRoute();
const router = useRouter();
const { locale } = useI18n();
const { isDark, toggleTheme } = useTheme();
const {
  accountId,
  detail,
  accountInitials,
  mainLinks,
  workspaceLinks,
  accountLinks,
  personalLinks,
} = useMobileMenuLinks();

const panel = ref<HTMLElement | null>(null);
const { activate, deactivate, isActive } = useFocusTrap(panel);
let overlayActive = false;

const currentRoute = computed(() => (typeof route.name === 'string' ? route.name : ''));
const primaryRoute = computed(() => activeNavigationRoute(route));
const localeLabel = computed(() => (locale.value === 'ru' ? 'RU' : 'EN'));

function close(): void {
  open.value = false;
}

function activateOverlay(): void {
  if (overlayActive) {
    return;
  }
  overlayActive = true;
  document.addEventListener('keydown', onKeydown);
  lockScroll();
  void nextTick(() => {
    if (overlayActive) {
      activate();
    }
  });
}

function deactivateOverlay(): void {
  document.removeEventListener('keydown', onKeydown);
  if (overlayActive) {
    deactivate();
    overlayActive = false;
    unlockScroll();
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && !event.defaultPrevented && isActive()) {
    event.preventDefault();
    close();
  }
}

function toggleLocale(): void {
  setLocale(locale.value === 'ru' ? 'en' : 'ru');
}

function openCommandPalette(): void {
  close();
  operations.commandPaletteOpen = true;
}

function openOperations(): void {
  close();
  operations.drawerOpen = true;
}

async function logout(): Promise<void> {
  close();
  try {
    await auth.logout();
  } finally {
    await router.push({ name: 'login' });
  }
}

function goLogin(): void {
  close();
  void router.push({ name: 'login' });
}

watch(open, (value) => {
  if (value) {
    activateOverlay();
  } else {
    deactivateOverlay();
  }
});

watch(
  () => route.fullPath,
  () => {
    if (open.value) {
      close();
    }
  },
);

onBeforeUnmount(deactivateOverlay);
</script>

<template>
  <Teleport to="body">
    <Transition name="mobile-menu">
      <div
        v-if="open"
        class="mobile-menu"
        role="dialog"
        aria-modal="true"
        :aria-label="$t('nav.menuTitle')"
        @click.self="close"
      >
        <div
          ref="panel"
          class="mobile-menu__panel"
          tabindex="-1"
        >
          <!-- Account Card (Authenticated) -->
          <AppMobileMenuAccount
            v-if="accountId !== null && detail !== null"
            :account-id="accountId"
            :name="detail.display_name"
            :initials="accountInitials"
            :role="detail.role"
            :status="detail.status"
            @select="close"
          />

          <!-- Content Sections -->
          <div class="mobile-menu__content">
            <!-- Main Navigation -->
            <nav
              class="mobile-menu__section"
              :aria-label="$t('nav.main')"
            >
              <p class="mobile-menu__section-title">{{ $t('nav.main') }}</p>
              <AppMobileMenuSection
                :links="mainLinks"
                :active-route="primaryRoute"
                @select="close"
              />
            </nav>

            <!-- Workspace Navigation -->
            <nav
              v-if="workspaceLinks.length > 0"
              class="mobile-menu__section"
              :aria-label="$t('nav.workspace')"
            >
              <p class="mobile-menu__section-title">{{ $t('nav.workspace') }}</p>
              <AppMobileMenuSection
                :links="workspaceLinks"
                :active-route="currentRoute"
                @select="close"
              />
            </nav>

            <!-- Account Navigation -->
            <nav
              v-if="accountLinks.length > 0"
              class="mobile-menu__section"
              :aria-label="$t('nav.account')"
            >
              <p class="mobile-menu__section-title">{{ $t('nav.account') }}</p>
              <AppMobileMenuSection
                :links="accountLinks"
                :active-route="currentRoute"
                @select="close"
              />
            </nav>

            <!-- Personal Navigation -->
            <nav
              class="mobile-menu__section"
              :aria-label="$t('nav.personal')"
            >
              <p class="mobile-menu__section-title">{{ $t('nav.personal') }}</p>
              <AppMobileMenuSection
                :links="personalLinks"
                :active-route="currentRoute"
                @select="close"
              />
            </nav>

            <!-- Preferences -->
            <AppMobileMenuPreferences
              :is-dark="isDark"
              :locale-label="localeLabel"
              :show-workspace-actions="adminAuth.isAuthenticated"
              @toggle-theme="toggleTheme"
              @toggle-locale="toggleLocale"
              @command-palette="openCommandPalette"
              @operations="openOperations"
            />
          </div>

          <!-- Footer Auth Button -->
          <footer class="mobile-menu__footer">
            <button
              v-if="auth.isAuthenticated"
              type="button"
              class="mobile-menu__auth mobile-menu__auth--logout"
              @click="logout"
            >
              <LogOut
                :size="18"
                aria-hidden="true"
              />
              <span>{{ $t('nav.logout') }}</span>
            </button>
            <button
              v-else
              type="button"
              class="mobile-menu__auth mobile-menu__auth--login"
              @click="goLogin"
            >
              <LogIn
                :size="18"
                aria-hidden="true"
              />
              <span>{{ $t('nav.login') }}</span>
            </button>
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.mobile-menu {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  width: 100%;
  height: 100vh;
  height: 100dvh;
  z-index: 850;
  display: flex;
  justify-content: flex-end;
  background: rgba(0, 0, 0, 0.45);
  backdrop-filter: blur(12px);
  -webkit-backdrop-filter: blur(12px);
  isolation: isolate;
  overflow: hidden;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}

.mobile-menu__panel {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 100%;
  height: 100%;
  background: var(--bg);
  background-image:
    radial-gradient(
      ellipse at 90% 0%,
      color-mix(in srgb, var(--accent) 10%, transparent) 0%,
      transparent 60%
    ),
    radial-gradient(
      ellipse at 10% 100%,
      color-mix(in srgb, var(--accent) 6%, transparent) 0%,
      transparent 60%
    );
  padding: var(--space-16) var(--pad-page-mobile-horizontal)
    calc(env(safe-area-inset-bottom) + var(--space-16));
  overflow-y: auto;
  outline: none;
  box-shadow: -8px 0 32px rgba(0, 0, 0, 0.24);
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease);
}

@media (min-width: 480px) {
  .mobile-menu__panel {
    max-width: 400px;
    border-left: 1px solid var(--border);
  }
}

.mobile-menu__section {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.mobile-menu__section-title {
  padding: 0 var(--space-4);
  margin: 0;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--text-3);
}

.mobile-menu__content {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-12) 0;
  width: 100%;
}

.mobile-menu__footer {
  margin-top: auto;
  padding-top: var(--space-16);
  border-top: 1px solid var(--border);
}

.mobile-menu__auth {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-8);
  width: 100%;
  min-height: 50px;
  padding: var(--space-8) var(--space-16);
  border-radius: var(--radius-card-s);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  cursor: pointer;
  transition:
    var(--theme-transition),
    background-color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__auth:active {
  opacity: 0.85;
}

.mobile-menu__auth--logout {
  background: var(--surface);
  border: 1px solid var(--border);
  color: var(--danger-text);
}

.mobile-menu__auth--logout:hover {
  background: var(--danger-soft);
  border-color: var(--danger);
}

.mobile-menu__auth--login {
  background: var(--accent);
  border: 1px solid transparent;
  color: var(--on-accent);
  box-shadow: 0 4px 14px color-mix(in srgb, var(--accent) 26%, transparent);
}

.mobile-menu__auth--login:hover {
  background: var(--accent-hover);
}

/* Animations */
.mobile-menu-enter-active {
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}
.mobile-menu-leave-active {
  --motion-color-duration: var(--motion-leave-duration);
  transition:
    var(--theme-transition),
    opacity var(--motion-leave-duration) var(--motion-ease);
}

.mobile-menu-enter-active .mobile-menu__panel {
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-ease);
}
.mobile-menu-leave-active .mobile-menu__panel {
  --motion-color-duration: var(--motion-leave-duration);
  transition:
    var(--theme-transition),
    transform var(--motion-leave-duration) var(--motion-ease);
}

.mobile-menu-enter-from,
.mobile-menu-leave-to {
  opacity: 0;
}

.mobile-menu-enter-from .mobile-menu__panel,
.mobile-menu-leave-to .mobile-menu__panel {
  transform: translateX(100%);
}

@media (prefers-reduced-motion: reduce) {
  .mobile-menu-enter-active,
  .mobile-menu-leave-active,
  .mobile-menu-enter-active .mobile-menu__panel,
  .mobile-menu-leave-active .mobile-menu__panel {
    transition: none;
  }
}
</style>
