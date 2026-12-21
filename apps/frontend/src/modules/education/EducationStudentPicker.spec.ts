import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import type { Student, Page } from './educationTypes';
import { educationApi } from './api';
import EducationStudentPicker from './EducationStudentPicker.vue';

const workspace = reactive({ organizationId: 'school', revision: 1 });
vi.mock('./workspace', () => ({ useEducationWorkspace: () => workspace }));
vi.mock('./api', () => ({ educationApi: { students: vi.fn(), groupStudents: vi.fn() } }));

function page(names: string[], offset = 0, nextOffset: number | null = null): Page<Student> {
  return {
    items: names.map((name) => ({ id: name.toLowerCase(), personId: 'person-' + name, name })),
    offset,
    nextOffset,
    limit: 50,
  };
}

function open(multiple = false) {
  return mount(EducationStudentPicker, {
    global: { plugins: [i18n] },
    props: { modelValue: multiple ? [] : '', label: 'Student', multiple },
  });
}

beforeEach(() => {
  vi.useFakeTimers();
  workspace.organizationId = 'school';
});
afterEach(() => {
  vi.useRealTimers();
  vi.resetAllMocks();
});

describe('Education student picker', () => {
  it('keeps selection keys out of participant labels even for historical students', async () => {
    vi.mocked(educationApi.students).mockResolvedValue({
      ...page([]),
      items: [{ id: 'hidden-id', personId: 'private-person', name: '' }],
    });
    const wrapper = open();
    try {
      await wrapper.setProps({
        modelValue: 'hidden-id',
        historical: [
          { id: 'former', name: '' },
          { id: 'student', name: 'Alias' },
        ],
      });
      await flushPromises();
      const label = i18n.global.t('common.nameMissing');
      const dropdown = wrapper.getComponent(AppDropdown);
      expect(dropdown.props()).toMatchObject({
        options: [
          { value: 'hidden-id', label },
          { value: 'former', label },
          { value: 'student', label: 'Alias' },
        ],
      });
      expect(wrapper.text()).toContain(label);
      expect(wrapper.text()).not.toContain('hidden-id');
      await wrapper.setProps({ modelValue: 'unloaded-id' });
      expect(wrapper.text()).not.toContain('unloaded-id');
      dropdown.vm.$emit('update:modelValue', 'former');
      expect(wrapper.emitted('update:modelValue')).toEqual([['former']]);
    } finally {
      wrapper.unmount();
    }
  });

  it('uses server search, appends matching pages and keeps selected labels across searches', async () => {
    const students = vi
      .mocked(educationApi.students)
      .mockResolvedValueOnce(page(['Sam']))
      .mockResolvedValueOnce(page(['Ada'], 0, 50))
      .mockResolvedValueOnce(page(['Adam'], 50))
      .mockResolvedValueOnce(page(['Max']));
    const wrapper = open(true);
    try {
      await flushPromises();
      const dropdown = wrapper.getComponent(AppDropdown);
      expect(dropdown.props()).toMatchObject({ searchable: 'remote' });
      dropdown.vm.$emit('search', 'A');
      dropdown.vm.$emit('search', ' Ad ');
      await vi.advanceTimersByTimeAsync(250);
      expect(students).toHaveBeenCalledTimes(2);
      expect(students).toHaveBeenLastCalledWith('school', 0, expect.any(AbortSignal), 'Ad');
      expect(dropdown.props()).toMatchObject({ options: [{ label: 'Ada' }] });
      dropdown.vm.$emit('more');
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(students).toHaveBeenCalledTimes(3);
      expect(students).toHaveBeenLastCalledWith('school', 50, expect.any(AbortSignal), 'Ad');
      expect(dropdown.props()).toMatchObject({
        options: [{ label: 'Ada' }, { label: 'Adam' }],
        more: undefined,
      });
      await wrapper.setProps({ modelValue: ['adam'] });
      dropdown.vm.$emit('search', 'Max');
      await vi.advanceTimersByTimeAsync(250);
      expect(students).toHaveBeenLastCalledWith('school', 0, expect.any(AbortSignal), 'Max');
      expect(dropdown.props()).toMatchObject({ options: [{ label: 'Max' }] });
      expect(wrapper.text()).toContain('Adam');
    } finally {
      wrapper.unmount();
    }
  });

  it('cancels stale searches, clears the old workspace, and never queries the full school for a group', async () => {
    let finish!: (result: Page<Student>) => void;
    const students = vi
      .mocked(educationApi.students)
      .mockResolvedValueOnce(page(['Ann']))
      .mockReturnValueOnce(
        new Promise((resolve) => {
          finish = resolve;
        }),
      )
      .mockResolvedValueOnce(page(['Lee']));
    const roster = vi
      .mocked(educationApi.groupStudents)
      .mockResolvedValueOnce(page(['Noah'], 0, 50))
      .mockResolvedValueOnce(page(['Maya'], 0, 50))
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(page(['Mary'], 50))
      .mockResolvedValueOnce(page(['Noah'], 0, 50))
      .mockResolvedValueOnce(page(['Other']));
    const wrapper = open();
    try {
      await flushPromises();
      await wrapper.setProps({ modelValue: 'ann' });
      expect(wrapper.text()).toContain('Ann');
      wrapper.getComponent(AppDropdown).vm.$emit('search', 'Jane');
      await vi.advanceTimersByTimeAsync(250);
      const signal = students.mock.calls[1]![2];
      workspace.organizationId = 'other';
      await flushPromises();
      expect(signal?.aborted).toBe(true);
      expect(wrapper.text()).not.toContain('Ann');
      expect(wrapper.emitted('update:modelValue')).toEqual([['']]);
      expect(students).toHaveBeenLastCalledWith('other', 0, expect.any(AbortSignal), '');
      finish(page(['Jane']));
      await flushPromises();
      expect(wrapper.getComponent(AppDropdown).props()).toMatchObject({
        options: [{ label: 'Lee' }],
      });
      await wrapper.setProps({ groupId: 'group' });
      await flushPromises();
      const dropdown = wrapper.getComponent(AppDropdown);
      expect(roster).toHaveBeenCalledWith('other', 'group', 0, expect.any(AbortSignal), '');
      expect(dropdown.props()).toMatchObject({ searchable: 'remote' });
      dropdown.vm.$emit('search', 'Ma');
      await vi.advanceTimersByTimeAsync(250);
      expect(roster).toHaveBeenLastCalledWith('other', 'group', 0, expect.any(AbortSignal), 'Ma');
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(dropdown.props()).toMatchObject({ options: [{ label: 'Maya' }] });
      wrapper.getComponent(AppContentState).vm.$emit('retry');
      await flushPromises();
      expect(roster).toHaveBeenLastCalledWith('other', 'group', 50, expect.any(AbortSignal), 'Ma');
      expect(dropdown.props()).toMatchObject({ options: [{ label: 'Maya' }, { label: 'Mary' }] });
      await wrapper.setProps({ modelValue: 'mary' });
      dropdown.vm.$emit('search', '');
      await flushPromises();
      expect(roster).toHaveBeenLastCalledWith('other', 'group', 0, expect.any(AbortSignal), '');
      expect(wrapper.text()).toContain('Mary');
      dropdown.vm.$emit('search', 'old group');
      await wrapper.setProps({ groupId: 'new-group', modelValue: '' });
      await vi.advanceTimersByTimeAsync(250);
      expect(roster).toHaveBeenLastCalledWith('other', 'new-group', 0, expect.any(AbortSignal), '');
      expect(wrapper.text()).not.toContain('Mary');
      expect(students).toHaveBeenCalledTimes(3);
    } finally {
      wrapper.unmount();
    }
  });
});
