import { ref } from 'vue';
import { beforeEach, describe, it, expect, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { closeFileViewer, fileViewerSession } from '@/shared/media/fileViewer';
import { mediaController } from '@/shared/media/mediaController';
import MediaPlayer from './MediaPlayer.vue';
import AudioPlayer from './AudioPlayer.vue';
import VoiceMessagePlayer from './VoiceMessagePlayer.vue';
import VideoPlayer from './VideoPlayer.vue';
import AppMediaCarousel from './AppMediaCarousel.vue';
import DocumentPreview from './DocumentPreview.vue';
import AudioWaveform from './AudioWaveform.vue';
import VideoNotePlayer from './VideoNotePlayer.vue';
import VideoNoteRecorder from './VideoNoteRecorder.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import FileAttachment from './FileAttachment.vue';
import type { MediaAsset } from './types';

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string) => key,
    locale: ref('en'),
  }),
}));

describe('Media UI Kit', () => {
  beforeEach(() => {
    closeFileViewer();
    mediaController.reset();
    mediaController.setPlaybackRate(1);
    mediaController.setVolume(1);
    window.localStorage.clear();
  });

  it.each([AudioPlayer, VideoPlayer])(
    'handles keyboard playback controls only on the player itself',
    async (component) => {
      const wrapper = mount(component, {
        props: { src: '/media', durationHint: 12, policy: 'independent' },
      });
      try {
        const media = wrapper.get('audio,video').element as HTMLMediaElement;
        await wrapper.trigger('keydown', { key: 'ArrowRight' });
        expect(media.currentTime).toBe(5);
        await wrapper.get('button').trigger('keydown', { key: 'ArrowRight' });
        expect(media.currentTime).toBe(5);
        await wrapper.trigger('keydown', { key: 'ArrowLeft' });
        expect(media.currentTime).toBe(0);
        const initial = media.muted;
        await wrapper.trigger('keydown', { key: 'M' });
        expect(media.muted).toBe(!initial);
        await wrapper.get('audio,video').trigger('play');
        await wrapper.get('audio,video').trigger('pause');
        await wrapper.get('audio,video').trigger('ended');
        for (const event of ['play', 'pause', 'ended'])
          expect(wrapper.emitted(event)).toHaveLength(1);
      } finally {
        wrapper.unmount();
      }
    },
  );

  it.each([
    [AudioPlayer, 'audio'],
    [VideoPlayer, 'video'],
    [VideoNotePlayer, 'video_note'],
  ] as const)('keeps reactive source metadata in the registered track', async (component, kind) => {
    const registered = vi.spyOn(mediaController, 'registerInstance');
    const asset: MediaAsset = {
      id: 'clip',
      kind,
      originalName: 'Sample',
      originalMime: 'video/webm',
      sizeBytes: 1234,
      durationSeconds: 12,
      status: 'READY',
      playbackUrl: '/sample',
    };
    const wrapper = mount(component, { props: { asset } });
    try {
      const instance = registered.mock.calls[0]?.[0];
      expect(instance?.getTrack()).toMatchObject({
        trackKey: 'asset:clip',
        kind,
        title: 'Sample',
        durationHint: 12,
        src: '/sample',
      });
      const resolveSource = vi.fn();
      await wrapper.setProps({
        src: '/other',
        trackKey: 'next',
        title: 'Second',
        durationHint: 9,
        resolveSource,
      });
      expect(instance?.getTrack()).toMatchObject({
        trackKey: 'next',
        kind,
        title: 'Second',
        durationHint: 9,
        src: '/other',
        resolveSource,
      });
      expect(resolveSource).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
      registered.mockRestore();
    }
  });

  it('renders VoiceMessagePlayer for voice media kind', () => {
    const asset: MediaAsset = {
      id: 'ast-voice-1',
      kind: 'voice',
      originalName: 'voice_note.ogg',
      originalMime: 'audio/ogg',
      sizeBytes: 15400,
      sha256: 'a'.repeat(64),
      storageKey: 'stg-1',
      durationSeconds: 12.5,
      status: 'READY',
      playbackUrl: '/api/media/stream/ast-voice-1',
    };

    const wrapper = mount(MediaPlayer, {
      props: { asset },
    });

    expect(wrapper.findComponent(VoiceMessagePlayer).exists()).toBe(true);
    expect(wrapper.findComponent(AudioPlayer).exists()).toBe(true);
    expect(wrapper.text()).toContain('0:00 / 0:12');
  });

  it('renders VideoNotePlayer for video_note media kind', () => {
    const asset: MediaAsset = {
      id: 'ast-video-1',
      kind: 'video_note',
      originalName: 'circle.mp4',
      originalMime: 'video/mp4',
      sizeBytes: 124000,
      sha256: 'b'.repeat(64),
      storageKey: 'stg-2',
      durationSeconds: 8.0,
      status: 'READY',
      playbackUrl: '/api/media/stream/ast-video-1',
    };

    const wrapper = mount(MediaPlayer, {
      props: { asset },
    });

    expect(wrapper.findComponent(VideoNotePlayer).exists()).toBe(true);
    expect(wrapper.find('.app-video-note-player').exists()).toBe(true);
  });

  it('cycles playback speed on VideoNotePlayer', async () => {
    const wrapper = mount(VideoNotePlayer, {
      props: {
        src: '/test.mp4',
        autoplay: false,
      },
    });

    // Simulate play so speed button is visible
    await wrapper.find('.app-video-note-player__overlay').trigger('click');
    await wrapper.find('video').trigger('play');
    const speedBtn = wrapper.find('.app-video-note-player__speed');
    expect(speedBtn.exists()).toBe(true);
    expect(speedBtn.text()).toBe('1x');

    await speedBtn.trigger('click');
    expect(speedBtn.text()).toBe('1.5x');

    await speedBtn.trigger('click');
    expect(speedBtn.text()).toBe('2x');
  });

  it('renders FileAttachment for document media kind', () => {
    const asset: MediaAsset = {
      id: 'ast-doc-1',
      kind: 'document',
      originalName: 'assignment_guide.pdf',
      originalMime: 'application/pdf',
      sizeBytes: 204800,
      sha256: 'c'.repeat(64),
      storageKey: 'stg-3',
      status: 'READY',
      playbackUrl: '/api/media/stream/ast-doc-1',
    };

    const wrapper = mount(MediaPlayer, {
      props: { asset },
    });

    expect(wrapper.findComponent(FileAttachment).exists()).toBe(true);
    expect(wrapper.text()).toContain('assignment_guide.pdf');
    expect(wrapper.text()).toContain('200 KB');
  });

  it('handles seeking in AudioWaveform correctly', async () => {
    const wrapper = mount(AudioWaveform, {
      props: {
        progress: 0.3,
        barCount: 20,
      },
    });

    await wrapper.trigger('keydown.right');
    expect(wrapper.emitted('seek')?.[0]).toEqual([0.35]);

    await wrapper.trigger('keydown.left');
    expect(wrapper.emitted('seek')?.[1]).toEqual([0.25]);

    await wrapper.trigger('keydown.home');
    expect(wrapper.emitted('seek')?.[2]).toEqual([0]);

    await wrapper.trigger('keydown.end');
    expect(wrapper.emitted('seek')?.[3]).toEqual([1]);
  });

  it('toggles playback speed in AudioPlayer', async () => {
    const wrapper = mount(AudioPlayer, {
      props: {
        src: '/test.mp3',
      },
    });

    const speedBtn = wrapper.find('.app-audio-player__speed-btn');
    expect(speedBtn.text()).toBe('1x');

    await speedBtn.trigger('click');
    expect(speedBtn.text()).toBe('1.5x');

    await speedBtn.trigger('click');
    expect(speedBtn.text()).toBe('2x');

    await speedBtn.trigger('click');
    expect(speedBtn.text()).toBe('1x');
  });

  it('keeps a signed playback descriptor and its start callback in the common player', () => {
    const resolveSource = vi.fn();
    const resolveWaveform = vi.fn();
    const onStart = vi.fn();
    const wrapper = mount(MediaPlayer, {
      props: {
        presentation: 'viewer',
        file: {
          id: 'voice-signed',
          name: 'Voice',
          kind: 'voice',
          trackKey: 'voice-key',
          resolveSource,
          resolveWaveform,
          durationHint: 9,
          onStart,
        },
      },
    });
    const player = wrapper.getComponent(AudioPlayer);
    expect(player.props()).toMatchObject({
      trackKey: 'voice-key',
      resolveSource,
      resolveWaveform,
      durationHint: 9,
      title: 'Voice',
      showDownload: false,
    });
    expect(resolveSource).not.toHaveBeenCalled();
    player.vm.$emit('start');
    expect(onStart).toHaveBeenCalledOnce();
    expect(wrapper.emitted('start')).toHaveLength(1);
    wrapper.unmount();
  });

  it('renders VideoNoteRecorder and handles cancel', async () => {
    const wrapper = mount(VideoNoteRecorder, {
      props: { size: 240 },
    });
    expect(wrapper.find('.app-video-note-recorder__bubble').exists()).toBe(true);
    const cancelBtn = wrapper.find('.app-video-note-recorder__btn--cancel');
    expect(cancelBtn.exists()).toBe(true);
    await cancelBtn.trigger('click');
    expect(wrapper.emitted('cancel')).toBeTruthy();
  });

  it('renders VideoPlayer for video media kind with controls', () => {
    const wrapper = mount(MediaPlayer, {
      props: {
        kind: 'video',
        src: '/clip.mp4',
        name: 'Lesson Video',
      },
    });
    expect(wrapper.findComponent(VideoPlayer).exists()).toBe(true);
    expect(wrapper.find('video').exists()).toBe(true);
    expect(wrapper.find('.app-video-player__controls').exists()).toBe(true);
  });

  it('navigates between photos and video and keeps the shared video controls', async () => {
    const wrapper = mount(AppMediaCarousel, {
      props: {
        modelValue: '1',
        thumbnails: true,
        items: [
          { id: '1', src: '/img1.png', name: 'First', kind: 'image' },
          { id: '2', src: '/clip.mp4', name: 'Second.mp4' },
        ],
      },
    });
    await flushPromises();
    expect(wrapper.text()).toContain('1 / 2');
    const stage = wrapper.get('.app-media-carousel__stage');
    const img = stage.get('img');
    expect(img.attributes('src')).toMatch(/img1.png$/);
    await img.trigger('load');
    await stage.trigger('keydown', { key: '+' });
    expect(wrapper.text()).toContain('125%');

    await wrapper.get('button[aria-label="Second.mp4"]').trigger('click');
    expect(wrapper.emitted('update:modelValue')).toEqual([['2']]);
    await wrapper.setProps({ modelValue: '2' });
    expect(wrapper.text()).toContain('2 / 2');
    expect(wrapper.findComponent(VideoPlayer).exists()).toBe(true);
    expect(wrapper.find('.app-video-player__controls').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('125%');
    wrapper.unmount();
  });

  it('allows disabling the carousel chrome and only resolves nearby photos', async () => {
    const distant = vi.fn(async () => ({ url: '/photo3.png' }));
    const wrapper = mount(AppMediaCarousel, {
      props: {
        arrows: false,
        counter: false,
        zoom: false,
        swipe: false,
        fullscreen: false,
        slideshow: false,
        items: [
          { id: '1', name: 'Photo 1.png', src: '/photo1.png' },
          { id: '2', name: 'Photo 2.png', src: '/photo2.png' },
          { id: '3', name: 'Photo 3.png', resolveSource: distant },
          { id: '4', name: 'Notes.txt', src: '/notes.txt' },
        ],
      },
    });
    await flushPromises();
    expect(distant).not.toHaveBeenCalled();
    expect(wrapper.find('output').exists()).toBe(false);
    expect(wrapper.find('button').exists()).toBe(false);
    await wrapper.get('.app-media-carousel__stage').trigger('keydown', { key: 'End' });
    await flushPromises();
    expect(wrapper.emitted('update:modelValue')).toEqual([['3']]);
    expect(distant).toHaveBeenCalledOnce();
    expect(wrapper.get('.app-media-carousel__slide--current img').attributes('src')).toMatch(
      /photo3.png$/,
    );
    wrapper.unmount();
  });

  it('handles Ctrl-wheel locally and mirrors only the current photo', async () => {
    const wrapper = mount(AppMediaCarousel, {
      props: { thumbnails: true, items: [{ id: '1', name: 'Photo.png', src: '/photo.png' }] },
    });
    await flushPromises();
    const root = wrapper.get('.app-media-carousel');
    const img = root.get('img');
    await img.trigger('load');
    const wheel = new WheelEvent('wheel', { deltaY: -120, cancelable: true });
    // Happy DOM does not populate modifier properties on WheelEvent.
    Object.defineProperty(wheel, 'ctrlKey', { value: true });
    root.element.dispatchEvent(wheel);
    expect(wheel.defaultPrevented).toBe(true);
    const scroll = new WheelEvent('wheel', { deltaY: -120, cancelable: true });
    root.element.dispatchEvent(scroll);
    expect(scroll.defaultPrevented).toBe(false);
    expect(wrapper.find('.app-media-carousel__thumbs').exists()).toBe(false);
    expect(wrapper.find('output').exists()).toBe(false);
    const mirror = wrapper.get('button[aria-label="media.mirrorImage"]');
    await mirror.trigger('click');
    expect(mirror.attributes('aria-pressed')).toBe('true');
    expect(img.attributes('style')).toContain('scaleX(-1)');
    expect(wrapper.text()).toContain('127%');
    await wrapper.get('button[aria-label="media.resetZoom"]').trigger('click');
    expect(mirror.attributes('aria-pressed')).toBe('false');
    expect(wrapper.text()).toContain('100%');
    wrapper.unmount();
  });

  it('starts on demand, pauses without advancing, and stops on a video', async () => {
    const wrapper = mount(AppMediaCarousel, {
      props: {
        loop: true,
        items: [
          { id: '1', name: 'First.png', src: '/first.png' },
          { id: '2', name: 'Second.png', src: '/second.png' },
          { id: '3', name: 'Video.mp4', src: '/video.mp4' },
        ],
      },
    });
    await flushPromises();
    vi.useFakeTimers();
    try {
      await vi.advanceTimersByTimeAsync(5000);
      expect(wrapper.text()).toContain('1 / 3');
      await wrapper.get('button[aria-label="media.startSlideshow"]').trigger('click');
      await vi.advanceTimersByTimeAsync(5000);
      expect(wrapper.text()).toContain('2 / 3');
      await wrapper.get('button[aria-label="media.pauseSlideshow"]').trigger('click');
      await vi.advanceTimersByTimeAsync(5000);
      expect(wrapper.text()).toContain('2 / 3');
      await wrapper.get('button[aria-label="media.startSlideshow"]').trigger('click');
      await vi.advanceTimersByTimeAsync(10_000);
      expect(wrapper.text()).toContain('3 / 3');
      expect(wrapper.findComponent(VideoPlayer).exists()).toBe(true);
      expect(wrapper.find('button[aria-label="media.pauseSlideshow"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
      vi.useRealTimers();
    }
  });

  it('sends an attachment to the global viewer', async () => {
    const wrapper = mount(FileAttachment, { props: { name: 'report.pdf', url: '/report.pdf' } });
    await wrapper.get('button[aria-label="media.preview report.pdf"]').trigger('click');
    expect(fileViewerSession.value?.files[0]?.name).toBe('report.pdf');
    wrapper.unmount();
    expect(fileViewerSession.value).toBeNull();
  });

  it('transfers inline actions to the host without removing viewer download capabilities', async () => {
    const file = { id: 'report', name: 'report.pdf', src: '/report.pdf', mime: 'application/pdf' };
    const wrapper = mount(MediaPlayer, { props: { file, compactActions: true } });
    try {
      expect(wrapper.findAll('button')).toHaveLength(1);
      const trigger = wrapper.get('button[aria-label="media.preview report.pdf"]');
      expect(trigger.text()).toContain(file.name);
      await trigger.trigger('click');
      expect(fileViewerSession.value?.files[0]).toEqual(file);
      await wrapper.setProps({ compactActions: false });
      expect(wrapper.find('button[aria-label="media.download report.pdf"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('allows wrapping a filename at separators without changing the name or suffix', () => {
    const file = { id: 'photo', name: 'landscape-3840x2160_4.PNG', src: '/photo.png' };
    const wrapper = mount(FileAttachment, { props: { file, compactActions: true } });
    try {
      const trigger = wrapper.get('button[aria-label="media.preview landscape-3840x2160_4.PNG"]');
      expect(trigger.text()).toBe(file.name);
      expect(trigger.findAll('wbr')).toHaveLength(2);
      expect(trigger.get('.app-file-identity__extension').text()).toBe('.PNG');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the filename, extension and permitted commands in a compact attachment', async () => {
    const download = vi.fn(async (_signal: AbortSignal) => undefined);
    const file = { id: 'notes', name: 'Lesson notes.TXT', src: '/notes.txt', download };
    const wrapper = mount(FileAttachment, {
      props: { file, compactActions: true, removeLabel: 'Delete' },
    });
    try {
      const trigger = wrapper.get('button[aria-label="media.preview Lesson notes.TXT"]');
      expect(trigger.text()).toBe(file.name);
      expect(trigger.get('.app-file-identity__extension').text()).toBe('.TXT');
      await trigger.trigger('click');
      expect(fileViewerSession.value?.files[0]).toEqual(file);
      const menu = wrapper.getComponent(AppContextMenu);
      const actions = menu.props('items') ?? [];
      expect(actions.map((item) => item.id)).toEqual(['preview', 'download', 'remove']);
      const [, save, remove] = actions;
      menu.vm.$emit('select', save!, null);
      await flushPromises();
      expect(download).toHaveBeenCalledOnce();
      await wrapper.setProps({ removeDisabled: true });
      menu.vm.$emit('select', remove!, null);
      expect(wrapper.emitted('remove')).toBeUndefined();
      await wrapper.setProps({ removeDisabled: false });
      menu.vm.$emit('select', remove!, null);
      expect(wrapper.emitted('remove')).toHaveLength(1);
      await wrapper.setProps({ removeLabel: undefined });
      expect(wrapper.findComponent(AppContextMenu).exists()).toBe(false);
      expect(wrapper.find('button[aria-label="media.download Lesson notes.TXT"]').exists()).toBe(
        true,
      );
    } finally {
      wrapper.unmount();
    }
  });

  it.each([false, true, 'external'] as const)(
    'shows download-only attachments without offering an unavailable preview in mode %s',
    async (compactActions) => {
      const download = vi.fn(async (_signal: AbortSignal) => undefined);
      const wrapper = mount(FileAttachment, {
        props: { file: { id: 'archive', name: 'archive.zip', download }, compactActions },
      });
      expect(wrapper.find('[aria-label="media.preview archive.zip"]').exists()).toBe(false);
      await wrapper.get('[aria-label="media.download archive.zip"]').trigger('click');
      expect(download).toHaveBeenCalledOnce();
      wrapper.unmount();
    },
  );

  it('renders the unsupported state without embedding a native document frame', () => {
    const wrapper = mount(DocumentPreview, {
      props: {
        file: { id: 'doc', src: '/report.doc', name: 'report.doc', mime: 'application/msword' },
      },
    });
    expect(wrapper.find('iframe').exists()).toBe(false);
    expect(wrapper.text()).toContain('media.unsupportedPreview');
    wrapper.unmount();
  });
});
