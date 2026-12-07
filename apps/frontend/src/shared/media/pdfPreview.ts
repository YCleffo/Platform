import { getDocument, GlobalWorkerOptions, PDFDataRangeTransport } from 'pdfjs-dist';
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import { normalizeMime, type createFileSource } from './fileViewer';
import { PreviewLimitError, readPreviewBytes } from './documentBytes';

GlobalWorkerOptions.workerSrc = workerUrl;
const chunkSize = 64 * 1024;
const maxFallback = 16 * 1024 * 1024;
const maxPdfSize = 512 * 1024 * 1024;
const supportAssets = import.meta.glob<string>(
  [
    '/node_modules/pdfjs-dist/cmaps/*.bcmap',
    '/node_modules/pdfjs-dist/standard_fonts/*.{pfb,ttf}',
    '/node_modules/pdfjs-dist/wasm/*_nowasm_fallback.js',
  ],
  { eager: true, import: 'default', query: '?url&no-inline' },
);
const supportFolders: Record<string, string> = {
  cMapUrl: 'cmaps',
  standardFontDataUrl: 'standard_fonts',
  wasmUrl: 'wasm',
};

function contentRange(response: Response) {
  const match = /^bytes (\d+)-(\d+)\/(\d+)$/.exec(response.headers.get('content-range') ?? '');
  return match && match.slice(1).map(Number);
}

function checkType(response: Response) {
  const mime = normalizeMime(response.headers.get('content-type') ?? undefined);
  return (
    mime === '' ||
    mime === 'application/pdf' ||
    mime === 'application/octet-stream' ||
    mime === 'binary/octet-stream'
  );
}

export async function openPdf(
  source: ReturnType<typeof createFileSource>,
  signal: AbortSignal,
  onRangeError: (reason: unknown) => void,
) {
  const response = await source.fetch('bytes=0-' + (chunkSize - 1));
  if (!checkType(response)) {
    await response.body?.cancel();
    throw new Error('Invalid PDF response type');
  }
  const range = response.status === 206 ? contentRange(response) : null;
  let length = 0;
  if (response.status === 206) {
    length = range?.[2] ?? 0;
    if (
      length > maxPdfSize ||
      !range ||
      range[0] !== 0 ||
      range[1] !== Math.min(length, chunkSize) - 1
    ) {
      await response.body?.cancel();
      if (length > maxPdfSize) throw new PreviewLimitError();
      throw new Error('Invalid PDF range');
    }
  }
  const bytes = await readPreviewBytes(response, range ? chunkSize : maxFallback);
  if (
    (range && bytes.length !== Math.min(length, chunkSize)) ||
    !/^[\s\S]{0,1024}%PDF-\d/.test(new TextDecoder().decode(bytes.subarray(0, 1032)))
  ) {
    throw new Error('Invalid PDF signature');
  }
  signal.throwIfAborted();

  class Transport extends PDFDataRangeTransport {
    override requestDataRange(begin: number, end: number) {
      void (async () => {
        if (end - begin > 32 * 1024 * 1024) throw new PreviewLimitError();
        const result = new Uint8Array(end - begin);
        for (let offset = begin; offset < end; offset += chunkSize) {
          const last = Math.min(end, offset + chunkSize) - 1;
          const part = await source.fetch('bytes=' + offset + '-' + last);
          const actual = contentRange(part);
          if (
            !checkType(part) ||
            part.status !== 206 ||
            !actual ||
            actual[0] !== offset ||
            actual[1] !== last ||
            actual[2] !== length
          ) {
            await part.body?.cancel();
            throw new Error('Incomplete PDF range');
          }
          const data = await readPreviewBytes(part, last - offset + 1);
          signal.throwIfAborted();
          if (data.length !== last - offset + 1) throw new Error('Incomplete PDF range');
          result.set(data, offset - begin);
        }
        this.onDataRange(begin, result);
      })().catch((error: unknown) => {
        if (!signal.aborted) onRangeError(error);
      });
    }
  }

  class LocalPdfData {
    async fetch({ kind, filename }: { kind: string; filename: string }) {
      const asset =
        supportAssets['/node_modules/pdfjs-dist/' + supportFolders[kind] + '/' + filename];
      if (!asset || !/^[\w.-]+$/.test(filename)) throw new Error('Unsupported PDF resource');
      const response = await fetch(asset, { signal, credentials: 'omit', redirect: 'error' });
      return readPreviewBytes(response, 4 * 1024 * 1024);
    }
  }

  return getDocument({
    ...(range && length > bytes.length
      ? { range: new Transport(length, bytes, true) }
      : { data: bytes }),
    rangeChunkSize: chunkSize,
    disableStream: true,
    disableAutoFetch: true,
    enableXfa: false,
    useWasm: false,
    useSystemFonts: true,
    useWorkerFetch: false,
    BinaryDataFactory: LocalPdfData,
    cMapPacked: true,
    stopAtErrors: true,
    maxImageSize: 16_000_000,
    canvasMaxAreaInBytes: 32_000_000,
  });
}
