import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppSearchEmptyAction from '@/shared/ui/feedback/AppSearchEmptyAction.vue';
import ClassroomManagerDialog from './ClassroomManagerDialog.vue';

function formFor(id: string): HTMLFormElement {
  const input = document.getElementById(id) as HTMLInputElement | null;
  if (!input?.form) throw new Error(`Expected an embedded form for ${id}`);
  return input.form;
}

function submit(form: HTMLFormElement): void {
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

const classroom = {
  id: 'classroom',
  name: 'Existing classroom',
  createdAt: '2026-11-14T12:00:00Z',
};
function mountManager(editingId: string | null = null) {
  return mount(ClassroomManagerDialog, {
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
      editingId,
      newName: ' ',
      editingName: ' ',
      search: '',
      showArchived: false,
    },
  });
}

describe('classroom management forms', () => {
  it('keeps classroom search available on a single page and can reset an empty result locally', async () => {
    const wrapper = mountManager();
    try {
      await flushPromises();
      const input = document.getElementById('classroom-search');
      expect(input).toBeInstanceOf(HTMLInputElement);
      expect(document.querySelector('.app-pagination')).toBeNull();
      await wrapper.setProps({ classrooms: [], search: 'missing', showArchived: true });
      expect(document.querySelector('.app-empty')?.textContent).toContain(
        i18n.global.t('education.noSearchResults'),
      );
      const reset = wrapper.getComponent(AppSearchEmptyAction);
      expect(reset.props('pageSearch')).toBe(false);
      await reset.get('button').trigger('click');
      expect(wrapper.emitted('update:search')).toEqual([['']]);
      expect(wrapper.emitted('update:showArchived')).toBeUndefined();
      await wrapper.setProps({ classrooms: [classroom], search: '' });
      expect(document.getElementById('classroom-search')).toBe(input);
      expect(document.body.textContent).toContain(classroom.name);
      await wrapper.setProps({ classrooms: [] });
      expect(document.querySelector('.app-empty')?.textContent).toContain(
        i18n.global.t('education.noClassrooms'),
      );
      expect(wrapper.findComponent(AppSearchEmptyAction).exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('blocks empty or busy commands and sends the selected classroom when renaming', async () => {
    const wrapper = mountManager(classroom.id);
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
