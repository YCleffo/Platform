import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppSearchEmptyAction from '@/shared/ui/feedback/AppSearchEmptyAction.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { educationApi } from '../api';
import DeviceAssignDialog from './DeviceAssignDialog.vue';

vi.mock('../workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school', revision: 0 }),
}));

afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

function mountAssignment() {
  return mount(DeviceAssignDialog, {
    attachTo: document.body,
    global: { plugins: [i18n] },
    props: {
      open: false,
      device: null,
      detailLoading: false,
      busy: false,
      assignAllowed: true,
      error: '',
    },
  });
}

function action(key: string) {
  const button = [...document.querySelectorAll('button')].find(
    (node) => node.textContent?.trim() === i18n.global.t(key),
  );
  if (!button) throw new Error(`Missing action ${key}`);
  return button;
}

const student = { id: 'abc', name: 'Alex', personId: 'a', createdAt: '2026-03-08T12:00:00Z' };
const page = { items: [student], limit: 50, offset: 0, nextOffset: null };

it('keeps single-page search local to the dialog and clears a hidden assignment on no matches', async () => {
  const list = vi
    .spyOn(educationApi, 'students')
    .mockResolvedValueOnce(page)
    .mockResolvedValueOnce({ ...page, items: [] })
    .mockResolvedValueOnce(page);
  const wrapper = mountAssignment();
  try {
    await flushPromises();
    expect(list).not.toHaveBeenCalled();
    await wrapper.setProps({ open: true });
    await flushPromises();
    const input = wrapper.getComponent(AppSearchField).get('input');
    document.querySelector<HTMLButtonElement>('.edu-roster-item')!.click();
    await flushPromises();
    expect(action('education.startPreparation').disabled).toBe(false);
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await input.setValue('  Nobody ');
    await vi.runOnlyPendingTimersAsync();
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 0, expect.any(AbortSignal), 'Nobody');
    expect(document.querySelector('.app-empty')?.textContent).toContain(
      i18n.global.t('education.noSearchResults'),
    );
    expect(action('education.startPreparation').disabled).toBe(true);
    const reset = wrapper.getComponent(AppSearchEmptyAction);
    expect(reset.props('pageSearch')).toBe(false);
    await reset.get('button').trigger('click');
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 0, expect.any(AbortSignal), '');
    expect(document.getElementById('roster-search')).toBe(input.element);
    expect(document.querySelector('.edu-roster-item')?.textContent).toContain(student.name);
    expect(action('education.startPreparation').disabled).toBe(true);
  } finally {
    wrapper.unmount();
  }
});

it('does not announce an empty roster while there is another page of candidates', async () => {
  vi.spyOn(educationApi, 'students')
    .mockResolvedValueOnce({ ...page, items: [], nextOffset: 50 })
    .mockResolvedValueOnce({ ...page, items: [], offset: 50 });
  const wrapper = mountAssignment();
  try {
    await wrapper.setProps({ open: true });
    await flushPromises();
    expect(document.querySelector('.app-empty')).toBeNull();
    action('education.loadMore').click();
    await flushPromises();
    expect(document.querySelector('.app-empty')?.textContent).toContain(
      i18n.global.t('education.noPeople'),
    );
    expect(wrapper.findComponent(AppSearchEmptyAction).exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('loads subsequent roster pages on demand and sends the selected student ID', async () => {
  const list = vi
    .spyOn(educationApi, 'students')
    .mockResolvedValueOnce({ ...page, nextOffset: 50 })
    .mockResolvedValueOnce({
      ...page,
      items: [{ ...student, id: 'xyz', name: 'Sam' }],
      offset: 50,
    });
  const wrapper = mountAssignment();
  try {
    await wrapper.setProps({ open: true });
    await flushPromises();
    expect(list).toHaveBeenCalledTimes(1);
    action('education.loadMore').click();
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 50, expect.any(AbortSignal), '');
    const entries = document.querySelectorAll<HTMLButtonElement>('.edu-roster-item');
    expect(entries).toHaveLength(2);
    entries.item(1).click();
    await flushPromises();
    action('education.startPreparation').click();
    expect(wrapper.emitted('assign')).toEqual([['xyz']]);
  } finally {
    wrapper.unmount();
  }
});
