import { nextTick } from 'vue';
import { createRouter, createWebHistory, type RouteLocationNormalized, type RouterHistory } from 'vue-router';
import AppLayout from '@/app/layouts/AppLayout.vue';
import AuthLayout from '@/app/layouts/AuthLayout.vue';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { educationRoutes } from '@/modules/education/routes';
import { safeCoreAdminRedirect } from '@/modules/admin/auth/externalRecovery';
import { safeEducationRedirect } from '@/modules/education/contexts';
import { appScrollContainer } from '@/shared/navigation/appScroll';

const CatalogView = () => import('@/modules/commercial/catalog/CatalogView.vue');
const PlanComparisonView = () => import('@/modules/commercial/catalog/PlanComparisonView.vue');
const PlanDetailView = () => import('@/modules/commercial/catalog/PlanDetailView.vue');
const AccountCabinetView = () => import('@/modules/commercial/account/AccountCabinetView.vue');
const AccountLayout = () => import('@/modules/commercial/account/AccountLayout.vue');
const AccountOverviewView = () => import('@/modules/commercial/account/AccountOverviewView.vue');
const AccountMembersView = () => import('@/modules/commercial/account/AccountMembersView.vue');
const AccountBillingView = () => import('@/modules/commercial/billing/AccountBillingView.vue');
const AccountUsageView = () => import('@/modules/commercial/usage/AccountUsageView.vue');
const AccountAnalyticsView = () =>
  import('@/modules/commercial/analytics/AccountAnalyticsView.vue');
const AccountAuditView = () => import('@/modules/commercial/audit/AccountAuditView.vue');
const SecuritySettingsView = () => import('@/modules/commercial/security/SecuritySettingsView.vue');
const InvitationsView = () => import('@/modules/commercial/invitations/InvitationsView.vue');
const InvitationAcceptView = () =>
  import('@/modules/commercial/invitations/InvitationAcceptView.vue');
const LoginView = () => import('@/modules/commercial/auth/LoginView.vue');
const RegisterView = () => import('@/modules/commercial/onboarding/RegisterView.vue');
const VerifyEmailView = () => import('@/modules/commercial/onboarding/VerifyEmailView.vue');
const MfaChallengeView = () => import('@/modules/commercial/auth/MfaChallengeView.vue');
const EmailRequestView = () => import('@/modules/commercial/auth/EmailRequestView.vue');
const PasswordResetConfirmView = () =>
  import('@/modules/commercial/auth/PasswordResetConfirmView.vue');
const NotFoundView = () => import('@/app/views/NotFoundView.vue');
const SettingsLayout = () => import('@/modules/settings/SettingsLayout.vue');
const AppearanceSettingsView = () => import('@/modules/settings/AppearanceSettingsView.vue');
const ShortcutSettingsView = () => import('@/modules/settings/ShortcutSettingsView.vue');
const NavigationSettingsView = () => import('@/modules/settings/NavigationSettingsView.vue');
const ComponentsSettingsView = () => import('@/modules/settings/ComponentsSettingsView.vue');
const PrivacySettingsView = () => import('@/modules/settings/PrivacySettingsView.vue');

function waitForScrollSpace(top: number): Promise<{ left: number; top: number }> {
  return new Promise((resolve) => {
    const started = Date.now();
    const check = (): void => {
      const available =
        Math.max(document.documentElement.scrollHeight, document.body.scrollHeight) -
        window.innerHeight;
      const settled = Date.now() - started >= 320;
      if ((settled && available >= top) || Date.now() - started > 1000) {
        resolve({ left: 0, top });
      } else {
        window.setTimeout(check, 40);
      }
    };
    check();
  });
}

function usesAppScroll(route: RouteLocationNormalized): boolean {
  return route.meta.workspaceShell === true;
}

export function usesCommercialSession(route: RouteLocationNormalized): boolean {
  return route.meta.requiresAuth === true ||
    (route.meta.restoreCommercialSession === true &&
      route.meta.requiresAdminAuth !== true &&
      route.meta.requiresEducationAuth !== true);
}

