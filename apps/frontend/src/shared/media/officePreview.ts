import { Uint8ArrayReader, ZipReader, type FileEntry } from '@zip.js/zip.js';
import { PreviewLimitError } from './documentBytes';
import { fileExtension, normalizeMime, type ViewerFile } from './fileViewer';

export interface OfficeSection {
  label: string;
  blocks: OfficeBlock[];
}

interface OfficeRun {
  text: string;
  bold: boolean;
  italic: boolean;
  underline: boolean;
}

type OfficeBlock =
  { kind: 'paragraph'; heading: number; runs: OfficeRun[] } | { kind: 'table'; rows: string[][] };

const word = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
const sheet = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const drawing = 'http://schemas.openxmlformats.org/drawingml/2006/main';
const presentation = 'http://schemas.openxmlformats.org/presentationml/2006/main';
const relationship = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const packageRelationships = 'http://schemas.openxmlformats.org/package/2006/relationships';

export async function readOffice(file: ViewerFile, bytes: Uint8Array, signal: AbortSignal) {
  const mime = normalizeMime(file.mime);
  const format = mime.includes('wordprocessingml')
    ? 'docx'
    : mime.includes('spreadsheetml')
      ? 'xlsx'
      : mime.includes('presentationml')
        ? 'pptx'
        : fileExtension(file.name);
  const archive = new ZipReader(new Uint8ArrayReader(bytes), {
    useWebWorkers: false,
    checkCrc32: true,
    checkOverlappingEntry: true,
    signal,
  });
  const entries = new Map<string, FileEntry>();
  const sections: OfficeSection[] = [];
  let truncated = false;
  let xmlBudget = 8 * 1024 * 1024;
  let textBudget = 250_000;
  const maxSectionText = 16_000;
  const values = (node: Document | Element, ns: string, key: string) =>
    Array.from(node.getElementsByTagNameNS(ns, key));
  const content = (node: Document | Element, ns: string, key: string) => {
    let text = '';
    for (const child of node.getElementsByTagNameNS(ns, key)) {
      text += (child.textContent ?? '').slice(0, maxSectionText + 1 - text.length);
      if (text.length > maxSectionText) break;
    }
    return text;
  };
  const cap = (text: string) => {
    const limit = Math.min(textBudget, maxSectionText);
    if (text.length > limit) truncated = true;
    const value = text.slice(0, limit);
    textBudget -= value.length;
    return value;
  };

  async function xml(path: string, namespace: string, root: string): Promise<Document> {
    signal.throwIfAborted();
    const entry = entries.get(path);
    if (!entry || entry.encrypted) throw new Error('Missing Office part');
    if (entry.uncompressedSize > Math.min(2 * 1024 * 1024, xmlBudget))
      throw new PreviewLimitError();
    let remaining = entry.uncompressedSize;
    let text = '';
    const decoder = new TextDecoder('utf-8', { fatal: true });
    await entry.getData(
      new WritableStream<Uint8Array>({
        write(chunk) {
          signal.throwIfAborted();
          remaining -= chunk.length;
          xmlBudget -= chunk.length;
          if (remaining < 0 || xmlBudget < 0) throw new PreviewLimitError();
          text += decoder.decode(chunk, { stream: true });
        },
      }),
    );
    text += decoder.decode();
    if (/<!\s*(DOCTYPE|ENTITY)/i.test(text)) throw new Error('XML declarations are disabled');
    const doc = new DOMParser().parseFromString(text, 'application/xml');
    if (doc.documentElement.namespaceURI !== namespace || doc.documentElement.localName !== root) {
      throw new Error('Invalid Office XML');
    }
    return doc;
  }

  const parts = (pattern: RegExp) => {
    const names = [...entries.keys()]
      .filter((name) => pattern.test(name))
      .sort((a, b) => Number(a.match(/(\d+)\.xml$/)?.[1]) - Number(b.match(/(\d+)\.xml$/)?.[1]));
    if (!names.length) throw new Error('Missing Office content');
    if (names.length > 30) truncated = true;
    return names.slice(0, 30);
  };
  const subset = <T>(list: T[], max: number): T[] => {
    if (list.length > max) truncated = true;
    return list.slice(0, max);
  };

  function wordBlocks(doc: Document): OfficeBlock[] {
    const body = values(doc, word, 'body')[0];
    if (!body) throw new Error('Missing Word body');
    if (values(body, word, 'drawing').length || values(body, word, 'pict').length) truncated = true;
    const direct = (node: Element, key: string) =>
      Array.from(node.children).filter(
        (child) => child.namespaceURI === word && child.localName === key,
      );
    const blocks: OfficeBlock[] = [];
    for (const node of subset(Array.from(body.children), 1000)) {
      if (node.namespaceURI !== word) continue;
      if (node.localName === 'p') {
        const properties = direct(node, 'pPr')[0];
        const style = properties && direct(properties, 'pStyle')[0]?.getAttributeNS(word, 'val');
        const level = /^(?:heading|h)([1-9])$/i.exec(style ?? '')?.[1];
        const heading = style === 'Title' ? 1 : Number(level ?? 0);
        let remaining = maxSectionText;
        const runs: OfficeRun[] = [];
        for (const run of subset(values(node, word, 'r'), 200)) {
          const style = direct(run, 'rPr')[0];
          const flag = (name: string) => {
            const property = style && direct(style, name)[0];
            return (
              !!property &&
              !/^(?:0|false|off|none)$/i.test(property.getAttributeNS(word, 'val') ?? '')
            );
          };
          const text = Array.from(run.children)
            .map((child) => {
              if (child.namespaceURI !== word) return '';
              if (child.localName === 'tab') return '\t';
              if (child.localName === 'br' || child.localName === 'cr') return '\n';
              return child.localName === 't' ? (child.textContent ?? '') : '';
            })
            .join('');
          if (text.length > remaining) truncated = true;
          const value = cap(text.slice(0, remaining));
          remaining -= value.length;
          if (value)
            runs.push({ text: value, bold: flag('b'), italic: flag('i'), underline: flag('u') });
        }
        blocks.push({ kind: 'paragraph', heading, runs });
      } else if (node.localName === 'tbl') {
        const rows = subset(direct(node, 'tr'), 200).map((row) =>
          subset(direct(row, 'tc'), 40).map((cell) =>
            cap(
              subset(values(cell, word, 'p'), 80)
                .map((paragraph) => content(paragraph, word, 't'))
                .join('\n'),
            ),
          ),
        );
        blocks.push({ kind: 'table', rows });
      } else if (node.localName !== 'sectPr') {
        truncated = true;
      }
    }
    return blocks;
  }
  async function orderedParts(
    folder: string,
    document: string,
    nodes: Element[],
    pattern: RegExp,
  ): Promise<{ path: string; label: string }[]> {
    const location = folder + '/_rels/' + document + '.xml.rels';
    if (!entries.has(location))
      return parts(pattern).map((path, index) => ({
        path,
        label: nodes[index]?.getAttribute('name') ?? String(index + 1),
      }));
    const relations = values(
      await xml(location, packageRelationships, 'Relationships'),
      packageRelationships,
      'Relationship',
    );
    const targets = new Map(
      relations.flatMap((entry) => {
        const id = entry.getAttribute('Id');
        const target = entry.getAttribute('Target');
        if (!id || !target || entry.getAttribute('TargetMode') === 'External') return [];
        const path = target.startsWith('/') ? target.slice(1) : folder + '/' + target;
        return pattern.test(path) && entries.has(path) ? [[id, path] as const] : [];
      }),
    );
    const ordered = nodes.flatMap((node, index) => {
      const id = node.getAttributeNS(relationship, 'id');
      const path = id && targets.get(id);
      return path ? [{ path, label: node.getAttribute('name') ?? String(index + 1) }] : [];
    });
    if (!ordered.length) throw new Error('Missing Office content');
    if (ordered.length !== nodes.length) truncated = true;
    return subset(ordered, 30);
  }
  try {
    let count = 0;
    for await (const entry of archive.getEntriesGenerator()) {
      if (++count > 2048) throw new PreviewLimitError();
      if (entry.directory) continue;
      if (entries.has(entry.filename)) throw new Error('Duplicate Office part');
      entries.set(entry.filename, entry);
    }
    if (!entries.has('[Content_Types].xml')) throw new Error('Invalid Office package');
    if (format === 'docx') {
      const doc = await xml('word/document.xml', word, 'document');
      sections.push({
        label: '',
        blocks: wordBlocks(doc),
      });
    } else if (format === 'xlsx') {
      const book = await xml('xl/workbook.xml', sheet, 'workbook');
      const sheets = await orderedParts(
        'xl',
        'workbook',
        values(book, sheet, 'sheet'),
        /^xl\/worksheets\/sheet\d+\.xml$/,
      );
      const strings = entries.has('xl/sharedStrings.xml')
        ? Array.from((await xml('xl/sharedStrings.xml', sheet, 'sst')).documentElement.children)
            .filter((node) => node.namespaceURI === sheet && node.localName === 'si')
            .map((node) => content(node, sheet, 't'))
        : [];
      for (const { path, label } of sheets) {
        const doc = await xml(path, sheet, 'worksheet');
        const rows = subset(values(doc, sheet, 'row'), 200).map((row) => {
          const cells: string[] = [];
          for (const cell of subset(values(row, sheet, 'c'), 40)) {
            const type = cell.getAttribute('t');
            const value = content(cell, sheet, 'v');
            const column = /^([A-Z]+)\d+$/.exec(cell.getAttribute('r') ?? '')?.[1];
            const position = column
              ? [...column].reduce((n, char) => n * 26 + char.charCodeAt(0) - 64, 0) - 1
              : cells.length;
            if (position >= 40) {
              truncated = true;
              continue;
            }
            const shared = type === 's' ? strings[Number(value)] : undefined;
            cells[position] = cap(
              shared ?? (type === 'inlineStr' ? content(cell, sheet, 't') : value),
            );
          }
          return Array.from(cells, (value) => value ?? '');
        });
        sections.push({ label: label.slice(0, 128), blocks: [{ kind: 'table', rows }] });
      }
    } else if (format === 'pptx') {
      const pattern = /^ppt\/slides\/slide\d+\.xml$/;
      const slides = entries.has('ppt/presentation.xml')
        ? await orderedParts(
            'ppt',
            'presentation',
            values(
              await xml('ppt/presentation.xml', presentation, 'presentation'),
              presentation,
              'sldId',
            ),
            pattern,
          )
        : parts(pattern).map((path, index) => ({ path, label: String(index + 1) }));
      for (const { path, label } of slides) {
        const doc = await xml(path, presentation, 'sld');
        sections.push({
          label,
          blocks: subset(values(doc, drawing, 'p'), 200).map((paragraph) => {
            const shape = paragraph.parentElement?.parentElement;
            const placeholder = shape && values(shape, presentation, 'ph')[0]?.getAttribute('type');
            return {
              kind: 'paragraph',
              heading: placeholder === 'title' || placeholder === 'ctrTitle' ? 1 : 0,
              runs: [
                {
                  text: cap(content(paragraph, drawing, 't')),
                  bold: false,
                  italic: false,
                  underline: false,
                },
              ],
            };
          }),
        });
      }
    } else throw new Error('Unsupported Office type');
    return { sections, truncated };
  } finally {
    await archive.close();
  }
}
