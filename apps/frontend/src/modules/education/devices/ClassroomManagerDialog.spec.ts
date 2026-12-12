import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import ClassroomManagerDialog from './ClassroomManagerDialog.vue';

function formFor(id: string): HTMLFormElement {
  const input = document.getElementById(id) as HTMLInputElement | null;
  if (!input?.form) throw new Error(`Expected an embedded form for ${id}`);
  return input.form;
}

function submit(form: HTMLFormElement): void {
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

describe('classroom management forms', () => {
  it('blocks empty or busy commands and sends the selected classroom when renaming', async () => {
    const classroom = {
      id: 'classroom',
      name: 'Existing classroom',
      createdAt: '2026-11-14T12:00:00Z',
    };
    const wrapper = mount(ClassroomManagerDialog, {
      attachTo: document.body,
      global: { plugins: [i18n] },
      props: {
        open: true,
        classrooms: [classroom],
        loading: false,
        listError: null,
        error: '',
        busy: false,
        offset: 0,
        nextOffset: null,
        editingId: classroom.id,
        newName: ' ',
        editingName: ' ',
        search: '',
        showArchived: false,
      },
    });
    try {
      await flushPromises();
      const createForm = formFor('new-classroom-name');
      const renameForm = formFor('rename-classroom');
      submit(createForm);
      submit(renameForm);
      expect(wrapper.emitted('create')).toBeUndefined();
      expect(wrapper.emitted('rename')).toBeUndefined();

      await wrapper.setProps({ newName: 'New classroom', editingName: 'Renamed classroom' });
      submit(createForm);
      submit(renameForm);
      expect(wrapper.emitted('create')).toEqual([[]]);
      expect(wrapper.emitted('rename')).toEqual([[classroom]]);

      await wrapper.setProps({ busy: true });
      submit(createForm);
      submit(renameForm);
      expect(wrapper.emitted('create')).toHaveLength(1);
      expect(wrapper.emitted('rename')).toHaveLength(1);
    } finally {
      wrapper.unmount();
    }
  });
});