function restoreAppScroll(isCurrent: () => boolean, top: number, hash: string): void {
  if (typeof window === 'undefined') return;
  const deadline = Date.now() + 1000;
  const check = (): void => {
    if (!isCurrent()) return;
    const scroll = appScrollContainer();
    const transition = '[data-app-page-transition]';
    const transitioning = scroll?.closest(transition) || scroll?.querySelector(transition);
    // The shell resets the scroll when the incoming page begins to enter.
    // A second reset after the transition can undo an interaction on that page.
    if (scroll && transitioning && !hash && top === 0) return;
    const timedOut = Date.now() >= deadline;
    if (scroll && (!transitioning || timedOut)) {
      if (hash) {
        const anchor = document.getElementById(hash.slice(1));
        if (anchor && scroll.contains(anchor)) {
          anchor.scrollIntoView({ block: 'start', behavior: 'instant' });
          return;
        }
      } else if (scroll.scrollHeight - scroll.clientHeight >= top || timedOut) {
        const restoring = top > 0 && document.documentElement.dataset.motion === 'full';
        scroll.scrollTo({ top, behavior: restoring ? 'smooth' : 'instant' });
        return;
      }
    }
    if (!timedOut) window.requestAnimationFrame(check);
  };
  check();
}

export function createAppRouter(
  history: RouterHistory = createWebHistory(import.meta.env.BASE_URL),
  educationEnabled = import.meta.env.VITE_EDUCATION_ENABLED === '1',
) {
  const contentPositions = new Map<number, number>();
  let activeHistoryPosition: number | null = null;

  const router = createRouter({
    history,
    scrollBehavior(to, from, savedPosition) {
      if (usesAppScroll(to)) {
        const position = history.state.position;
        const restored = savedPosition && typeof position === 'number'
          ? contentPositions.get(position)
          : undefined;
        if (to.path !== from.path || to.hash || restored !== undefined) {
          restoreAppScroll(() => router.currentRoute.value === to, restored ?? 0, to.hash);
        }
        return false;
      }
      if (savedPosition) {
        return savedPosition.top > 0 ? waitForScrollSpace(savedPosition.top) : savedPosition;
      }
      if (to.hash) return { el: to.hash, top: 80 };
      if (to.path === from.path) return false;
      return { top: 0 };
    },
    routes: [
      ...(educationEnabled ? educationRoutes : []),
      {
        path: '/operator',
        component: () => import('@/modules/commercial/operator/OperatorLayout.vue'),
        meta: { workspaceShell: true },
        children: [
          {
            path: '',
            name: 'operator-console',
            component: () => import('@/modules/commercial/operator/OperatorConsole.vue'),
          },
          {
            path: 'catalog',
            name: 'operator-catalog',
            component: () => import('@/modules/commercial/operator/OperatorCatalogView.vue'),
          },
        ],
      },
      {
        path: '/',
        component: AppLayout,
        meta: { workspaceShell: true, restoreCommercialSession: true },
        children: [
          ...(import.meta.env.DEV || import.meta.env.MODE === 'test'
            ? [{ path: '__dev/components', name: 'dev-components', component: ComponentsSettingsView }]
            : []),
          { path: '', name: 'catalog', component: CatalogView },
          {
            path: 'plans',
            name: 'plans',
            component: PlanComparisonView,
            meta: { primaryNavigation: 'catalog' },
          },
          {
            path: 'plans/:code',
            name: 'plan-detail',
            component: PlanDetailView,
            meta: { primaryNavigation: 'catalog' },
          },
          {
            path: 'cabinet',
            name: 'cabinet',
            component: AccountCabinetView,
            meta: { requiresAuth: true },
          },
          {
            path: 'workspace',
            name: 'workspace',
            component: () => import('@/modules/workspace/WorkspaceDashboardView.vue'),
            meta: { requiresAdminAuth: true, primaryNavigation: 'workspace' },
          },
          {
            path: 'modules',
            name: 'workspace-modules',
            component: () => import('@/modules/workspace/WorkspaceModulesView.vue'),
            meta: { requiresAdminAuth: true, primaryNavigation: 'workspace' },
          },
          {
            path: 'search',
            name: 'search',
            component: () => import('@/modules/workspace/GlobalSearchView.vue'),
            meta: { requiresAdminAuth: true, primaryNavigation: 'search' },
          },
          {
            path: 'trash',
            name: 'trash',
            component: () => import('@/modules/workspace/TrashView.vue'),
            meta: { requiresAdminAuth: true, primaryNavigation: 'trash' },
          },
          {
            path: 'drive',
            name: 'drive',
            component: () => import('@/modules/storage/CloudDriveView.vue'),
            meta: { requiresAdminAuth: true, primaryNavigation: 'drive' },
          },
          {
            path: 'chat',
            name: 'universal-chat',
            component: () => import('@/modules/chat/UniversalChatPage.vue'),
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'chat/:id',
            name: 'universal-chat-room',
            component: () => import('@/modules/chat/UniversalChatPage.vue'),
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'notifications-center',
            name: 'universal-notifications',
            component: () => import('@/modules/notifications/UniversalNotificationsPage.vue'),
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'activities',
            name: 'universal-activities',
            component: () => import('@/modules/activity/ActivityCatalogView.vue'),
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'activities/studio',
            name: 'universal-activity-studio',
            component: () => import('@/modules/activity/ActivityStudioView.vue'),
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'activities/studio/:activityId',
            name: 'universal-activity-studio-edit',
            component: () => import('@/modules/activity/ActivityStudioView.vue'),
            props: true,
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'activities/:activityId/run',
            name: 'universal-activity-run',
            component: () => import('@/modules/activity/ActivityRunnerView.vue'),
            props: true,
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'activities/attempts/:attemptId',
            name: 'universal-activity-attempt',
            component: () => import('@/modules/activity/ActivityRunnerView.vue'),
            props: true,
            meta: { requiresAdminAuth: true },
          },
          {
            path: 'settings',
            component: SettingsLayout,
            meta: { primaryNavigation: 'settings' },
            children: [
              { path: '', name: 'settings', component: AppearanceSettingsView },
              { path: 'appearance', name: 'settings-appearance', component: AppearanceSettingsView },
              { path: 'shortcuts', name: 'settings-shortcuts', component: ShortcutSettingsView },
              { path: 'navigation', name: 'settings-navigation', component: NavigationSettingsView },
              {
                path: 'security',
                name: 'security',
                component: SecuritySettingsView,
                meta: { requiresAuth: true },
              },
              {
                path: 'privacy',
                name: 'privacy',
                component: PrivacySettingsView,
                meta: { requiresAuth: true },
              },
              {
                path: 'developer',
                name: 'settings-developer',
                redirect: { name: 'admin-accounts' },
              },
            ],
          },
          {
            path: 'accounts/:accountId',
            component: AccountLayout,
            meta: { requiresAuth: true, primaryNavigation: 'cabinet' },
            children: [
              {
                path: '',
                name: 'account-overview',
                component: AccountOverviewView,
                meta: { requiresAuth: true },
              },
              {
                path: 'members',
                name: 'account-members',
                component: AccountMembersView,
                meta: { requiresAuth: true },
              },
              {
                path: 'billing',
                name: 'account-billing',
                component: AccountBillingView,
                meta: { requiresAuth: true },
              },
              {
                path: 'usage',
                name: 'account-usage',
                component: AccountUsageView,
                meta: { requiresAuth: true },
              },
              {
                path: 'analytics',
                name: 'account-analytics',
                component: AccountAnalyticsView,
                meta: { requiresAuth: true },
              },
              {
                path: 'audit',
                name: 'account-audit',
                component: AccountAuditView,
                meta: { requiresAuth: true },
              },
              {
                path: 'invitations',
                name: 'account-invitations',
                component: InvitationsView,
                meta: { requiresAuth: true },
              },
            ],
          },
          { path: ':pathMatch(.*)*', name: 'not-found', component: NotFoundView },
        ],
      },
      {
        path: '/login',
        component: AuthLayout,
        meta: { restoreCommercialSession: true },
        children: [{ path: '', name: 'login', component: LoginView }],
      },
      {
        path: '/admin/login',
        component: AuthLayout,
        children: [
          {
            path: '',
            name: 'admin-login',
            component: () => import('@/modules/admin/CoreSignInView.vue'),
          },
        ],
      },
      {
        path: '/admin',
        component: () => import('@/modules/admin/AdminLayout.vue'),
        meta: { requiresAdminAuth: true, workspaceShell: true },
        children: [
          {
            path: '',
            name: 'admin-dashboard',
            component: () => import('@/modules/admin/AdminDashboardView.vue'),
          },
          {
            path: 'organizations',
            name: 'admin-organizations',
            component: () => import('@/modules/admin/AdminResourcePageView.vue'),
            meta: { adminResource: 'organizations' },
          },
          {
            path: 'persons',
            name: 'admin-persons',
            component: () => import('@/modules/admin/AdminResourcePageView.vue'),
            meta: { adminResource: 'persons' },
          },
          {
            path: 'accounts',
            name: 'admin-accounts',
            component: () => import('@/modules/admin/AdminResourcePageView.vue'),
            meta: { adminResource: 'accounts' },
          },
          {
            path: 'rbac',
            name: 'admin-rbac',
            component: () => import('@/modules/admin/AdminRbacView.vue'),
          },
          {
            path: 'superadmin',
            name: 'admin-superadmin',
            component: () => import('@/modules/admin/superadmin/PlatformSuperadminView.vue'),
          },
          {
            path: 'modules',
            name: 'admin-modules',
            component: () => import('@/modules/admin/AdminModulesView.vue'),
          },
          {
            path: 'settings',
            name: 'admin-settings',
            component: () => import('@/modules/admin/AdminSettingsView.vue'),
          },
          {
            path: 'profile',
            component: () => import('@/modules/admin/profile/CoreProfileLayout.vue'),
            children: [
              {
                path: '',
                name: 'admin-profile',
                component: () => import('@/modules/admin/profile/CorePersonalProfileView.vue'),
              },
              {
                path: 'preferences',
                name: 'admin-profile-preferences',
                component: () => import('@/modules/admin/profile/CorePreferencesView.vue'),
              },
              {
                path: 'consents',
                name: 'admin-profile-consents',
                component: () => import('@/modules/admin/profile/CoreConsentsView.vue'),
              },
              {
                path: 'privacy',
                name: 'admin-profile-privacy',
                component: () => import('@/modules/admin/profile/CorePrivacyRequestsView.vue'),
              },
              {
                path: 'privacy/:id',
                name: 'admin-profile-privacy-request',
                component: () => import('@/modules/admin/profile/CorePrivacyRequestView.vue'),
              },
            ],
          },
          {
            path: 'privacy',
            name: 'admin-privacy',
            component: () => import('@/modules/admin/AdminPrivacyView.vue'),
          },
          {
            path: 'privacy/registry/:kind?',
            name: 'admin-privacy-registry',
            component: () => import('@/modules/admin/AdminPrivacyRegistryView.vue'),
          },
          {
            path: 'privacy/requests/:id',
            name: 'admin-privacy-request',
            component: () => import('@/modules/admin/privacy/PrivacyOperatorRequestView.vue'),
          },
          {
            path: 'audit',
            name: 'admin-audit',
            component: () => import('@/modules/admin/AdminResourcePageView.vue'),
            meta: { adminResource: 'audit' },
          },
          {
            path: 'security',
            component: () => import('@/modules/admin/AdminSecurityLayout.vue'),
            children: [
              {
                path: '',
                name: 'admin-security',
                component: () => import('@/modules/admin/AdminSecurityView.vue'),
              },
              {
                path: 'mfa',
                name: 'admin-security-mfa',
                component: () => import('@/modules/admin/AdminMfaView.vue'),
              },
              {
                path: 'sessions',
                name: 'admin-security-sessions',
                component: () => import('@/modules/admin/AdminSessionsView.vue'),
              },
              {
                path: 'passkeys',
                name: 'admin-security-passkeys',
                component: () => import('@/modules/admin/AdminPasskeysView.vue'),
              },
              {
                path: 'identities',
                name: 'admin-security-identities',
                component: () => import('@/modules/admin/AdminIdentitiesView.vue'),
              },
            ],
          },
          {
            path: 'finance',
            name: 'admin-finance',
            component: () => import('@/modules/admin/AdminFinanceView.vue'),
          },
        ],
      },
      ...[
        { path: '/activate', name: 'core-activation', kind: 'activation' },
        { path: '/password-reset', name: 'core-password-reset', kind: 'password' },
        { path: '/mfa-recovery', name: 'core-mfa-recovery', kind: 'mfa' },
      ].map(({ path, name, kind }) => ({
        path,
        component: AuthLayout,
        children: [
          {
            path: '',
            name,
            component: () => import('@/modules/admin/auth/CoreAuthLinkView.vue'),
            props: { kind },
          },
        ],
      })),
      {
        path: '/auth/callback/:provider',
        component: AuthLayout,
        children: [
          {
            path: '',
            name: 'core-recovery-callback',
            component: () => import('@/modules/admin/auth/CoreRecoveryCallbackView.vue'),
          },
        ],
      },
      ...[
        { path: '/admin/forgot-password', name: 'core-password-reset-request', kind: 'password' },
        { path: '/admin/mfa-recovery', name: 'core-mfa-recovery-request', kind: 'mfa' },
      ].map(({ path, name, kind }) => ({
        path,
        component: AuthLayout,
        children: [
          {
            path: '',
            name,
            component: () => import('@/modules/admin/auth/CoreRecoveryRequestView.vue'),
            props: { kind },
          },
        ],
      })),
      {
        path: '/register',
        component: AuthLayout,
        children: [{ path: '', name: 'register', component: RegisterView }],
      },
      {
        path: '/verify-email',
        component: AuthLayout,
        children: [{ path: '', name: 'verify-email', component: VerifyEmailView }],
      },
      {
        path: '/resend-verification',
        component: AuthLayout,
        children: [
          {
            path: '',
            name: 'resend-verification',
            component: EmailRequestView,
            props: { purpose: 'verification' },
          },
        ],
      },
      {
        path: '/forgot-password',
        component: AuthLayout,
        children: [
          {
            path: '',
            name: 'password-reset-request',
            component: EmailRequestView,
            props: { purpose: 'password' },
          },
        ],
      },
      {
        path: '/reset-password',
        component: AuthLayout,
        children: [
          { path: '', name: 'password-reset-confirm', component: PasswordResetConfirmView },
        ],
      },
      {
        path: '/mfa',
        component: AuthLayout,
        children: [{ path: '', name: 'mfa', component: MfaChallengeView }],
      },
      {
        path: '/invitation',
        component: AuthLayout,
        meta: { restoreCommercialSession: true },
        children: [{ path: '', name: 'invitation', component: InvitationAcceptView }],
      },
    ],
  });

  router.beforeEach(async (to, from) => {
    if (activeHistoryPosition !== null && usesAppScroll(from)) {
      const scroll = appScrollContainer();
      if (scroll) contentPositions.set(activeHistoryPosition, scroll.scrollTop);
    }
    const adminAuth = useAdminAuthStore();
    const auth = useAuthStore();
    if (
      !adminAuth.isAuthenticated &&
      (to.name === 'education-login' ||
        to.name === 'admin-login' ||
        to.matched.some(({ meta }) => meta.requiresEducationAuth || meta.requiresAdminAuth))
    ) await adminAuth.restoreBrowserSession();
    if (
      to.matched.some((record) => record.meta.requiresEducationAuth === true) &&
      !adminAuth.isAuthenticated
    ) {
      return { name: 'education-login', query: { redirect: to.fullPath } };
    }
    if (to.name === 'education-login' && adminAuth.isAuthenticated) {
      const target = typeof to.query.redirect === 'string' ? to.query.redirect : '';
      return safeEducationRedirect(target) ?? { name: 'education-contexts' };
    }
    if (
      to.matched.some((record) => record.meta.requiresAdminAuth === true) &&
      !adminAuth.isAuthenticated
    ) {
      return { name: 'admin-login', query: { redirect: to.fullPath } };
    }
    if (to.name === 'admin-login' && adminAuth.isAuthenticated) {
      return safeCoreAdminRedirect(to.query.redirect, router);
    }

    if (!auth.isAuthenticated && usesCommercialSession(to)) {
      if (to.meta.requiresAuth === true || to.name === 'login') {
        await auth.restoreBrowserSession();
      } else {
        void auth.restoreBrowserSession();
      }
    }
    if (to.meta.requiresAuth === true && !auth.isAuthenticated && !auth.restoreUnavailable) {
      return { name: 'login', query: { redirect: to.fullPath } };
    }
    if (to.name === 'login' && auth.isAuthenticated) {
      return { name: 'cabinet' };
    }
    if (to.name === 'mfa' && auth.status !== 'mfa_required') {
      return { name: 'login' };
    }
    return true;
  });

  router.afterEach((to, from, failure) => {
    if (failure) return;
    const position = history.state.position;
    activeHistoryPosition = typeof position === 'number' ? position : null;
    if (to.path === from.path || to.hash) return;
    void nextTick(() => {
      const focusMain = (): void => {
        if (typeof document === 'undefined') return;
        const active = document.activeElement;
        if (
          active instanceof HTMLElement &&
          active !== document.body &&
          active.closest('[role="dialog"], [role="menu"], [role="listbox"], [data-route-focus-preserve]')
        ) {
          return;
        }
        document
          .querySelector<HTMLElement>('main[data-route-focus]')
          ?.focus({ preventScroll: true });
      };
      if (typeof requestAnimationFrame === 'function') requestAnimationFrame(focusMain);
      else focusMain();
    });
  });

  return router;
}

export const router = createAppRouter();
