import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import ChatNewChatDialog from './ChatNewChatDialog.vue';
import { chatApi } from './chatApi';

vi.mock('./chatApi', () => ({
  chatApi: {
    listContacts: vi.fn(),
    createRoom: vi.fn(),
  },
}));

const contact = {
  id: 'person-colleague',
  personId: 'person-colleague',
  name: 'Анна',
  role: 'teacher',
  contextType: null,
  contextId: null,
  contextName: null,
};

describe('ChatNewChatDialog', () => {
  it('loads contacts when the dialog is mounted already open', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({ items: [contact] });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    expect(chatApi.listContacts).toHaveBeenCalledWith(
      'org-1',
      undefined,
      undefined,
      expect.objectContaining({ limit: 100, offset: 0 }),
    );
    expect(wrapper.text()).toContain('Анна');
    wrapper.unmount();
  });

  it('does not request contacts without an organization and loads after it appears', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({ items: [contact] });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: '' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();
    expect(chatApi.listContacts).not.toHaveBeenCalled();

    await wrapper.setProps({ organizationId: 'org-2' });
    await flushPromises();

    expect(chatApi.listContacts).toHaveBeenCalledWith(
      'org-2',
      undefined,
      undefined,
      expect.objectContaining({ limit: 100, offset: 0 }),
    );
    wrapper.unmount();
  });

  it('cancels a stale contact response when the organization changes', async () => {
    let resolveFirst: (value: { items: typeof contact[] }) => void = () => undefined;
    vi.mocked(chatApi.listContacts)
      .mockReturnValueOnce(
        new Promise((resolve) => {
          resolveFirst = resolve;
        }),
      )
      .mockResolvedValueOnce({ items: [contact] });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-old' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    await wrapper.setProps({ organizationId: 'org-new' });
    await flushPromises();
    resolveFirst({ items: [{ ...contact, name: 'Старый контакт' }] });
    await flushPromises();

    expect(wrapper.text()).toContain('Анна');
    expect(wrapper.text()).not.toContain('Старый контакт');
    wrapper.unmount();
  });
});
