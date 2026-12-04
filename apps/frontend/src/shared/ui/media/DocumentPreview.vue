<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { PDFDocumentLoadingTask, PDFDocumentProxy, RenderTask } from 'pdfjs-dist';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import {
  createFileSource,
  fileCapability,
  normalizeMime,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { PreviewLimitError, previewText, readPreviewBytes } from '@/shared/media/documentBytes';
import type { OfficeSection } from '@/shared/media/officePreview';
import type { TextRun } from '@/shared/media/textHighlight';

const props = defineProps<{ file: ViewerFile }>();
const { t } = useI18n();
const capability = computed(() => fileCapability(props.file));
const state = ref<'loading' | 'ready' | 'unsupported' | 'error' | 'limited'>('loading');
const retry = ref(0);
const canvas = ref<HTMLCanvasElement>();
const scrollArea = ref<HTMLElement>();
const canvasWidth = ref(720);
const runs = shallowRef<TextRun[]>([]);
const text = ref('');
const sections = shallowRef<OfficeSection[]>([]);
const section = ref(0);
const truncated = ref(false);
const pdf = shallowRef<PDFDocumentProxy>();
const page = ref(1);
const pageInput = ref(1);
const zoom = ref(100);
const query = ref('');
const searching = ref(false);
const renderPending = ref(false);
const searchMessage = ref('');
const copyMessage = ref('');
const pageText = ref('');
const matches = ref<number[]>([]);
const match = ref(0);
let search: AbortController | undefined;

const copyText = computed(() => {
  if (capability.value === 'pdf') return pageText.value;
  if (capability.value === 'text') return text.value;
  const active = sections.value[section.value];
  return (
    active?.paragraphs?.join('\n') ?? active?.rows?.map((row) => row.join('\t')).join('\n') ?? ''
  );
});

watch(
  () => [props.file, retry.value] as const,
  (_value, _old, cleanup) => {
    const controller = new AbortController();
    const { signal } = controller;
    let task: PDFDocumentLoadingTask | undefined;
    const destroy = () => {
      void task?.destroy().catch(() => undefined);
    };
    cleanup(() => {
      controller.abort();
      search?.abort();
      destroy();
    });
    state.value = 'loading';
    pdf.value = undefined;
    runs.value = [];
    sections.value = [];
    text.value = pageText.value = query.value = searchMessage.value = copyMessage.value = '';
    page.value = pageInput.value = 1;
    zoom.value = 100;
    section.value = 0;
    truncated.value = false;
    matches.value = [];

    const fail = (error: unknown) => {
      if (signal.aborted) return;
      state.value = error instanceof PreviewLimitError ? 'limited' : 'error';
      pdf.value = undefined;
      destroy();
      controller.abort();
    };
    void (async () => {
      const file = props.file;
      const type = capability.value;
      if (type !== 'pdf' && type !== 'office' && type !== 'text') {
        state.value = 'unsupported';
        return;
      }
      const source = createFileSource(file, signal);
      if (type === 'pdf') {
        const { openPdf } = await import('@/shared/media/pdfPreview');
        task = await openPdf(source, signal, fail);
        if (signal.aborted) {
          destroy();
          return;
        }
        const document = await task.promise;
        if (document.numPages > 5000) throw new PreviewLimitError();
        if (!signal.aborted) pdf.value = document;
      } else {
        const limit = type === 'office' ? 16 * 1024 * 1024 : 1024 * 1024;
        if (file.sizeBytes !== undefined && file.sizeBytes > limit) throw new PreviewLimitError();
        const response = await source.fetch();
        const mime = normalizeMime(response.headers.get('content-type') ?? undefined);
        if (mime === 'text/html' && normalizeMime(file.mime) !== 'text/html') {
          await response.body?.cancel();
          throw new Error('Unexpected HTML response');
        }
        const bytes = await readPreviewBytes(response, limit);
        if (type === 'office') {
          const { readOffice } = await import('@/shared/media/officePreview');
          const result = await readOffice(file, bytes, signal);
          if (!signal.aborted) {
            sections.value = result.sections;
            truncated.value = result.truncated;
          }
        } else {
          const { textHighlight } = await import('@/shared/media/textHighlight');
          signal.throwIfAborted();
          text.value = previewText(bytes);
          runs.value = textHighlight(file, text.value);
        }
      }
      if (!signal.aborted) state.value = 'ready';
    })().catch(fail);
  },
  { immediate: true },
);

function go(value: number) {
  page.value = pageInput.value = Math.max(
    1,
    Math.min(pdf.value?.numPages ?? 1, Math.trunc(value) || 1),
  );
}

function changeZoom(delta: number) {
  zoom.value = Math.max(50, Math.min(300, zoom.value + delta));
}

async function extractPageText(document: PDFDocumentProxy, number: number) {
  const reader = (await document.getPage(number)).streamTextContent().getReader();
  const limit = 512_000;
  let text = '';
  try {
    while (text.length < limit) {
      const { done, value } = await reader.read();
      if (done) return text;
      for (const item of value.items) {
        if ('str' in item)
          text += item.str.slice(0, limit - text.length) + (item.hasEOL ? '\n' : ' ');
        if (text.length >= limit) break;
      }
    }
    await reader.cancel();
    return text;
  } finally {
    reader.releaseLock();
  }
}

watch(scrollArea, (element, _old, cleanup) => {
  if (!element) return;
  const resize = () => {
    canvasWidth.value = Math.max(100, element.clientWidth - 32);
  };
  resize();
  if (typeof ResizeObserver === 'undefined') return;
  const observer = new ResizeObserver(resize);
  observer.observe(element);
  cleanup(() => observer.disconnect());
});

watch(
  [pdf, page, zoom, canvas, canvasWidth],
  ([document, number, scale, target, available], _old, cleanup) => {
    let cancelled = false;
    let task: RenderTask | undefined;
    cleanup(() => {
      cancelled = true;
      task?.cancel();
    });
    pageText.value = '';
    renderPending.value = false;
    if (!document || !target) return;
    renderPending.value = true;
    void (async () => {
      const current = await document.getPage(number);
      if (cancelled) return;
      const base = current.getViewport({ scale: 1 });
      if (
        !Number.isFinite(base.height) ||
        !Number.isFinite(base.width) ||
        base.height <= 0 ||
        base.width <= 0
      ) {
        throw new Error('Invalid PDF page dimensions');
      }
      const viewport = current.getViewport({
        scale: Math.min(
          8192 / Math.max(base.width, base.height),
          (Math.min(1.5, available / base.width) * scale) / 100,
        ),
      });
      const density = Math.min(
        window.devicePixelRatio || 1,
        2,
        Math.sqrt(8_000_000 / (viewport.width * viewport.height)),
      );
      target.width = Math.max(1, Math.floor(viewport.width * density));
      target.height = Math.max(1, Math.floor(viewport.height * density));
      target.style.width = Math.round(viewport.width) + 'px';
      target.style.height = Math.round(viewport.height) + 'px';
      task = current.render({
        canvas: target,
        viewport,
        transform: [density, 0, 0, density, 0, 0],
      });
      await task.promise;
      if (cancelled) return;
      renderPending.value = false;
      const value = await extractPageText(document, number);
      if (!cancelled) pageText.value = value;
    })().catch(() => {
      if (!cancelled) {
        renderPending.value = false;
        state.value = 'error';
      }
    });
  },
  { flush: 'post' },
);

watch(query, () => {
  search?.abort();
  searching.value = false;
  searchMessage.value = '';
  matches.value = [];
});

async function find() {
  const document = pdf.value;
  const needle = query.value.trim().toLocaleLowerCase();
  if (!document || !needle) return;
  search?.abort();
  const controller = new AbortController();
  search = controller;
  searching.value = true;
  matches.value = [];
  searchMessage.value = '';
  const normalize = (value: string) => value.toLocaleLowerCase().replace(/\s+/g, ' ');
  const start = page.value;
  try {
    for (let offset = 0; offset < document.numPages; offset++) {
      const number = ((start - 1 + offset) % document.numPages) + 1;
      const value = await extractPageText(document, number);
      if (controller.signal.aborted) return;
      if (normalize(value).includes(normalize(needle))) {
        if (!matches.value.length) {
          match.value = 0;
          go(number);
        }
        matches.value.push(number);
      }
    }
    if (!matches.value.length) searchMessage.value = 'media.searchEmpty';
  } catch {
    if (!controller.signal.aborted) searchMessage.value = 'media.unavailable';
  } finally {
    if (search === controller) searching.value = false;
  }
}

function nextMatch(direction: number) {
  const count = matches.value.length;
  if (!count) return;
  match.value = (match.value + direction + count) % count;
  go(matches.value[match.value]!);
}

async function copy() {
  const current = props.file;
  try {
    await navigator.clipboard.writeText(copyText.value);
    if (props.file === current) copyMessage.value = 'media.copiedText';
  } catch {
    if (props.file === current) copyMessage.value = 'media.unavailable';
  }
}

function pageKey(event: KeyboardEvent) {
  if (event.altKey || event.ctrlKey || event.metaKey) return;
  const destination: Record<string, number> = {
    PageUp: page.value - 1,
    PageDown: page.value + 1,
    Home: 1,
    End: pdf.value?.numPages ?? 1,
  };
  const number = destination[event.key];
  if (number === undefined) return;
  event.preventDefault();
  go(number);
}

watch(page, async () => {
  await nextTick();
  if (scrollArea.value) scrollArea.value.scrollTop = 0;
});
</script>

<template>
  <div class="app-document-preview">
    <p
      v-if="state === 'loading'"
      role="status"
    >
      {{ t('media.loading') }}
    </p>
    <div
      v-else-if="state !== 'ready'"
      class="document-state"
      :role="state === 'error' ? 'alert' : 'status'"
    >
      <p>
        {{
          t(
            state === 'unsupported'
              ? 'media.unsupportedPreview'
              : state === 'limited'
                ? 'media.previewLimit'
                : 'media.documentError',
          )
        }}
      </p>
      <AppButton
        v-if="state === 'error'"
        @click="retry++"
      >
        {{ t('media.retryPreview') }}
      </AppButton>
    </div>
    <template v-else>
      <div
        v-if="pdf"
        class="document-toolbar"
      >
        <AppButton
          icon="chevron-left"
          :label="t('media.previous')"
          :disabled="page === 1"
          @click="go(page - 1)"
        />
        <label>
          {{ t('media.page') }}
          <input
            v-model.number="pageInput"
            type="number"
            min="1"
            :max="pdf.numPages"
            @change="go(Number(pageInput))"
            @keydown.enter="go(Number(pageInput))"
          />
        </label>
        <span aria-live="polite">{{ page }} / {{ pdf.numPages }}</span>
        <AppButton
          icon="chevron-right"
          :label="t('media.next')"
          :disabled="page === pdf.numPages"
          @click="go(page + 1)"
        />
        <AppButton
          icon="zoom-out"
          :label="t('media.zoomOut')"
          @click="changeZoom(-25)"
        />
        <AppButton
          tooltip
          :aria-label="t('media.resetZoom')"
          @click="zoom = 100"
        >
          {{ zoom }}%
        </AppButton>
        <AppButton
          icon="zoom-in"
          :label="t('media.zoomIn')"
          @click="changeZoom(25)"
        />
      </div>
      <form
        v-if="pdf"
        class="document-toolbar"
        @submit.prevent="find"
      >
        <label>
          {{ t('media.searchText') }}
          <input
            v-model="query"
            type="search"
            maxlength="160"
          />
        </label>
        <AppButton
          type="submit"
          :disabled="!query.trim() || searching"
        >
          {{ t('media.searchText') }}
        </AppButton>
        <template v-if="matches.length">
          <AppButton
            icon="arrow-up"
            :label="t('media.previousMatch')"
            @click="nextMatch(-1)"
          />
          <AppButton
            icon="arrow-down"
            :label="t('media.nextMatch')"
            @click="nextMatch(1)"
          />
          <output>{{ match + 1 }} / {{ matches.length }}</output>
        </template>
        <span aria-live="polite">
          {{ searching ? t('media.loading') : searchMessage ? t(searchMessage) : '' }}
        </span>
      </form>
      <div
        v-if="pdf"
        ref="scrollArea"
        class="document-canvas"
        tabindex="0"
        :aria-label="t('media.page')"
        @keydown="pageKey"
      >
        <p
          v-if="renderPending"
          role="status"
        >
          {{ t('media.loading') }}
        </p>
        <canvas
          ref="canvas"
          :aria-label="t('media.page') + ' ' + page"
        />
      </div>
      <template v-else-if="capability === 'office'">
        <label v-if="sections.length > 1">
          {{ t('media.documentSection') }}
          <select v-model.number="section">
            <option
              v-for="(item, idx) in sections"
              :key="idx"
              :value="idx"
            >
              {{ item.label }}
            </option>
          </select>
        </label>
        <p
          v-if="truncated"
          role="status"
        >
          {{ t('media.previewTruncated') }}
        </p>
        <div
          v-if="copyText.trim()"
          class="document-content"
          tabindex="0"
          :aria-label="file.name"
        >
          <table
            v-if="sections[section]?.rows"
            :aria-label="sections[section]?.label"
          >
            <tbody>
              <tr
                v-for="(row, rowIndex) in sections[section]?.rows"
                :key="rowIndex"
              >
                <td
                  v-for="(cell, columnIndex) in row"
                  :key="columnIndex"
                >
                  {{ cell }}
                </td>
              </tr>
            </tbody>
          </table>
          <p
            v-for="(paragraph, idx) in sections[section]?.paragraphs"
            :key="idx"
          >
            {{ paragraph }}
          </p>
        </div>
        <p
          v-else
          role="status"
        >
          {{ t('media.emptyDocument') }}
        </p>
      </template>
      <pre
        v-else-if="text"
        class="document-content document-code"
        tabindex="0"
        :aria-label="file.name"
      ><code><span v-for="(run, idx) in runs" :key="idx" :class="run.tone">{{ run.text }}</span></code></pre>
      <p
        v-else
        role="status"
      >
        {{ t('media.emptyDocument') }}
      </p>
      <div class="document-toolbar">
        <AppButton
          icon="copy"
          :label="t('media.copyText')"
          v-if="copyText"
          @click="copy"
        />
        <span
          v-if="copyMessage"
          role="status"
        >
          {{ t(copyMessage) }}
        </span>
      </div>
      <details v-if="pdf && pageText">
        <summary>{{ t('media.pageText') }}</summary>
        <pre class="document-content">{{ pageText }}</pre>
      </details>
    </template>
  </div>
</template>

<style scoped>
.app-document-preview {
  display: grid;
  gap: var(--space-12);
  min-width: 0;
  color: var(--text-1);
}
.document-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}
.document-toolbar label {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}
.document-toolbar input,
select {
  max-width: 100%;
  color: var(--text-1);
  background: var(--surface-2);
  padding: var(--space-8);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-s);
}
input[type='number'] {
  width: 5rem;
}
.document-content,
.document-canvas,
.document-state {
  max-height: 65dvh;
  overflow: auto;
  margin: 0;
  padding: var(--space-12);
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
}
.document-state {
  text-align: center;
}
.document-canvas canvas {
  display: block;
  margin-inline: auto;
  background: var(--color-white);
}
.document-code {
  font-family: var(--font-mono, monospace);
  tab-size: 4;
}
.document-code .keyword {
  color: var(--text-1);
  font-weight: var(--type-h3-weight);
}
.document-code .comment {
  color: var(--text-2);
  font-style: italic;
}
.document-code .literal {
  color: var(--accent);
}
td {
  padding: var(--space-4) var(--space-8);
  border: 1px solid var(--border);
  min-width: 2rem;
}
table {
  border-collapse: collapse;
}
details pre {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
