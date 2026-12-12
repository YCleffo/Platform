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
  const b = await vi.waitFor(
    () => {
      const target = scopeButtons(dialog).find(
        (button) => (button.getAttribute('aria-label') ?? button.textContent?.trim()) === name,
      );
      if (!target) throw new Error(`Button "${name}" did not render`);
      if (target.disabled) throw new Error(`Button "${name}" is not enabled yet`);
      return target;
    },
    { timeout: 3000, interval: 50 },
  );
  b.click();
  await flushPromises();
}
async function setup(moduleCode?: string) {
  wrapper = mount(ConfigSettingsPanel, {
    attachTo: document.body,
    global: { plugins: [i18n] },
    props: { moduleCode },
  });
  await flushPromises();
}
async function openEdit() {
  await chooseAction('Edit');
  await vi.waitFor(() => {
    expect(document.querySelector('[role=dialog] #config-key')).not.toBeNull();
  });
}
async function chooseAction(name: string, title = 'ui.title') {
  await click(`Actions for ${title}`);
  const command = await vi.waitFor(() => {
    const item = Array.from(document.querySelectorAll<HTMLElement>('[role=menuitem]')).find(
      (element) => element.textContent?.trim() === name,
    );
    if (!item) throw new Error(`Action "${name}" did not render`);
    return item;
  });
  command.click();
  await flushPromises();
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
  it('lets authorized operators disable the default Typing incentive explicitly', async () => {
    vi.mocked(coreConfiguration.settings).mockResolvedValue([]);
    await setup('activity');
    expect(coreConfiguration.saveSetting).not.toHaveBeenCalled();
    await chooseAction('Edit', 'Typing incentive');
    const input = document.querySelector<HTMLInputElement>('#config-typing-incentive')!;
    expect(input.value).toBe('1');
    expect(input.min).toBe('0');
    expect(input.max).toBe('100');
    input.value = '0';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
    await click('Save changes', true);
    expect(coreConfiguration.saveSetting).toHaveBeenCalledWith(
      'typing.incentive',
      { value: 0, description: 'Typing incentive' },
      'activity',
    );
  });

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
    expect(buttons().some((b) => b.getAttribute('aria-label') === 'Add setting')).toBe(false);
    expect(buttons().some((b) => b.getAttribute('aria-label') === 'Delete')).toBe(false);
    await chooseAction('View details');
    expect(buttons().some((b) => b.textContent?.trim() === 'Save changes')).toBe(false);
  });
  it('retains an uncertain-write block after cancelling and permits review through refresh', async () => {
    vi.mocked(coreConfiguration.saveSetting).mockRejectedValue(new NetworkError());
    await setup();
    await openEdit();
    await click('Save changes', true);
    expect(document.body.textContent).toContain('The result could not be confirmed.');
    await click('Cancel', true);
    expect(buttons().find((b) => b.getAttribute('aria-label') === 'Add setting')?.disabled).toBe(
      true,
    );
    await click('Refresh');
    expect(buttons().find((b) => b.getAttribute('aria-label') === 'Add setting')?.disabled).toBe(
      false,
    );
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
