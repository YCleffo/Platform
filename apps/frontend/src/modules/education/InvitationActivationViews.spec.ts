import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { reactive } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import InvitationActivationView from './InvitationActivationView.vue';

const mocks = vi.hoisted(() => ({
  auth: { isAuthenticated: true, login: vi.fn() },
  replace: vi.fn(),
  activateParent: vi.fn(),
  registerParent: vi.fn(),
  activateStudent: vi.fn(),
}));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => mocks.auth }));
vi.mock('@/core/admin/session', async () => {
  const { ref } = await import('vue');
  const epoch = ref(0);
  return {
    coreAdminSessionEpoch: epoch,
    coreAdminSession: {
      epoch: () => epoch.value,
      clear: () => {
        epoch.value++;
      },
    },
  };
});
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRouter: () => ({ replace: mocks.replace }),
}));
vi.mock('./api', () => ({ educationApi: { activateStudent: mocks.activateStudent } }));
vi.mock('./parent/api', () => ({
  parentApi: { activate: mocks.activateParent, register: mocks.registerParent },
}));

const global = { plugins: [i18n], stubs: ['RouterLink'] };
let wrapper: VueWrapper;

function pendingRequest() {
  let resolve!: () => void;
  let reject!: (error: unknown) => void;
  const promise = new Promise<void>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return { promise, resolve, reject };
}

beforeEach(() => {
  vi.resetAllMocks();
  mocks.auth = reactive({ isAuthenticated: true, login: vi.fn() });
});
afterEach(() => wrapper?.unmount());

describe('education invitation activation forms', () => {
  it('submits the student code once and renders invalid invitations as a form error', async () => {
    const response = pendingRequest();
    mocks.activateStudent.mockReturnValue(response.promise);
    wrapper = mount(InvitationActivationView, { global, props: { audience: 'student' } });
    expect(wrapper.findComponent(AppFormPage).exists()).toBe(true);
    await wrapper.get('#education-student-invite').setValue(' STUDENT ');

    await wrapper.get('form').trigger('submit');
    await wrapper.get('form').trigger('submit');
    expect(mocks.activateStudent).toHaveBeenCalledExactlyOnceWith(
      'STUDENT',
      expect.any(AbortSignal),
    );

    response.reject(new ApiError(410, 'invite_expired', 'Private detail'));
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toBe(i18n.global.t('education.invalidInvite'));
    expect(mocks.replace).not.toHaveBeenCalled();
  });

  it('aborts a parent invitation when the authenticated session changes', async () => {
    const response = pendingRequest();
    mocks.activateParent.mockReturnValue(response.promise);
    wrapper = mount(InvitationActivationView, { global, props: { audience: 'parent' } });
    expect(wrapper.findComponent(AppFormPage).exists()).toBe(true);
    await wrapper.get('#parent-invite-code').setValue(' PARENT ');
    await wrapper.get('form').trigger('submit');

    const [code, signal] = mocks.activateParent.mock.calls[0]!;
    expect(code).toBe('PARENT');
    coreAdminSession.clear();
    expect(signal.aborted).toBe(true);
    response.resolve();
    await flushPromises();

    expect(wrapper.get<HTMLInputElement>('#parent-invite-code').element.value).toBe('');
    expect(mocks.replace).not.toHaveBeenCalled();
  });

  it('continues registration through its own sign-in after accepting a guest invitation', async () => {
    mocks.auth.isAuthenticated = false;
    mocks.auth.login.mockImplementation(async () => {
      coreAdminSession.clear();
      mocks.auth.isAuthenticated = true;
    });
    wrapper = mount(InvitationActivationView, { global, props: { audience: 'parent' } });
    await wrapper.get('button').trigger('click');
    await wrapper.get('#parent-invite-code').setValue('PARENT');
    await wrapper.get('#parent-invite-email').setValue('parent@example.test');
    await wrapper.get('#parent-invite-password').setValue('fixture-password');
    await wrapper.get('#parent-invite-repeat').setValue('fixture-password');
    await wrapper.get('form').trigger('submit');
    await flushPromises();

    expect(mocks.registerParent).toHaveBeenCalledExactlyOnceWith(
      { code: 'PARENT', email: 'parent@example.test', password: 'fixture-password' },
      expect.any(AbortSignal),
    );
    expect(mocks.replace).toHaveBeenCalledExactlyOnceWith('/parent/home');
  });

  it('drops a late invitation and clears the code when moving between roles', async () => {
    const pending = pendingRequest();
    mocks.activateParent.mockReturnValue(pending.promise);
    wrapper = mount(InvitationActivationView, { global, props: { audience: 'parent' } });
    await wrapper.get('#parent-invite-code').setValue('PARENT');
    await wrapper.get('form').trigger('submit');
    await wrapper.setProps({ audience: 'student' });
    pending.resolve();
    await flushPromises();
    expect(mocks.activateParent.mock.calls[0]![1].aborted).toBe(true);
    expect(mocks.replace).not.toHaveBeenCalled();
    const input = wrapper.get<HTMLInputElement>('#education-student-invite');
    expect(input.element.value).toBe('');
    expect(input.attributes('maxlength')).toBe('64');
    await input.setValue(' STUDENT ');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(mocks.activateStudent).toHaveBeenCalledExactlyOnceWith(
      'STUDENT',
      expect.any(AbortSignal),
    );
    expect(mocks.replace).toHaveBeenCalledExactlyOnceWith('/student/home');
  });
});
