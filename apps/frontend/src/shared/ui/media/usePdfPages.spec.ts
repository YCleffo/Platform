import { describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick } from 'vue';
import { flushPromises } from '@vue/test-utils';
import type { PDFDocumentProxy } from 'pdfjs-dist';
import { usePdfPages } from './usePdfPages';

function sample(streamTextContent: () => ReadableStream) {
  const render = vi.fn(() => ({ promise: Promise.resolve(), cancel: vi.fn() }));
  const page = { streamTextContent, render, getViewport: () => ({ width: 320, height: 640 }) };
  return {
    render,
    pdf: { numPages: 1, getPage: async () => page } as unknown as PDFDocumentProxy,
  };
}

describe('PDF pages', () => {
  it('redraws on zoom without extracting text again and preserves the canvas on optional text failure', async () => {
    const scope = effectScope();
    const fail = vi.fn();
    const model = scope.run(() => usePdfPages(fail))!;
    const stream = vi.fn(() => {
      throw new Error('text unavailable');
    });
    const { pdf, render } = sample(stream);
    try {
      model.canvas.value = document.createElement('canvas');
      model.pdf.value = pdf;
      await flushPromises();
      model.changeZoom(25);
      await flushPromises();
      expect(render).toHaveBeenCalledTimes(2);
      expect(fail).not.toHaveBeenCalled();
      expect(stream).toHaveBeenCalledTimes(1);
      expect(model.renderPending.value).toBe(false);
      expect(model.pageText.value).toBe('');
    } finally {
      scope.stop();
    }
  });

  it('cancels both outstanding text readers when switching documents', async () => {
    const scope = effectScope();
    const model = scope.run(() => usePdfPages(vi.fn()))!;
    const cancel = vi.fn();
    try {
      model.pdf.value = sample(() => new ReadableStream({ cancel })).pdf;
      model.query.value = 'needle';
      await nextTick();
      const pending = model.find();
      await flushPromises();
      model.resetPdf();
      await nextTick();
      expect(cancel).toHaveBeenCalledTimes(2);
      expect(cancel).toHaveBeenNthCalledWith(1, expect.any(Error));
      expect(cancel).toHaveBeenNthCalledWith(2, expect.any(Error));
      await pending;
      expect(model.searching.value).toBe(false);
      expect(model.matches.value).toEqual([]);
      expect(model.searchMessage.value).toBe('');
    } finally {
      scope.stop();
    }
  });

  it('provides the PDF worker a cancellation reason when the text limit is reached', async () => {
    const scope = effectScope();
    const model = scope.run(() => usePdfPages(vi.fn()))!;
    const cancel = vi.fn();
    try {
      model.pdf.value = sample(
        () =>
          new ReadableStream({
            start(controller) {
              controller.enqueue({ items: [{ str: 'a'.repeat(511_999), hasEOL: true }] });
            },
            cancel,
          }),
      ).pdf;
      await flushPromises();
      expect(cancel).toHaveBeenCalledExactlyOnceWith(expect.any(Error));
      expect(model.pageText.value).toHaveLength(512_000);
    } finally {
      scope.stop();
    }
  });
});
