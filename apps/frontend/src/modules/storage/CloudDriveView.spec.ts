import { createPinia, setActivePinia, type Pinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import { createRouter, createMemoryHistory } from 'vue-router';
import { closeFileViewer, fileViewerSession } from '@/shared/media/fileViewer';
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
      getAsset: vi.fn(),
      reserveUpload: vi.fn(),
      uploadBinary: vi.fn(),
      confirmUpload: vi.fn(),
      cancelUpload: vi.fn().mockResolvedValue(undefined),
      getPlaybackUrl: vi.fn(),
      getDownloadUrl: vi.fn(),
      createFolder: vi.fn(),
      deleteFolder: vi.fn(),
      renameAsset: vi.fn(),
      moveAsset: vi.fn(),
      copyAsset: vi.fn(),
      reprocessAsset: vi.fn(),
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

const showSuccess = vi.hoisted(() => vi.fn());
const showError = vi.hoisted(() => vi.fn());
vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: showSuccess,
    error: showError,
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

  function listing(items: MediaAsset[], folders: string[] = []) {
    return {
      items,
      folders,
      total: items.length,
      fileCount: assetsData.length,
      totalBytes: assetsData.reduce((sum, asset) => sum + asset.sizeBytes, 0),
      offset: 0,
      limit: 25,
    };
  }
  function bulkButton(wrapper: ReturnType<typeof mount>) {
    const trigger = wrapper
      .findAll('button[aria-haspopup="menu"]')
      .find((button) => button.text().includes('Actions ·'));
    expect(trigger).toBeDefined();
    return trigger!;
  }
  async function bulkAction(wrapper: ReturnType<typeof mount>, label: string) {
    await bulkButton(wrapper).trigger('click');
    await flushPromises();
    const option = Array.from(document.querySelectorAll<HTMLElement>('[data-menu-id]')).find(
      (item) => item.textContent?.trim() === label,
    );
    expect(option).toBeDefined();
    option!.click();
    await flushPromises();
  }

  let pinia: Pinia;
  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
    const ops = useOperationsCenter();
    ops.setOrganizationId('org-1');
    vi.mocked(mediaApi.listAssets)
      .mockReset()
      .mockImplementation(async (_, query) =>
        query?.folder === 'designs' || query?.q === 'diagram'
          ? listing([assetsData[1]!])
          : listing([assetsData[0]!], ['designs']),
      );
  });

  it('opens the exact linked asset outside the current folder and ignores late replies', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { name: 'trash', path: '/trash', component: {} },
        {
          name: 'drive',
          path: '/drive',
          component: CloudDriveView,
          meta: { requiresAdminAuth: true },
        },
      ],
    });
    const id = '22222222-2222-2222-2222-222222222222';
    const target = { ...assetsData[0]!, id, originalName: 'Linked.pdf' };
    await router.push({ name: 'drive', query: { workspaceOrg: 'org-1', assetId: id } });
    let finish!: (value: MediaAsset) => void;
    const get = vi
      .mocked(mediaApi.getAsset)
      .mockResolvedValueOnce(target)
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            finish = resolve;
          }),
      );
    const wrapper = mount(CloudDriveView, { global: { plugins: [pinia, i18n, router] } });
    try {
      await flushPromises();
      expect(get).toHaveBeenCalledExactlyOnceWith('org-1', id, expect.any(AbortSignal));
      expect(fileViewerSession.value?.files.map((file) => file.name)).toEqual(['Linked.pdf']);
      closeFileViewer();
      await flushPromises();
      expect(router.currentRoute.value.query).toEqual({ workspaceOrg: 'org-1' });
      await router.push('/drive?assetId=11111111-2222-3333-4444-555555555555');
      await flushPromises();
      expect(fileViewerSession.value).toBeNull();
      const request = get.mock.calls[1]![2]!;
      useOperationsCenter().setOrganizationId('org-2');
      expect(request.aborted).toBe(true);
      finish(target);
      await flushPromises();
      expect(fileViewerSession.value).toBeNull();
      expect(get).toHaveBeenCalledTimes(2);
      await router.push('/drive?assetId=bad');
      await flushPromises();
      expect(get).toHaveBeenCalledTimes(2);
      expect(showError).toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps upload, folder creation and refresh while hiding empty drive controls', async () => {
    vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(listing([]));
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      expect(wrapper.find('input[type="file"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="drive-new-folder-btn"]').exists()).toBe(true);
      expect(
        wrapper.find('#drive-search-input, table, [data-testid="drive-view-grid"]').exists(),
      ).toBe(false);
      await wrapper.get('.app-empty__action button').trigger('click');
      await flushPromises();
      expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
      expect(wrapper.find('#drive-search-input').exists()).toBe(true);
      expect(wrapper.find('[data-testid="drive-file-row"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  async function submitNewFolder(name: string): Promise<void> {
    const field = document.querySelector<HTMLInputElement>('[role="dialog"] input')!;
    field.value = name;
    field.dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
    document.querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')!.click();
    await flushPromises();
  }

  it('lists only persisted folders, keeps a failed creation open and deletes an empty folder after confirmation', async () => {
    const created = new Set<string>();
    vi.mocked(mediaApi.listAssets).mockImplementation(async (_, query) =>
      listing([], query?.folder === '/' ? [...created] : []),
    );
    vi.mocked(mediaApi.createFolder)
      .mockRejectedValueOnce(new Error('offline'))
      .mockImplementationOnce(async (_, path) => {
        created.add(path);
      });
    vi.mocked(mediaApi.deleteFolder).mockImplementationOnce(async (_, path) => {
      created.delete(path);
    });
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      expect(wrapper.find('[data-testid="drive-delete-folder-btn"]').exists()).toBe(false);
      await wrapper.get('[data-testid="drive-new-folder-btn"]').trigger('click');
      await flushPromises();
      await submitNewFolder('../Archive');
      expect(mediaApi.createFolder).not.toHaveBeenCalled();
      expect(showError).toHaveBeenLastCalledWith(i18n.global.t('drive.invalidFolderName'));
      await submitNewFolder('Archive');
      expect(mediaApi.createFolder).toHaveBeenCalledExactlyOnceWith('org-1', 'Archive');
      expect(showSuccess).not.toHaveBeenCalled();
      expect(wrapper.find('.cloud-drive__folder-btn').exists()).toBe(false);
      expect(document.querySelector('[role="dialog"]')).not.toBeNull();
      await submitNewFolder('Archive');
      expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
      expect(wrapper.get('.cloud-drive__folder-btn').text()).toBe('Archive');
      expect(document.querySelector('[role="dialog"]')).toBeNull();
      await wrapper.get('.cloud-drive__folder-btn').trigger('click');
      await flushPromises();
      await wrapper.get('[data-testid="drive-delete-folder-btn"]').trigger('click');
      await flushPromises();
      expect(mediaApi.deleteFolder).not.toHaveBeenCalled();
      expect(document.querySelector('[role="dialog"]')?.textContent).toContain('Archive');
      document
        .querySelector<HTMLButtonElement>('[role="dialog"] .confirm__actions button:last-child')!
        .click();
      await flushPromises();
      expect(mediaApi.deleteFolder).toHaveBeenCalledExactlyOnceWith('org-1', 'Archive');
      expect(mediaApi.listAssets).toHaveBeenLastCalledWith(
        'org-1',
        expect.objectContaining({ folder: '/' }),
      );
      expect(wrapper.find('.cloud-drive__folder-btn').exists()).toBe(false);
      expect(wrapper.find('[data-testid="drive-delete-folder-btn"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps a late folder creation out of a different organization', async () => {
    let finish!: () => void;
    vi.mocked(mediaApi.createFolder).mockReturnValueOnce(
      new Promise<void>((resolve) => {
        finish = resolve;
      }),
    );
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await wrapper.get('.cloud-drive__folder-btn').trigger('click');
      await flushPromises();
      await wrapper.get('[data-testid="drive-new-folder-btn"]').trigger('click');
      await flushPromises();
      await submitNewFolder('Drafts');
      expect(mediaApi.createFolder).toHaveBeenCalledExactlyOnceWith('org-1', 'designs/Drafts');
      expect(
        document.querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')
          ?.disabled,
      ).toBe(true);
      expect(wrapper.find('[role="progressbar"]').exists()).toBe(false);
      await wrapper.setProps({ organizationId: 'org-2' });
      await flushPromises();
      const requests = vi.mocked(mediaApi.listAssets).mock.calls.length;
      finish();
      await flushPromises();
      expect(document.querySelector('[role="dialog"]')).toBeNull();
      expect(showSuccess).not.toHaveBeenCalled();
      expect(wrapper.text()).not.toContain('Drafts');
      expect(mediaApi.listAssets).toHaveBeenCalledTimes(requests);
    } finally {
      wrapper.unmount();
    }
  });

  it('pages the whole drive, resets the offset on column sort and shares the file action menu', async () => {
    const file = { ...assetsData[1]!, metadata: {}, thumbnailUrl: '/api/media/thumbnail.png' };
    vi.mocked(mediaApi.listAssets).mockImplementation(async (_, query) => ({
      ...listing([file]),
      total: 56,
      fileCount: 56,
      offset: query?.offset ?? 0,
    }));
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const row = wrapper.get('[data-testid="drive-file-row"]');
      expect(row.get('.app-file-summary img').attributes('src')).toBe(file.thumbnailUrl);
      expect(row.findAll('button')).toHaveLength(2);
      await wrapper.get('button[aria-label="Next"]').trigger('click');
      await flushPromises();
      expect(mediaApi.listAssets).toHaveBeenLastCalledWith(
        'org-1',
        expect.objectContaining({ offset: 25, limit: 25 }),
      );
      const name = wrapper.get('th[aria-sort]');
      await name.get('button').trigger('click');
      await flushPromises();
      expect(mediaApi.listAssets).toHaveBeenLastCalledWith(
        'org-1',
        expect.objectContaining({ sort: 'name', direction: 'asc', offset: 0 }),
      );
      expect(name.attributes('aria-sort')).toBe('ascending');
    } finally {
      wrapper.unmount();
    }
  });

  it.each([null, '/api/media/preview.webp'])(
    'requests a preview variant only when advertised (%s)',
    async (previewUrl) => {
      vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(
        listing([{ ...assetsData[1]!, metadata: {}, previewUrl }]),
      );
      const wrapper = mount(CloudDriveView, {
        props: { organizationId: 'org-1' },
        global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
      });
      try {
        await flushPromises();
        await wrapper.get('.app-file-identity').trigger('click');
        const file = fileViewerSession.value?.files[0];
        expect(file?.name).toBe('diagram.png');
        expect(file?.resolveSource).toBeTypeOf('function');
        expect(Boolean(file?.previewSource)).toBe(Boolean(previewUrl));
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('explains missing membership and never accepts files before a workspace is resolved', async () => {
    const ops = useOperationsCenter();
    ops.setOrganizationId(null);
    const wrapper = mount(CloudDriveView, {
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      expect(wrapper.find('input[type="file"]').exists()).toBe(false);
      await flushPromises();
      expect(wrapper.text()).toContain(i18n.global.t('workspace.noOrganization'));
      expect(wrapper.find('[data-testid="drive-new-folder-btn"]').exists()).toBe(false);
      expect(mediaApi.listAssets).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('retries loading files and replaces the error with the file list', async () => {
    vi.mocked(mediaApi.listAssets).mockRejectedValueOnce(new Error('Temporary read failure'));
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const error = wrapper.get('.app-error');
    expect(error.attributes('role')).toBe('alert');
    expect(wrapper.find('[data-testid="drive-storage-summary"]').exists()).toBe(false);
    expect(mediaApi.listAssets).toHaveBeenCalledTimes(1);
    await error.get('button').trigger('click');
    await flushPromises();

    expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.app-error').exists()).toBe(false);
    expect(wrapper.text()).toContain('financial_summary.pdf');
    wrapper.unmount();
  });

  it('localizes the total storage used across the drive and keeps a single page heading', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    const previousLocale = i18n.global.locale.value;
    try {
      const summary = '[data-testid="drive-storage-summary"]';
      expect(wrapper.find(summary).exists()).toBe(false);
      await flushPromises();
      i18n.global.locale.value = 'en';
      await wrapper.vm.$nextTick();
      expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(['Cloud Drive']);
      expect(wrapper.get(summary).text()).toBe('Drive total — 2 · 2.5 MB');
      i18n.global.locale.value = 'ru';
      await wrapper.vm.$nextTick();
      expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(['Файловый диск']);
      expect(wrapper.get(summary).text()).toBe('Всего на Диске — 2 · 2,5 MB');
    } finally {
      i18n.global.locale.value = previousLocale;
      wrapper.unmount();
    }
  });

  it('shows the source folder of a search match outside the current folder', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await wrapper.get<HTMLInputElement>('#drive-search-input').setValue('diagram');
      await vi.waitFor(() =>
        expect(mediaApi.listAssets).toHaveBeenLastCalledWith(
          'org-1',
          expect.objectContaining({ q: 'diagram' }),
        ),
      );
      await flushPromises();
      const result = wrapper.get('[data-testid="drive-file-row"]');
      expect(result.text()).toContain('diagram.png');
      expect(result.text()).toContain('/designs');
      expect(result.text()).toContain('500 KB');
    } finally {
      wrapper.unmount();
    }
  });

  it('renders files, folders, and navigates into nested folder', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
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
    expect(fileIcons).toContainEqual(expect.stringMatching(/#more-horizontal$/));
    expect(fileIcons.join(' ')).not.toMatch(/#(eye|download)\b/);
    expect(fileRow!.findAll('.app-data-table__actions-cell button')).toHaveLength(1);

    const folderBtn = wrapper.find('.cloud-drive__folder-btn');
    await folderBtn.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('diagram.png');
    expect(wrapper.text()).not.toContain('financial_summary.pdf');
    expect(wrapper.get('.app-breadcrumbs [aria-current="location"]').text()).toBe('designs');
    await wrapper.get('.app-breadcrumbs__root button').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('financial_summary.pdf');
    expect(wrapper.text()).not.toContain('diagram.png');
  });

  it('selects only files in a folder listing with named selection and preserves the same bulk operations', async () => {
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const folder = wrapper.get('.cloud-drive__folder-btn');
      expect(folder.element.closest('tr')?.querySelector('input[type="checkbox"]')).toBeNull();

      expect(wrapper.find('tbody input[type="checkbox"]').exists()).toBe(false);
      await wrapper.get('button[aria-label="Select"]').trigger('click');
      const asset = wrapper.get('[data-testid="drive-file-row"]');
      const checkbox = asset.get<HTMLInputElement>('input[type="checkbox"]');
      const labelId = checkbox.attributes('aria-labelledby');
      expect(asset.get(`[id="${labelId}"]`).text()).toContain('financial_summary.pdf');
      await checkbox.setValue(true);
      await flushPromises();
      expect(bulkButton(wrapper).text()).toContain('Actions · 1');
      await bulkAction(wrapper, 'Move selected');
      expect(document.querySelector('[role="dialog"] input')).not.toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('moves only search matches that are not already in the target folder', async () => {
    vi.mocked(mediaApi.listAssets).mockImplementation(async () => listing(assetsData));
    vi.mocked(mediaApi.moveAsset).mockResolvedValue({ ...assetsData[1]!, metadata: {} });
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await wrapper.get<HTMLInputElement>('#drive-search-input').setValue('i');
      await vi.waitFor(() =>
        expect(mediaApi.listAssets).toHaveBeenLastCalledWith(
          'org-1',
          expect.objectContaining({ q: 'i' }),
        ),
      );
      await flushPromises();
      await wrapper.get('button[aria-label="Select"]').trigger('click');
      const boxes = wrapper.findAll('[data-testid="drive-file-row"] input[type="checkbox"]');
      expect(boxes).toHaveLength(2);
      for (const box of boxes) await box.setValue(true);
      await bulkAction(wrapper, 'Move selected');
      await submitNewFolder('/');
      expect(mediaApi.moveAsset).toHaveBeenCalledExactlyOnceWith('org-1', 'asset-img-2', '');
    } finally {
      wrapper.unmount();
    }
  });

  it('moves a selected file to the root with the shared single-field dialog', async () => {
    vi.mocked(mediaApi.moveAsset).mockResolvedValue({ ...assetsData[1]!, metadata: {} });
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await wrapper.get('.cloud-drive__folder-btn').trigger('click');
      await flushPromises();
      await wrapper.get('button[aria-label="Select"]').trigger('click');
      await wrapper.get('[data-testid="drive-file-row"] input[type="checkbox"]').setValue(true);
      await bulkAction(wrapper, 'Move selected');
      vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(listing([]));
      await flushPromises();
      const path = document.querySelector<HTMLInputElement>('[role="dialog"] input');
      expect(path?.value).toBe('designs');
      path!.value = '/designs//./';
      path!.dispatchEvent(new Event('input', { bubbles: true }));
      await flushPromises();
      expect(
        document.querySelector('[role="dialog"] button[type="submit"]:disabled'),
      ).not.toBeNull();
      path!.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
      await flushPromises();
      expect(mediaApi.moveAsset).not.toHaveBeenCalled();
      expect(showSuccess).not.toHaveBeenCalled();
      path!.value = '';
      path!.dispatchEvent(new Event('input', { bubbles: true }));
      await flushPromises();
      path!.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
      await flushPromises();
      expect(mediaApi.moveAsset).toHaveBeenCalledExactlyOnceWith('org-1', 'asset-img-2', '');
      expect(wrapper.text()).not.toContain('diagram.png');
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
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    await flushPromises();

    const name = wrapper.get('[data-testid="drive-file-row"] .app-file-identity');
    expect(name.text()).toContain('financial_summary.pdf');
    await name.trigger('click');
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

  it('opens the shared file actions from a row and a grid card', async () => {
    vi.mocked(mediaApi.copyAsset).mockResolvedValueOnce({
      ...assetsData[0]!,
      id: 'asset-doc-copy',
      originalName: 'financial_summary (copy).pdf',
    });
    vi.mocked(workspaceApi.moveToTrash).mockResolvedValueOnce({} as never);

    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });

    try {
      await flushPromises();
      const row = wrapper.get('[data-testid="drive-file-row"]');
      expect(row.find('.app-data-table__actions-cell [data-context-trigger]').exists()).toBe(true);
      const copyText = new KeyboardEvent('keydown', {
        key: 'c',
        code: 'KeyC',
        ctrlKey: true,
        bubbles: true,
        cancelable: true,
      });
      row.element.dispatchEvent(copyText);
      expect(copyText.defaultPrevented).toBe(false);
      expect(mediaApi.copyAsset).not.toHaveBeenCalled();

      const open = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2 });
      row.element.dispatchEvent(open);
      expect(open.defaultPrevented).toBe(true);
      await flushPromises();

      const copyItem = document.querySelector<HTMLButtonElement>('[data-menu-id="copy-file"]');
      expect(copyItem).not.toBeNull();
      const copied = {
        ...assetsData[0]!,
        id: 'asset-doc-copy',
        originalName: 'financial_summary (copy).pdf',
      };
      vi.mocked(mediaApi.listAssets)
        .mockResolvedValueOnce(listing([assetsData[0]!, copied]))
        .mockResolvedValueOnce(listing([copied]));
      copyItem!.click();
      await flushPromises();

      expect(mediaApi.copyAsset).toHaveBeenCalledExactlyOnceWith('org-1', 'asset-doc-1', '');
      expect(wrapper.text()).toContain('financial_summary (copy).pdf');

      await wrapper.get('[data-testid="drive-view-grid"]').trigger('click');
      const trigger = wrapper.get('[data-drive-asset-id="asset-doc-1"] [data-context-trigger]');
      await trigger.trigger('keydown', { key: 'ArrowDown' });
      await flushPromises();
      expect(trigger.attributes('aria-expanded')).toBe('true');
      const deleteItem = document.querySelector<HTMLButtonElement>('[data-menu-id="delete"]');
      expect(deleteItem).not.toBeNull();
      deleteItem!.click();
      await flushPromises();
      expect(workspaceApi.moveToTrash).not.toHaveBeenCalled();
      const confirm = document.querySelector<HTMLButtonElement>(
        '[role="dialog"] .confirm__actions button:last-child',
      );
      expect(confirm).not.toBeNull();
      confirm!.click();
      await flushPromises();
      expect(workspaceApi.moveToTrash).toHaveBeenCalledExactlyOnceWith({
        entityType: 'media.asset',
        entityId: 'asset-doc-1',
        organizationId: 'org-1',
      });
      expect(wrapper.find('[data-drive-asset-id="asset-doc-1"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  function mountProcessingFile(file: MediaAsset) {
    vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(listing([file]));
    return mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
  }

  const reprocessButton = () =>
    document.querySelector<HTMLButtonElement>('[data-menu-id="reprocess"]');
  const failedImage: MediaAsset = { ...assetsData[1]!, mediaState: 'FAILED' };

  it.each([
    { ...assetsData[0]!, mediaState: 'FAILED' as const },
    { ...failedImage, status: 'QUARANTINED' },
    { ...failedImage, kind: 'unsupported' },
    { ...failedImage, mediaState: 'PROCESSING' as const },
    { ...failedImage, mediaState: 'READY' as const },
    assetsData[1]!,
  ])('hides retry for $kind with $status / $mediaState', async (file) => {
    const wrapper = mountProcessingFile(file);
    try {
      await flushPromises();
      await wrapper.get('[data-testid="drive-file-row"] [data-context-trigger]').trigger('click');
      await flushPromises();
      expect(document.querySelector('[data-menu-id="info"]')).not.toBeNull();
      expect(reprocessButton()).toBeNull();
      expect(mediaApi.reprocessAsset).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('retries failed preview processing once and refreshes the file badge', async () => {
    const wrapper = mountProcessingFile(failedImage);
    const pending: MediaAsset = { ...failedImage, mediaState: 'PENDING' };
    let release!: (file: MediaAsset) => void;
    vi.mocked(mediaApi.reprocessAsset).mockReturnValueOnce(
      new Promise((resolve) => {
        release = resolve;
      }),
    );
    vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(listing([pending]));
    try {
      await flushPromises();
      const open = async () => {
        await wrapper.get('[data-testid="drive-file-row"] [data-context-trigger]').trigger('click');
        await flushPromises();
      };
      await open();
      expect(reprocessButton()?.textContent).toContain('Retry processing');
      reprocessButton()!.click();
      await flushPromises();
      await open();
      expect(reprocessButton()).toBeNull();
      expect(mediaApi.reprocessAsset).toHaveBeenCalledExactlyOnceWith('org-1', failedImage.id);
      release(pending);
      await flushPromises();
      expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).toContain('Preparing preview');
      expect(wrapper.text()).not.toContain('Preview unavailable');
      expect(showSuccess).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('allows retry after a grid request fails and ignores a late response from another organization', async () => {
    const wrapper = mountProcessingFile(failedImage);
    let release!: (file: MediaAsset) => void;
    vi.mocked(mediaApi.reprocessAsset)
      .mockRejectedValueOnce(new Error('Request failed'))
      .mockReturnValueOnce(
        new Promise((resolve) => {
          release = resolve;
        }),
      );
    try {
      await flushPromises();
      await wrapper.get('[data-testid="drive-view-grid"]').trigger('click');
      const retry = async () => {
        await wrapper
          .get('[data-drive-asset-id="asset-img-2"] [data-context-trigger]')
          .trigger('click');
        await flushPromises();
        reprocessButton()!.click();
        await flushPromises();
      };
      await retry();
      expect(showError).toHaveBeenCalledTimes(1);
      await retry();
      expect(mediaApi.reprocessAsset).toHaveBeenCalledTimes(2);
      await wrapper.setProps({ organizationId: 'org-2' });
      await flushPromises();
      release({ ...failedImage, mediaState: 'PENDING' });
      await flushPromises();
      expect(mediaApi.listAssets).toHaveBeenCalledTimes(2);
      expect(showSuccess).not.toHaveBeenCalled();
      expect(wrapper.text()).not.toContain(failedImage.originalName);
    } finally {
      wrapper.unmount();
    }
  });

  it('closes file actions on organization change and keeps an older response out of a new dialog', async () => {
    const firstAsset = assetsData[0]!;
    const secondAsset = { ...firstAsset, id: 'second-org-asset', originalName: 'other-report.pdf' };
    vi.mocked(mediaApi.listAssets).mockImplementation(async (organizationId) =>
      listing([organizationId === 'org-1' ? firstAsset : secondAsset]),
    );
    function pendingRename() {
      let resolve!: (value: MediaAsset) => void;
      const promise = new Promise<MediaAsset>((complete) => {
        resolve = complete;
      });
      return { promise, resolve };
    }
    const firstRename = pendingRename();
    const secondRename = pendingRename();
    vi.mocked(mediaApi.renameAsset)
      .mockReturnValueOnce(firstRename.promise)
      .mockReturnValueOnce(secondRename.promise);
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });

    const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]');
    async function renameFile(name: string) {
      const row = wrapper.get('[data-testid="drive-file-row"]');
      await row.get('[data-context-trigger]').trigger('click');
      await flushPromises();
      document.querySelector<HTMLButtonElement>('[data-menu-id="rename"]')!.click();
      await flushPromises();
      const field = dialog()!.querySelector('input')!;
      field.value = name;
      field.dispatchEvent(new Event('input', { bubbles: true }));
      await flushPromises();
      dialog()!.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
      await flushPromises();
    }

    try {
      await flushPromises();
      await renameFile('old-reply.pdf');
      expect(mediaApi.renameAsset).toHaveBeenCalledExactlyOnceWith(
        'org-1',
        firstAsset.id,
        'old-reply.pdf',
      );
      await wrapper.setProps({ organizationId: 'org-2' });
      await flushPromises();
      expect(dialog()).toBeNull();
      await renameFile('new-report.pdf');
      expect(mediaApi.renameAsset).toHaveBeenLastCalledWith(
        'org-2',
        secondAsset.id,
        'new-report.pdf',
      );

      firstRename.resolve({ ...firstAsset, originalName: 'old-reply.pdf' });
      await flushPromises();
      expect(dialog()?.querySelector<HTMLButtonElement>('button[type="submit"]')?.disabled).toBe(
        true,
      );
      expect(wrapper.text()).not.toContain('old-reply.pdf');

      vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(
        listing([{ ...secondAsset, originalName: 'new-report.pdf' }]),
      );
      secondRename.resolve({ ...secondAsset, originalName: 'new-report.pdf' });
      await flushPromises();
      expect(dialog()).toBeNull();
      expect(wrapper.text()).toContain('new-report.pdf');
    } finally {
      wrapper.unmount();
    }
  });

  it('applies the successful part of a Trash operation and retries only remaining files', async () => {
    const flatAssets = assetsData.map((asset) => ({ ...asset, metadata: {} }));
    vi.mocked(mediaApi.listAssets)
      .mockResolvedValueOnce(listing(flatAssets))
      .mockResolvedValueOnce(listing([flatAssets[1]!]))
      .mockResolvedValueOnce(listing([]));
    vi.mocked(workspaceApi.moveToTrash)
      .mockResolvedValueOnce({} as never)
      .mockRejectedValueOnce(new Error('Could not move the second file'))
      .mockResolvedValueOnce({} as never);
    const wrapper = mount(CloudDriveView, {
      attachTo: document.body,
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    const confirm = () =>
      document.querySelector<HTMLButtonElement>(
        '[role="dialog"] .confirm__actions button:last-child',
      );
    try {
      await flushPromises();
      await wrapper.get('button[aria-label="Select"]').trigger('click');
      for (const row of wrapper.findAll('[data-testid="drive-file-row"]')) {
        await row.get('input[type="checkbox"]').setValue(true);
      }
      await bulkAction(wrapper, i18n.global.t('drive.deleteSelected'));
      await flushPromises();
      confirm()!.click();
      await flushPromises();
      expect(wrapper.findAll('[data-testid="drive-file-row"]')).toHaveLength(1);
      expect(confirm()?.disabled).toBe(false);
      const calls = vi.mocked(workspaceApi.moveToTrash).mock.calls;
      expect(calls.map(([request]) => request.entityId)).toHaveLength(2);
      confirm()!.click();
      await flushPromises();
      expect(calls.map(([request]) => request.entityId)).toEqual([
        calls[0]![0].entityId,
        calls[1]![0].entityId,
        calls[1]![0].entityId,
      ]);
      expect(wrapper.findAll('[data-testid="drive-file-row"]')).toHaveLength(0);
      expect(confirm()).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('reports one count for a completed multi-file upload', async () => {
    const files = Array.from({ length: 7 }, (_, index) => {
      const name = `image-${index}.png`;
      vi.mocked(mediaApi.reserveUpload).mockResolvedValueOnce({
        id: name,
        upload: { url: '/upload', method: 'PUT', headers: {} },
      } as never);
      vi.mocked(mediaApi.confirmUpload).mockResolvedValueOnce({
        ...assetsData[1]!,
        id: name,
        originalName: name,
        metadata: {},
      });
      return new File(['image'], name, { type: 'image/png' });
    });
    const wrapper = mount(CloudDriveView, {
      props: { organizationId: 'org-1' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const input = wrapper.get('input[type="file"]');
      Object.defineProperty(input.element, 'files', { configurable: true, value: files });
      await input.trigger('change');
      await vi.waitFor(() =>
        expect(showSuccess).toHaveBeenCalledExactlyOnceWith('Files uploaded to Drive: 7.'),
      );
      expect(mediaApi.confirmUpload).toHaveBeenCalledTimes(7);
    } finally {
      wrapper.unmount();
    }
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
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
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
    expect(wrapper.get('.app-file-preview__name').text()).toBe('notes.txt');
    vi.mocked(mediaApi.listAssets).mockResolvedValueOnce(
      listing([{ ...assetsData[0]!, id: 'asset-upload-1', originalName: 'notes.txt' }]),
    );
    await retry.trigger('click');
    await vi.waitFor(() =>
      expect(
        wrapper
          .findAll('[data-testid="drive-file-row"]')
          .some((row) => row.text().includes('notes.txt')),
      ).toBe(true),
    );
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
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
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
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true } },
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
