import {
  interfaceRouteName,
  interfaceRoutes,
  type InterfaceSection,
} from '@/modules/settings/interfaceRoutes';
import { nextTick } from 'vue';
import {
  createRouter,
  createWebHistory,
  type RouteLocationNormalized,
  type RouterHistory,
  type RouteRecordRaw,
} from 'vue-router';
import PublicLayout from '@/app/layouts/PublicLayout.vue';
import { hasPlatformSessionHint, usePlatformSession } from '@/core/auth/platformSession';
import { platformRedirect } from './redirect';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { linkedOrganization } from '@/modules/workspace/workspaceLinks';
import { safeCoreAdminRedirect } from '@/modules/admin/auth/externalRecovery';
import { appScrollContainer } from '@/shared/navigation/appScroll';

const CatalogView = () => import('@/modules/commercial/catalog/CatalogView.vue');
const PlanComparisonView = () => import('@/modules/commercial/catalog/PlanComparisonView.vue');
const PlanDetailView = () => import('@/modules/commercial/catalog/PlanDetailView.vue');
const AccountCabinetView = () => import('@/modules/commercial/account/AccountCabinetView.vue');
const AccountLayout = () => import('@/modules/commercial/account/AccountLayout.vue');
const AccountOverviewView = () => import('@/modules/commercial/account/AccountOverviewView.vue');
const AccountMembersView = () => import('@/modules/commercial/account/AccountMembersView.vue');
const AccountBillingView = () => import('@/modules/commercial/billing/AccountBillingView.vue');
const PaymentReturnView = () => import('@/modules/commercial/billing/PaymentReturnView.vue');
const AccountUsageView = () => import('@/modules/commercial/usage/AccountUsageView.vue');
const AccountAnalyticsView = () =>
  import('@/modules/commercial/analytics/AccountAnalyticsView.vue');
const AccountAuditView = () => import('@/modules/commercial/audit/AccountAuditView.vue');
const SecuritySettingsView = () => import('@/modules/commercial/security/SecuritySettingsView.vue');
const InvitationsView = () => import('@/modules/commercial/invitations/InvitationsView.vue');
const InvitationAcceptView = () =>
  import('@/modules/commercial/invitations/InvitationAcceptView.vue');
const LoginView = () => import('@/modules/commercial/auth/LoginView.vue');
const MfaChallengeView = () => import('@/modules/commercial/auth/MfaChallengeView.vue');
const EmailRequestView = () => import('@/modules/commercial/auth/EmailRequestView.vue');
const PasswordLinkView = () => import('@/modules/commercial/auth/PasswordLinkView.vue');
const NotFoundView = () => import('@/app/views/NotFoundView.vue');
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
  return (
    route.meta.requiresAuth === true ||
    (route.meta.restoreCommercialSession === true &&
      route.meta.requiresAdminAuth !== true &&
      route.meta.requiresEducationAuth !== true)
  );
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

const installedRoutes =
  import.meta.env.VITE_EDUCATION_ENABLED === '1'
    ? (await import('@/modules/education/routes')).educationRoutes
    : [];

