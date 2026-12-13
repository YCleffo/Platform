import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import type { Group } from './educationTypes';
import { educationApi } from './api';
import EducationGroupPicker from './EducationGroupPicker.vue';

const work = vi.hoisted(() => ({ organizationId: 'school', revision: 1 }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => work }));
vi.mock('./api', () => ({ educationApi: { groups: vi.fn() } }));

const first: Group = { id: 'shared00000000000001', name: 'Практикум', archivedAt: null };
const target: Group = { id: 'shared00000000000002', name: 'Практикум', archivedAt: null };
const other = Array.from({ length: 55 }, (_, index): Group => ({
  id: `group-${index}`,
  name: `Group ${index}`,
  archivedAt: null,
}));
const full = [...other, first, target];
beforeEach(() => {
  vi.useFakeTimers();
  i18n.global.locale.value = 'en';
  vi.mocked(educationApi.groups).mockImplementation(
    async (_org, offset = 0, _signal, filters = {}) => {
      const rows = full.filter(
        (row) =>
          (!filters.id || row.id === filters.id) &&
          (!filters.q || row.name.toLowerCase().includes(filters.q.toLowerCase())) &&
          row.id !== filters.excludeId,
      );
      return {
        items: rows.slice(offset, offset + 50),
        limit: 50,
        offset,
        nextOffset: rows.length > offset + 50 ? offset + 50 : null,
      };
    },
  );
});
afterEach(() => {
  vi.useRealTimers();
  vi.clearAllMocks();
});
describe('Education group selection', () => {
  it('resolves a preselected group beyond the first page and searches server-side with the same scope', async () => {
    const wrapper = mount(EducationGroupPicker, {
      attachTo: document.body,
      props: {
        id: 'find-group',
        modelValue: target.id,
        label: 'Group',
        excludeId: 'current',
        sameOwnerAs: 'current',
      },
      global: { plugins: [i18n] },
    });
    try {
      await flushPromises();
      expect(wrapper.get('#find-group').text()).toContain(target.id.slice(-12));
      expect(educationApi.groups).toHaveBeenCalledWith(
        'school',
        0,
        expect.any(AbortSignal),
        expect.objectContaining({
          activeOnly: true,
          id: target.id,
          excludeId: 'current',
          sameOwnerAs: 'current',
        }),
      );

      await wrapper.get('#find-group-search').setValue('практикум');
      await vi.advanceTimersByTimeAsync(300);
      await flushPromises();
      expect(educationApi.groups).toHaveBeenCalledWith(
        'school',
        0,
        expect.any(AbortSignal),
        expect.objectContaining({ q: 'практикум', activeOnly: true, sameOwnerAs: 'current' }),
      );
      await wrapper.get('#find-group').trigger('click');
      const menu = document.getElementById('find-group-menu');
      expect(menu?.textContent).toContain(first.id.slice(-12));
      expect(menu?.textContent).toContain(target.id.slice(-12));
      expect(menu?.textContent).not.toContain('Group 0');
    } finally {
      wrapper.unmount();
    }
  });
});
