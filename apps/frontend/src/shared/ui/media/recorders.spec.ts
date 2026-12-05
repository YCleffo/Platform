import { i18n } from '@/shared/i18n';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AudioRecorder from './AudioRecorder.vue';
import VideoNoteRecorder from './VideoNoteRecorder.vue';

function fakeStream() {
  const stop = vi.fn();
  return { getTracks: () => [{ stop }], stop };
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
    vi.unstubAllGlobals();
  });

  it('stops a pending microphone stream when the audio recorder is cancelled', async () => {
    const camera = installPendingCamera();
    const wrapper = mount(AudioRecorder, {
      global: { plugins: [i18n] },
    });
    try {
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
