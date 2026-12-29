import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { chatApi } from './chatApi';
import { chatT } from './chatI18n';
import UniversalChatPage from './UniversalChatPage.vue';
import UniversalMessenger from './UniversalMessenger.vue';

const first = { id: 'school', name: 'School' };
const second = { id: 'other', name: 'Other' };
const discovery = { personId: 'person', items: [first, second] };

async function mountChat(path = '/chat') {
  const pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'person' },
    roles: [],
    permissions: ['chat.use'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'chat-test',
  };
  const ops = useOperationsCenter(pinia);
  ops.setOrganizationId(second.id);
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/chat', name: 'universal-chat', component: UniversalChatPage },
      { path: '/chat/:id', name: 'universal-chat-room', component: UniversalChatPage },
      { path: '/elsewhere', component: { template: '<div />' } },
    ],
  });
  await router.push(path);
  const wrapper = mount(RouterView, { global: { plugins: [pinia, router, i18n] } });
  await flushPromises();
  return {
    wrapper,
    router,
    ops,
    auth,
    dispose: () => {
      wrapper.unmount();
      disposePinia(pinia);
    },
  };
}

describe('workspace Messenger', () => {
  beforeEach(() => {
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: 'chat-test',
    });
    vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
      items: [],
      activeCount: 0,
      total: 0,
    });
    vi.spyOn(chatApi, 'listOrganizations').mockResolvedValue(discovery);
    vi.spyOn(chatApi, 'listRooms').mockResolvedValue({ items: [], hasMore: false, offset: 0 });
    vi.spyOn(chatApi, 'listMessages').mockResolvedValue({
      items: [],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    vi.spyOn(chatApi, 'getRoom').mockRejectedValue(new ApiError(403, 'access_denied', 'denied'));
  });
  afterEach(() => {
    coreAdminSession.clear();
    vi.restoreAllMocks();
  });

  it('retries failed discovery, preserves the current organization and closes on permission loss', async () => {
    vi.mocked(chatApi.listOrganizations).mockRejectedValueOnce(new NetworkError());
    const { wrapper, ops, auth, dispose } = await mountChat();
    try {
      expect(wrapper.findAll('h1')).toHaveLength(1);
      expect(wrapper.findComponent(UniversalMessenger).exists()).toBe(false);
      await wrapper.get('[role="alert"] button').trigger('click');
      await flushPromises();
      expect(wrapper.findAll('h1')).toHaveLength(1);
      expect(wrapper.getComponent(UniversalMessenger).props('organizationId')).toBe(second.id);
      expect(ops.organizationId).toBe(second.id);
      auth.identity!.permissions = [];
      await flushPromises();
      expect(wrapper.findComponent(UniversalMessenger).exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(chatApi.listOrganizations).toHaveBeenCalledTimes(2);
    } finally {
      dispose();
    }
  });

  it('previews only an exact room ID and confirms a scoped handoff without joining the room', async () => {
    const { wrapper, auth, ops, dispose } = await mountChat();
    const id = '019f0000-0000-7000-8000-000000000001';
    const personId = '019f0000-0000-7000-8000-000000000002';
    const path = '/chat/rooms/' + id + '/ownership-recovery';
    const ownershipRecoveryVersion = 'a'.repeat(64);
    const request = vi
      .spyOn(coreAdminHttp, 'request')
      .mockResolvedValueOnce({ ownershipRecoveryVersion })
      .mockResolvedValueOnce({ roomId: id, ownerPersonId: personId });
    const button = (label: string) =>
      Array.from(document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')).find(
        (item) => item.textContent?.trim() === label,
      );
    const fillRecovery = async () => {
      for (const [selector, value] of [
        ['#ownership-room', id],
        ['#ownership-successor', personId],
      ] as const) {
        const input = document.querySelector<HTMLInputElement>(selector)!;
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
      }
      await flushPromises();
    };
    try {
      expect(wrapper.find(`button[aria-label="${chatT('recoverRoom')}"]`).exists()).toBe(false);
      auth.identity!.roles = ['core.admin'];
      await flushPromises();
      const trigger = wrapper
        .findAll('button')
        .find((item) => item.attributes('aria-label') === chatT('recoverRoom'));
      expect(trigger).toBeDefined();
      await trigger!.trigger('click');
      await flushPromises();
      await fillRecovery();
      const form = document.querySelector<HTMLInputElement>('#ownership-successor')!.form!;
      const review = button(chatT('reviewRecovery'))!;
      expect(form.id).not.toBe('');
      expect(review.type).toBe('submit');
      expect(review.getAttribute('form')).toBe(form.id);
      review.click();
      await flushPromises();
      const headers = { 'X-Platform-Organization': second.id };
      expect(request).toHaveBeenCalledExactlyOnceWith(
        path,
        expect.objectContaining({ method: 'GET', headers }),
      );
      expect(document.body.textContent).toContain(personId);
      const transfer = button(chatT('transferOwner'))!;
      expect(transfer.type).toBe('submit');
      expect(transfer.getAttribute('form')).toBe(form.id);
      transfer.click();
      await flushPromises();
      expect(request).toHaveBeenLastCalledWith(
        path,
        expect.objectContaining({
          method: 'POST',
          headers,
          body: { personId, ownershipRecoveryVersion },
        }),
      );
      expect(request).toHaveBeenCalledTimes(2);
      expect(chatApi.getRoom).not.toHaveBeenCalled();
      await trigger!.trigger('click');
      await flushPromises();
      expect(document.querySelector('#ownership-room')).not.toBeNull();
      request.mockRejectedValueOnce(new Error('private owner or processing details'));
      await fillRecovery();
      button(chatT('reviewRecovery'))!.click();
      await flushPromises();
      expect(request).toHaveBeenCalledTimes(3);
      expect(document.body.textContent).toContain(chatT('recoveryFailed'));
      expect(document.body.textContent).not.toContain('private owner or processing details');
      expect(button(chatT('transferOwner'))).toBeUndefined();
      expect(chatApi.getRoom).not.toHaveBeenCalled();
      ops.setOrganizationId(first.id);
      await flushPromises();
      expect(document.querySelector('#ownership-room')).toBeNull();
      auth.identity!.roles = [];
      await flushPromises();
      expect(wrapper.find(`button[aria-label="${chatT('recoverRoom')}"]`).exists()).toBe(false);
    } finally {
      dispose();
    }
  });

  it('resolves external room links across organizations and clears room parameters on a manual switch', async () => {
    const { wrapper, ops, router, dispose } = await mountChat();
    try {
      expect(ops.organizationId).toBe(second.id);
      await router.push('/chat/thread?messageId=message');
      await flushPromises();
      expect(chatApi.listOrganizations).toHaveBeenLastCalledWith('thread', expect.any(AbortSignal));
      expect(ops.organizationId).toBe(first.id);
      expect(wrapper.getComponent(UniversalMessenger).props('initialMessageId')).toBe('message');
      expect(chatApi.getRoom).toHaveBeenCalledExactlyOnceWith(
        first.id,
        'thread',
        undefined,
        expect.any(AbortSignal),
      );
      wrapper.getComponent(AppDropdown).vm.$emit('update:modelValue', second.id);
      await flushPromises();
      expect(router.currentRoute.value.fullPath).toBe('/chat');
      expect(ops.organizationId).toBe(second.id);
      expect(chatApi.listOrganizations).toHaveBeenCalledTimes(2);
      expect(chatApi.getRoom).toHaveBeenCalledOnce();
    } finally {
      dispose();
    }
  });

  it('drops stale organization discovery when leaving the route', async () => {
    let finish!: (value: typeof discovery) => void;
    vi.mocked(chatApi.listOrganizations).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const { wrapper, ops, router, dispose } = await mountChat('/chat/thread');
    try {
      expect(wrapper.find('[role="status"]').exists()).toBe(true);
      const signal = vi.mocked(chatApi.listOrganizations).mock.calls[0]?.[1];
      await router.push('/elsewhere');
      expect(signal?.aborted).toBe(true);
      finish(discovery);
      await flushPromises();
      expect(ops.organizationId).toBe(second.id);
      expect(chatApi.listRooms).not.toHaveBeenCalled();
    } finally {
      dispose();
    }
  });
});