export function createAppRouter(
  history: RouterHistory = createWebHistory(import.meta.env.BASE_URL),
  moduleRoutes: readonly RouteRecordRaw[] = installedRoutes,
) {
  const contentPositions = new Map<number, number>();
  let activeHistoryPosition: number | null = null;

  const router = createRouter({
    history,
    scrollBehavior(to, from, savedPosition) {
      if (usesAppScroll(to)) {
        const position = history.state.position;
        const restored =
          savedPosition && typeof position === 'number'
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
      ...moduleRoutes.filter((record) => !record.meta?.workspaceShell),
      {
        path: '/platform',
        component: PublicLayout,
        props: { framed: false },
        children: [
          {
            path: '',
            name: 'platform',
            component: () => import('@/modules/commercial/catalog/PlatformView.vue'),
          },
        ],
      },
      {
        path: '/login',
        component: PublicLayout,
        meta: { restoreCommercialSession: true },
        children: [{ path: '', name: 'login', component: LoginView }],
      },
      {
        path: '/admin/login',
        component: PublicLayout,
        children: [
          {
            path: '',
            name: 'admin-login',
            component: LoginView,
          },
        ],
      },
      {
        path: '/',
        component: () => import('@/app/layouts/AppLayout.vue'),
        meta: { workspaceShell: true, restoreCommercialSession: true },
        children: [
          ...moduleRoutes.filter((record) => record.meta?.workspaceShell),
          {
            path: '/operator',
            component: () => import('@/modules/commercial/operator/OperatorLayout.vue'),
            meta: { restoreCommercialSession: false, interfaceScope: 'operator' },
            children: [
              interfaceRoutes('operator'),
              {
                path: '',
                name: 'operator-console',
                props: (route) => ({
                  requestCompensations: route.query.registry === 'compensations',
                }),
                component: () => import('@/modules/commercial/operator/OperatorConsole.vue'),
              },
              {
                path: 'catalog',
                name: 'operator-catalog',
                component: () => import('@/modules/commercial/operator/OperatorCatalogView.vue'),
              },
              {
                path: 'payments',
                name: 'operator-payments',
                component: () => import('@/modules/commercial/operator/OperatorPaymentsView.vue'),
              },
              {
                path: 'analytics',
                name: 'operator-analytics',
                component: () => import('@/modules/commercial/operator/OperatorAnalyticsView.vue'),
              },
            ],
          },
          {
            path: '/admin',
            component: () => import('@/modules/admin/AdminLayout.vue'),
            meta: { requiresAdminAuth: true, interfaceScope: 'admin' },
            children: [
              interfaceRoutes('admin'),
              {
                path: '',
                name: 'admin-dashboard',
                component: () => import('@/modules/admin/AdminDashboardView.vue'),
              },
              // Common tools share the human session guard with protected account pages.
              {
                path: '/workspace',
                name: 'workspace',
                component: () => import('@/modules/workspace/WorkspaceDashboardView.vue'),
                meta: { primaryNavigation: 'workspace', workspaceTool: true },
              },
              {
                path: '/modules',
                name: 'workspace-modules',
                component: () => import('@/modules/workspace/WorkspaceModulesView.vue'),
                meta: { primaryNavigation: 'workspace-modules' },
              },
              {
                path: '/search',
                name: 'search',
                component: () => import('@/modules/workspace/GlobalSearchView.vue'),
                meta: { primaryNavigation: 'search', workspaceTool: true },
              },
              {
                path: '/trash',
                name: 'trash',
                component: () => import('@/modules/workspace/TrashView.vue'),
                meta: { primaryNavigation: 'trash', workspaceTool: true },
              },
              {
                path: '/drive',
                name: 'drive',
                component: () => import('@/modules/storage/CloudDriveView.vue'),
                meta: { primaryNavigation: 'drive', workspaceTool: true },
              },
              {
                path: '/chat',
                name: 'universal-chat',
                component: () => import('@/modules/chat/UniversalChatPage.vue'),
                meta: { hideMobileBottomNavigation: true, workspaceTool: true },
              },
              {
                path: '/chat/:id',
                name: 'universal-chat-room',
                component: () => import('@/modules/chat/UniversalChatPage.vue'),
                meta: {
                  hideMobileBottomNavigation: true,
                  primaryNavigation: 'universal-chat',
                  workspaceTool: true,
                },
              },
              {
                path: '/notifications-center',
                name: 'universal-notifications',
                meta: { workspaceTool: true },
                component: () => import('@/modules/notifications/UniversalNotificationsPage.vue'),
              },
              {
                path: '/activities',
                name: 'universal-activities',
                meta: { workspaceTool: true },
                component: () => import('@/modules/activity/ActivityCatalogView.vue'),
              },
              {
                path: '/activities/modules',
                name: 'activity-modules',
                component: () => import('@/modules/activity/ActivityModulesView.vue'),
                meta: { workspaceTool: true, primaryNavigation: 'universal-activities' },
              },
              {
                path: '/activities/mafia',
                name: 'activity-mafia',
                component: () => import('@/modules/activity/mafia/MafiaLobbyView.vue'),
                meta: { workspaceTool: true, primaryNavigation: 'universal-activities' },
              },
              {
                path: '/activities/mafia/:gameId',
                name: 'activity-mafia-game',
                component: () => import('@/modules/activity/mafia/MafiaGameView.vue'),
                props: true,
                meta: {
                  hideMobileBottomNavigation: true,
                  workspaceTool: true,
                  primaryNavigation: 'universal-activities',
                },
              },
              {
                path: '/activities/studio',
                name: 'universal-activity-studio',
                component: () => import('@/modules/activity/ActivityStudioView.vue'),
                meta: {
                  hideMobileBottomNavigation: true,
                  primaryNavigation: 'universal-activities',
                  workspaceTool: true,
                },
              },
              {
                path: '/activities/studio/:activityId',
                name: 'universal-activity-studio-edit',
                component: () => import('@/modules/activity/ActivityStudioView.vue'),
                props: true,
                meta: {
                  hideMobileBottomNavigation: true,
                  primaryNavigation: 'universal-activities',
                  workspaceTool: true,
                },
              },
              {
                path: '/activities/:activityId/run',
                name: 'universal-activity-run',
                component: () => import('@/modules/activity/ActivityRunnerView.vue'),
                props: true,
                meta: {
                  hideMobileBottomNavigation: true,
                  primaryNavigation: 'universal-activities',
                  workspaceTool: true,
                },
              },
              {
                path: '/activities/attempts/:attemptId',
                name: 'universal-activity-attempt',
                component: () => import('@/modules/activity/ActivityRunnerView.vue'),
                props: true,
                meta: {
                  hideMobileBottomNavigation: true,
                  primaryNavigation: 'universal-activities',
                  workspaceTool: true,
                },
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
                meta: { primaryNavigation: 'admin-profile' },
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
                meta: { primaryNavigation: 'admin-security' },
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
                redirect: { name: 'operator-console', query: { registry: 'compensations' } },
              },
            ],
          },
          ...(import.meta.env.DEV || import.meta.env.MODE === 'test'
            ? [
                {
                  path: '__dev/components',
                  name: 'dev-components',
                  component: ComponentsSettingsView,
                },
              ]
            : []),
          { path: '', name: 'catalog', component: CatalogView },
          {
            path: 'legal/:id?/:document?',
            name: 'legal',
            component: () => import('@/modules/commercial/legal/LegalView.vue'),
            meta: { primaryNavigation: 'catalog' },
          },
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
            path: 'payments/return',
            name: 'payment-return',
            component: PaymentReturnView,
            meta: { requiresAuth: true, primaryNavigation: 'cabinet' },
          },
          interfaceRoutes(undefined, [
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
          ]),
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
      ...[
        { path: '/activate', name: 'core-activation', kind: 'activation' },
        { path: '/password-reset', name: 'core-password-reset', kind: 'password' },
        { path: '/mfa-recovery', name: 'core-mfa-recovery', kind: 'mfa' },
      ].map(({ path, name, kind }) => ({
        path,
        component: PublicLayout,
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
        component: PublicLayout,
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
        component: PublicLayout,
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
        component: PublicLayout,
        children: [
          {
            path: '',
            name: 'register',
            component: EmailRequestView,
            props: { purpose: 'registration' },
          },
        ],
      },
      {
        path: '/verify-email',
        component: PublicLayout,
        children: [
          {
            path: '',
            name: 'verify-email',
            component: PasswordLinkView,
            props: { purpose: 'verification' },
          },
        ],
      },
      {
        path: '/resend-verification',
        component: PublicLayout,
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
        component: PublicLayout,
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
        component: PublicLayout,
        children: [
          {
            path: '',
            name: 'password-reset-confirm',
            component: PasswordLinkView,
            props: { purpose: 'password' },
          },
        ],
      },
      {
        path: '/mfa',
        component: PublicLayout,
        children: [{ path: '', name: 'mfa', component: MfaChallengeView }],
      },
      {
        path: '/invitation',
        component: PublicLayout,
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
    const session = usePlatformSession();
    if (
      from.meta.interfaceScope === 'operator' &&
      !session.hasOperatorAccess &&
      to.meta.interfaceSection &&
      !to.meta.interfaceScope
    ) {
      return {
        name: interfaceRouteName(
          from.meta.interfaceScope,
          to.meta.interfaceSection as InterfaceSection,
        ),
        query: to.query,
        hash: to.hash,
      };
    }
    const adminAuth = useAdminAuthStore();
    const auth = useAuthStore();
    const requiresCore =
      to.meta.requiresEducationAuth === true || to.meta.requiresAdminAuth === true;
    const commonTool = to.meta.requiresAdminAuth === true && !to.path.startsWith('/admin');
    const login = to.name === 'login' || to.name === 'admin-login' || to.name === 'education-login';
    const personal = usesCommercialSession(to);
    const operator = to.meta.interfaceScope === 'operator';
    if (
      requiresCore ||
      to.meta.restoreCoreSession === true ||
      login ||
      personal ||
      (operator && hasPlatformSessionHint())
    ) {
      await session.restore(personal || commonTool);
    }
    if (requiresCore && !adminAuth.isAuthenticated) {
      if (session.workspaceUnavailable || (commonTool && session.workspaceRestoreUnavailable))
        return true;
      const name =
        commonTool && !session.hasChallenge && !adminAuth.restoreUnavailable
          ? 'login'
          : to.meta.requiresEducationAuth
            ? 'education-login'
            : 'admin-login';
      return { name, query: { redirect: to.fullPath } };
    }
    if (
      to.meta.workspaceShell &&
      (!to.meta.requiresEducationAuth || linkedOrganization(to) !== undefined) &&
      (!operator || session.hasOperatorAccess) &&
      adminAuth.isAuthenticated &&
      !session.restoreBlocked
    ) {
      // Synchronize the menu before the first page. Subsequent visits reuse the same
      // request and organization until the session or the selection changes.
      await useOperationsCenter()
        .ensureOrganization()
        .catch(() => undefined);
    }
    if (to.name === 'admin-login' && adminAuth.isAuthenticated) {
      return safeCoreAdminRedirect(to.query.redirect, router);
    }
    if (to.meta.requiresAuth === true && !session.hasPersonalAccount && !auth.restoreUnavailable) {
      if (adminAuth.isAuthenticated) return { name: 'workspace' };
      return { name: 'login', query: { redirect: to.fullPath } };
    }
    if (to.name === 'login' && auth.isAuthenticated) {
      return platformRedirect(to.query.redirect, router) ?? { name: 'cabinet' };
    }
    if (to.name === 'login' && adminAuth.isAuthenticated) return { name: 'workspace' };
    if (to.name === 'mfa' && auth.status !== 'mfa_required') {
      return { name: 'login' };
    }
    return true;
  });

  router.afterEach((to, from, failure) => {
    if (failure) return;
    const requested = linkedOrganization(to);
    if (requested) {
      const operations = useOperationsCenter();
      if (operations.organizations.some((org) => org.id === requested))
        operations.setOrganizationId(requested);
    }
    const position = history.state.position;
    activeHistoryPosition = typeof position === 'number' ? position : null;
    if (to.path === from.path || to.hash) return;
    const previousFocus = typeof document === 'undefined' ? null : document.activeElement;
    void nextTick(() => {
      const focusMain = (): void => {
        if (typeof document === 'undefined' || router.currentRoute.value !== to) return;
        const active = document.activeElement;
        // A user or the destination form may have moved focus before this frame.
        if (active !== previousFocus && active && active !== document.body) return;
        if (
          active instanceof HTMLElement &&
          active !== document.body &&
          active.closest(
            '[role="dialog"], [role="menu"], [role="listbox"], [autofocus], [data-route-focus-preserve]',
          )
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
