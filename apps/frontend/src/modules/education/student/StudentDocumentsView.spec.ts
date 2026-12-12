import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';
import { i18n } from '@/shared/i18n';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { studentSession } from './session';
import { storageApi, type StorageDirectory } from './storage';
import StudentDocumentsToolbar from './StudentDocumentsToolbar.vue';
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
    directory: vi.fn(),
    conflicts: vi.fn(),
    fileVersions: vi.fn(),
    restoreFile: vi.fn(),
    deleteFile: vi.fn(),
    renameFile: vi.fn(),
    resolveConflict: vi.fn(),
    uploadFile: vi.fn(),
  },
}));
vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    subscribe: vi.fn(() => () => undefined),
    disconnect: vi.fn(),
  },
}));
const id = '11111111-2222-3333-4444-555555555555',
  org = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
const file = {
  id,
  path: 'projects/week1/code.txt',
  version: 2,
  sizeBytes: 1536,
  sha256: 'a'.repeat(64),
  createdAt: '2026-03-08T10:00:00Z',
};
const stubs = { AppInput: true, AppDropdown: true, EducationState: true, RouterLink: true };
const page = (items: StorageDirectory['items'] = [], folders: string[] = []): StorageDirectory => ({
  items,
  folders,
  offset: 0,
  limit: 50,
  nextOffset: null,
});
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
  studentSession.personId = id;
  vi.mocked(storageApi.space).mockResolvedValue({
    id,
    studentId: id,
    maxFiles: 10,
    maxBytes: 10_240,
    fileCount: 1,
    totalBytes: 1536,
    createdAt: file.createdAt,
  });
  vi.mocked(storageApi.directory).mockImplementation(async (_, path) => {
    if (!path) return page([], ['projects']);
    if (path === 'projects') return page([], ['projects/week1']);
    return page([file]);
  });
  vi.mocked(storageApi.fileVersions).mockResolvedValue({ items: [] });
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
  studentSession.personId = '';
});
describe('student documents', () => {
  it('shows accessible byte progress while downloading and supports cancellation', async () => {
    const toolbar = mount(StudentDocumentsToolbar, {
      props: {
        folders: [],
        folder: '',
        uploadFolder: '',
        uploadBusy: false,
        uploadPreview: null,
        transferProgress: null,
        downloading: true,
        downloadProgress: { loaded: 512, total: 1024, phase: 'downloading' },
      },
      global: { plugins: [i18n], stubs },
    });
    wrapper = toolbar;
    const progress = toolbar.get('#document-download-progress[role="progressbar"]');
    expect(progress.attributes('aria-valuenow')).toBe('512');
    expect(progress.attributes('aria-valuemax')).toBe('1024');
    const labelId = progress.attributes('aria-labelledby');
    expect(toolbar.get(`[id="${labelId}"]`).text()).toBe('education.transfer_downloading');
    await toolbar.get('button[aria-label="education.cancelTransfer"]').trigger('click');
    expect(toolbar.emitted('cancelDownload')).toEqual([[]]);
    await toolbar.setProps({ downloading: false });
    expect(toolbar.find('#document-download-progress').exists()).toBe(false);
  });

  it('opens without a teacher workspace and browses actual nested paths', async () => {
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    expect(storageApi.space).toHaveBeenCalledWith(org, expect.any(AbortSignal));
    const folderButton = wrapper
      .findAll('button')
      .find((button) => button.text().endsWith(': projects'));
    expect(folderButton).toBeDefined();
    await folderButton!.trigger('click');
    await flushPromises();
    const child = wrapper.findAll('button').find((button) => button.text().endsWith(': week1'));
    await child!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('code.txt');
    expect(wrapper.text()).toContain('1.5 KB');
  });
  it('clears loaded documents and ignores a pending response after logout', async () => {
    let finish: (value: StorageDirectory) => void = () => undefined;
    vi.mocked(storageApi.directory).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          finish = resolve;
        }),
    );
    wrapper = mount(StudentDocumentsView, { global: { plugins: [i18n], stubs } });
    await flushPromises();
    coreAdminSession.clear();
    finish(page([file], ['projects']));
    await flushPromises();
    expect(wrapper.text()).not.toContain('projects');
    expect(storageApi.directory).toHaveBeenCalledTimes(1);
  });
  it('shows API failures and permits retry without displaying a previous student list', async () => {
    vi.mocked(storageApi.directory).mockRejectedValueOnce(new NetworkError());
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
  it('loads one page of a 1001-file directory and keeps its focused row during Realtime refresh', async () => {
    const files = Array.from({ length: 1001 }, (_, index) => ({
      ...file,
      id: `${id}-${index}`,
      path: `document-${index}.txt`,
    }));
    const firstPage = { ...page(files.slice(0, 50)), nextOffset: 50 };
    vi.mocked(storageApi.directory).mockResolvedValueOnce(firstPage);
    wrapper = mount(StudentDocumentsView, {
      attachTo: document.body,
      global: { plugins: [i18n], stubs },
    });
    await flushPromises();
    expect(storageApi.directory).toHaveBeenCalledExactlyOnceWith(
      org,
      '',
      0,
      expect.any(AbortSignal),
    );
    expect(wrapper.findAll('.app-item-list__main')).toHaveLength(50);
    const button = wrapper.get<HTMLButtonElement>('button[aria-label="media.preview"]').element;
    button.focus();
    let finish: (value: StorageDirectory) => void = () => undefined;
    vi.mocked(storageApi.directory).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          finish = resolve;
        }),
    );
    const callback = vi.mocked(realtimeClient.subscribe).mock.calls[0]?.[1];
    expect(callback).toBeDefined();
    callback?.({ organizationId: org, eventType: 'storage.file.changed' } as Parameters<
      NonNullable<typeof callback>
    >[0]);
    await flushPromises();
    expect(document.activeElement).toBe(button);
    finish({ ...firstPage, items: firstPage.items.map((item) => ({ ...item, version: 3 })) });
    await flushPromises();
    expect(document.activeElement).toBe(button);
    expect(wrapper.text()).toContain('v3');
    expect(storageApi.directory).toHaveBeenCalledTimes(2);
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
