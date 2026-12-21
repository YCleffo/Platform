import { isUuid } from '@/shared/api/guards';
import { createApp, watch } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { router } from './app/router';
import { initPageMetadata } from './app/pageMetadata';
import { i18n, initLocale } from './shared/i18n';
import { initTheme } from './app/theme';
import { initAppearance } from './app/appearance';
import { loadPlatformBranding } from './shared/branding';
import { sessionEpoch, setUnauthorizedHandler } from './core/auth/session';
import { platformSessionHint, usePlatformSession } from './core/auth/platformSession';
import { useAuthStore } from './core/auth/authStore';
import { useAdminAuthStore } from './core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from './core/admin/session';
import { clearToasts } from './shared/composables/useToast';
import { useOperationsCenter } from './modules/workspace/useOperationsCenter';
import { mediaController } from './shared/media/mediaController';
import './shared/styles/tokens.css';
import './shared/styles/theme.css';
import './shared/styles/fonts.css';
import './shared/styles/typography.css';
import './shared/styles/base.css';
import './shared/styles/appearance.css';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
app.use(router);
app.use(i18n);

initAppearance();
initTheme();
initLocale();
void router.isReady().then(() => {
  initPageMetadata(router.currentRoute);
});
if (import.meta.env.VITE_CORE_BRANDING_ENABLED !== '0') {
  void loadPlatformBranding().catch(() => undefined);
}

const session = usePlatformSession(pinia);
const core = useAdminAuthStore(pinia);
const personal = useAuthStore(pinia);
setUnauthorizedHandler(() => {
  const route = router.currentRoute.value;
  const redirect =
    personal.isAuthenticated &&
    (route.meta.requiresAuth === true || session.linked || session.workspaceUnavailable);
  personal.reset();
  if (redirect) void router.replace({ name: 'login', query: { redirect: route.fullPath } });
});

function refreshSession(): void {
  if (session.signingOut) return;
  if (session.hasPersonalAccount) void personal.refreshUser().catch(() => undefined);
  if (core.isAuthenticated && !session.restoreBlocked) {
    void useOperationsCenter()
      .refreshWorkspaceAccess()
      .catch(() => undefined);
  }
}
window.addEventListener('focus', refreshSession);
window.addEventListener('storage', (event) => {
  if (event.key === platformSessionHint) refreshSession();
});

watch(
  () => core.isAuthenticated,
  (active, previous) => {
    if (active || !previous || session.signingOut) return;
    const route = router.currentRoute.value;
    if (route.meta.requiresEducationAuth || route.meta.requiresAdminAuth) {
      if (session.workspaceUnavailable) {
        refreshSession();
        return;
      }
      const name = route.meta.requiresEducationAuth
        ? 'education-login'
        : route.path.startsWith('/admin')
          ? 'admin-login'
          : 'login';
      void router.replace({ name, query: { redirect: route.fullPath } });
    }
  },
);

// Any session boundary invalidates transient notifications from the previous user.
watch(
  [sessionEpoch, coreAdminSessionEpoch],
  () => {
    clearToasts();
    mediaController.reset();
  },
  { flush: 'sync' },
);

app.mount('#app');

// The canonical Service Worker is registered for every session; it handles PWA
// lifecycle and Web Push only. Browser permission is requested exclusively from
// the explicit notification settings action.
if ('serviceWorker' in navigator && window.isSecureContext) {
  navigator.serviceWorker.addEventListener('message', (event: MessageEvent) => {
    if (event.data?.type === 'platform-push-subscription-changed') {
      void router.push({ name: 'universal-notifications' });
      return;
    }
    if (event.data?.type !== 'platform-notification-click') return;
    const rawToken: unknown = event.data.token;
    const token = isUuid(rawToken) ? rawToken : undefined;
    void router.push({ name: 'universal-notifications', query: { delivery: token } });
  });
  const register = (): void => {
    void navigator.serviceWorker
      .register('/platform-web-push.js', { scope: '/', updateViaCache: 'none' })
      .then(() => navigator.serviceWorker.startMessages?.())
      .catch(() => undefined);
  };
  if (document.readyState === 'complete') register();
  else window.addEventListener('load', register, { once: true });
}
