<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = withDefaults(
  defineProps<{
    src?: string;
    name?: string;
    mime?: string;
    sizeBytes?: number;
  }>(),
  {
    src: undefined,
    name: 'document',
    mime: 'application/octet-stream',
    sizeBytes: undefined,
  },
);

const { t } = useI18n();

const textContent = ref<string | null>(null);
const textLoading = ref(false);
const textError = ref(false);
let textAbortController: AbortController | null = null;

const normalizedMime = computed(() => (props.mime || '').toLowerCase().split(';')[0]!.trim());
const lowerName = computed(() => (props.name || '').toLowerCase());

const isSafeUrl = computed(() => {
  if (!props.src) return false;
  if (props.src.startsWith('/') || props.src.startsWith('blob:')) return true;
  try {
    const parsed = new URL(
      props.src,
      typeof window !== 'undefined' ? window.location.origin : 'http://localhost',
    );
    return parsed.protocol === 'https:' || parsed.protocol === 'http:';
  } catch {
    return false;
  }
});

const isPdf = computed(
  () => normalizedMime.value === 'application/pdf' || lowerName.value.endsWith('.pdf'),
);

const isText = computed(
  () =>
    normalizedMime.value === 'text/plain' ||
    normalizedMime.value === 'text/markdown' ||
    normalizedMime.value === 'text/csv' ||
    normalizedMime.value === 'application/json' ||
    lowerName.value.endsWith('.txt') ||
    lowerName.value.endsWith('.md') ||
    lowerName.value.endsWith('.csv') ||
    lowerName.value.endsWith('.log') ||
    lowerName.value.endsWith('.json'),
);

async function loadTextPreview(): Promise<void> {
  textAbortController?.abort();
  textAbortController = null;
  textContent.value = null;
  textError.value = false;
  if (!isText.value || !isSafeUrl.value || !props.src) return;
  if (props.sizeBytes && props.sizeBytes > 1024 * 1024) {
    return;
  }
  const controller = new AbortController();
  textAbortController = controller;
  textLoading.value = true;
  try {
    const res = await fetch(props.src, { signal: controller.signal });
    if (!res.ok) {
      if (!controller.signal.aborted) textError.value = true;
      return;
    }
    const text = await res.text();
    if (!controller.signal.aborted) {
      textContent.value = text;
    }
  } catch {
    if (!controller.signal.aborted) textError.value = true;
  } finally {
    if (!controller.signal.aborted) textLoading.value = false;
  }
}

onBeforeUnmount(() => {
  textAbortController?.abort();
  textAbortController = null;
});

watch(
  () => [props.src, props.mime, props.name] as const,
  () => {
    void loadTextPreview();
  },
  { immediate: true },
);
</script>

<template>
  <div class="app-document-preview">
    <div
      v-if="!isSafeUrl"
      class="app-document-preview__fallback"
      role="alert"
    >
      <p>{{ t('media.unavailable') }}</p>
    </div>

    <div
      v-else-if="isPdf"
      class="app-document-preview__pdf-wrap"
    >
      <iframe
        :src="src"
        :title="name"
        class="app-document-preview__pdf"
        referrerpolicy="no-referrer"
      />
      <div class="app-document-preview__actions">
        <a
          :href="src"
          target="_blank"
          rel="noopener noreferrer"
          class="app-document-preview__action"
        >
          {{ t('media.openInNewTab') }}
        </a>
        <a
          :href="src"
          :download="name"
          class="app-document-preview__action"
        >
          {{ t('media.download') }}
        </a>
      </div>
    </div>

    <div
      v-else-if="isText"
      class="app-document-preview__text-wrap"
    >
      <div
        v-if="textLoading"
        class="app-document-preview__fallback"
      >
        {{ t('media.loading') }}
      </div>
      <div
        v-else-if="textError || textContent === null"
        class="app-document-preview__fallback"
      >
        <p>{{ t('media.unsupportedPreview') }}</p>
        <a
          :href="src"
          :download="name"
          class="app-document-preview__action"
        >
          {{ t('media.download') }}
        </a>
      </div>
      <pre
        v-else
        class="app-document-preview__pre"
        >{{ textContent }}</pre>
    </div>

    <div
      v-else
      class="app-document-preview__fallback"
    >
      <p class="app-document-preview__name">{{ name }}</p>
      <p>{{ t('media.unsupportedPreview') }}</p>
      <a
        :href="src"
        :download="name"
        class="app-document-preview__action"
      >
        {{ t('media.download') }}
      </a>
    </div>
  </div>
</template>

<style scoped>
.app-document-preview {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.app-document-preview__pdf-wrap {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.app-document-preview__pdf {
  width: 100%;
  height: 64vh;
  min-height: 360px;
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--color-white);
}

.app-document-preview__actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
}

.app-document-preview__action {
  display: inline-flex;
  align-items: center;
  padding: 6px 12px;
  border-radius: 8px;
  background: var(--surface-2);
  color: var(--text-1);
  border: 1px solid var(--border);
  text-decoration: none;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}

.app-document-preview__pre {
  margin: 0;
  padding: 14px;
  max-height: 60vh;
  overflow: auto;
  border-radius: var(--radius-card-m);
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-1);
  font-family: var(--font-mono, monospace);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  white-space: pre-wrap;
  word-break: break-word;
}

.app-document-preview__fallback {
  padding: 24px;
  text-align: center;
  border-radius: var(--radius-card-m);
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-2);
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.app-document-preview__name {
  color: var(--text-1);
  font-weight: var(--type-h3-weight);
  margin: 0;
}
</style>
