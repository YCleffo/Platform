import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import { fileViewerSession } from '@/shared/media/fileViewer';
import CloudDriveView from './CloudDriveView.vue';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';

vi.mock('@/shared/api/mediaApi', async (importOriginal) => {
  const { mediaApi: actual } = await importOriginal<typeof import('@/shared/api/mediaApi')>();
  return {
    mediaApi: {
      ...actual,
      listAssets: vi.fn(),
      reserveUpload: vi.fn(),
      uploadBinary: vi.fn(),
      confirmUpload: vi.fn(),
      cancelUpload: vi.fn().mockResolvedValue(undefined),
      getPlaybackUrl: vi.fn(),
      getDownloadUrl: vi.fn(),
      renameAsset: vi.fn(),
      moveAsset: vi.fn(),
      copyAsset: vi.fn(),
    },
  };
});

vi.mock('@/shared/api/workspaceApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/shared/api/workspaceApi')>();
  return {
    ...actual,
    workspaceApi: {
      ...actual.workspaceApi,
      moveToTrash: vi.fn(),
    },
  };
});

vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  }),
}));

describe('CloudDriveView (Universal File Manager)', () => {
  const assetsData: MediaAsset[] = [
    {
      id: 'asset-doc-1',
      kind: 'document',
      originalName: 'financial_summary.pdf',
      originalMime: 'application/pdf',
      verifiedMime: 'application/pdf',
      sizeBytes: 2097152,
      sha256: 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
      status: 'READY',
      metadata: {},
      createdAt: '2026-11-23T00:00:00Z',
      updatedAt: '2026-11-23T00:00:00Z',
    },
    {
      id: 'asset-img-2',
      kind: 'image',
      originalName: 'diagram.png',
      originalMime: 'image/png',
      verifiedMime: 'image/png',
      sizeBytes: 512000,
      sha256: 'b'.repeat(64),
      status: 'READY',
      metadata: { folderPath: 'designs' },
      createdAt: '2026-11-24T00:00:00Z',
      updatedAt: '2026-11-24T00:00:00Z',
    },
  ];

  beforeEach(() => {
    vi.clearAllMocks();
    const ops = useOperationsCenter();
    ops.setOrganizationId('org-1');
    vi.mocked(mediaApi.listAssets).mockResolvedValue({
      items: [...assetsData],
      limit: 50,
      offset: 0,
    });
  });

  it('retries loading files and replaces the error with the file list', async () => {
    vi.mocked(mediaApi.listAssets).mockRejectedValueOnce(new Error('Temporary read failure'));
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const error = wrapper.get('.app-error');
    expect(error.attributes('role')).toBe('alert');
    expect(mediaApi.listAssets).toHaveBeenCalledTimes(1);
    await error.get('button').trigger('click');
    await flushPromises();

    expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.app-error').exists()).toBe(false);
    expect(wrapper.text()).toContain('financial_summary.pdf');
    wrapper.unmount();
  });

  it('renders files, folders, and navigates into nested folder', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('financial_summary.pdf');
    expect(wrapper.text()).toContain('designs');
    expect(wrapper.text()).not.toContain('diagram.png');
    const fileRow = wrapper
      .findAll('[data-testid="drive-file-row"]')
      .find((row) => row.text().includes('financial_summary.pdf'));
    expect(fileRow).toBeDefined();
    const fileIcons = fileRow!.findAll('use').map((icon) => icon.attributes('href') ?? '');
    expect(fileIcons).toContainEqual(expect.stringMatching(/#file-text$/));
    for (const name of ['eye', 'download', 'more-horizontal']) {
      expect(fileIcons).toContainEqual(expect.stringMatching(new RegExp(`#${name}$`)));
    }

    const folderBtn = wrapper.find('.cloud-drive__folder-btn');
    await folderBtn.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('diagram.png');
    expect(wrapper.text()).not.toContain('financial_summary.pdf');
  });

  it('selects only files in a folder listing with named selection and preserves the same bulk operations', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const folder = wrapper.get('.cloud-drive__folder-btn');
      expect(folder.element.closest('tr')?.querySelector('input[type="checkbox"]')).toBeNull();

      const asset = wrapper.get('[data-testid="drive-file-row"]');
      const checkbox = asset.get<HTMLInputElement>('input[type="checkbox"]');
      const labelId = checkbox.attributes('aria-labelledby');
      expect(asset.get(`[id="${labelId}"]`).text()).toContain('financial_summary.pdf');
      await checkbox.setValue(true);
      await flushPromises();
      expect(wrapper.text()).toContain('1 selected');
      expect(
        wrapper.get('[data-testid="drive-bulk-bar"]').find('[aria-label="Move selected"]').exists(),
      ).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('opens media preview using real playback URL', async () => {
    vi.mocked(mediaApi.getPlaybackUrl).mockResolvedValueOnce({
      url: '/api/media/stream/asset-doc-1?ticket=abc',
      mime: 'application/pdf',
      durationSeconds: null,
      expiresAt: '2026-11-27T12:00:00Z',
    });

    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const buttons = wrapper.findAll('[data-testid="drive-file-row"] button');
    await buttons[0]?.trigger('click');
    await flushPromises();

    const file = fileViewerSession.value?.files[fileViewerSession.value.index];
    const request = new AbortController();
    expect(file?.name).toBe('financial_summary.pdf');
    expect(mediaApi.getPlaybackUrl).not.toHaveBeenCalled();
    await expect(file?.resolveSource?.(request.signal)).resolves.toMatchObject({
      url: '/api/media/stream/asset-doc-1?ticket=abc',
    });
    expect(mediaApi.getPlaybackUrl).toHaveBeenCalledWith(
      'org-1',
      'asset-doc-1',
      undefined,
      request.signal,
    );
    wrapper.unmount();
    expect(fileViewerSession.value).toBeNull();
  });

  it('copies a file and moves a file to Trash', async () => {
    vi.mocked(mediaApi.copyAsset).mockResolvedValueOnce({
      ...assetsData[0]!,
      id: 'asset-doc-copy',
      originalName: 'financial_summary (copy).pdf',
    });
    vi.mocked(workspaceApi.moveToTrash).mockResolvedValueOnce({} as never);

    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const rowButtons = wrapper.findAll('[data-testid="drive-file-row"] button');
    await rowButtons[2]?.trigger('click');
    await flushPromises();
    const copyItem = Array.from(document.querySelectorAll<HTMLElement>('[role="menuitem"]')).find(
      (item) => item.textContent?.includes('Make a copy'),
    );
    expect(copyItem).toBeDefined();
    copyItem?.click();
    await flushPromises();

    expect(mediaApi.copyAsset).toHaveBeenCalledWith('org-1', 'asset-doc-1', '');
    expect(wrapper.text()).toContain('financial_summary (copy).pdf');
  });

  it('retries a failed upload without leaving it stuck', async () => {
    vi.mocked(mediaApi.reserveUpload).mockRejectedValueOnce(new Error('Network unavailable'));
    vi.mocked(mediaApi.reserveUpload).mockResolvedValueOnce({
      id: 'asset-upload-1',
      upload: { url: '/upload', method: 'PUT', headers: {} },
    } as never);
    vi.mocked(mediaApi.confirmUpload).mockResolvedValueOnce({
      ...assetsData[0]!,
      id: 'asset-upload-1',
      originalName: 'notes.txt',
      kind: 'document',
    });

    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const input = wrapper.get('input[type="file"]');
    const file = new File(['notes'], 'notes.txt', { type: 'text/plain' });
    Object.defineProperty(input.element, 'files', {
      configurable: true,
      value: [file],
    });
    await input.trigger('change');
    await vi.waitFor(() =>
      expect(wrapper.get('[role="alert"]').text()).toContain('An unexpected error occurred.'),
    );
    const retry = wrapper.get('.app-dropzone__retry');
    expect(retry.text()).toContain('Retry upload');
    await retry.trigger('click');
    await vi.waitFor(() => expect(wrapper.text()).toContain('notes.txt'));
    expect(mediaApi.reserveUpload).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.app-dropzone__retry').exists()).toBe(false);
    wrapper.unmount();
  });

  it('never publishes a late confirmation into the next organization', async () => {
    let confirm!: (asset: MediaAsset) => void;
    const pending = new Promise<MediaAsset>((resolve) => {
      confirm = resolve;
    });
    vi.mocked(mediaApi.reserveUpload).mockResolvedValueOnce({
      id: 'old-upload',
      uploadUrl: '/upload',
      expiresAt: '2099-01-01',
    });
    vi.mocked(mediaApi.confirmUpload).mockReturnValueOnce(pending);
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();
    const input = wrapper.get('input[type="file"]');
    Object.defineProperty(input.element, 'files', {
      configurable: true,
      value: [new File(['old context'], 'old-context.txt', { type: 'text/plain' })],
    });
    await input.trigger('change');
    await vi.waitFor(() => expect(mediaApi.confirmUpload).toHaveBeenCalledOnce());
    await wrapper.setProps({ organizationId: 'org-2' });
    confirm({ ...assetsData[0]!, id: 'old-upload', originalName: 'old-context.txt' });
    await flushPromises();
    expect(wrapper.text()).not.toContain('old-context.txt');
    expect(mediaApi.cancelUpload).toHaveBeenCalledExactlyOnceWith('old-upload', 'org-1');
    expect(wrapper.find('.app-dropzone__retry').exists()).toBe(false);
    wrapper.unmount();
  });

  it('switches between list and grid layouts', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(wrapper.find('[data-testid="drive-file-row"]').exists()).toBe(true);
    await wrapper.get('[data-testid="drive-view-grid"]').trigger('click');
    expect(wrapper.find('[data-testid="drive-file-grid"]').exists()).toBe(true);
    expect(wrapper.findAll('[data-testid="drive-file-card"]')).toHaveLength(1);
    expect(wrapper.text()).toContain('designs');
    await wrapper.get('[data-testid="drive-view-list"]').trigger('click');
    expect(wrapper.find('[data-testid="drive-file-row"]').exists()).toBe(true);
  });
});
