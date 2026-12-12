import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { i18n } from '@/shared/i18n';
import { workspaceApi, type WorkspaceOperation } from '@/shared/api/workspaceApi';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { formatDateTime } from '@/shared/formatting/date';
import { clearToasts } from '@/shared/composables/useToast';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';
import { useOperationsCenter, useOperationsCenterStore } from './useOperationsCenter';

vi.mock('@/shared/api/workspaceApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/shared/api/workspaceApi')>();
  return {
    ...actual,
    workspaceApi: { ...actual.workspaceApi, listOperations: vi.fn(), cancelOperation: vi.fn() },
  };
});

describe('OperationsCenterDrawer', () => {
  it('refreshes the feed and uses shared side dialog dismissal and focus restoration', async () => {
    const operation: WorkspaceOperation = {
      id: 'operations-fixture',
      status: 'running',
      actionCode: 'export',
      title: 'Download report',
      progress: 30,
      createdAt: '2026-12-12T10:00:00Z',
      updatedAt: '2026-12-12T10:00:00Z',
    };
    const scheduled: WorkspaceOperation = {
      ...operation,
      id: 'scheduled-fixture',
      title: 'Scheduled export',
      status: 'scheduled',
      scheduledFor: '2026-12-12T10:00:00Z',
      canCancel: false,
    };
    const pinia = createPinia();
    useAdminAuthStore(pinia).identity = {
      account: { id: 'account-1', personId: 'person-1' },
      roles: [],
      permissions: [],
      locale: 'en',
      timezone: 'Asia/Yekaterinburg',
      sessionId: 'operations-session',
    };
    const list = vi.mocked(workspaceApi.listOperations);
    list.mockResolvedValue({ items: [operation, scheduled], activeCount: 2, total: 2 });
    const wrapper = mount(
      defineComponent({
        setup() {
          const operations = useOperationsCenter();
          operations.setOrganizationId('org-1');
          return () =>
            h('div', [
              h(
                'button',
                { type: 'button', onClick: () => (operations.drawerOpen = true) },
                'Open',
              ),
              h(OperationsCenterDrawer),
            ]);
        },
      }),
      { attachTo: document.body, global: { plugins: [pinia, i18n] } },
    );

    try {
      const trigger = wrapper.get<HTMLButtonElement>('button');
      const findDrawer = () =>
        document.querySelector<HTMLElement>('[data-testid="operations-drawer"]');
      const open = async () => {
        trigger.element.focus();
        await trigger.trigger('click');
        await flushPromises();
        const drawer = findDrawer();
        expect(drawer).not.toBeNull();
        expect(drawer?.contains(document.activeElement)).toBe(true);
        return drawer!;
      };
      const drawer = await open();
      expect(drawer.closest('.app-dialog--end')).not.toBeNull();
      expect(drawer.querySelector('.app-dialog__grip')).toBeNull();
      expect(
        drawer.querySelector('[data-testid="operations-running-item"]')?.textContent,
      ).toContain(operation.title);
      expect(drawer.querySelector('[data-testid="operations-running-item"] .app-badge')?.textContent)
        .toBe(i18n.global.t('workspace.operationStatus.running'));
      const time = drawer.querySelector('time');
      expect(time?.getAttribute('datetime')).toBe(scheduled.scheduledFor);
      expect(time?.textContent).toBe(
        formatDateTime(scheduled.scheduledFor, i18n.global.locale.value, 'Asia/Yekaterinburg'),
      );
      expect(time?.textContent).not.toBe(
        formatDateTime(scheduled.scheduledFor, i18n.global.locale.value, 'UTC'),
      );
      expect(drawer.querySelector('[data-testid="operations-scheduled-item"] button')).toBeNull();
      expect(drawer.querySelector('[role="progressbar"]')?.getAttribute('aria-valuenow')).toBe(
        '30',
      );

      list.mockResolvedValueOnce({
        items: [{ ...operation, progress: 70 }],
        activeCount: 1,
        total: 1,
      });
      const refresh = [...drawer.querySelectorAll('button')].find(
        (button) => button.getAttribute('aria-label') === i18n.global.t('workspace.opsRefresh'),
      );
      refresh!.click();
      await flushPromises();
      expect(drawer.querySelector('[role="progressbar"]')?.getAttribute('aria-valuenow')).toBe(
        '70',
      );
      expect(list).toHaveBeenCalledTimes(2);

      document.activeElement?.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
      );
      await flushPromises();
      expect(findDrawer()).toBeNull();
      expect(document.activeElement).toBe(trigger.element);

      const openAgain = await open();
      expect(list).toHaveBeenCalledTimes(3);
      const close = [...openAgain.querySelectorAll('button')].find(
        (button) => button.getAttribute('aria-label') === i18n.global.t('common.close'),
      );
      close!.click();
      await flushPromises();
      expect(findDrawer()).toBeNull();
      expect(document.activeElement).toBe(trigger.element);

      const reopened = await open();
      expect(list).toHaveBeenCalledTimes(4);
      reopened.closest<HTMLElement>('.app-dialog')!.click();
      await flushPromises();
      expect(findDrawer()).toBeNull();
      expect(document.activeElement).toBe(trigger.element);
    } finally {
      wrapper.unmount();
      list.mockReset();
    }
  });

  it('keeps both rows busy when cancellation requests overlap', async () => {
    const first: WorkspaceOperation = {
      id: 'cancel-first',
      status: 'running',
      actionCode: 'export',
      title: 'First export',
      createdAt: '2026-12-12T10:00:00Z',
      updatedAt: '2026-12-12T10:00:00Z',
    };
    const second: WorkspaceOperation = { ...first, id: 'cancel-second', title: 'Second export' };
    const list = vi.mocked(workspaceApi.listOperations);
    list.mockResolvedValue({ items: [first, second], activeCount: 2, total: 2 });
    const cancel = vi.mocked(workspaceApi.cancelOperation);
    const completions: Array<() => void> = [];
    cancel.mockImplementation((id) => new Promise((resolve) => {
      const operation = id === first.id ? first : second;
      completions.push(() => resolve({ operation: { ...operation, status: 'cancelled' }, cancelled: true }));
    }));
    const pinia = createPinia();
    const operations = useOperationsCenterStore(pinia);
    operations.setOrganizationId('org-1');
    operations.drawerOpen = true;
    const wrapper = mount(OperationsCenterDrawer, {
      attachTo: document.body,
      global: { plugins: [pinia, i18n] },
    });
    try {
      await flushPromises();
      const [firstButton, secondButton] = document.querySelectorAll<HTMLButtonElement>(
        '[data-testid="operation-cancel-btn"]',
      );
      firstButton!.click();
      secondButton!.click();
      firstButton!.click();
      await flushPromises();
      expect(cancel.mock.calls).toEqual([[first.id, 'org-1'], [second.id, 'org-1']]);
      expect(firstButton!.getAttribute('aria-busy')).toBe('true');
      expect(secondButton!.getAttribute('aria-busy')).toBe('true');

      completions[0]!();
      await flushPromises();
      expect(secondButton!.disabled).toBe(true);
      completions[1]!();
      await flushPromises();
      expect(document.querySelector('[data-testid="operation-cancel-btn"]')).toBeNull();
    } finally {
      wrapper.unmount();
      list.mockReset();
      cancel.mockReset();
      clearToasts();
    }
  });
});
