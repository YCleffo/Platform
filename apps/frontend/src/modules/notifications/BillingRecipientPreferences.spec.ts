import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { notificationsApi } from '@/shared/api/notificationsApi';
import { i18n } from '@/shared/i18n';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import BillingRecipientPreferences from './BillingRecipientPreferences.vue';

const address = 'installation:organization:account';
const bindingId = 'my-binding';

function setup() {
  return mount(BillingRecipientPreferences, {
    props: { organizationId: 'org' },
    global: { plugins: [i18n] },
  });
}

afterEach(() => vi.restoreAllMocks());

describe('personal billing consent', () => {
  it('loads on request, requires explicit consent, and clears inbox after revoke', async () => {
    const status = vi
      .spyOn(notificationsApi, 'billingRecipient')
      .mockResolvedValueOnce({ address, bindingId, status: 'pending' })
      .mockResolvedValueOnce({ address, bindingId, status: 'confirmed' })
      .mockResolvedValueOnce({ address, bindingId: null, status: 'none' });
    const grant = vi
      .spyOn(notificationsApi, 'confirmBillingRecipient')
      .mockResolvedValue({ confirmed: true });
    const revoke = vi
      .spyOn(notificationsApi, 'revokeBillingRecipient')
      .mockResolvedValue({ revoked: true });
    const view = setup();
    expect(status).not.toHaveBeenCalled();
    await view.get('.app-disclosure__trigger').trigger('click');
    await flushPromises();
    expect((view.get('#billing-recipient-code').element as HTMLInputElement).value).toBe(address);
    const action = () =>
      view
        .findAll('button')
        .find(
          (button) =>
            button.text().trim() ===
            i18n.global.t(
              grant.mock.calls.length ? 'billingRecipient.stop' : 'billingRecipient.confirm',
            ),
        )!;
    await action().trigger('click');
    expect(grant).not.toHaveBeenCalled();
    const dialog = view.getComponent(AppConfirmDialog);
    expect(dialog.props('modelValue')).toBe(true);
    dialog.vm.$emit('confirm');
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(grant).toHaveBeenCalledExactlyOnceWith('org', bindingId);
    await action().trigger('click');
    expect(revoke).not.toHaveBeenCalled();
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(revoke).toHaveBeenCalledExactlyOnceWith('org', bindingId);
    expect(view.emitted('revoked')).toHaveLength(1);
    expect(view.text()).toContain(i18n.global.t('billingRecipient.none'));
    view.unmount();
  });
  it('does not offer a code for a disconnected installation', async () => {
    vi.spyOn(notificationsApi, 'billingRecipient').mockResolvedValue({ status: 'disabled' });
    const view = setup();
    await view.get('.app-disclosure__trigger').trigger('click');
    await flushPromises();
    expect(view.text()).toContain(i18n.global.t('billingRecipient.disabled'));
    expect(view.find('#billing-recipient-code').exists()).toBe(false);
    view.unmount();
  });
});
