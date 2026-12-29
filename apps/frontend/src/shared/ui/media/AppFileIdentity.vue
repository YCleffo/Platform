<script setup lang="ts">
import { computed, useId } from 'vue';
import { fileExtension } from '@/shared/media/fileViewer';
import { useI18n } from 'vue-i18n';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppFilePreview from './AppFilePreview.vue';
import type { MediaKind } from './types';

const props = withDefaults(
  defineProps<{
    name: string;
    file?: Blob | null;
    mime?: string;
    kind?: MediaKind;
    thumbnailUrl?: string | null;
    grid?: boolean;
    disabled?: boolean;
    interactive?: boolean;
  }>(),
  { interactive: true },
);
defineEmits<{ preview: [] }>();
const { t } = useI18n();
const nameParts = computed(() => {
  const length = fileExtension(props.name).length;
  const split = length ? props.name.length - length - 1 : props.name.length;
  // Explicit breaks also work before digits, where browsers may keep a hyphen glued to the number.
  const segments = props.name.slice(0, split).match(/[^_.-]*[_.-]+|[^_.-]+/gu) ?? [];
  return { segments, suffix: props.name.slice(split) };
});
const detailsId = `file-details-${useId()}`;
</script>

<template>
  <div
    class="app-file-summary"
    :class="{ 'app-file-summary--grid': grid }"
  >
    <AppFilePreview
      :file="file"
      :name="name"
      :mime="mime"
      :kind="kind"
      :thumbnail-url="thumbnailUrl"
      thumbnail-only
    />
    <div class="app-file-summary__details">
      <component
        :is="interactive ? 'button' : 'span'"
        class="app-file-identity"
        v-tooltip="interactive"
        v-bind="
          interactive
            ? {
                type: 'button',
                'data-context-long-press': '',
                'aria-label': `${t('media.preview')} ${name}`,
                'aria-describedby': $slots.default ? detailsId : undefined,
                disabled,
                onClick: () => $emit('preview'),
              }
            : {}
        "
      >
        <strong :title="interactive ? undefined : name">
          <template
            v-for="(part, index) in nameParts.segments"
            :key="index"
          >
            <wbr v-if="index" />
            <span>{{ part }}</span>
          </template>
          <span
            v-if="nameParts.suffix"
            class="app-file-identity__extension"
          >
            {{ nameParts.suffix }}
          </span>
        </strong>
      </component>
      <span
        v-if="$slots.default"
        :id="detailsId"
        class="app-file-summary__metadata"
      >
        <slot />
      </span>
    </div>
  </div>
</template>

<style scoped>
.app-file-summary {
  position: relative;
  display: grid;
  grid-template-columns: var(--control-size-m) minmax(0, 1fr);
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  max-width: 100%;
  text-align: start;
  color: var(--text-1);
}

.app-file-identity {
  min-inline-size: 0;
  max-inline-size: 100%;
  padding: 0;
  border-radius: var(--radius-control-s);
  text-align: inherit;
  color: inherit;
}

/* Keep the thumbnail and metadata in the preview hit area, outside the button's name. */
button.app-file-identity::after {
  content: '';
  position: absolute;
  inset: 0;
}

button.app-file-identity:not(:disabled):hover strong,
button.app-file-identity:focus-visible strong {
  text-decoration: underline;
}

.app-file-summary--grid {
  grid-template-columns: minmax(0, 1fr);
  inline-size: 100%;
}

.app-file-summary__details,
.app-file-summary__metadata {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
  max-inline-size: 100%;
  justify-items: start;
  gap: var(--space-2);
  white-space: normal;
  overflow-wrap: anywhere;
}

.app-file-summary__metadata:empty {
  display: none;
}

.app-file-identity__extension {
  display: inline-block;
  max-inline-size: 100%;
  vertical-align: bottom;
}

.app-file-identity strong {
  display: block;
  text-wrap: pretty;
  white-space: normal;
  overflow-wrap: anywhere;
}
</style>
