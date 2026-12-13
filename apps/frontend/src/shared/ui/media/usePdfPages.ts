import { nextTick, onScopeDispose, ref, shallowRef, watch } from 'vue';
import type { PDFDocumentProxy, RenderTask } from 'pdfjs-dist';
import { matchesShortcut } from '@/shared/navigation/shortcuts';

async function extractPageText(document: PDFDocumentProxy, number: number, signal: AbortSignal) {
  const current = await document.getPage(number);
  signal.throwIfAborted();
  const reader = current.streamTextContent().getReader();
  const cancel = () => {
    // PDF.js requires an Error before it marks its worker stream as closed.
    // Cancelling without a reason leaves queued chunks targeting a closed reader.
    void reader.cancel(new Error('PDF text extraction aborted')).catch(() => undefined);
  };
  signal.addEventListener('abort', cancel, { once: true });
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
    await reader.cancel(new Error('PDF text limit reached'));
    return text;
  } finally {
    signal.removeEventListener('abort', cancel);
    reader.releaseLock();
  }
}

export function usePdfPages(onRenderError: () => void) {
  const canvas = ref<HTMLCanvasElement>();
  const scrollArea = ref<HTMLElement | null>(null);
  const canvasWidth = ref(720);
  const pdf = shallowRef<PDFDocumentProxy>();
  const page = ref(1);
  const pageInput = ref(1);
  const zoom = ref(100);
  const query = ref('');
  const searching = ref(false);
  const renderPending = ref(false);
  const searchMessage = ref('');
  const pageText = ref('');
  const matches = ref<number[]>([]);
  const match = ref(0);
  let search: AbortController | undefined;

  function resetPdf() {
    search?.abort();
    pdf.value = undefined;
    page.value = pageInput.value = 1;
    zoom.value = 100;
    pageText.value = query.value = searchMessage.value = '';
    searching.value = false;
    matches.value = [];
  }

  onScopeDispose(() => search?.abort());
  function go(value: number) {
    page.value = pageInput.value = Math.max(
      1,
      Math.min(pdf.value?.numPages ?? 1, Math.trunc(value) || 1),
    );
  }

  function changeZoom(delta: number) {
    zoom.value = Math.max(50, Math.min(300, zoom.value + delta));
  }

  // Read text once per page. Resizing and zooming only invalidate the canvas.
  // Text extraction is optional and must never hide a successfully rendered page.
  watch([pdf, page], ([document, number], _, cleanup) => {
    pageText.value = '';
    if (!document) return;
    const controller = new AbortController();
    cleanup(() => controller.abort());
    void extractPageText(document, number, controller.signal)
      .then((value) => {
        if (!controller.signal.aborted) pageText.value = value;
      })
      .catch(() => {
        if (!controller.signal.aborted) pageText.value = '';
      });
  });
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
      })().catch(() => {
        if (!cancelled) {
          renderPending.value = false;
          onRenderError();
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
    const term = normalize(needle);
    const start = page.value;
    try {
      for (let offset = 0; offset < document.numPages; offset++) {
        const number = ((start - 1 + offset) % document.numPages) + 1;
        const value = await extractPageText(document, number, controller.signal);
        if (controller.signal.aborted) return;
        if (normalize(value).includes(term)) {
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

  function pageKey(event: KeyboardEvent) {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const viewport = scrollArea.value;
    if (
      viewport &&
      viewport.scrollWidth > viewport.clientWidth &&
      (event.key === 'ArrowLeft' || event.key === 'ArrowRight')
    )
      return;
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

  return {
    canvas,
    scrollArea,
    pdf,
    page,
    pageInput,
    zoom,
    query,
    searching,
    renderPending,
    searchMessage,
    pageText,
    matches,
    match,
    resetPdf,
    go,
    changeZoom,
    find,
    nextMatch,
    documentSearchShortcut,
    pageKey,
  };
}
