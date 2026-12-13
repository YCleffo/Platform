import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it, vi } from 'vitest';
import { commercialBilling } from '@/core/api';
import { i18n } from '@/shared/i18n';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import BillingRecipientsCard from './BillingRecipientsCard.vue';

const installation_id = '018f2892-aaaa-7aaa-8aaa-111111111111';
const organization_id = '018f2892-aaaa-7aaa-8aaa-222222222222';
const account_id = '018f2892-aaaa-7aaa-8aaa-333333333333';
const deployment = {
  installation_id,
  deployment_id: 'deployment',
  system_slug: null,
  binding_id: null,
  organization_id: null,
  account_id: null,
  status: 'none' as const,
};

describe('billing recipient assignment', () => {
  it('loads lazily, checks the exact installation, then reloads before revocation', async () => {
    const assigned = {
      ...deployment,
      status: 'pending' as const,
      binding_id: 'binding',
      organization_id,
      account_id,
    };
    const api = {
      ...commercialBilling,
      recipients: vi
        .fn()
        .mockResolvedValueOnce({ items: [deployment], has_more: false })
        .mockResolvedValueOnce({ items: [assigned], has_more: false })
        .mockResolvedValue({ items: [deployment], has_more: false }),
      grantRecipient: vi.fn().mockResolvedValue({ binding_id: 'binding' }),
      revokeRecipient: vi.fn().mockResolvedValue(undefined),
    };
    const view = mount(BillingRecipientsCard, {
      props: { api, accountId: 'owner' },
      global: { plugins: [i18n, createPinia()] },
    });
    expect(api.recipients).not.toHaveBeenCalled();
    await view.get('.app-disclosure__trigger').trigger('click');
    await flushPromises();
    const table = view.getComponent(AppDataTable);
    expect(table.props()).toMatchObject({ rows: [deployment] });
    expect(table.text()).toContain(i18n.global.t('billingRecipient.none'));
    table.vm.$emit('row-command', { id: 'assign' }, deployment);
    await flushPromises();
    const input = document.querySelector<HTMLInputElement>('#billing-recipient-address')!;
    expect(input).toBeTruthy();
    const dialog = view.getComponent(AppConfirmDialog);
    input.value = [account_id, organization_id, account_id].join(':');
    input.dispatchEvent(new Event('input'));
    await flushPromises();
    expect(dialog.props('confirmDisabled')).toBe(true);
    dialog.vm.$emit('confirm');
    expect(api.grantRecipient).not.toHaveBeenCalled();
    input.value = [installation_id, organization_id, account_id].join(':');
    input.dispatchEvent(new Event('input'));
    await flushPromises();
    expect(dialog.props('confirmDisabled')).toBe(false);
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(api.grantRecipient).toHaveBeenCalledExactlyOnceWith('owner', 'deployment', {
      installation_id,
      organization_id,
      account_id,
    });
    expect(table.props()).toMatchObject({ rows: [assigned] });
    expect(table.text()).toContain(i18n.global.t('billingRecipient.pending'));
    table.vm.$emit('row-command', { id: 'revoke' }, assigned);
    await flushPromises();
    expect(dialog.props('danger')).toBe(true);
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(api.revokeRecipient).toHaveBeenCalledExactlyOnceWith('owner', 'deployment', 'binding');
    expect(table.props()).toMatchObject({ rows: [deployment] });
    expect(table.text()).toContain(i18n.global.t('billingRecipient.none'));
    view.unmount();
  });
});
