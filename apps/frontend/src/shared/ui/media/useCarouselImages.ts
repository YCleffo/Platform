import { shallowRef, watch, type ComputedRef } from 'vue';
import { createFileSource, type ViewerFile } from '@/shared/media/fileViewer';
import { imagePreviewUrl } from '@/shared/media/imagePreview';
import type { MediaSource } from '@/shared/media/types';

type Preview = { url?: string; failed?: boolean };

export function useCarouselImages(files: ComputedRef<ViewerFile[]>) {
  const previews = shallowRef(new Map<string, Preview>());
  const entries = new Map<
    string,
    {
      file: ViewerFile;
      controller: AbortController;
      source: ReturnType<typeof createFileSource>;
      resolved?: MediaSource;
      pending?: boolean;
      automaticRetry?: boolean;
    }
  >();

  function set(id: string, preview?: Preview) {
    const next = new Map(previews.value);
    if (preview) next.set(id, preview);
    else next.delete(id);
    previews.value = next;
  }

  async function load(id: string, refresh = false) {
    const entry = entries.get(id);
    if (!entry || entry.pending) return;
    const {
      file,
      source,
      controller: { signal },
    } = entry;
    entry.pending = true;
    try {
      const previousUrl = previews.value.get(id)?.url;
      const resolved = await source.resolve(refresh ? entry.resolved : undefined);
      const url = await imagePreviewUrl(file, resolved, source, signal);
      if (signal.aborted) return;
      entry.resolved = resolved;
      set(id, refresh && previousUrl === url ? { failed: true } : { url });
    } catch {
      if (!signal.aborted) set(id, { failed: true });
    } finally {
      entry.pending = false;
    }
  }

  function imageError(id: string) {
    const entry = entries.get(id);
    if (!entry || entry.pending) return;
    if ((entry.file.resolveSource || entry.file.previewSource) && !entry.automaticRetry) {
      entry.automaticRetry = true;
      void load(id, true);
    } else set(id, { failed: true });
  }

  function retry(id: string) {
    set(id);
    void load(id, true);
  }

  function remove(id: string) {
    entries.get(id)?.controller.abort();
    entries.delete(id);
    set(id);
  }

  watch(
    files,
    (visible) => {
      for (const [id, entry] of entries) {
        if (!visible.includes(entry.file)) remove(id);
      }
      for (const file of visible) {
        if (entries.has(file.id)) continue;
        const controller = new AbortController();
        const source = createFileSource(
          file.previewSource ? { ...file, resolveSource: file.previewSource } : file,
          controller.signal,
        );
        entries.set(file.id, { file, controller, source });
        void load(file.id);
      }
    },
    { immediate: true },
  );

  return { previews, retry, imageError, dispose: () => [...entries.keys()].forEach(remove) };
}
