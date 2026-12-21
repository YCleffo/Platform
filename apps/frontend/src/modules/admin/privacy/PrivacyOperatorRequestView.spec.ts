import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { reactive } from 'vue';
import { i18n } from '@/shared/i18n';
import { coreAdminSession } from '@/core/admin/session';
import { privacyOperator } from '@/shared/api/core/privacyOperator';
import { ApiError, NetworkError } from '@/shared/api/errors';
import type { OwnPrivacyRequest, PrivacyResponse } from '@/shared/api/core/privacy';
import PrivacyOperatorRequestView from './PrivacyOperatorRequestView.vue';
const permissions = reactive({ read: true, manage: true });
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({
    can: (permission: string) =>
      permission === 'core.privacy.requests.read' ? permissions.read : permissions.manage,
  }),
}));
vi.mock('@/shared/api/core/privacyOperator', async (original) => ({
  ...(await original<typeof import('@/shared/api/core/privacyOperator')>()),
  privacyOperator: { get: vi.fn(), blocks: vi.fn(), options: vi.fn(), response: vi.fn() },
}));
const id = '01900000-0000-7000-8000-000000000001';
const person = '01900000-0000-7000-8000-000000000002';
const row: OwnPrivacyRequest = {
  id,
  subjectPersonId: person,
  representationId: null,
  intakeChannel: 'paper',
  requestType: 'access',
  status: 'in_progress',
  submittedAt: '2026-11-04',
  completedAt: null,
  resolutionCode: null,
  deadlines: [],
};
const document = {
  schemaVersion: '1',
  subjectPersonId: person,
  generatedAt: '2026-11-04',
  sections: [{ data: 'owned private payload' }],
};
const payload: PrivacyResponse = { raw: JSON.stringify(document), document };
function deferred<T>() {
  let resolve!: (v: T) => void;
  const promise = new Promise<T>((yes) => {
    resolve = yes;
  });
  return { resolve, promise };
}
let wrapper: VueWrapper | undefined;
async function setup() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: '/admin/privacy/requests/:id',
        name: 'admin-privacy-request',
        component: PrivacyOperatorRequestView,
      },
      { path: '/admin/privacy', name: 'admin-privacy', component: { template: '<div />' } },
    ],
  });
  await router.push('/admin/privacy/requests/' + id);
  await router.isReady();
  wrapper = mount(PrivacyOperatorRequestView, {
    attachTo: globalThis.document.body,
    global: { plugins: [router, i18n] },
  });
  await flushPromises();
  return router;
}
async function issue() {
  const button = wrapper!.findAll('button').find((b) => b.text() === 'Issue response');
  expect(button).toBeDefined();
  await button!.trigger('click');
  await flushPromises();
  globalThis.document.querySelector<HTMLInputElement>('#op-action-ack')!.click();
  await flushPromises();
  const confirm = Array.from(
    globalThis.document.querySelectorAll<HTMLButtonElement>('[role=dialog] button'),
  ).find((b) => b.textContent?.trim() === 'Issue response');
  expect(confirm?.disabled).toBe(false);
  confirm!.click();
  await flushPromises();
}
beforeEach(() => {
  vi.resetAllMocks();
  permissions.read = true;
  permissions.manage = true;
  coreAdminSession.clear();
  i18n.global.locale.value = 'en';
  vi.mocked(privacyOperator.get).mockResolvedValue({ ...row });
  vi.mocked(privacyOperator.blocks).mockResolvedValue([]);
  vi.mocked(privacyOperator.options).mockResolvedValue([]);
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  vi.restoreAllMocks();
});
describe('operator request races and issuance', () => {
  it('removes the record and aborts issuance when read access is revoked in the current session', async () => {
    const pending = deferred<PrivacyResponse>();
    vi.mocked(privacyOperator.response).mockReturnValue(pending.promise);
    await setup();
    expect(wrapper!.get('.app-entity-page h1').text()).toBe('Access to personal data');
    await issue();
    const signal = vi.mocked(privacyOperator.response).mock.calls[0]![1];
    permissions.read = false;
    await flushPromises();
    pending.resolve(payload);
    await flushPromises();
    expect(signal.aborted).toBe(true);
    expect(wrapper!.text()).not.toContain(row.id);
    expect(globalThis.document.body.textContent).not.toContain('owned private payload');
    expect(globalThis.document.querySelector('[role=dialog]')).toBeNull();
    expect(wrapper!.get('[role=alert]').text()).toContain('Access denied');
  });
  it('does not offer operator issuance for an online subject request', async () => {
    vi.mocked(privacyOperator.get).mockResolvedValue({ ...row, intakeChannel: null });
    await setup();
    expect(wrapper!.findAll('button').some((b) => b.text() === 'Issue response')).toBe(false);
    expect(wrapper!.text()).toContain(
      'Operator delivery is available for verified offline intake.',
    );
  });
  it('cannot replace a new route with an old request response', async () => {
    const pending = deferred<OwnPrivacyRequest>();
    const next = { ...row, id: '01900000-0000-7000-8000-000000000003', requestType: 'export' };
    vi.mocked(privacyOperator.get).mockReturnValueOnce(pending.promise).mockResolvedValueOnce(next);
    const router = await setup();
    await router.push('/admin/privacy/requests/' + next.id);
    await flushPromises();
    pending.resolve(row);
    await flushPromises();
    expect(wrapper!.text()).toContain(next.id);
    expect(wrapper!.text()).not.toContain(row.id);
  });
  it('aborts a document on session change and discards its late contents', async () => {
    const pending = deferred<PrivacyResponse>();
    vi.mocked(privacyOperator.response).mockReturnValue(pending.promise);
    await setup();
    await issue();
    const signal = vi.mocked(privacyOperator.response).mock.calls[0]![1];
    coreAdminSession.clear();
    pending.resolve(payload);
    await flushPromises();
    expect(signal.aborted).toBe(true);
    expect(globalThis.document.body.textContent).not.toContain('owned private payload');
    expect(globalThis.document.querySelector('[role=dialog]')).toBeNull();
  });
  it('retains the exact issued document if the metadata reload fails', async () => {
    vi.mocked(privacyOperator.get)
      .mockResolvedValueOnce({ ...row })
      .mockRejectedValueOnce(new ApiError(503, 'unavailable', 'Unavailable'));
    vi.mocked(privacyOperator.response).mockResolvedValue(payload);
    const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:private');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    await setup();
    await issue();
    expect(globalThis.document.body.textContent).toContain('owned private payload');
    Array.from(globalThis.document.querySelectorAll<HTMLButtonElement>('[role=dialog] button'))
      .find((b) => b.textContent?.trim() === 'Save JSON file')!
      .click();
    await flushPromises();
    expect(create).toHaveBeenCalledTimes(1);
    expect((create.mock.calls[0]![0] as Blob).size).toBe(new Blob([payload.raw]).size);
  });
  it('blocks another issuance after an unknown outcome until explicit status review', async () => {
    vi.mocked(privacyOperator.response).mockRejectedValue(new NetworkError());
    await setup();
    await issue();
    Array.from(globalThis.document.querySelectorAll<HTMLButtonElement>('[role=dialog] button'))
      .find((b) => b.textContent?.trim() === 'Cancel')!
      .click();
    await flushPromises();
    expect(
      wrapper!
        .findAll('button')
        .find((b) => b.text() === 'Issue response')!
        .attributes('disabled'),
    ).toBeDefined();
    vi.mocked(privacyOperator.get).mockResolvedValue({ ...row, status: 'completed' });
    await wrapper!.get('button[aria-label="Refresh"]').trigger('click');
    await flushPromises();
    expect(wrapper!.findAll('button').some((b) => b.text() === 'Issue response')).toBe(false);
    expect(privacyOperator.response).toHaveBeenCalledTimes(1);
  });
});
