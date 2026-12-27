import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { actT } from '../activityI18n';
import MemoryStudioPlugin from './MemoryStudioPlugin.vue';

const exercise = { rounds: [{ id: 'first', gridSize: 2, previewMs: 500, pattern: [0] }] };

describe('Memory Studio', () => {
  it('uses stored sequence numbers with gaps and previews cells in server order', async () => {
    vi.useFakeTimers();
    const first = { id: 'a', sequence: 1, gridSize: 2, previewMs: 800, pattern: [2, 0] };
    const last = { ...first, id: 'b', sequence: 3 };
    const wrapper = mount(MemoryStudioPlugin, {
      props: { exercise: { mode: 'sequence', rounds: [first, last] } },
    });
    try {
      const shown = () =>
        wrapper
          .findAllComponents(AppButton)
          .flatMap((cell, index) => (cell.props('variant') === 'primary' ? [index] : []));
      expect(shown()).toEqual([2]);
      expect(wrapper.get('strong').text()).toBe(actT('memoryRound', { number: 1 }));
      await vi.advanceTimersByTimeAsync(400);
      expect(shown()).toEqual([0]);
      await vi.advanceTimersByTimeAsync(400);
      await wrapper.get('.uact-mem__cell').trigger('click');
      await wrapper.get('button:not(.uact-mem__cell)').trigger('click');
      expect(wrapper.get('strong').text()).toBe(actT('memoryRound', { number: 3 }));
      expect(shown()).toEqual([2]);
      await vi.advanceTimersByTimeAsync(800);
      await wrapper.get('.uact-mem__cell').trigger('click');
      await wrapper.get('button:not(.uact-mem__cell)').trigger('click');
      expect(wrapper.emitted('submit')).toEqual([[{ answers: { a: [0], b: [0] } }, {}]]);
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('names cells, prevents preview answers and submits only the final selection', async () => {
    vi.useFakeTimers();
    const wrapper = mount(MemoryStudioPlugin, { props: { exercise } });
    try {
      const cells = wrapper.findAll<HTMLButtonElement>('.uact-mem__cell');
      expect(cells).toHaveLength(4);
      expect(cells.every((cell) => cell.element.disabled)).toBe(true);
      expect(cells[2]!.attributes('aria-label')).toBe(actT('memoryCell', { row: 2, column: 1 }));
      await cells[0]!.trigger('click');
      expect(wrapper.emitted('update:submission')).toBeUndefined();
      await vi.advanceTimersByTimeAsync(500);
      expect(cells.every((cell) => !cell.element.disabled)).toBe(true);
      await cells[2]!.trigger('click');
      expect(cells[2]!.attributes('aria-pressed')).toBe('true');
      await cells[2]!.trigger('click');
      expect(cells[2]!.attributes('aria-pressed')).toBe('false');
      await cells[0]!.trigger('click');
      const answer = [{ answers: { first: [0] } }, {}];
      expect(wrapper.emitted('update:submission')?.at(-1)).toEqual(answer);
      await wrapper.get('button:not(.uact-mem__cell)').trigger('click');
      expect(wrapper.emitted('submit')).toEqual([answer]);
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });
});
