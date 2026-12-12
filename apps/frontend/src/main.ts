import { createApp, watch } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { router, usesCommercialSession } from './app/router';
import { initPageMetadata } from './app/pageMetadata';
import { i18n, initLocale } from './shared/i18n';
import { initTheme } from './app/theme';
import { initAppearance } from './app/appearance';
import { loadPlatformBranding } from './shared/branding';
import { sessionEpoch, setUnauthorizedHandler } from './core/auth/session';
import { useAuthStore } from './core/auth/authStore';
import { useAdminAuthStore } from './core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from './core/admin/session';
import { clearToasts } from './shared/composables/useToast';
import { studentSession } from './modules/education/student/session';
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
  if (router.currentRoute.value.name !== 'core-recovery-callback') {
    void useAdminAuthStore(pinia).restoreBrowserSession();
  }
});
if (import.meta.env.VITE_CORE_BRANDING_ENABLED !== '0') {
  void loadPlatformBranding().catch(() => undefined);
}

setUnauthorizedHandler(() => {
  const auth = useAuthStore(pinia);
  const route = router.currentRoute.value;
  const redirect = auth.isAuthenticated && route.meta.requiresAuth === true;
  auth.reset();
  clearToasts();
  if (redirect) void router.replace({ name: 'login', query: { redirect: route.fullPath } });
});

window.addEventListener('focus', () => {
  if (usesCommercialSession(router.currentRoute.value)) {
    void useAuthStore(pinia).refreshUser().catch(() => undefined);
  }
});

// Any session boundary invalidates transient notifications from the previous user.
watch(
  sessionEpoch,
  () => {
    clearToasts();
    mediaController.reset();
  },
  { flush: 'sync' },
);
watch(
  coreAdminSessionEpoch,
  () => {
    clearToasts();
    mediaController.reset();
  },
  { flush: 'sync' },
);

let lastStudentOrganization = '';
watch(
  () => studentSession.organizationId,
  (organization) => {
    if (!organization) return;
    if (lastStudentOrganization && lastStudentOrganization !== organization)
      mediaController.reset();
    lastStudentOrganization = organization;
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
    const token =
      typeof rawToken === 'string' &&
        /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(rawToken)
        ? rawToken
        : undefined;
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
