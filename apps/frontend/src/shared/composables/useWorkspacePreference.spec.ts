import { createPinia, disposePinia } from 'pinia';
import { effectScope, nextTick, ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { createPreferenceStore, useAccountPreference } from './useWorkspacePreference';

describe('account display preferences', () => {
  it('shares a read and writes the latest choice without showing a former scope', async () => {
    const epoch = ref(1);
    const organization = ref('alpha');
    let finishRead!: (value: [string, unknown][]) => void;
    let finishWrite!: () => void;
    const read = vi.fn((scope: string | null) =>
      scope === 'alpha'
        ? new Promise<[string, unknown][]>((resolve) => {
            finishRead = resolve;
          })
        : Promise.resolve<[string, unknown][]>([['rows', 50]]),
    );
    const save = vi
      .fn()
      .mockImplementationOnce(
        () =>
          new Promise<void>((resolve) => {
            finishWrite = resolve;
          }),
      )
      .mockResolvedValue(undefined);
    const pinia = createPinia();
    const store = createPreferenceStore('displayPreferenceTest', epoch, { read, save })(pinia);
    const lifetime = effectScope();
    const [rows, sidebar, localSidebar] = lifetime.run(() => [
      useAccountPreference(
        store,
        epoch,
        () => 'rows',
        (value) => (typeof value === 'number' ? value : 25),
        () => organization.value,
      ),
      useAccountPreference(
        store,
        epoch,
        () => 'sidebar',
        (value) => value === true,
        () => organization.value,
      ),
      useAccountPreference(
        store,
        epoch,
        () => undefined,
        (value) => value === true,
        () => organization.value,
      ),
    ])!;

    try {
      expect(read).toHaveBeenCalledTimes(1);
      rows.value.value = 10;
      rows.value.value = 100;
      expect(rows.value.value).toBe(100);
      expect(save).toHaveBeenCalledTimes(1);
      finishRead([
        ['rows', 25],
        ['sidebar', true],
      ]);
      await flushPromises();
      expect(rows.value.value).toBe(100);
      expect(sidebar.value.value).toBe(true);
      localSidebar.value.value = true;
      expect(localSidebar.value.value).toBe(true);
      expect(save).toHaveBeenCalledTimes(1);
      organization.value = 'beta';
      expect(rows.value.value).toBe(25);
      expect(sidebar.value.value).toBe(false);
      expect(localSidebar.value.value).toBe(false);
      await nextTick();
      finishWrite();
      await flushPromises();
      expect(save).toHaveBeenLastCalledWith('alpha', 'rows', 100, expect.any(AbortSignal));
      expect(rows.value.value).toBe(50);
      epoch.value += 1;
      expect(rows.value.value).toBe(25);
      await flushPromises();
      expect(read).toHaveBeenCalledTimes(3);
    } finally {
      lifetime.stop();
      disposePinia(pinia);
    }
  });
});
