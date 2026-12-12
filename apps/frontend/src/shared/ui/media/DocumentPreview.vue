<script setup lang="ts">
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';
import { computed, nextTick, ref, shallowRef, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatPercent } from '@/shared/formatting/number';
import type { PDFDocumentLoadingTask, PDFDocumentProxy, RenderTask } from 'pdfjs-dist';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { writeClipboardText } from '@/shared/browser/clipboard';
import {
  ArrowDown,
  ArrowUp,
  ChevronLeft,
  ChevronRight,
  Copy,
  FileText,
  Search,
  ZoomIn,
  ZoomOut,
} from '@/shared/ui/icons';
import type { MenuItem } from '@/shared/ui/menus/types';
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
const emit = defineEmits<{ focusActions: [] }>();
const { t, locale } = useI18n();
const searchId = useId();
const toolId = `${searchId}-panel`;
const tool = ref<'find' | 'page' | 'text' | null>(null);
const toolPanel = ref<HTMLElement>();
const capability = computed(() => fileCapability(props.file));
const state = ref<'loading' | 'ready' | 'unsupported' | 'error' | 'limited'>('loading');
const retry = ref(0);
const canvas = ref<HTMLCanvasElement>();
const scrollArea = ref<HTMLElement>();
const canvasWidth = ref(720);
const runs = shallowRef<TextRun[]>([]);
const text = ref('');
const narrow = useMediaQuery('(max-width: 767px)');
const wrapCode = ref(narrow.value);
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

const activeSection = computed(() => sections.value[section.value]);
const codeLines = computed(() => {
  const lines: TextRun[][] = [[]];
  let line = lines[0]!;
  for (const run of runs.value) {
    for (const [index, part] of run.text.split('\n').entries()) {
      if (index > 0) {
        if (lines.length >= 4000) return null;
        line = [];
        lines.push(line);
      }
      if (part) line.push({ text: part, tone: run.tone });
    }
  }
  return lines;
});

