import { onBeforeUnmount, ref, shallowRef, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from './mediaController';

const mimeTypes = {
  audio: [
    'audio/webm;codecs=opus',
    'audio/webm',
    'audio/ogg;codecs=opus',
    'audio/ogg',
    'audio/mp4',
    'audio/aac',
  ],
  video: [
    'video/webm;codecs=vp9,opus',
    'video/webm;codecs=vp8,opus',
    'video/webm',
    'video/mp4;codecs=avc1,mp4a.40.2',
    'video/mp4',
  ],
};

export function useMediaRecorder(
  maxDurationSeconds: () => number,
  videoPreview?: Ref<HTMLVideoElement | null>,
) {
  const { t } = useI18n();
  const kind = videoPreview ? 'video' : 'audio';
  const unavailable = videoPreview ? 'media.cameraUnavailable' : 'media.micUnavailable';
  const streamInstance = shallowRef<MediaStream | null>(null);
  const isRecording = ref(false);
  const isPaused = ref(false);
  const recordingSeconds = ref(0);
  const recordedBlob = shallowRef<Blob | null>(null);
  const previewUrl = ref<string | null>(null);
  const errorMessage = ref<string | null>(null);
  let recorder: MediaRecorder | null = null;
  let timer: number | undefined;
  let pending: symbol | null = null;

  function clearTimer(): void {
    window.clearInterval(timer);
    timer = undefined;
  }

  function releaseStream(): void {
    clearTimer();
    if (videoPreview?.value) videoPreview.value.srcObject = null;
    streamInstance.value?.getTracks().forEach((track) => track.stop());
    streamInstance.value = null;
    recorder = null;
    isRecording.value = isPaused.value = false;
  }

  function reset(): void {
    pending = null;
    if (recorder) {
      recorder.onstop = recorder.ondataavailable = null;
      if (recorder.state !== 'inactive') recorder.stop();
    }
    releaseStream();
    if (previewUrl.value) mediaController.revokeObjectUrl(previewUrl.value);
    previewUrl.value = null;
    recordedBlob.value = null;
    recordingSeconds.value = 0;
  }

  async function openStream(): Promise<void> {
    if (pending || streamInstance.value) return;
    const request = Symbol();
    pending = request;
    errorMessage.value = null;
    try {
      const constraints: MediaStreamConstraints = { audio: true };
      if (videoPreview) {
        constraints.video = {
          width: { ideal: 480 },
          height: { ideal: 480 },
          aspectRatio: { ideal: 1 },
          facingMode: 'user',
        };
      }
      const stream = await navigator.mediaDevices.getUserMedia(constraints);
      // getUserMedia cannot be aborted while the browser permission prompt is open.
      if (pending !== request) {
        stream.getTracks().forEach((track) => track.stop());
        return;
      }
      streamInstance.value = stream;
      if (videoPreview?.value) {
        videoPreview.value.srcObject = stream;
        void videoPreview.value.play();
      }
    } catch {
      if (pending === request) {
        errorMessage.value = t(unavailable);
        releaseStream();
      }
    } finally {
      if (pending === request) pending = null;
    }
  }

  function stopRecording(): void {
    clearTimer();
    if (recorder && recorder.state !== 'inactive') recorder.stop();
  }

  async function startRecording(): Promise<void> {
    if (pending || recorder || recordedBlob.value) return;
    mediaController.notifyRecordingStart();
    if (!streamInstance.value) await openStream();
    if (!streamInstance.value) return;
    errorMessage.value = null;
    recordingSeconds.value = 0;
    try {
      const mimeType = mimeTypes[kind].find((type) => MediaRecorder.isTypeSupported(type));
      const current = new MediaRecorder(streamInstance.value, mimeType ? { mimeType } : undefined);
      recorder = current;
      const chunks: Blob[] = [];
      current.ondataavailable = ({ data }) => {
        if (data.size > 0) chunks.push(data);
      };
      current.onstop = () => {
        releaseStream();
        if (!chunks.length) {
          errorMessage.value = t('media.emptyRecording');
          return;
        }
        const blob = new Blob(chunks, { type: current.mimeType || `${kind}/webm` });
        recordedBlob.value = blob;
        previewUrl.value = mediaController.trackObjectUrl(URL.createObjectURL(blob));
      };
      current.start(250);
      isRecording.value = true;
      timer = window.setInterval(() => {
        if (isPaused.value) return;
        recordingSeconds.value++;
        if (recordingSeconds.value >= maxDurationSeconds()) stopRecording();
      }, 1000);
    } catch {
      errorMessage.value = t(unavailable);
      releaseStream();
    }
  }

  function pauseRecording(): void {
    if (recorder?.state === 'recording') {
      recorder.pause();
      isPaused.value = true;
    }
  }

  function resumeRecording(): void {
    if (recorder?.state === 'paused') {
      recorder.resume();
      isPaused.value = false;
    }
  }

  onBeforeUnmount(reset);

  return {
    isRecording,
    isPaused,
    recordingSeconds,
    recordedBlob,
    previewUrl,
    errorMessage,
    streamInstance,
    openStream,
    startRecording,
    pauseRecording,
    resumeRecording,
    stopRecording,
    reset,
  };
}
