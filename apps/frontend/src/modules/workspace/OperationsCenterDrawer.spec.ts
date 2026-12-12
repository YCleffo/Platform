import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { i18n } from '@/shared/i18n';
import { workspaceApi, type WorkspaceOperation } from '@/shared/api/workspaceApi';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';
import { useOperationsCenter } from './useOperationsCenter';

vi.mock('@/shared/api/workspaceApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/shared/api/workspaceApi')>();
  return { ...actual, workspaceApi: { ...actual.workspaceApi, listOperations: vi.fn() } };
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
    const list = vi.mocked(workspaceApi.listOperations);
    list.mockResolvedValue({ items: [operation], activeCount: 1, total: 1 });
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
      { attachTo: document.body, global: { plugins: [createPinia(), i18n] } },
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
});
