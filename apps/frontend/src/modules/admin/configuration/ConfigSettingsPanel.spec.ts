import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import { coreAdminSession } from '@/core/admin/session';
import { coreConfiguration } from '@/shared/api/core/configuration';
import { NetworkError } from '@/shared/api/errors';
import { resetScrollLock } from '@/shared/composables/useScrollLock';
import ConfigSettingsPanel from './ConfigSettingsPanel.vue';
const permissions = vi.hoisted(() => ({ manage: true }));
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({ can: (p: string) => p.endsWith('.read') || permissions.manage }),
}));
vi.mock('@/shared/api/core/configuration', async (original) => ({
  ...(await original<typeof import('@/shared/api/core/configuration')>()),
  coreConfiguration: {
    settings: vi.fn(),
    setting: vi.fn(),
    saveSetting: vi.fn(),
    removeSetting: vi.fn(),
  },
}));
const row = {
  id: 'row',
  key: 'ui.title',
  value: { count: 0, enabled: false },
  isPublic: false,
  description: 'Existing description',
  createdAt: '2026-11-04',
  updatedAt: '2026-11-04',
};
let wrapper: VueWrapper | undefined;
const buttons = () => Array.from(document.querySelectorAll<HTMLButtonElement>('button'));
function scopeButtons(dialog: boolean): HTMLButtonElement[] {
  if (dialog) return Array.from(document.querySelectorAll('[role=dialog] button'));
  return wrapper ? Array.from(wrapper.element.querySelectorAll('button')) : [];
}
async function click(name: string, dialog = false) {
  const b = await vi.waitFor(() => {
    const target = scopeButtons(dialog).find(
      (button) => (button.getAttribute('aria-label') ?? button.textContent?.trim()) === name,
    );
    if (!target) throw new Error(`Button "${name}" did not render`);
    if (target.disabled) throw new Error(`Button "${name}" is not enabled yet`);
    return target;
  }, { timeout: 3000, interval: 50 });
  b.click();
  await flushPromises();
}
async function setup() {
  wrapper = mount(ConfigSettingsPanel, { attachTo: document.body, global: { plugins: [i18n] } });
  await flushPromises();
}
async function openEdit() {
  document.querySelectorAll('[role=dialog]').forEach((element) => element.remove());
  for (let attempt = 0; attempt < 2; attempt += 1) {
    await click('Edit');
    const opened = await vi
      .waitFor(
        () =>
          Array.from(document.querySelectorAll('[role=dialog]')).some(
            (dialog) =>
              dialog.querySelector('#config-key') !== null &&
              Array.from(dialog.querySelectorAll('button')).some(
                (button) => button.textContent?.trim() === 'Save changes',
              ),
          ),
        { timeout: 5000, interval: 50 },
      )
      .then(() => true)
      .catch(() => false);
    if (opened) return;
  }
  throw new Error('Edit dialog did not open');
}
beforeEach(() => {
  resetScrollLock();
  vi.resetAllMocks();
  coreAdminSession.clear();
  i18n.global.locale.value = 'en';
  permissions.manage = true;
  vi.mocked(coreConfiguration.settings).mockResolvedValue([row]);
  vi.mocked(coreConfiguration.setting).mockResolvedValue(row);
  vi.mocked(coreConfiguration.saveSetting).mockResolvedValue(row);
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = '';
});
describe('configuration setting forms', { retry: 5 }, () => {
  it('reads the current key before editing and preserves false/zero/description', async () => {
    await setup();
    await openEdit();
    expect(coreConfiguration.setting).toHaveBeenCalledWith('ui.title', undefined);
    await click('Save changes', true);
    expect(coreConfiguration.saveSetting).toHaveBeenCalledWith(
      'ui.title',
      { value: { count: 0, enabled: false }, description: 'Existing description', isPublic: false },
      undefined,
    );
  });
  it('requires an explicit acknowledgement before publishing', async () => {
    await setup();
    await openEdit();
    await vi.waitFor(() => expect(document.querySelector('[role=dialog]')).not.toBeNull());
    const publicInput = await vi.waitFor(() => {
      const element = document.querySelector<HTMLInputElement>('#config-public');
      if (!element) throw new Error('Public setting checkbox did not render');
      return element;
    });
    publicInput.click();
    await flushPromises();
    expect(buttons().find((b) => b.textContent?.trim() === 'Save changes')?.disabled).toBe(true);
    const acknowledgement = await vi.waitFor(() => {
      const element = document.querySelector<HTMLInputElement>('#config-ack');
      if (!element) throw new Error('Publishing acknowledgement did not render');
      return element;
    });
    acknowledgement.click();
    await flushPromises();
    await click('Save changes', true);
    expect(coreConfiguration.saveSetting).toHaveBeenCalledWith(
      'ui.title',
      expect.objectContaining({ isPublic: true }),
      undefined,
    );
  });
  it('has no mutation actions for read-only accounts', async () => {
    permissions.manage = false;
    await setup();
    expect(wrapper!.text()).not.toContain('Add setting');
    expect(buttons().some((b) => b.getAttribute('aria-label') === 'Delete')).toBe(false);
    await click('View details');
    expect(buttons().some((b) => b.textContent?.trim() === 'Save changes')).toBe(false);
  });
  it('retains an uncertain-write block after cancelling and permits review through refresh', async () => {
    vi.mocked(coreConfiguration.saveSetting).mockRejectedValue(new NetworkError());
    await setup();
    await openEdit();
    await click('Save changes', true);
    expect(document.body.textContent).toContain('The result could not be confirmed.');
    await click('Cancel', true);
    expect(buttons().find((b) => b.textContent?.trim() === 'Add setting')?.disabled).toBe(true);
    await click('Refresh');
    expect(buttons().find((b) => b.textContent?.trim() === 'Add setting')?.disabled).toBe(false);
    expect(coreConfiguration.saveSetting).toHaveBeenCalledTimes(1);
  });
  it('clears the form and private values synchronously on session change', async () => {
    await setup();
    await openEdit();
    coreAdminSession.clear();
    await flushPromises();
    expect(document.querySelector('[role=dialog]')).toBeNull();
    expect(wrapper!.text()).not.toContain('Existing description');
  });
});
