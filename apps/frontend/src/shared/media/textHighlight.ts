import hljs from 'highlight.js/lib/core';
import javascript from 'highlight.js/lib/languages/javascript';
import typescript from 'highlight.js/lib/languages/typescript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import xml from 'highlight.js/lib/languages/xml';
import css from 'highlight.js/lib/languages/css';
import python from 'highlight.js/lib/languages/python';
import php from 'highlight.js/lib/languages/php';
import sql from 'highlight.js/lib/languages/sql';
import bash from 'highlight.js/lib/languages/bash';
import yaml from 'highlight.js/lib/languages/yaml';
import diff from 'highlight.js/lib/languages/diff';
import java from 'highlight.js/lib/languages/java';
import cpp from 'highlight.js/lib/languages/cpp';
import csharp from 'highlight.js/lib/languages/csharp';
import go from 'highlight.js/lib/languages/go';
import rust from 'highlight.js/lib/languages/rust';
import ruby from 'highlight.js/lib/languages/ruby';
import kotlin from 'highlight.js/lib/languages/kotlin';
import swift from 'highlight.js/lib/languages/swift';
import powershell from 'highlight.js/lib/languages/powershell';
import ini from 'highlight.js/lib/languages/ini';
import { fileExtension, normalizeMime, type ViewerFile } from './fileViewer';

export interface TextRun {
  text: string;
  tone?: 'literal' | 'comment' | 'keyword';
}

for (const [name, grammar] of Object.entries({
  javascript,
  typescript,
  json,
  markdown,
  xml,
  css,
  python,
  php,
  sql,
  bash,
  yaml,
  diff,
  java,
  cpp,
  csharp,
  go,
  rust,
  ruby,
  kotlin,
  swift,
  powershell,
  ini,
})) {
  hljs.registerLanguage(name, grammar);
}

export function textHighlight(file: ViewerFile, text: string): TextRun[] {
  const languageByExtension: Record<string, string> = {
    js: 'javascript',
    jsx: 'javascript',
    mjs: 'javascript',
    cjs: 'javascript',
    ts: 'typescript',
    tsx: 'typescript',
    json: 'json',
    md: 'markdown',
    markdown: 'markdown',
    xml: 'xml',
    html: 'xml',
    svg: 'xml',
    vue: 'xml',
    css: 'css',
    scss: 'css',
    py: 'python',
    php: 'php',
    sql: 'sql',
    sh: 'bash',
    yaml: 'yaml',
    yml: 'yaml',
    diff: 'diff',
    patch: 'diff',
    java: 'java',
    cpp: 'cpp',
    c: 'cpp',
    h: 'cpp',
    cs: 'csharp',
    go: 'go',
    rs: 'rust',
    rb: 'ruby',
    kt: 'kotlin',
    swift: 'swift',
    ps1: 'powershell',
    ini: 'ini',
    toml: 'ini',
  };
  const extension = fileExtension(file.name);
  const mime = normalizeMime(file.mime);
  if (
    (extension === 'csv' || extension === 'tsv' || mime === 'text/csv') &&
    text.length <= 64_000
  ) {
    return text.split(/("(?:[^"]|"")*"|[,\t])/).map((token, index) => ({
      text: token,
      tone: index % 2 ? (token.startsWith('"') ? 'literal' : 'keyword') : undefined,
    }));
  }
  const languageByMime: Record<string, string> = {
    'application/json': 'json',
    'text/markdown': 'markdown',
    'text/html': 'xml',
    'text/xml': 'xml',
    'application/xml': 'xml',
    'text/javascript': 'javascript',
    'application/javascript': 'javascript',
    'text/css': 'css',
    'application/yaml': 'yaml',
    'application/x-yaml': 'yaml',
  };
  const language = languageByExtension[extension] ?? languageByMime[mime];
  if (!language || text.length > 64_000) return [{ text }];
  const marked = hljs.highlight(text, { language, ignoreIllegals: true }).value;
  const parsed = new DOMParser().parseFromString(marked, 'text/html');
  const runs: TextRun[] = [];
  function walk(node: Node, tone?: TextRun['tone']) {
    if (node.nodeType === Node.TEXT_NODE) {
      runs.push({ text: node.textContent ?? '', tone });
      return;
    }
    const classes = node instanceof Element ? node.className : '';
    const next = /comment|quote/.test(classes)
      ? 'comment'
      : /string|number|literal/.test(classes)
        ? 'literal'
        : classes
          ? 'keyword'
          : tone;
    for (const child of node.childNodes) walk(child, next);
  }
  walk(parsed.body);
  return runs.length < 20_000 ? runs : [{ text }];
}
