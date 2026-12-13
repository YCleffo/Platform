import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import ChatNewChatDialog from './ChatNewChatDialog.vue';
import { chatT } from './chatI18n';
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
  it('keeps contacts on a failed next page and retries from the same offset', async () => {
    vi.mocked(chatApi.listContacts)
      .mockResolvedValueOnce({ items: [contact], hasMore: true, offset: 0 })
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({
        items: [{ ...contact, personId: 'another', id: 'another', name: 'Beth' }],
        hasMore: false,
        offset: 1,
      });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    try {
      await flushPromises();
      const button = (label: string) => wrapper.get(`button[aria-label="${label}"]`);
      await button(chatT('loadMoreContacts')).trigger('click');
      await flushPromises();
      expect(wrapper.get('[role="alert"]').text()).toBe(chatT('contactsUnavailable'));
      expect(wrapper.text()).toContain(contact.name);
      await button(chatT('retry')).trigger('click');
      await flushPromises();
      expect(chatApi.listContacts).toHaveBeenLastCalledWith(
        'org-1',
        undefined,
        undefined,
        expect.objectContaining({ offset: 1 }),
      );
      expect(wrapper.find('[role="alert"]').exists()).toBe(false);
      expect(wrapper.text()).toContain('Beth');
      expect(wrapper.text()).toContain(contact.name);
    } finally {
      wrapper.unmount();
    }
  });

  it('loads contacts when the dialog is mounted already open', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({ items: [contact], hasMore: false, offset: 0 });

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
    vi.mocked(chatApi.listContacts).mockResolvedValue({ items: [contact], hasMore: false, offset: 0 });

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

  it('renders every server contact result without re-filtering it locally', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });
    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    await wrapper.get('#uchat-contact-search').setValue('teacher');
    await new Promise((resolve) => setTimeout(resolve, 300));
    await flushPromises();

    expect(wrapper.text()).toContain('Анна');
    wrapper.unmount();
  });

  it('resets participants and transient fields when the dialog is closed', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });
    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    await wrapper.get('#chat-contact-person-colleague').setValue(true);
    await wrapper.get('#uchat-new-title').setValue('Временное название');
    await wrapper.get('#uchat-contact-search').setValue('Анна');
    expect(wrapper.text()).toContain('Анна');

    await wrapper.setProps({ modelValue: false });
    await flushPromises();
    await wrapper.setProps({ modelValue: true });
    await flushPromises();

    expect(wrapper.get('#uchat-new-title').element).toHaveProperty('value', '');
    expect(wrapper.get('#uchat-contact-search').element).toHaveProperty('value', '');
    expect(
      (wrapper.get('#chat-contact-person-colleague').element as HTMLInputElement).checked,
    ).toBe(false);
    wrapper.unmount();
  });

  it('drops selected participants when the chat context changes', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });
    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1', contextType: 'group', contextId: 'group-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();
    await wrapper.get('#chat-contact-person-colleague').setValue(true);

    await wrapper.setProps({ contextType: 'group', contextId: 'group-2' });
    await flushPromises();

    expect(
      (wrapper.get('#chat-contact-person-colleague').element as HTMLInputElement).checked,
    ).toBe(false);
    wrapper.unmount();
  });

  it('ignores a create response that arrives after the dialog is closed', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });
    let finishCreate: (value: Awaited<ReturnType<typeof chatApi.createRoom>>) => void = () =>
      undefined;
    vi.mocked(chatApi.createRoom).mockReturnValue(
      new Promise((resolve) => {
        finishCreate = resolve;
      }),
    );
    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-1', contextType: 'group', contextId: 'group-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();
    await wrapper.get('#chat-contact-person-colleague').setValue(true);
    await wrapper.findAll('button').find((button) => button.text().includes('Создать'))?.trigger('click');
    await flushPromises();

    await wrapper.setProps({ modelValue: false });
    finishCreate({ id: 'room-late' } as Awaited<ReturnType<typeof chatApi.createRoom>>);
    await flushPromises();

    expect(wrapper.emitted('created')).toBeUndefined();
    wrapper.unmount();
  });

  it('cancels a stale contact response when the organization changes', async () => {
    let resolveFirst: (value: { items: (typeof contact)[]; hasMore: boolean; offset: number }) => void = () => undefined;
    vi.mocked(chatApi.listContacts)
      .mockReturnValueOnce(
        new Promise((resolve) => {
          resolveFirst = resolve;
        }),
      )
      .mockResolvedValueOnce({ items: [contact], hasMore: false, offset: 0 });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, organizationId: 'org-old' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    await wrapper.setProps({ organizationId: 'org-new' });
    await flushPromises();
    resolveFirst({ items: [{ ...contact, name: 'Старый контакт' }], hasMore: false, offset: 0 });
    await flushPromises();

    expect(wrapper.text()).toContain('Анна');
    expect(wrapper.text()).not.toContain('Старый контакт');
    wrapper.unmount();
  });
});
