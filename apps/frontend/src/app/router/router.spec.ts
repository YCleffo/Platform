import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from './index';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { beginSession, endSession } from '@/core/auth/session';
import { commercialAccount } from '@/core/api';
import { ApiError } from '@/shared/api/errors';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';

const accountId = '018f0000-0000-7000-8000-000000000001';

describe('router account guard', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    endSession();
    vi.spyOn(commercialAccount, 'me').mockReset().mockRejectedValue(new ApiError(401, 'authentication_required', ''));
  });

  it('redirects unauthenticated account routes to login', async () => {
    const router = createAppRouter(createMemoryHistory());
    await router.push('/accounts/' + accountId);
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('login');
    expect(router.currentRoute.value.query.redirect).toBe('/accounts/' + accountId);
  });

  it('only probes the Commercial session for destinations that use it', async () => {
    const router = createAppRouter(createMemoryHistory(), true);
    for (const path of ['/admin/', '/admin/login', '/drive', '/education/login', '/operator']) {
      await router.push(path);
    }
    expect(commercialAccount.me).not.toHaveBeenCalled();

    await router.push('/plans');
    expect(commercialAccount.me).toHaveBeenCalledOnce();
    expect(router.currentRoute.value.name).toBe('plans');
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

  it('requires the Core session for Drive and returns to the requested workspace page after login', async () => {
    beginSession('commercial-user');
    const commercial = useAuthStore();
    commercial.status = 'authenticated';
    const router = createAppRouter(createMemoryHistory(), false);
    for (const path of [
      '/drive',
      '/workspace',
      '/search',
      '/trash',
      '/activities/attempts/example',
    ]) {
      await router.push(path);
      expect(router.currentRoute.value.name).toBe('admin-login');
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
    beginSession('commercial-user');
    const commercial = useAuthStore();
    commercial.status = 'authenticated';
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
    await router.push('/settings/developer');
    expect(router.currentRoute.value.name).toBe('admin-accounts');
    expect(commercial.isAuthenticated).toBe(true);

    endSession();
    commercial.status = 'anonymous';
    await router.push('/settings/developer');
    expect(router.currentRoute.value.name).toBe('admin-accounts');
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

  it('keeps Education absent by default and uses Core authentication when enabled', async () => {
    const disabled = createAppRouter(createMemoryHistory(), false);
    await disabled.push('/today');
    expect(disabled.currentRoute.value.name).toBe('not-found');
    const enabled = createAppRouter(createMemoryHistory(), true);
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
    const router = createAppRouter(createMemoryHistory(), true);
    await router.push('/education/login?redirect=/parent/activate');
    expect(router.currentRoute.value.name).toBe('education-parent-activate');
    await router.push('/education/login?redirect=/student/documents');
    expect(router.currentRoute.value.fullPath).toBe('/student/documents');
    await router.push('/education/login?redirect=//evil.example');
    expect(router.currentRoute.value.name).toBe('education-contexts');
  });

  it('resolves teacher and student deep links to their navigation sections', () => {
    const router = createAppRouter(createMemoryHistory(), true);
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
