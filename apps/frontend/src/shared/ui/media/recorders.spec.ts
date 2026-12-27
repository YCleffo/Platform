import { i18n } from '@/shared/i18n';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AudioRecorder from './AudioRecorder.vue';
import VideoNoteRecorder from './VideoNoteRecorder.vue';

function fakeStream() {
  const stop = vi.fn();
  return Object.assign(new MediaStream(), { getTracks: () => [{ stop }], stop });
}

function installPendingCamera() {
  const original = Object.getOwnPropertyDescriptor(navigator, 'mediaDevices');
  let resolveStream!: (stream: ReturnType<typeof fakeStream>) => void;
  const getUserMedia = vi.fn(
    () =>
      new Promise<ReturnType<typeof fakeStream>>((resolve) => {
        resolveStream = resolve;
      }),
  );
  Object.defineProperty(navigator, 'mediaDevices', {
    configurable: true,
    value: { getUserMedia },
  });
  return {
    getUserMedia,
    finish() {
      const stream = fakeStream();
      resolveStream(stream);
      return stream;
    },
    restore() {
      if (original) Object.defineProperty(navigator, 'mediaDevices', original);
      else Reflect.deleteProperty(navigator, 'mediaDevices');
    },
  };
}

describe('media recorders', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it.each(['audio', 'video'] as const)(
    'stops %s at the limit and releases its preview',
    async (kind) => {
      vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
      const camera = installPendingCamera();
      const revoke = vi.fn();
      const type = kind === 'audio' ? 'audio/webm' : 'video/webm';
      vi.stubGlobal(
        'URL',
        class extends URL {
          static override createObjectURL = () => 'blob:test';
          static override revokeObjectURL = revoke;
        },
      );
      vi.stubGlobal(
        'MediaRecorder',
        class {
          static isTypeSupported = (mime: string) => mime === type;
          state = 'inactive';
          mimeType: string;
          ondataavailable?: (event: { data: Blob }) => void;
          onstop?: () => void;
          constructor(_stream: MediaStream, options: MediaRecorderOptions) {
            this.mimeType = options.mimeType ?? '';
          }
          start() {
            this.state = 'recording';
          }
          pause() {
            this.state = 'paused';
          }
          resume() {
            this.state = 'recording';
          }
          stop() {
            this.state = 'inactive';
            this.ondataavailable?.({ data: new Blob(['payload']) });
            this.onstop?.();
          }
        },
      );
      vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue();
      const wrapper =
        kind === 'audio'
          ? mount(AudioRecorder, {
              props: { maxDurationSeconds: 2, autoStart: true },
              global: { plugins: [i18n] },
            })
          : mount(VideoNoteRecorder, {
              props: { maxDurationSeconds: 2 },
              global: { plugins: [i18n] },
            });
      try {
        const stream = camera.finish();
        await flushPromises();
        if (kind === 'audio') {
          await wrapper.get('.app-audio-recorder__control-btn').trigger('click');
          await vi.advanceTimersByTimeAsync(3000);
          expect(stream.stop).not.toHaveBeenCalled();
          await wrapper.get('.app-audio-recorder__control-btn').trigger('click');
        } else {
          await wrapper.get('.app-video-note-recorder__btn--record').trigger('click');
        }
        await vi.advanceTimersByTimeAsync(2000);
        expect(stream.stop).toHaveBeenCalledOnce();
        expect(wrapper.find('[src="blob:test"]').exists()).toBe(true);
        await wrapper
          .get(
            kind === 'audio'
              ? '.app-audio-recorder__actions button:last-child'
              : '.app-video-note-recorder__btn--send',
          )
          .trigger('click');
        expect(wrapper.emitted('record-complete')?.[0]?.[0]).toMatchObject({
          durationSeconds: 2,
          mimeType: type,
          blob: expect.any(Blob),
        });
      } finally {
        wrapper.unmount();
        camera.restore();
      }
      expect(revoke).toHaveBeenCalledOnce();
      expect(vi.getTimerCount()).toBe(0);
    },
  );

  it('stops a pending microphone stream when the audio recorder is cancelled', async () => {
    const camera = installPendingCamera();
    const wrapper = mount(AudioRecorder, {
      global: { plugins: [i18n] },
    });
    try {
      await wrapper.get('.app-audio-recorder__btn--start').trigger('click');
      await wrapper.get('.app-audio-recorder__btn--start').trigger('click');
      await flushPromises();
      expect(camera.getUserMedia).toHaveBeenCalledOnce();

      wrapper.unmount();
      const stream = camera.finish();
      await flushPromises();

      expect(stream.getTracks()[0]?.stop).toHaveBeenCalledOnce();
    } finally {
      camera.restore();
    }
  });

  it('releases camera and timer when the video recorder stops without data', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    const camera = installPendingCamera();
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue();
    vi.stubGlobal(
      'MediaRecorder',
      class {
        static isTypeSupported = () => false;
        state = 'inactive';
        onstop?: () => void;
        start() {
          this.state = 'recording';
        }
        stop() {
          this.state = 'inactive';
          this.onstop?.();
        }
      },
    );
    const wrapper = mount(VideoNoteRecorder, {
      props: { maxDurationSeconds: 1 },
      global: { plugins: [i18n] },
    });
    try {
      const stream = camera.finish();
      await flushPromises();
      await wrapper.get('.app-video-note-recorder__btn--record').trigger('click');
      await vi.advanceTimersByTimeAsync(1000);
      expect(wrapper.get('[role="alert"]').text()).toBe(i18n.global.t('media.emptyRecording'));
      expect(stream.stop).toHaveBeenCalledOnce();
      expect(vi.getTimerCount()).toBe(0);
      expect(wrapper.emitted('record-complete')).toBeUndefined();
    } finally {
      wrapper.unmount();
      camera.restore();
    }
  });

  it('stops a pending camera and microphone stream when the video note is cancelled', async () => {
    const camera = installPendingCamera();
    const wrapper = mount(VideoNoteRecorder, {
      global: { plugins: [i18n] },
    });
    try {
      await flushPromises();
      expect(camera.getUserMedia).toHaveBeenCalledOnce();

      wrapper.unmount();
      const stream = camera.finish();
      await flushPromises();

      expect(stream.getTracks()[0]?.stop).toHaveBeenCalledOnce();
    } finally {
      camera.restore();
    }
  });
});
