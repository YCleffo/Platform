import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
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
    await new DOMWrapper(document.querySelector<HTMLButtonElement>('.edu-roster-item')!).trigger(
      'click',
    );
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
    vi.useRealTimers();
    wrapper.unmount();
  }
});

it('does not announce an empty roster while there is another page of candidates', async () => {
  let resolveNext!: (value: typeof page) => void;
  const next = new Promise<typeof page>((resolve) => {
    resolveNext = resolve;
  });
  const list = vi
    .spyOn(educationApi, 'students')
    .mockResolvedValueOnce({ ...page, items: [], nextOffset: 50 })
    .mockReturnValueOnce(next);
  const wrapper = mountAssignment();
  try {
    await wrapper.setProps({ open: true });
    await flushPromises();
    expect(document.querySelector('.app-empty')).toBeNull();
    const loadMore = action('education.loadMore');
    expect(loadMore.disabled).toBe(false);
    await new DOMWrapper(loadMore).trigger('click');
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 50, expect.any(AbortSignal), '');
    expect(document.querySelector('.app-empty')).toBeNull();
    resolveNext({ ...page, items: [], offset: 50 });
    await flushPromises();
    expect(document.querySelector('.app-empty')?.textContent).toContain(
      i18n.global.t('education.noPeople'),
    );
    expect(wrapper.findComponent(AppSearchEmptyAction).exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('continues a filtered roster before offering to clear a search with no results', async () => {
  const list = vi
    .spyOn(educationApi, 'students')
    .mockResolvedValueOnce(page)
    .mockResolvedValueOnce({ ...page, items: [], nextOffset: 50 })
    .mockResolvedValueOnce({ ...page, offset: 50 });
  const wrapper = mountAssignment();
  try {
    await wrapper.setProps({ open: true });
    await flushPromises();
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await wrapper.getComponent(AppSearchField).get('input').setValue('Alex');
    await vi.advanceTimersByTimeAsync(250);
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 0, expect.any(AbortSignal), 'Alex');
    expect(document.querySelector('.app-empty')).toBeNull();
    expect(wrapper.findComponent(AppSearchEmptyAction).exists()).toBe(false);
    await new DOMWrapper(action('education.loadMore')).trigger('click');
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 50, expect.any(AbortSignal), 'Alex');
    expect(document.querySelector('.edu-roster-item')?.textContent).toContain(student.name);
    expect(document.querySelector('.app-empty')).toBeNull();
  } finally {
    vi.useRealTimers();
    wrapper.unmount();
  }
});

it('shows a localized label for an unnamed pupil and assigns the original ID', async () => {
  vi.spyOn(educationApi, 'students').mockResolvedValue({
    ...page,
    items: [{ ...student, id: 'private-student', name: '' }],
  });
  const wrapper = mountAssignment();
  try {
    await wrapper.setProps({ open: true });
    await flushPromises();
    const item = document.querySelector<HTMLButtonElement>('.edu-roster-item')!;
    expect(item.textContent).toContain(i18n.global.t('common.nameMissing'));
    expect(item.textContent).not.toContain('private');
    await new DOMWrapper(item).trigger('click');
    await flushPromises();
    await new DOMWrapper(action('education.startPreparation')).trigger('click');
    expect(wrapper.emitted('assign')).toEqual([['private-student']]);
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
    await new DOMWrapper(action('education.loadMore')).trigger('click');
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith('school', 50, expect.any(AbortSignal), '');
    const entries = document.querySelectorAll<HTMLButtonElement>('.edu-roster-item');
    expect(entries).toHaveLength(2);
    await new DOMWrapper(entries.item(1)).trigger('click');
    await flushPromises();
    await new DOMWrapper(action('education.startPreparation')).trigger('click');
    expect(wrapper.emitted('assign')).toEqual([['xyz']]);
  } finally {
    wrapper.unmount();
  }
});
