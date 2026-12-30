import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from './index';
import { educationRoutes } from '@/modules/education/routes';
import PublicLayout from '@/app/layouts/PublicLayout.vue';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { beginSession, endSession } from '@/core/auth/session';
import { commercialAccount, commercialAuth } from '@/core/api';
import { usePlatformSession, platformSessionHint } from '@/core/auth/platformSession';
import { platformRedirect } from './redirect';
import { ApiError } from '@/shared/api/errors';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';

const accountId = '018f0000-0000-7000-8000-000000000001';

describe('router account guard', () => {
  beforeEach(() => {
    localStorage.removeItem(platformSessionHint);
    setActivePinia(createPinia());
    endSession();
    vi.spyOn(commercialAccount, 'me')
      .mockReset()
      .mockRejectedValue(new ApiError(401, 'authentication_required', ''));
  });

  it('redirects unauthenticated account routes to login', async () => {
    const router = createAppRouter(createMemoryHistory());
    await router.push('/accounts/' + accountId);
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('login');
    expect(router.currentRoute.value.query.redirect).toBe('/accounts/' + accountId);
  });

  it('restores a payment return in the cabinet shell after signing in', async () => {
    const path = '/payments/return?paymentId=' + accountId;
    const router = createAppRouter(createMemoryHistory());
    await router.push(path);
    expect(router.currentRoute.value.name).toBe('login');
    expect(router.currentRoute.value.query.redirect).toBe(path);
    beginSession('commercial-user');
    useAuthStore().status = 'authenticated';
    const restored = createAppRouter(createMemoryHistory());
    await restored.push(router.currentRoute.value.fullPath);
    const route = restored.currentRoute.value;
    expect(route.name).toBe('payment-return');
    expect(route.fullPath).toBe(path);
    expect(route.meta.requiresAuth).toBe(true);
    expect(route.matched[0]).toBe(restored.resolve('/cabinet').matched[0]);
    expect(activeNavigationRoute(route)).toBe('cabinet');
  });

  it('focuses main on navigation unless the destination already received focus', async () => {
    const router = createAppRouter(createMemoryHistory());
    const main = document.createElement('main');
    main.tabIndex = -1;
    main.dataset.routeFocus = '';
    const button = document.createElement('button');
    main.append(button);
    document.body.append(main);
    const frames: FrameRequestCallback[] = [];
    const scheduled = vi
      .spyOn(window, 'requestAnimationFrame')
      .mockImplementation((fn) => frames.push(fn));
    try {
      await router.push('/operator');
      expect(frames.length).toBeGreaterThan(0);
      button.focus();
      frames.splice(0).forEach((frame) => frame(0));
      expect(document.activeElement).toBe(button);
      await router.push('/login');
      frames.splice(0).forEach((frame) => frame(1));
      expect(document.activeElement).toBe(main);
      const input = document.createElement('input');
      input.setAttribute('autofocus', '');
      main.append(input);
      input.focus();
      await router.push('/admin/login');
      frames.splice(0).forEach((frame) => frame(2));
      expect(document.activeElement).toBe(input);
    } finally {
      scheduled.mockRestore();
      main.remove();
    }
  });

  it('only probes the Commercial session for destinations that use it', async () => {
    const router = createAppRouter(createMemoryHistory(), educationRoutes);
    for (const path of ['/platform', '/admin/', '/admin/login', '/education/login', '/operator']) {
      await router.push(path);
    }
    expect(commercialAccount.me).not.toHaveBeenCalled();

    await router.push('/drive');
    expect(commercialAccount.me).toHaveBeenCalledOnce();
    expect(router.currentRoute.value.name).toBe('login');
    expect(router.currentRoute.value.query.redirect).toBe('/drive');
    await router.push('/plans');
    expect(commercialAccount.me).toHaveBeenCalledOnce();
    expect(router.currentRoute.value.name).toBe('plans');
  });

  it.each([true, false])(
    'keeps Core tools in the same workspace as /admin (Education %s)',
    (education) => {
      const router = createAppRouter(createMemoryHistory(), education ? educationRoutes : []);
      const shell = router.resolve('/admin').matched[0];
      expect(shell).toBeDefined();
      for (const path of [
        '/drive',
        '/workspace',
        '/modules',
        '/search?q=report',
        '/trash',
        '/chat',
        '/chat/example',
        '/notifications-center',
        '/activities',
        '/activities/studio',
        '/activities/studio/example',
        '/activities/example/run',
        '/activities/attempts/example',
      ]) {
        const route = router.resolve(path);
        expect(route.matched[0], path).toBe(shell);
        expect(route.meta.requiresAdminAuth, path).toBe(true);
        expect(route.meta.workspaceShell, path).toBe(true);
      }
      expect(router.resolve('/cabinet').matched[0]).toBe(shell);
      if (education) {
        for (const path of ['/today', '/student/home', '/parent/home']) {
          expect(router.resolve(path).matched[0]).toBe(shell);
        }
      }
      expect(router.resolve('/admin/login').matched[0]).not.toBe(shell);
      expect(router.resolve('/modules').meta.primaryNavigation).toBe('workspace-modules');
    },
  );

  it('keeps interface preferences in the originating shell and protects Core links', async () => {
    const router = createAppRouter(createMemoryHistory(), educationRoutes);
    for (const [source, base] of [
      ['/drive', '/admin'],
      ['/today', '/education'],
      ['/student/home', '/student'],
      ['/parent/home', '/parent'],
      ['/operator', '/operator'],
    ] as const) {
      for (const section of ['', '/appearance', '/shortcuts', '/navigation']) {
        const target = router.resolve(base + '/interface' + section);
        expect(target.matched[0]).toBe(router.resolve(source).matched[0]);
        expect(target.meta.interfaceSettings).toBe(true);
        expect(target.matched.at(-1)?.components?.default).toBeTypeOf('function');
      }
    }
    await router.push('/admin/interface/navigation');
    expect(router.currentRoute.value.name).toBe('admin-login');
    expect(router.currentRoute.value.query.redirect).toBe('/admin/interface/navigation');
    await router.push('/settings/appearance');
    expect(router.currentRoute.value.name).toBe('settings-appearance');
  });

  it('opens a direct account URL when authenticated', async () => {
    beginSession('commercial-user');
    const auth = useAuthStore();
    auth.status = 'authenticated';

    const router = createAppRouter(createMemoryHistory());
    await router.push('/accounts/' + accountId);
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('account-overview');
    expect(router.currentRoute.value.params.accountId).toBe(accountId);
  });

  it('keeps the component examples out of settings and protects personal destinations', async () => {
    const router = createAppRouter(createMemoryHistory());
    expect(router.hasRoute('settings-components')).toBe(false);
    expect(router.resolve('/__dev/components').name).toBe('dev-components');
    for (const path of ['/settings/security', '/settings/privacy']) {
      await router.push(path);
      expect(router.currentRoute.value.name).toBe('login');
      expect(router.currentRoute.value.query.redirect).toBe(path);
    }
  });

  it.each(['/chat', '/drive?folder=one', '/notifications-center'])(
    'keeps sign-in reachable for guests opening %s when Commercial is offline',
    async (path) => {
      vi.mocked(commercialAccount.me).mockRejectedValue(new ApiError(503, 'unavailable', ''));
      const router = createAppRouter(createMemoryHistory(), []);
      await router.push(path);
      expect(useAuthStore().restoreUnavailable).toBe(true);
      expect(usePlatformSession().workspaceRestoreUnavailable).toBe(false);
      expect(useAdminAuthStore().isAuthenticated).toBe(false);
      expect(router.currentRoute.value.name).toBe('login');
      expect(router.currentRoute.value.query.redirect).toBe(path);
      expect(commercialAccount.me).toHaveBeenCalledOnce();
    },
  );

  it('preserves the recovery screen for a previously signed-in browser during an outage', async () => {
    localStorage.setItem(platformSessionHint, '1');
    vi.mocked(commercialAccount.me).mockRejectedValue(new ApiError(503, 'unavailable', ''));
    const router = createAppRouter(createMemoryHistory(), []);
    await router.push('/chat');
    expect(router.currentRoute.value.fullPath).toBe('/chat');
    expect(useAdminAuthStore().isAuthenticated).toBe(false);
    expect(useAuthStore().restoreUnavailable).toBe(true);
    expect(usePlatformSession().workspaceRestoreUnavailable).toBe(true);
    expect(localStorage.getItem(platformSessionHint)).toBe('1');
  });

  it('uses a single verified session for the cabinet and common tools without prompting again', async () => {
    const core = useAdminAuthStore();
    const commercial = useAuthStore();
    const connect = vi.spyOn(core, 'loginWithWorkspace').mockImplementation(async (user, issue) => {
      expect(user).toBe('commercial-user');
      expect(issue).toBe(commercialAuth.issueWorkspaceLogin);
      core.identity = {
        account: { id: accountId, personId: accountId, platformUserId: user },
        roles: ['core.member'],
        permissions: ['chat.use', 'notifications.use', 'workspace.use'],
        locale: 'en-US',
        timezone: 'UTC',
        sessionId: 'core-session',
      };
      core.status = 'authenticated';
    });
    beginSession('commercial-user');
    commercial.status = 'authenticated';
    const router = createAppRouter(createMemoryHistory(), []);
    for (const path of [
      '/cabinet',
      '/drive',
      '/chat',
      '/notifications-center',
      '/workspace',
      '/search',
      '/trash',
      '/activities/attempts/example',
      '/settings',
      '/cabinet',
    ]) {
      await router.push(path);
      expect(router.currentRoute.value.fullPath).toBe(path);
      expect(usePlatformSession().linked).toBe(true);
    }
    expect(connect).toHaveBeenCalledOnce();
    expect(commercialAccount.me).not.toHaveBeenCalled();
  });

  it('requires a valid human session before opening a direct tool address', async () => {
    const commercial = useAuthStore();
    const router = createAppRouter(createMemoryHistory(), []);
    for (const path of [
      '/drive',
      '/workspace',
      '/search',
      '/trash',
      '/activities/attempts/example',
    ]) {
      await router.push(path);
      expect(router.currentRoute.value.name).toBe('login');
      expect(router.currentRoute.value.query.redirect).toBe(path);
    }

    endSession();
    commercial.status = 'anonymous';
    const core = useAdminAuthStore();
    core.status = 'authenticated';
    core.identity = {
      account: { id: accountId, personId: accountId },
      roles: [],
      permissions: [],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 'core-session',
    };
    for (const path of [
      '/drive',
      '/workspace',
      '/search',
      '/trash',
      '/activities/attempts/example',
    ]) {
      await router.push({ name: 'admin-login', query: { redirect: path } });
      expect(router.currentRoute.value.fullPath).toBe(path);
    }
    expect(commercial.isAuthenticated).toBe(false);
  });

  it('routes Developer credentials to Core Accounts in guest, Core and dual sessions', async () => {
    const router = createAppRouter(createMemoryHistory());
    const commercial = useAuthStore();
    await router.push('/settings/developer');
    expect(router.currentRoute.value.name).toBe('admin-login');
    expect(router.currentRoute.value.query.redirect).toBe('/admin/accounts');

    const core = useAdminAuthStore();
    core.status = 'authenticated';
    core.identity = {
      account: { id: accountId, personId: accountId },
      roles: [],
      permissions: ['core.accounts.read', 'core.service_credentials.read'],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 'core-session',
    };
    beginSession('different-user');
    commercial.status = 'authenticated';
    await router.push('/settings/developer');
    expect(router.currentRoute.value.name).toBe('admin-accounts');
    expect(commercial.isAuthenticated).toBe(true);
    await router.push('/cabinet');
    expect(router.currentRoute.value.name).toBe('workspace');
    expect(usePlatformSession().hasPersonalAccount).toBe(false);

    endSession();
    commercial.status = 'anonymous';
    await router.push('/settings/developer');
    expect(router.currentRoute.value.name).toBe('admin-accounts');
  });

  it('only accepts local, known product routes as sign-in targets', () => {
    const router = createAppRouter(createMemoryHistory());
    expect(platformRedirect('/drive?folder=one#files', router)).toBe('/drive?folder=one#files');
    for (const path of [
      '//example.org',
      '/\\example.org',
      '/login',
      '/operator',
      '/unknown',
      null,
    ]) {
      expect(platformRedirect(path, router)).toBeNull();
    }
  });

  it('exposes public plan comparison and detail routes', async () => {
    const router = createAppRouter(createMemoryHistory());

    await router.push('/plans');
    expect(router.currentRoute.value.name).toBe('plans');

    await router.push('/plans/start');
    expect(router.currentRoute.value.name).toBe('plan-detail');
    expect(router.currentRoute.value.params.code).toBe('start');

    await router.push('/operator/catalog');
    expect(router.currentRoute.value.name).toBe('operator-catalog');
  });

  it('keeps /cabinet and / routes working', async () => {
    beginSession('commercial-user');
    const auth = useAuthStore();
    auth.status = 'authenticated';

    const router = createAppRouter(createMemoryHistory());
    await router.push('/cabinet');
    expect(router.currentRoute.value.name).toBe('cabinet');

    await router.push('/');
    expect(router.currentRoute.value.name).toBe('catalog');
  });

  it('exposes account recovery routes and a catch-all page', async () => {
    const router = createAppRouter(createMemoryHistory());

    await router.push('/forgot-password');
    expect(router.currentRoute.value.name).toBe('password-reset-request');

    await router.push('/reset-password?token=synthetic');
    expect(router.currentRoute.value.name).toBe('password-reset-confirm');
    expect(router.currentRoute.value.query.token).toBe('synthetic');

    await router.push('/resend-verification');
    expect(router.currentRoute.value.name).toBe('resend-verification');

    await router.push('/does-not-exist');
    expect(router.currentRoute.value.name).toBe('not-found');
  });

  it.each([true, false])(
    'keeps all entry points under a shared header (Education %s)',
    (education) => {
      const router = createAppRouter(createMemoryHistory(), education ? educationRoutes : []);
      for (const entry of router.options.routes) {
        expect(
          entry.component === PublicLayout || entry.meta?.workspaceShell === true,
          entry.path,
        ).toBe(true);
      }
    },
  );

  it('keeps invitations in the auth frame and the protected role selector inside the workspace', async () => {
    const router = createAppRouter(createMemoryHistory(), educationRoutes);
    await router.push('/parent/activate');
    expect(router.currentRoute.value.name).toBe('education-parent-activate');
    expect(router.currentRoute.value.matched[0]?.components?.default).toBe(PublicLayout);
    for (const path of ['/education/contexts', '/education/student-activate']) {
      const target = router.resolve(path);
      if (path === '/education/contexts') {
        expect(target.matched[0]).toBe(router.resolve('/today').matched[0]);
        expect(target.meta.workspaceShell).toBe(true);
      } else {
        expect(target.matched[0]?.components?.default).toBe(PublicLayout);
      }
      expect(target.meta.requiresEducationAuth).toBe(true);
      await router.push(path);
      expect(router.currentRoute.value.name).toBe('education-login');
      expect(router.currentRoute.value.query.redirect).toBe(path);
    }
  });

  it('keeps Education absent by default and uses Core authentication when enabled', async () => {
    const disabled = createAppRouter(createMemoryHistory(), []);
    await disabled.push('/today');
    expect(disabled.currentRoute.value.name).toBe('not-found');
    const enabled = createAppRouter(createMemoryHistory(), educationRoutes);
    await enabled.push('/today');
    expect(enabled.currentRoute.value.name).toBe('education-login');
    expect(enabled.currentRoute.value.query.redirect).toBe('/today');
    await enabled.push('/');
    expect(enabled.currentRoute.value.name).toBe('catalog');
    const educationNames = enabled
      .getRoutes()
      .map((route) => route.name?.toString())
      .filter((name) => name?.startsWith('education-'));
    expect(educationNames).toEqual(
      expect.arrayContaining([
        'education-today',
        'education-student-home',
        'education-parent-home',
        'education-parent-activate',
        'education-contexts',
      ]),
    );
    expect(new Set(educationNames).size).toBe(educationNames.length);
  });

  it('lets an authenticated Core account reach invitation activation before it has Education roles', async () => {
    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: accountId, personId: accountId },
      roles: [],
      permissions: [],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 'synthetic-parent-session',
    };
    const router = createAppRouter(createMemoryHistory(), educationRoutes);
    await router.push('/education/login?redirect=/parent/activate');
    expect(router.currentRoute.value.name).toBe('education-parent-activate');
    await router.push('/education/login?redirect=/student/documents');
    expect(router.currentRoute.value.fullPath).toBe('/student/documents');
    await router.push('/education/login?redirect=//evil.example');
    expect(router.currentRoute.value.name).toBe('education-contexts');
  });

  it('resolves teacher and student deep links to their navigation sections', () => {
    const router = createAppRouter(createMemoryHistory(), educationRoutes);
    for (const path of ['/lessons/lesson', '/lessons/lesson/edit', '/lessons/lesson/materials']) {
      expect(router.resolve(path).meta.educationTab).toBe('calendar');
    }
    for (const [path, section] of [
      ['/student/diary/lesson', 'education-student-diary'],
      ['/student/homework/work', 'education-student-homework'],
      ['/student/typing/intro', 'education-student-activities'],
      ['/student/logic/intro', 'education-student-activities'],
      ['/student/schedule', 'education-student-schedule'],
    ] as const) {
      expect(activeNavigationRoute(router.resolve(path), 'studentNavigation')).toBe(section);
    }
    expect(
      router.resolve('/parent/notifications?child=child&organization=org').meta.parentSection,
    ).toBe('notifications');
  });
});
