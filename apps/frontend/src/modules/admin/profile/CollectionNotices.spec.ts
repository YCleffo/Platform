import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { i18n } from '@/shared/i18n';
import CollectionNotices from './CollectionNotices.vue';

const subject = '01900000-0000-7000-8000-000000000011';
const path = '/core/persons/' + subject + '/collection-notices';
const notice = {
  id: '01900000-0000-7000-8000-000000000022',
  source: 'administrator',
  purpose: 'identity',
  basis: 'test',
  collectedAt: '2026-03-25T12:00:00Z',
  version: 'v2',
  sha256: 'a'.repeat(64),
  text: 'Synthetic notice <em>text</em>',
};
let wrapper: VueWrapper;
function render() {
  wrapper = mount(CollectionNotices, {
    props: { offlineSubject: subject },
    attachTo: document.body,
    global: { plugins: [i18n] },
  });
}
beforeEach(() => {
  coreAdminSession.clear();
  i18n.global.locale.value = 'en';
});
afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
});

it('records the displayed version and evidence only after an explicit offline action', async () => {
  const get = vi
    .spyOn(coreAdminHttp, 'get')
    .mockResolvedValueOnce({ items: [notice] })
    .mockResolvedValue({ items: [] });
  const submit = vi.spyOn(coreAdminHttp, 'post').mockResolvedValue({ issued: true });
  render();
  await flushPromises();
  expect(get.mock.calls[0]?.[0]).toBe(path);
  expect(wrapper.text()).toContain(notice.text);
  expect(wrapper.find('em').exists()).toBe(false);
  expect(submit).not.toHaveBeenCalled();
  const button = wrapper.findAll('button').find((item) => item.text().includes('Record delivery'))!;
  const input = wrapper.get('input');
  expect(input.attributes('id')).toBeTruthy();
  expect(button.attributes('disabled')).toBeDefined();
  await input.setValue('invalid');
  expect(button.attributes('disabled')).toBeDefined();
  await input.setValue('paper://test');
  await button.trigger('click');
  await button.trigger('click');
  await flushPromises();
  expect(submit).toHaveBeenCalledTimes(1);
  expect(submit.mock.calls[0]?.slice(0, 2)).toEqual([
    path + '/' + notice.id + '/issue',
    { version: notice.version, sha256: notice.sha256, evidenceReference: 'paper://test' },
  ]);
  expect(wrapper.text()).not.toContain(notice.text);
  expect(wrapper.text()).toContain('Delivery recorded');
});

it('clears the former subject and ignores a late response after a subject switch', async () => {
  let finish!: (data: unknown) => void;
  const get = vi
    .spyOn(coreAdminHttp, 'get')
    .mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          finish = resolve;
        }),
    )
    .mockResolvedValue({ items: [] });
  render();
  await flushPromises();
  await wrapper.setProps({ offlineSubject: '01900000-0000-7000-8000-000000000033' });
  await flushPromises();
  finish({ items: [notice] });
  await flushPromises();
  expect(get).toHaveBeenCalledTimes(2);
  expect(wrapper.text()).not.toContain(notice.text);
});

it('keeps an unconfirmed delivery visible and clears evidence on sign out', async () => {
  vi.spyOn(coreAdminHttp, 'get').mockResolvedValue({ items: [notice] });
  vi.spyOn(coreAdminHttp, 'post').mockResolvedValue({ issued: false });
  render();
  await flushPromises();
  await wrapper.get('input').setValue('vault://test');
  await wrapper
    .findAll('button')
    .find((item) => item.text().includes('Record delivery'))!
    .trigger('click');
  await flushPromises();
  expect(wrapper.text()).toContain(notice.text);
  expect(wrapper.text()).not.toContain('Delivery recorded');
  expect(wrapper.find('[role="alert"]').exists()).toBe(true);
  coreAdminSession.clear();
  await flushPromises();
  expect(wrapper.find('input').exists()).toBe(false);
  expect(wrapper.text()).not.toContain(notice.text);
});
