import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import ChatNewChatDialog from './ChatNewChatDialog.vue';
import { ApiError } from '@/shared/api/errors';
import { availableChatTypes } from './chatTypes';
import { chatT } from './chatI18n';
import { chatApi } from './chatApi';

vi.mock('./chatApi', () => ({
  chatApi: {
    listContacts: vi.fn(),
    createRoom: vi.fn(),
  },
}));

const allowedTypes = availableChatTypes(() => true, false);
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
      props: { modelValue: true, allowedTypes, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    try {
      await flushPromises();
      const button = (label: string) => wrapper.get(`button[aria-label="${label}"]`);
      await button(chatT('loadMoreContacts')).trigger('click');
      await flushPromises();
      expect(wrapper.get('[role="alert"] .app-error__message').text()).toBe(
        chatT('contactsUnavailable'),
      );
      expect(wrapper.text()).toContain(contact.name);
      const retry = wrapper.get('[role="alert"] button');
      expect(retry.text()).toBe(i18n.global.t('common.retry'));
      await retry.trigger('click');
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

  it('shows only permitted types, preserves direct text on denied creation and blocks a live permission change', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });
    vi.mocked(chatApi.createRoom).mockRejectedValueOnce(
      new ApiError(403, 'access_denied', 'Denied'),
    );
    const direct = (permission: string) => permission === 'chat.rooms.direct';
    expect(availableChatTypes(direct, true)).toEqual(['direct']);
    expect(availableChatTypes(() => false, false)).toEqual([]);
    const wrapper = mount(ChatNewChatDialog, {
      attachTo: document.body,
      props: {
        modelValue: true,
        organizationId: 'org',
        allowedTypes: availableChatTypes(direct, false),
      },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    try {
      await flushPromises();
      expect(wrapper.text()).not.toContain(chatT('roomTypeOrg'));
      expect(wrapper.text()).not.toContain(chatT('roomTypeGroup'));
      expect(wrapper.find('#uchat-new-title').exists()).toBe(false);
      await wrapper.get('input[type="checkbox"]').setValue(true);
      await wrapper.get('#uchat-new-body').setValue('My question');
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(vi.mocked(chatApi.createRoom).mock.calls.at(-1)?.[1]).toMatchObject({
        roomType: 'direct',
        title: undefined,
        body: 'My question',
      });
      expect(wrapper.get('[role="dialog"] [role="alert"]').text()).toContain(chatT('createDenied'));
      expect(wrapper.get('#uchat-new-body').element).toHaveProperty('value', 'My question');
      const attempts = vi.mocked(chatApi.createRoom).mock.calls.length;
      await wrapper.setProps({ allowedTypes: [] });
      expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
      await wrapper.get('form').trigger('submit');
      expect(chatApi.createRoom).toHaveBeenCalledTimes(attempts);
    } finally {
      wrapper.unmount();
    }
  });

  it('loads contacts when the dialog is mounted already open', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [{ ...contact, role: 'core.member' }],
      hasMore: false,
      offset: 0,
    });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, allowedTypes, organizationId: 'org-1' },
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
    expect(wrapper.text()).toContain(chatT('roleMember'));
    expect(wrapper.text()).not.toContain('core.member');
    wrapper.unmount();
  });

  it('does not request contacts without an organization and loads after it appears', async () => {
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [contact],
      hasMore: false,
      offset: 0,
    });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, allowedTypes, organizationId: '' },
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
      props: { modelValue: true, allowedTypes, organizationId: 'org-1' },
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
      props: { modelValue: true, allowedTypes, organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();

    await wrapper.get('#chat-contact-person-colleague').setValue(true);
    expect(wrapper.find('#uchat-new-title').exists()).toBe(false);
    const selectGroup = () =>
      wrapper
        .findAll('[role="tab"]')
        .find((tab) => tab.text().includes(chatT('roomTypeGroup')))!
        .trigger('click');
    await selectGroup();
    await wrapper.get('#uchat-new-title').setValue('Временное название');
    await wrapper.get('#uchat-contact-search').setValue('Анна');
    expect(wrapper.text()).toContain('Анна');

    await wrapper.setProps({ modelValue: false });
    await flushPromises();
    await wrapper.setProps({ modelValue: true });
    await flushPromises();

    expect(wrapper.find('#uchat-new-title').exists()).toBe(false);
    await selectGroup();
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
      props: {
        modelValue: true,
        allowedTypes,
        organizationId: 'org-1',
        contextType: 'group',
        contextId: 'group-1',
      },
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

  it.each(['parent', 'teacher'])(
    'binds a one-to-one %s conversation to the selected student',
    async (role) => {
      const recipient = {
        ...contact,
        role,
        contextType: 'student',
        contextId: 'child-one',
        contextName: 'First child',
      };
      vi.mocked(chatApi.listContacts).mockResolvedValueOnce({
        items: [recipient],
        hasMore: false,
        offset: 0,
      });
      vi.mocked(chatApi.createRoom).mockResolvedValueOnce({ id: 'student-room' } as Awaited<
        ReturnType<typeof chatApi.createRoom>
      >);
      const wrapper = mount(ChatNewChatDialog, {
        attachTo: document.body,
        props: { modelValue: true, allowedTypes, organizationId: 'org-1' },
        global: { plugins: [i18n], stubs: { teleport: true } },
      });
      try {
        await flushPromises();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        await wrapper
          .findAll('button')
          .find((button) => button.text().includes(chatT('createRoom')))!
          .trigger('click');
        await flushPromises();
        expect(vi.mocked(chatApi.createRoom).mock.calls.at(-1)?.[1]).toMatchObject({
          roomType: 'context',
          contextType: 'student',
          contextId: 'child-one',
          memberPersonIds: [contact.personId],
        });
        expect(wrapper.emitted('created')).toHaveLength(1);
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('lists the same teacher separately for each child across pages and sends only the selected context', async () => {
    const teacher = { ...contact, contextType: 'student', contextId: 'one', contextName: 'Мария' };
    vi.mocked(chatApi.listContacts)
      .mockResolvedValueOnce({ items: [teacher], hasMore: true, offset: 0 })
      .mockResolvedValueOnce({
        items: [teacher, { ...teacher, contextId: 'two', contextName: 'Максим' }],
        hasMore: false,
        offset: 1,
      });
    vi.mocked(chatApi.createRoom).mockResolvedValueOnce({ id: 'student-room' } as Awaited<
      ReturnType<typeof chatApi.createRoom>
    >);
    const wrapper = mount(ChatNewChatDialog, {
      attachTo: document.body,
      props: {
        modelValue: true,
        allowedTypes,
        organizationId: 'org-1',
        initialRecipientId: contact.personId,
      },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    try {
      await flushPromises();
      await wrapper.get(`button[aria-label="${chatT('loadMoreContacts')}"]`).trigger('click');
      await flushPromises();
      expect(wrapper.text()).toContain('Мария');
      expect(wrapper.text()).toContain('Максим');
      const boxes = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
      expect(boxes.map((box) => box.element.checked)).toEqual([false, false]);
      await boxes[1]!.setValue(true);
      await wrapper.get('#uchat-new-title').setValue('Child two');
      expect(boxes.map((box) => box.element.checked)).toEqual([false, true]);
      await wrapper
        .findAll('button')
        .find((button) => button.text().includes(chatT('createRoom')))!
        .trigger('click');
      await flushPromises();
      expect(vi.mocked(chatApi.createRoom).mock.calls.at(-1)?.[1]).toMatchObject({
        roomType: 'context',
        contextType: 'student',
        contextId: 'two',
        title: 'Child two',
        memberPersonIds: [teacher.personId],
      });
    } finally {
      wrapper.unmount();
    }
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
      attachTo: document.body,
      props: {
        modelValue: true,
        allowedTypes,
        organizationId: 'org-1',
        contextType: 'group',
        contextId: 'group-1',
      },
      global: { plugins: [i18n], stubs: { teleport: true } },
    });
    await flushPromises();
    await wrapper.get('#chat-contact-person-colleague').setValue(true);
    await wrapper
      .findAll('button')
      .find((button) => button.text().includes(chatT('createRoom')))!
      .trigger('click');
    await flushPromises();

    expect(vi.mocked(chatApi.createRoom).mock.calls.at(-1)?.[1]).toMatchObject({
      contextType: 'group',
      contextId: 'group-1',
    });
    await wrapper.setProps({ modelValue: false });
    finishCreate({ id: 'room-late' } as Awaited<ReturnType<typeof chatApi.createRoom>>);
    await flushPromises();

    expect(wrapper.emitted('created')).toBeUndefined();
    wrapper.unmount();
  });

  it('cancels a stale contact response when the organization changes', async () => {
    let resolveFirst: (value: {
      items: (typeof contact)[];
      hasMore: boolean;
      offset: number;
    }) => void = () => undefined;
    vi.mocked(chatApi.listContacts)
      .mockReturnValueOnce(
        new Promise((resolve) => {
          resolveFirst = resolve;
        }),
      )
      .mockResolvedValueOnce({ items: [contact], hasMore: false, offset: 0 });

    const wrapper = mount(ChatNewChatDialog, {
      props: { modelValue: true, allowedTypes, organizationId: 'org-old' },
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
