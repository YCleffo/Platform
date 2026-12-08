import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';
import { i18n } from '@/shared/i18n';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { studentSession } from './session';
import { storageApi } from './storage';
import StudentDocumentsView from './StudentDocumentsView.vue';
vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
vi.mock('../resources', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../resources')>()),
  useEducationError: () => () => 'Request failed',
}));
vi.mock('./storage', async (importOriginal) => ({
  ...(await importOriginal<typeof import('./storage')>()),
  storageApi: {
    space: vi.fn(),
    allFiles: vi.fn(),
    conflicts: vi.fn(),
    fileVersions: vi.fn(),
    restoreFile: vi.fn(),
    deleteFile: vi.fn(),
    renameFile: vi.fn(),
    resolveConflict: vi.fn(),
    uploadFile: vi.fn(),
  },
}));
const id = '11111111-2222-3333-4444-555555555555',
  org = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
const file = {
  id,
  path: 'projects/week1/code.txt',
  version: 2,
  sizeBytes: 3,
  sha256: 'a'.repeat(64),
  createdAt: '2026-03-08T10:00:00Z',
};
const stubs = { AppInput: true, AppDropdown: true, EducationState: true };
let wrapper: ReturnType<typeof mount> | null = null;
beforeEach(() => {
  vi.clearAllMocks();
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '2099-01-01T00:00:00Z',
    sessionExpiresAt: '2099-01-01T00:00:00Z',
    sessionId: id,
  });
  studentSession.organizationId = org;
  vi.mocked(storageApi.space).mockResolvedValue({
    id,
    studentId: id,
    maxFiles: 10,
    maxBytes: 1000,
    fileCount: 1,
    totalBytes: 3,
    createdAt: file.createdAt,
  });
  vi.mocked(storageApi.allFiles).mockResolvedValue([file]);
  vi.mocked(storageApi.conflicts).mockResolvedValue({
    items: [],
    offset: 0,
    limit: 50,
    nextOffset: null,
  });
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = null;
  coreAdminSession.clear();
  studentSession.organizationId = '';
});
describe('student documents', () => {
  it('opens without a teacher workspace and browses actual nested paths', async () => {
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    expect(storageApi.space).toHaveBeenCalledWith(org, expect.any(AbortSignal));
    const folderButton = wrapper
      .findAll('button')
      .find((button) => button.text().endsWith(': projects'));
    expect(folderButton).toBeDefined();
    await folderButton!.trigger('click');
    const child = wrapper.findAll('button').find((button) => button.text().endsWith(': week1'));
    await child!.trigger('click');
    expect(wrapper.text()).toContain('code.txt');
  });
  it('clears loaded documents and ignores a pending response after logout', async () => {
    let finish: (value: (typeof file)[]) => void = () => undefined;
    vi.mocked(storageApi.allFiles).mockImplementation(
      () =>
        new Promise((resolve) => {
          finish = resolve;
        }),
    );
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    coreAdminSession.clear();
    finish([file]);
    await flushPromises();
    expect(wrapper.text()).not.toContain('projects');
    expect(storageApi.allFiles).toHaveBeenCalledTimes(1);
  });
  it('shows API failures and permits retry without displaying a previous student list', async () => {
    vi.mocked(storageApi.allFiles).mockRejectedValueOnce(new NetworkError());
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('Request failed');
    expect(wrapper.text()).not.toContain('projects');
    await wrapper.get('[role="alert"] button').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('projects');
  });
  it('hides document data, actions and retry on 403 and opens a permitted scope', async () => {
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    expect(wrapper.text()).toContain('projects');
    vi.mocked(storageApi.space).mockRejectedValueOnce(new ApiError(403, 'forbidden', 'Forbidden'));
    await wrapper.get('button[aria-label="education.refresh"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[role="alert"]').text()).toContain('Access denied');
    expect(wrapper.text()).not.toContain('projects');
    expect(wrapper.find('input[type=file]').exists()).toBe(false);
    expect(wrapper.find('button').exists()).toBe(false);
    studentSession.organizationId = 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff';
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    expect(wrapper.find('input[type=file]').exists()).toBe(true);
  });
  it('retries a failed transfer with the original file and path without reopening the picker', async () => {
    vi.mocked(storageApi.uploadFile)
      .mockRejectedValueOnce(new Error('network'))
      .mockResolvedValueOnce({ path: 'submission.txt', version: 1, sha256: 'a'.repeat(64) });
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    const selectedFile = new File(['data'], 'submission.txt');
    const input = wrapper.get('input[type=file]');
    Object.defineProperty(input.element, 'files', { value: [selectedFile] });
    await input.trigger('change');
    await flushPromises();
    expect(wrapper.text()).toContain('Request failed');
    const retry = wrapper
      .findAll('button')
      .find((button) => button.text() === 'education.retryUpload');
    expect(retry).toBeDefined();
    await retry!.trigger('click');
    await flushPromises();
    expect(storageApi.uploadFile).toHaveBeenCalledTimes(2);
    expect(storageApi.uploadFile).toHaveBeenLastCalledWith(
      org,
      'submission.txt',
      selectedFile,
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain('education.uploaded');
    expect(wrapper.text()).not.toContain('education.retryUpload');
  });
});
