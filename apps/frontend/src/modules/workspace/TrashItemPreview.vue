<script setup lang="ts">
import { ref, watch } from 'vue';
import { workspaceApi, type TrashItem } from '@/shared/api/workspaceApi';
import AppFilePreview from '@/shared/ui/media/AppFilePreview.vue';

const props = defineProps<{ item: TrashItem; organizationId: string | null }>();
const host = ref<HTMLElement | null>(null);
const visible = ref(false);
const url = ref<string | null>(null);

watch(host, (element, _, onCleanup) => {
  if (!element || typeof IntersectionObserver === 'undefined') return;
  const observer = new IntersectionObserver(([entry]) => {
    if (!entry?.isIntersecting) return;
    visible.value = true;
    observer.disconnect();
  });
  observer.observe(element);
  onCleanup(() => observer.disconnect());
});

watch(
  [
    visible,
    () => props.item.id,
    () => props.item.entityType === 'media.asset' && props.item.thumbnailAvailable === true,
    () => props.organizationId,
  ],
  async ([inView, id, available, org], _, onCleanup) => {
    url.value = null;
    if (!inView || !available || !org) return;
    const controller = new AbortController();
    let objectUrl: string | undefined;
    onCleanup(() => {
      controller.abort();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    });
    try {
      const image = await workspaceApi.getTrashThumbnail(id, org, controller.signal);
      if (
        controller.signal.aborted ||
        !['image/jpeg', 'image/png', 'image/webp'].includes(image.type)
      )
        return;
      objectUrl = URL.createObjectURL(image);
      url.value = objectUrl;
    } catch {
      // A file can have no generated thumbnail. Its file-type icon remains visible.
    }
  },
);
</script>

<template>
  <div
    ref="host"
    class="ws-trash-preview"
    aria-hidden="true"
  >
    <AppFilePreview
      :name="item.title"
      :mime="typeof item.metadata?.mime === 'string' ? item.metadata.mime : undefined"
      :thumbnail-url="url"
      thumbnail-only
    />
  </div>
</template>

<style scoped>
.ws-trash-preview {
  flex: none;
  inline-size: var(--space-48);
}
</style>
