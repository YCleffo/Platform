import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

type NativeFullscreenVideo = HTMLVideoElement & { webkitEnterFullscreen?: () => void };

export function useVideoPresentation(
  getVideo: () => HTMLVideoElement | null | undefined,
  getFullscreenTarget: () => HTMLElement | null | undefined,
) {
  const isFullscreen = ref(false);
  const isPipActive = ref(false);
  const canFullscreen = computed(() =>
    Boolean(
      getVideo() &&
      (document.fullscreenEnabled || (getVideo() as NativeFullscreenVideo).webkitEnterFullscreen),
    ),
  );
  const canPictureInPicture = computed(() => {
    const video = getVideo();
    return Boolean(
      video &&
      document.pictureInPictureEnabled &&
      !video.disablePictureInPicture &&
      typeof video.requestPictureInPicture === 'function',
    );
  });

  function sync(): void {
    const video = getVideo();
    isPipActive.value = Boolean(video && document.pictureInPictureElement === video);
    const target = getFullscreenTarget();
    isFullscreen.value = Boolean(target && document.fullscreenElement === target);
  }

  watch(
    getVideo,
    (video, _previous, cleanup) => {
      video?.addEventListener('enterpictureinpicture', sync);
      video?.addEventListener('leavepictureinpicture', sync);
      cleanup(() => {
        video?.removeEventListener('enterpictureinpicture', sync);
        video?.removeEventListener('leavepictureinpicture', sync);
      });
      sync();
    },
    { flush: 'post' },
  );
  onMounted(() => document.addEventListener('fullscreenchange', sync));
  onBeforeUnmount(() => document.removeEventListener('fullscreenchange', sync));

  async function toggleFullscreen(): Promise<void> {
    const target = getFullscreenTarget();
    try {
      if (target && document.fullscreenElement === target) await document.exitFullscreen();
      else if (document.fullscreenEnabled && target?.requestFullscreen)
        await target.requestFullscreen();
      else (getVideo() as NativeFullscreenVideo | undefined)?.webkitEnterFullscreen?.();
    } catch {
      sync();
    }
  }

  async function togglePip(): Promise<void> {
    const video = getVideo();
    if (!video || !canPictureInPicture.value) return;
    try {
      if (document.pictureInPictureElement === video) await document.exitPictureInPicture();
      else await video.requestPictureInPicture();
    } catch {
      sync();
    }
  }

  return {
    canFullscreen,
    canPictureInPicture,
    isFullscreen,
    isPipActive,
    toggleFullscreen,
    togglePip,
  };
}
