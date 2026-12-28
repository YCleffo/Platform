import { beforeEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { commercialAuth } from '@/core/api';
import { beginSession, endSession } from '@/core/auth/session';
import { nextTick } from 'vue';
import { i18n } from '@/shared/i18n';
import SecuritySettingsView from './SecuritySettingsView.vue';
import type { ControlSession } from '@/shared/types';
import { ApiError } from '@/shared/api/errors';

vi.mock('@/core/api', () => ({
  commercialAuth: {
    passkeys: vi.fn(),
    mfaStatus: vi.fn(),
    sessions: vi.fn(),
    beginTotpSetup: vi.fn(),
    confirmTotpSetup: vi.fn(),
    reauthenticate: vi.fn(),
    changePassword: vi.fn(),
    regenerateRecoveryCodes: vi.fn(),
    disableMfa: vi.fn(),
    revokeSession: vi.fn(),
    revokeOtherSessions: vi.fn(),
  },
  commercialAccount: {
    me: vi.fn(),
    listAccounts: vi.fn(),
    getAccount: vi.fn(),
    listMemberships: vi.fn(),
    createAccount: vi.fn(),
    changeMembershipRole: vi.fn(),
    removeMembership: vi.fn(),
  },
  commercialCatalog: { listPlans: vi.fn() },
}));

const session: ControlSession = {
  id: '018f0000-0000-7000-8000-000000000001',
  issued_at: '2026-10-30T15:00:00Z',
  last_used_at: '2026-10-30T15:05:00Z',
  expires_at: '2026-11-29T15:00:00Z',
  revoked_at: null,
  revoke_reason: null,
  user_agent: 'test',
  authentication_method: 'password_totp',
  primary_authenticated_at: '2026-10-30T15:00:00Z',
  mfa_authenticated_at: '2026-10-30T15:00:00Z',
  current: true,
};

async function mountSecuritySettings(billingAccount?: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/security', name: 'security', component: SecuritySettingsView },
      {
        path: '/forgot-password',
        name: 'password-reset-request',
        component: { template: '<div />' },
      },
      {
        path: '/accounts/:accountId/billing',
        name: 'account-billing',
        component: { template: '<div />' },
      },
    ],
  });
  await router.push({ name: 'security', query: { billingAccount } });
  const wrapper = mount(SecuritySettingsView, {
    attachTo: document.body,
    global: { plugins: [i18n, createPinia(), router] },
  });
  return { wrapper, router };
}

