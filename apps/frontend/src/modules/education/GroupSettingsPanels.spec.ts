import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import GroupLinksPanel from './GroupLinksPanel.vue';
import GroupTeachersPanel from './GroupTeachersPanel.vue';

const api = vi.hoisted(() => ({
  groupLinks: vi.fn(),
  setGroupLink: vi.fn(),
  groupTeachers: vi.fn(),
  assignTeachers: vi.fn(),
}));
vi.mock('./api', () => ({ educationApi: api }));
vi.mock('./workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school', revision: 1 }),
}));

const global = { plugins: [i18n] };
let wrapper: VueWrapper;

beforeEach(() => {
  vi.resetAllMocks();
  api.groupLinks.mockResolvedValue({ items: [], offset: 0, limit: 50, nextOffset: null });
  api.groupTeachers.mockResolvedValue({
    canAssign: true,
    items: [
      { accountId: 'assigned', name: 'Assigned', assigned: true },
      { accountId: 'available', name: 'Available', assigned: false },
    ],
  });
});
afterEach(() => wrapper?.unmount());

describe('embedded group forms', () => {
  it('only submits a linked group after the authorized user has selected a target', async () => {
    wrapper = mount(GroupLinksPanel, {
      props: { groupId: 'source', archived: false, canManage: false },
      global: {
        ...global,
        stubs: {
          RouterLink: true,
          EducationGroupPicker: {
            template:
              '<button type="button" @click="$emit(\'update:selection\', { id: \'target\' })" />',
          },
        },
      },
    });
    await flushPromises();
    expect(wrapper.findComponent(AppFormPage).exists()).toBe(false);
    await wrapper.setProps({ canManage: true });
    await wrapper.get('header button').trigger('click');

    expect(wrapper.findComponent(AppFormPage).exists()).toBe(true);
    expect(wrapper.get('.app-form-actions button[type="submit"]').attributes('disabled')).toBeDefined();
    await wrapper.get('form').trigger('submit');
    expect(api.setGroupLink).not.toHaveBeenCalled();

    await wrapper.get('#education-link-target').trigger('click');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(api.setGroupLink).toHaveBeenCalledExactlyOnceWith('school', 'source', 'target', true);
    expect(wrapper.findComponent(AppFormPage).exists()).toBe(false);
  });

  it('hides teacher actions and rejects a submit when the group becomes read-only', async () => {
    wrapper = mount(GroupTeachersPanel, { props: { groupId: 'group' }, global });
    await flushPromises();
    expect(wrapper.findComponent(AppFormPage).exists()).toBe(true);
    await wrapper.get('#teacher-available').setValue(true);
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(api.assignTeachers).toHaveBeenCalledExactlyOnceWith('school', 'group', [
      'assigned',
      'available',
    ]);

    await wrapper.setProps({ archived: true });
    expect(wrapper.find('form .app-form-actions').exists()).toBe(false);
    expect(wrapper.find('#teacher-available').exists()).toBe(false);
    expect(wrapper.get('#teacher-assigned').attributes('disabled')).toBeDefined();
    await wrapper.get('form').trigger('submit');
    expect(api.assignTeachers).toHaveBeenCalledTimes(1);
  });
});
