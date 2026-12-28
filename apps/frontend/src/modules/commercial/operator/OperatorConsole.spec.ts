import { createPinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { describe, expect, it, vi } from 'vitest';
import { initialData, serialize } from '@/modules/admin/workbench/form';
import messages from '@/shared/i18n/messages/en';
import { formatDateTime } from '@/shared/formatting/date';
import { operatorEn } from '@/shared/i18n/operator';
import OperatorConsole from './OperatorConsole.vue';
import { operatorOperations } from './operations';

const { get } = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('./session', async () => {
  const { ref } = await import('vue');
  return {
    operatorHttp: { get },
    operatorIdentity: ref({
      user: { id: 'operator', email: 'operator@example.test' },
      privacy: true,
      finance: true,
    }),
    operatorEpoch: ref(1),
    operatorChallenge: ref(''),
  };
});

function mountConsole(requestCompensations = false) {
  return mount(OperatorConsole, {
    props: { requestCompensations },
    global: {
      plugins: [
        createPinia(),
        createI18n({
          legacy: false,
          locale: 'en',
          messages: { en: { ...messages, operator: operatorEn } },
        }),
      ],
      stubs: { OperatorSecurity: true, OperationDialog: true, Teleport: true },
    },
  });
}

describe('Commercial registers', () => {
  it.each(['2026-12-28T13:45:00.000000Z', null, undefined, 'invalid'])(
    'shows only past complete marker searches in manual refund details (%s)',
    async (checkedAt) => {
      const row = { id: 'manual', status: 'manual_review', marker_not_found_at: checkedAt };
      get.mockImplementation(async (path: string) =>
        path === '/me/interface-preferences' ? { preferences: {} } : { items: [row], total: 1 },
      );
      const wrapper = mountConsole();
      try {
        await flushPromises();
        await wrapper.get('[data-tab-value="refundRequests"]').trigger('click');
        await flushPromises();
        const table = wrapper.getComponent({ name: 'AppDataTable' });
        table.vm.$emit('row-command', { id: 'details' }, row);
        await flushPromises();
        if (checkedAt && checkedAt !== 'invalid') {
          expect(wrapper.text()).toContain(formatDateTime(checkedAt, 'en'));
          expect(wrapper.text()).toContain('The refund may still exist.');
        } else {
          expect(wrapper.text()).toContain(
            'A complete search for the request marker is unconfirmed.',
          );
        }
        expect(wrapper.text()).not.toContain('marker_not_found_at');
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('separates review queues from privacy actions and binds decisions to the selected row', async () => {
    const { operatorIdentity } = await import('./session');
    operatorIdentity.value!.privacy = false;
    const row = {
      id: 'review',
      status: 'requested',
      account_name: 'Account A',
      amount_minor: 1000,
      currency: 'RUB',
    };
    get.mockImplementation(async (path: string) =>
      path === '/me/interface-preferences'
        ? { preferences: {} }
        : {
            items: [
              { ...row, status: path.endsWith('reconciliations') ? 'manual_review' : 'requested' },
            ],
            total: 1,
          },
    );
    const wrapper = mountConsole();
    try {
      await flushPromises();
      for (const [tab, path, status, actions] of [
        ['refundRequests', 'refund-requests', 'requested', ['approveRefund', 'rejectRefund']],
        ['refundRequests', 'refund-requests', 'manual_review', ['reconcileRefund']],
        [
          'paymentReconciliations',
          'payment-reconciliations',
          'manual_review',
          ['reconcilePayment', 'closeMissingPayment'],
        ],
      ] as const) {
        await wrapper.get('[data-tab-value="' + tab + '"]').trigger('click');
        await flushPromises();
        expect(get.mock.calls.some(([url]) => url === '/operator/' + path)).toBe(true);
        expect(wrapper.text()).toContain(row.account_name);
        expect(wrapper.text()).not.toContain(operatorEn.detect);
        const table = wrapper.getComponent({ name: 'AppDataTable' });
        const menu = table.props('rowMenu') as (item: Record<string, unknown>) => { id: string }[];
        expect(menu({ ...row, status }).map((item) => item.id)).toEqual(['details', ...actions]);
        if (tab === 'refundRequests' && status === 'manual_review') {
          const eligible = { ...row, status, can_close_missing: true };
          expect(menu(eligible).map((item) => item.id)).toEqual([
            'details',
            'reconcileRefund',
            'closeMissingRefund',
          ]);
          expect(menu({ ...eligible, can_close_missing: 'true' }).map((item) => item.id)).toEqual([
            'details',
            'reconcileRefund',
          ]);
          expect(
            operatorOperations.find((entry) => entry.key === 'commercial.closeMissingRefund'),
          ).toMatchObject({
            permission: 'finance',
            method: 'POST',
            danger: true,
            path: '/finance/refund-requests/{id}/close-missing',
            fields: [],
          });
        }
        for (const action of actions) {
          const op = operatorOperations.find((entry) => entry.key === 'commercial.' + action)!;
          expect(op).toMatchObject({ permission: 'finance', method: 'POST', danger: true });
          expect(op.path).toContain('/finance/' + path + '/{id}/');
          expect(op.fields.map((f) => f.name)).toEqual(
            action === 'reconcilePayment'
              ? ['providerPaymentId']
              : action === 'reconcileRefund'
                ? ['providerRefundId']
                : action === 'rejectRefund'
                  ? ['customerReason']
                  : [],
          );
          if (action === 'rejectRefund') {
            const values = initialData(op.fields, { customerReason: 'private-review-note' });
            expect(values.customerReason).toBe('');
            for (const customerReason of ['', ' ', 'x'.repeat(501)]) {
              expect(() => serialize(op.fields, { customerReason })).toThrow();
            }
            expect(
              serialize(op.fields, { customerReason: ' Public reason ', comment: 'private' }),
            ).toEqual({ customerReason: 'Public reason' });
          }
        }
      }
      expect(get.mock.calls.some(([url]) => url.startsWith('/operator/privacy/'))).toBe(false);
    } finally {
      wrapper.unmount();
      operatorIdentity.value!.privacy = true;
      get.mockReset();
    }
  });

  it.each(['late', 'compensation'] as const)(
    'confirms the right financial action and shows its effect for %s refunds',
    async (kind) => {
      const late = kind === 'late';
      const row = {
        id: 'refund-id',
        status: 'manual_review',
        account_name: 'Synthetic account',
        amount_minor: 1200,
        currency: 'RUB',
        payment_id: 'payment-id',
        marker_not_found_at: '2026-12-27T13:45:00Z',
        plan_change_id: late ? undefined : 'change-id',
        late_provider_conflict: late,
        can_resolve_late: late,
        can_close_missing: !late,
      };
      get.mockImplementation(async (path: string) =>
        path === '/me/interface-preferences' ? { preferences: {} } : { items: [row], total: 1 },
      );
      const wrapper = mountConsole();
      try {
        await flushPromises();
        await wrapper.get('[data-tab-value="refundRequests"]').trigger('click');
        await flushPromises();
        const table = wrapper.getComponent({ name: 'AppDataTable' });
        const menu = table.props('rowMenu') as (
          item: Record<string, unknown>,
        ) => { id: string; label: string; danger?: boolean }[];
        const id = late ? 'resolveLateRefund' : 'closeMissingRefund';
        const title = late
          ? 'Record verified late refund'
          : 'Close missing compensation and keep amount due';
        const consequence = late
          ? 'No additional payment will be sent.'
          : 'The amount remains due until the external settlement is confirmed.';
        expect(menu(row).map((item) => item.id)).toEqual(
          late ? ['details', id] : ['details', 'reconcileRefund', id],
        );
        expect(menu(row).find((item) => item.id === id)).toMatchObject({
          label: title,
          danger: true,
        });
        if (late) {
          expect(wrapper.text()).toContain('Late refund reported');
          for (const can_resolve_late of [undefined, false, 'true', 1]) {
            const denied = { ...row, can_resolve_late, can_close_missing: true };
            expect(menu(denied).map((item) => item.id)).toEqual(['details']);
            table.vm.$emit('row-command', { id }, denied);
            await flushPromises();
            expect(wrapper.getComponent({ name: 'OperationDialog' }).props('modelValue')).toBe(
              false,
            );
          }
        }
        table.vm.$emit('row-command', { id: 'details' }, row);
        await flushPromises();
        expect(wrapper.text()).toContain(consequence);
        expect(wrapper.text()).not.toContain('can_resolve_late');
        expect(wrapper.text()).not.toContain('late_provider_conflict');
        if (late) expect(wrapper.text()).not.toContain('The refund may still exist.');
        table.vm.$emit('row-command', { id }, row);
        await flushPromises();
        const dialog = wrapper.getComponent({ name: 'OperationDialog' });
        expect(dialog.props('modelValue')).toBe(true);
        expect(dialog.props('row').label).toContain(consequence);
        expect(dialog.props('operation')).toMatchObject({
          key: 'commercial.' + id,
          label: late ? 'operator.resolveLateRefund' : 'operator.closeMissingCompensation',
          permission: 'finance',
          method: 'POST',
          danger: true,
          path: '/finance/refund-requests/{id}/' + (late ? 'resolve-late' : 'close-missing'),
          fields: [],
        });
      } finally {
        wrapper.unmount();
        get.mockReset();
      }
    },
  );

  it.each([true, false])(
    'opens the compensation registry only with finance access (%s)',
    async (finance) => {
      const { operatorIdentity } = await import('./session');
      operatorIdentity.value!.finance = finance;
      get.mockReset();
      get.mockImplementation((path: string) =>
        Promise.resolve(
          path === '/me/interface-preferences' ? { preferences: {} } : { items: [], total: 0 },
        ),
      );
      const wrapper = mountConsole(true);
      try {
        await flushPromises();
        expect(get.mock.calls.some(([path]) => path === '/operator/compensations')).toBe(finance);
        expect(get.mock.calls.some(([path]) => path.startsWith('/operator/privacy/'))).toBe(false);
        if (finance) expect(wrapper.text()).toContain(operatorEn.registryEmpty.compensations.title);
        else expect(wrapper.text()).toContain(messages.common.accessDeniedTitle);
      } finally {
        wrapper.unmount();
        operatorIdentity.value!.finance = true;
      }
    },
  );

  it('keeps refresh mounted and separates empty, failed and superseded tab loads', async () => {
    let finishIncidents: (value: unknown) => void = () => undefined;
    get.mockImplementation((path: string) => {
      if (path === '/me/interface-preferences') return Promise.resolve({ preferences: {} });
      if (path === '/operator/privacy/incidents') {
        return new Promise((resolve) => {
          finishIncidents = resolve;
        });
      }
      if (path === '/operator/compensations') return Promise.reject(new Error('offline'));
      return Promise.resolve({ items: [], total: 0 });
    });
    const wrapper = mountConsole();
    const refresh = () => wrapper.get('button[aria-label="Refresh"]');
    const currentPanel = () => wrapper.get('[role="tabpanel"]:not([hidden])');
    try {
      await flushPromises();
      expect(currentPanel().text()).toContain(operatorEn.registryEmpty.requests.title);
      const refreshElement = refresh().element;
      await wrapper.get('[data-tab-value="incidents"]').trigger('click');
      expect(currentPanel().get('[role="status"]').attributes('aria-label')).toBe('Loading…');
      const started = get.mock.calls.find(([path]) => path === '/operator/privacy/incidents');
      await wrapper.get('[data-tab-value="compensations"]').trigger('click');
      await flushPromises();
      expect(started?.[1].signal.aborted).toBe(true);
      expect(refresh().element).toBe(refreshElement);
      finishIncidents({ items: [{ id: 'stale' }], total: 1 });
      await flushPromises();
      expect(currentPanel().find('[role="alert"]').exists()).toBe(true);
      expect(currentPanel().text()).not.toContain(operatorEn.registryEmpty.compensations.title);
      expect(wrapper.find('[data-row-key="stale"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
      get.mockReset();
    }
  });
});