describe('SecuritySettingsView', () => {
  beforeEach(() => {
    vi.resetAllMocks();
    vi.mocked(commercialAuth.passkeys).mockResolvedValue([]);
    vi.mocked(commercialAuth.mfaStatus).mockResolvedValue({
      enabled: false,
      factor_id: null,
      recovery_codes_remaining: 0,
    });
    vi.mocked(commercialAuth.sessions).mockResolvedValue({ items: [] });
  });

  it('renders real MFA status and the current session', async () => {
    vi.mocked(commercialAuth.mfaStatus).mockResolvedValue({
      enabled: true,
      factor_id: '018f0000-0000-7000-8000-000000000002',
      recovery_codes_remaining: 7,
    });
    vi.mocked(commercialAuth.sessions).mockResolvedValue({ items: [session] });

    const { wrapper } = await mountSecuritySettings();
    try {
      await vi.waitFor(() => expect(wrapper.text()).toContain('Enabled'));
      expect(wrapper.text()).toContain('7 recovery codes remaining');
      expect(wrapper.text()).toContain('Password + authenticator');
      expect(wrapper.text()).toContain('This device');
      expect(wrapper.find('[data-testid="security-session-list"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('shows the connect action when MFA is disabled', async () => {
    const { wrapper } = await mountSecuritySettings();
    try {
      await vi.waitFor(() => expect(wrapper.text()).toContain('Not enabled'));
      expect(wrapper.text()).toContain('Connect authenticator');
      expect(wrapper.text()).toContain('Session details are unavailable.');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the shared password steps and resumes the same credentials only after recent authentication', async () => {
    vi.mocked(commercialAuth.mfaStatus).mockResolvedValue({
      enabled: true,
      factor_id: 'fixture-factor',
      recovery_codes_remaining: 2,
    });
    vi.mocked(commercialAuth.changePassword)
      .mockRejectedValueOnce(
        new ApiError(403, 'recent_authentication_required', 'Confirm identity'),
      )
      .mockResolvedValueOnce({ status: 'password_changed' });
    vi.mocked(commercialAuth.reauthenticate).mockResolvedValue(undefined);
    const { wrapper } = await mountSecuritySettings();
    try {
      await flushPromises();
      await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Change password')!
        .trigger('click');
      await flushPromises();
      const passwordDialog = new DOMWrapper(
        document.querySelector<HTMLElement>('#password-step-current')!.closest('[role="dialog"]')!,
      );
      await passwordDialog.get('#password-step-current').setValue('Fixture-old-password');
      await passwordDialog.get('form').trigger('submit');
      await passwordDialog.get('#password-step-new').setValue('я'.repeat(2049));
      await passwordDialog.get('form').trigger('submit');
      expect(passwordDialog.find('#password-step-confirm').exists()).toBe(false);
      expect(passwordDialog.text()).toContain('The password is too long.');
      await passwordDialog.get('#password-step-new').setValue('🦔'.repeat(11));
      await passwordDialog.get('form').trigger('submit');
      expect(passwordDialog.find('#password-step-confirm').exists()).toBe(false);
      expect(passwordDialog.text()).toContain('The password must be at least 12 characters.');
      await passwordDialog.get('#password-step-new').setValue('Fixture-new-password');
      await passwordDialog.get('form').trigger('submit');
      await passwordDialog.get('#password-step-confirm').setValue('mismatch');
      await passwordDialog.get('form').trigger('submit');
      expect(commercialAuth.changePassword).not.toHaveBeenCalled();
      await passwordDialog.get('#password-step-confirm').setValue('Fixture-new-password');
      await passwordDialog.get('form').trigger('submit');
      await flushPromises();
      expect(commercialAuth.changePassword).toHaveBeenCalledTimes(1);
      const reauthDialog = new DOMWrapper(
        document.querySelector<HTMLElement>('#reauth-password')!.closest('[role="dialog"]')!,
      );
      await reauthDialog.get('#reauth-password').setValue('Fixture-old-password');
      await reauthDialog.get('#reauth-code').setValue('123456');
      await reauthDialog.get('form').trigger('submit');
      await flushPromises();
      expect(commercialAuth.reauthenticate).toHaveBeenCalledExactlyOnceWith({
        password: 'Fixture-old-password',
        code: '123456',
        recoveryCode: undefined,
      });
      expect(commercialAuth.changePassword).toHaveBeenCalledTimes(2);
      expect(commercialAuth.changePassword).toHaveBeenNthCalledWith(
        2,
        'Fixture-old-password',
        'Fixture-new-password',
      );
      expect(document.querySelector('#password-step-confirm')).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('renders a fresh session with nullable last use and user agent', async () => {
    vi.mocked(commercialAuth.sessions).mockResolvedValue({
      items: [
        { ...session, authentication_method: 'password', last_used_at: null, user_agent: null },
      ],
    });
    const { wrapper } = await mountSecuritySettings();
    try {
      await vi.waitFor(() =>
        expect(wrapper.find('[data-testid="security-session-list"]').exists()).toBe(true),
      );
      expect(wrapper.text()).toContain('Unknown device');
      expect(wrapper.find('#commercial-sessions [role="alert"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('links back to billing only for a valid billing account route query', async () => {
    const accountId = '018f0000-0000-7000-8000-000000000014';
    const { wrapper, router } = await mountSecuritySettings(accountId);
    const billingHref = `/accounts/${accountId}/billing`;
    try {
      expect(wrapper.get(`a[href="${billingHref}"]`).text()).toBe('Return to billing');
      await router.push({ name: 'security', query: { billingAccount: 'not-an-account-id' } });
      expect(wrapper.find(`a[href="${billingHref}"]`).exists()).toBe(false);
      expect(wrapper.text()).not.toContain('Return to billing');
    } finally {
      wrapper.unmount();
    }
  });

  it('clears the previous sessions and discards a pending confirmation on account change', async () => {
    beginSession('first-user');
    vi.mocked(commercialAuth.mfaStatus).mockResolvedValue({
      enabled: true,
      factor_id: '018f0000-0000-7000-8000-000000000002',
      recovery_codes_remaining: 7,
    });
    vi.mocked(commercialAuth.sessions).mockResolvedValue({ items: [session] });
    const { wrapper } = await mountSecuritySettings();
    try {
      await vi.waitFor(() => expect(wrapper.text()).toContain('7 recovery codes remaining'));
      const button = wrapper.findAll('button').find((button) => button.text() === 'Disable MFA');
      expect(button).toBeDefined();
      await button?.trigger('click');
      expect(document.body.querySelector('[role="dialog"]')).not.toBeNull();

      beginSession('next-user');
      await nextTick();

      expect(wrapper.text()).not.toContain('7 recovery codes remaining');
      expect(wrapper.text()).not.toContain('This device');
      expect(document.body.querySelector('[role="dialog"]:not([aria-hidden="true"])')).toBeNull();
      expect(commercialAuth.disableMfa).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
      endSession();
    }
  });

  it('drops a stale security read failure after a session change', async () => {
    beginSession('first-user');
    let rejectStatus!: (failure: Error) => void;
    vi.mocked(commercialAuth.mfaStatus).mockImplementationOnce(
      () =>
        new Promise((_resolve, reject) => {
          rejectStatus = reject;
        }),
    );
    const { wrapper } = await mountSecuritySettings();
    try {
      const signal = vi.mocked(commercialAuth.mfaStatus).mock.lastCall?.[0];
      endSession();
      expect(signal?.aborted).toBe(true);
      rejectStatus(new Error('obsolete security failure'));
      await nextTick();

      expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