const copyText = computed(() => {
  if (capability.value === 'pdf') return pageText.value;
  if (capability.value === 'text') return text.value;
  return (
    activeSection.value?.blocks
      .map((block) =>
        block.kind === 'paragraph'
          ? block.runs.map((run) => run.text).join('')
          : block.rows.map((row) => row.join('\t')).join('\n'),
      )
      .join('\n') ?? ''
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
    wrapCode.value = narrow.value;
    tool.value = null;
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
          runs.value = textHighlight(file, text.value.replace(/\r\n?/g, '\n'));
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
    const style = getComputedStyle(element);
    canvasWidth.value = Math.max(
      100,
      element.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
    );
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

function documentSearchShortcut(event: KeyboardEvent): void {
  const direction = matchesShortcut(event, 'documentNext')
    ? 1
    : matchesShortcut(event, 'documentPrevious')
      ? -1
      : 0;
  if (!direction) return;
  event.preventDefault();
  nextMatch(direction);
}

async function copy() {
  const current = props.file;
  const copied = await writeClipboardText(copyText.value);
  if (props.file === current) copyMessage.value = copied ? 'media.copiedText' : 'media.unavailable';
}

function pageKey(event: KeyboardEvent) {
  if (event.altKey || event.ctrlKey || event.metaKey) return;
  const destination: Record<string, number> = {
    ArrowLeft: page.value - 1,
    ArrowRight: page.value + 1,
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

const actions = computed<MenuItem[]>(() => {
  if (state.value !== 'ready') return [];
  const items: MenuItem[] = [];
  if (pdf.value) {
    items.push(
      {
        id: 'doc:pages',
        label: t('media.pages'),
        icon: FileText,
        children: [
          {
            id: 'doc:previous',
            label: t('media.previous'),
            icon: ChevronLeft,
            disabled: page.value === 1,
          },
          {
            id: 'doc:next',
            label: t('media.next'),
            icon: ChevronRight,
            disabled: page.value === pdf.value.numPages,
          },
          { id: 'doc:go', label: t('media.goToPage') },
        ],
      },
      {
        id: 'doc:zoom',
        label: t('media.scale', { percent: zoom.value }),
        icon: ZoomIn,
        children: [
          {
            id: 'doc:zoom-out',
            label: t('media.zoomOut'),
            icon: ZoomOut,
            disabled: zoom.value === 50,
          },
          {
            id: 'doc:zoom-in',
            label: t('media.zoomIn'),
            icon: ZoomIn,
            disabled: zoom.value === 300,
          },
          { id: 'doc:zoom-reset', label: t('media.resetZoom'), disabled: zoom.value === 100 },
        ],
      },
      {
        id: 'doc:find',
        label: t('media.searchText'),
        icon: Search,
        checkType: 'checkbox',
        checked: tool.value === 'find',
      },
      {
        id: 'doc:text',
        label: t('media.pageText'),
        icon: FileText,
        checkType: 'checkbox',
        checked: tool.value === 'text',
        disabled: !pageText.value,
      },
    );
    if (matches.value.length)
      items.push(
        { id: 'doc:previous-match', label: t('media.previousMatch'), icon: ArrowUp },
        { id: 'doc:next-match', label: t('media.nextMatch'), icon: ArrowDown },
      );
  } else if (sections.value.length > 1) {
    items.push({
      id: 'doc:sections',
      label: t('media.documentSection'),
      icon: FileText,
      children: sections.value.map((entry, index) => ({
        id: `doc:section:${index}`,
        label: entry.label || String(index + 1),
        checkType: 'radio',
        checked: index === section.value,
      })),
    });
  } else if (capability.value === 'text' && text.value) {
    items.push({
      id: 'doc:wrap',
      label: t('media.wrapLines'),
      checkType: 'checkbox',
      checked: wrapCode.value,
    });
  }
  if (copyText.value) items.push({ id: 'doc:copy', label: t('media.copyText'), icon: Copy });
  return items;
});

function closeTool() {
  tool.value = null;
  emit('focusActions');
}

async function toggleTool(mode: NonNullable<typeof tool.value>) {
  if (tool.value === mode) {
    closeTool();
    return;
  }
  tool.value = mode;
  if (mode === 'page') pageInput.value = page.value;
  await nextTick();
  (toolPanel.value?.querySelector('input') ?? toolPanel.value)?.focus();
}

function submitPage() {
  go(Number(pageInput.value));
  closeTool();
}

function action(id: string): void {
  switch (id) {
    case 'doc:previous':
      go(page.value - 1);
      break;
    case 'doc:next':
      go(page.value + 1);
      break;
    case 'doc:go':
      void toggleTool('page');
      break;
    case 'doc:zoom-out':
      changeZoom(-25);
      break;
    case 'doc:zoom-in':
      changeZoom(25);
      break;
    case 'doc:zoom-reset':
      zoom.value = 100;
      break;
    case 'doc:find':
      void toggleTool('find');
      break;
    case 'doc:text':
      void toggleTool('text');
      break;
    case 'doc:previous-match':
      nextMatch(-1);
      break;
    case 'doc:next-match':
      nextMatch(1);
      break;
    case 'doc:wrap':
      wrapCode.value = !wrapCode.value;
      break;
    case 'doc:copy':
      void copy();
      break;
    default:
      if (id.startsWith('doc:section:')) {
        const index = Number(id.split(':').at(-1));
        if (sections.value[index]) section.value = index;
      }
  }
}

defineExpose({ actions, action });
</script>

<template>
  <div class="app-document-preview">
    <div
      v-if="state === 'loading'"
      role="status"
      :aria-label="t('media.loading')"
    >
      <AppSkeleton
        variant="text"
        :lines="5"
      />
    </div>
    <AppErrorState
      v-else-if="state === 'error'"
      :message="t('media.documentError')"
      retry
      @retry="retry++"
    />
    <AppEmptyState
      v-else-if="state !== 'ready'"
      :title="t(state === 'unsupported' ? 'media.unsupportedPreview' : 'media.previewLimit')"
    />
    <template v-else>
      <div
        v-if="pdf"
        class="document-progress"
      >
        <span aria-live="polite">{{ t('media.pagePosition', { page, total: pdf.numPages }) }}</span>
        <span>{{ formatPercent(zoom, locale) }}</span>
      </div>
      <section
        v-if="pdf && tool"
        ref="toolPanel"
        class="document-tool"
        :aria-label="
          t(
            tool === 'find'
              ? 'media.searchText'
              : tool === 'page'
                ? 'media.goToPage'
                : 'media.pageText',
          )
        "
        tabindex="-1"
        @keydown.esc.stop.prevent="closeTool"
      >
        <form
          v-if="tool === 'find'"
          @submit.prevent="find"
        >
          <AppInput
            :id="toolId"
            v-model="query"
            :label="t('media.searchText')"
            :placeholder="t('media.searchText')"
            hide-label
            type="search"
            enterkeyhint="search"
            maxlength="160"
            :aria-keyshortcuts="`${shortcutAria('documentNext')} ${shortcutAria('documentPrevious')}`"
            @keydown="documentSearchShortcut"
          />
          <output
            class="document-tool__status"
            aria-live="polite"
          >
            {{
              searching
                ? t('media.loading')
                : searchMessage
                  ? t(searchMessage)
                  : matches.length
                    ? t('media.matchPosition', { match: match + 1, total: matches.length })
                    : ''
            }}
          </output>
        </form>
        <form
          v-else-if="tool === 'page'"
          @submit.prevent="submitPage"
        >
          <AppInput
            :id="toolId"
            v-model.number="pageInput"
            :label="t('media.goToPage')"
            type="number"
            min="1"
            :max="pdf.numPages"
            enterkeyhint="go"
            required
          />
        </form>
        <pre
          v-else
          class="document-content document-extracted app-scroll-surface"
          tabindex="0"
          >{{ pageText }}</pre>
      </section>
      <div
        v-if="pdf"
        ref="scrollArea"
        class="document-canvas app-scroll-surface"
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
        <div
          v-if="sections.length > 1"
          class="document-progress"
          aria-live="polite"
        >
          {{ activeSection?.label }}
        </div>
        <p
          v-if="truncated"
          role="status"
        >
          {{ t('media.previewTruncated') }}
        </p>
        <div
          v-if="copyText.trim()"
          class="document-content document-office app-scroll-surface"
          tabindex="0"
          :aria-label="file.name"
        >
          <template
            v-for="(block, blockIndex) in activeSection?.blocks"
            :key="blockIndex"
          >
            <AppDataTable
              v-if="block.kind === 'table'"
              class="document-office__table"
              :label="activeSection?.label || file.name"
              :focusable="false"
              inner-rules
            >
              <template #structure>
                <tbody>
                  <tr
                    v-for="(row, rowIndex) in block.rows"
                    :key="rowIndex"
                  >
                    <td
                      v-for="(cell, columnIndex) in row"
                      :key="columnIndex"
                      class="document-office__cell"
                    >
                      {{ cell }}
                    </td>
                  </tr>
                </tbody>
              </template>
            </AppDataTable>
            <component
              :is="block.heading ? `h${Math.min(block.heading + 2, 6)}` : 'p'"
              v-else
              class="document-office__paragraph"
            >
              <span
                v-for="(run, runIndex) in block.runs"
                :key="runIndex"
                :class="{
                  'document-office__bold': run.bold,
                  'document-office__italic': run.italic,
                  'document-office__underline': run.underline,
                }"
              >
                {{ run.text }}
              </span>
            </component>
          </template>
        </div>
        <p
          v-else
          role="status"
        >
          {{ t('media.emptyDocument') }}
        </p>
      </template>
      <template v-else-if="text">
        <pre
          class="document-content document-code app-scroll-surface"
          :class="{ 'document-code--wrap': wrapCode }"
          tabindex="0"
          :aria-label="file.name"
        ><code v-if="codeLines"><span v-for="(line, lineIndex) in codeLines" :key="lineIndex" class="document-code__line"><span v-for="(run, idx) in line" :key="idx" :class="run.tone">{{ run.text }}</span>{{ lineIndex < codeLines.length - 1 ? '\n' : '' }}</span></code><code v-else>{{ text }}</code></pre>
      </template>
      <p
        v-else
        role="status"
      >
        {{ t('media.emptyDocument') }}
      </p>
      <p
        class="visually-hidden"
        role="status"
      >
        {{ copyMessage ? t(copyMessage) : '' }}
      </p>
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
.document-progress {
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.document-tool {
  min-width: 0;
}
.document-tool__status {
  display: block;
  min-height: 1lh;
  color: var(--text-2);
}
.document-extracted {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.document-content,
.document-canvas {
  min-width: 0;
  max-height: 65dvh;
  overflow: auto;
  margin: 0;
  padding: var(--space-12);
  background: var(--surface-2);
  border: 1px solid var(--border);
}
.document-canvas canvas {
  display: block;
  margin-inline: auto;
  background: var(--color-white);
  box-shadow: var(--shadow-soft);
}
.document-code {
  background: var(--surface);
  font-family: var(--font-mono, monospace);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  tab-size: 4;
  counter-reset: source-line;
}
.document-code--wrap {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.document-code__line {
  --source-line-number-width: 4ch;
  display: block;
  position: relative;
  min-height: 1lh;
  padding-inline-start: calc(var(--source-line-number-width) + var(--space-8));
  counter-increment: source-line;
}
.document-code__line::before {
  content: counter(source-line);
  position: absolute;
  inset-inline-start: 0;
  width: var(--source-line-number-width);
  padding-inline-end: var(--space-4);
  border-inline-end: 1px solid var(--border);
  color: var(--text-3);
  text-align: end;
  user-select: none;
}
.document-code .keyword {
  color: var(--accent-text);
  font-weight: var(--type-h3-weight);
}
.document-code .comment {
  color: var(--text-2);
  font-style: italic;
}
.document-code .literal {
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.document-office {
  background: var(--surface);
  margin-inline: auto;
  width: min(100%, 76ch);
  padding: var(--pad-modal-default);
  overflow-wrap: anywhere;
}
.document-office__paragraph {
  margin-block-end: var(--space-12);
  white-space: pre-wrap;
}
.document-office__paragraph:empty {
  min-height: 1lh;
}
.document-office__bold {
  font-weight: var(--type-body-medium-emphasis-weight);
}
.document-office__italic {
  font-style: italic;
}
.document-office__underline {
  text-decoration: underline;
}
.document-office__table:not(:last-child) {
  margin-block-end: var(--space-12);
}
.document-office__cell {
  min-width: 2rem;
  white-space: pre-wrap;
}
</style>
