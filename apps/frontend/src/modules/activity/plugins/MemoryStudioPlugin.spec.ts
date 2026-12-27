import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { actT } from '../activityI18n';
import MemoryStudioPlugin from './MemoryStudioPlugin.vue';

const exercise = { rounds: [{ id: 'first', gridSize: 2, previewMs: 500, pattern: [0] }] };

describe('Memory Studio', () => {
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
