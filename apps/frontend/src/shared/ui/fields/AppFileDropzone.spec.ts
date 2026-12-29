import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import AppFileDropzone from './AppFileDropzone.vue';
import { i18n } from '@/shared/i18n';

function mountDropzone(props: Record<string, unknown> = {}) {
  return mount(AppFileDropzone, {
    props,
    global: {
      plugins: [i18n],
    },
  });
}

describe('AppFileDropzone', () => {
  it('shows one picker prompt and only adds a hint for a real restriction', async () => {
    const wrapper = mountDropzone({ compact: true, multiple: true });
    try {
      expect(wrapper.get('.app-dropzone__zone').text()).toBe(
        i18n.global.t('fileDropzone.titleMultiple'),
      );
      expect(wrapper.find('.app-dropzone__hint').exists()).toBe(false);
      await wrapper.setProps({ accept: '.pdf' });
      expect(wrapper.get('.app-dropzone__hint').text()).toContain('PDF');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the same locale-aware file size as file lists', () => {
    const locale = i18n.global.locale.value;
    i18n.global.locale.value = 'ru';
    const wrapper = mountDropzone({ modelValue: new File([new Uint8Array(12800)], 'notes.txt') });
    try {
      expect(wrapper.get('.app-file-preview__size').text()).toBe('12,5 KB');
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = locale;
    }
  });

  it('returns focus to the upload control after clearing the file', async () => {
    const wrapper = mount(AppFileDropzone, {
      props: { modelValue: new File(['notes'], 'notes.txt') },
      attachTo: document.body,
      global: { plugins: [i18n] },
    });
    try {
      const clear = wrapper.get<HTMLButtonElement>('.app-dropzone__clear');
      clear.element.focus();
      await clear.trigger('click');
      await wrapper.setProps({ modelValue: null });
      expect(document.activeElement).toBe(wrapper.get('.app-dropzone__zone').element);
    } finally {
      wrapper.unmount();
    }
  });

  it('renders interactive dropzone and emits selected files on file input change', async () => {
    const wrapper = mountDropzone({
      label: 'Homework upload',
      accept: '.pdf,.png',
    });

    const input = wrapper.find('input[type="file"]');
    expect(input.exists()).toBe(true);

    const file = new File(['hello'], 'homework.pdf', { type: 'application/pdf' });
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');

    expect(wrapper.emitted('select')?.[0]?.[0]).toEqual([file]);
    expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual(file);
  });

  it('supports drag-and-drop and clear action', async () => {
    const wrapper = mountDropzone();
    const zone = wrapper.find('.app-dropzone__zone');
    const file = new File(['abc'], 'notes.txt', { type: 'text/plain' });

    await zone.trigger('dragenter', { dataTransfer: { files: [file] } });
    expect(wrapper.classes()).toContain('app-dropzone--dragging');

    await zone.trigger('drop', { dataTransfer: { files: [file] } });
    expect(wrapper.classes()).not.toContain('app-dropzone--dragging');
    expect(wrapper.emitted('select')?.[0]?.[0]).toEqual([file]);

    await wrapper.setProps({ modelValue: file });
    expect(wrapper.find('.app-file-preview__name').text()).toBe('notes.txt');

    await wrapper.find('.app-dropzone__clear').trigger('click');
    expect(wrapper.emitted('clear')).toHaveLength(1);
    expect(wrapper.emitted('update:modelValue')?.at(-1)?.[0]).toBeNull();
  });

  it('shows every photo in a batch and revokes its preview URL on removal', async () => {
    const files = Array.from(
      { length: 10 },
      (_, index) => new File(['image'], `photo-${index}.png`, { type: 'image/png' }),
    );
    let sequence = 0;
    const create = vi
      .spyOn(URL, 'createObjectURL')
      .mockImplementation(() => `blob:photo-${sequence++}`);
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
    const wrapper = mountDropzone({ multiple: true, modelValue: files });
    try {
      expect(wrapper.findAll('.app-file-preview')).toHaveLength(10);
      expect(wrapper.findAll('.app-file-preview img')).toHaveLength(10);
      expect(create).toHaveBeenCalledTimes(10);

      await wrapper.findAll('.app-dropzone__clear')[9]!.trigger('click');
      expect(wrapper.emitted('update:modelValue')?.at(-1)?.[0]).toEqual(files.slice(0, 9));
      expect(wrapper.emitted('clear')).toBeUndefined();
      await wrapper.setProps({ modelValue: files.slice(0, 9) });
      expect(revoke).toHaveBeenCalledExactlyOnceWith('blob:photo-9');
    } finally {
      wrapper.unmount();
      expect(revoke).toHaveBeenCalledTimes(10);
      create.mockRestore();
      revoke.mockRestore();
    }
  });

  it('keeps type-specific placeholders when a file has no preview or its decoder rejects it', async () => {
    const files = [
      new File(['broken'], 'bad.png', { type: 'image/png' }),
      new File(['movie'], 'video.webm', { type: 'video/webm' }),
      new File(['audio'], 'audio.wav', { type: 'audio/wav' }),
      new File(['text'], 'document.txt', { type: 'text/plain' }),
    ];
    const wrapper = mountDropzone({ multiple: true, modelValue: files });
    try {
      const tiles = wrapper.findAll('.app-file-preview');
      await tiles[0]!.get('img').trigger('error');
      expect(tiles[0]!.find('img').exists()).toBe(false);
      expect(tiles.map((tile) => tile.get('use').attributes('href')?.split('#')[1])).toEqual([
        'image',
        'video-camera',
        'volume',
        'file-text',
      ]);
      expect(tiles[1]!.get('video').attributes('preload')).toBe('metadata');
      expect(tiles[3]!.get('.app-file-preview__name').attributes('title')).toBe('document.txt');
    } finally {
      wrapper.unmount();
    }
  });

  it('shows progress bar and cancel button during upload', async () => {
    const wrapper = mountDropzone({
      busy: true,
      progress: 64,
      statusText: 'Uploading part 2',
      cancellable: true,
    });

    const bar = wrapper.find('[role="progressbar"]');
    expect(bar.attributes('aria-valuenow')).toBe('64');
    expect(wrapper.text()).toContain('64%');
    expect(wrapper.text()).toContain('Uploading part 2');

    await wrapper.find('.app-dropzone__cancel').trigger('click');
    expect(wrapper.emitted('cancel')).toHaveLength(1);
  });

  it('offers an explicit retry after a failed upload', async () => {
    const wrapper = mountDropzone({
      error: 'Network unavailable',
      retryable: true,
    });

    expect(wrapper.get('[role="alert"]').text()).toContain('Network unavailable');
    await wrapper.get('.app-dropzone__retry').trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(1);
  });
});
