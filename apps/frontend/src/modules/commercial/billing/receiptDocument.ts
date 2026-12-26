import { downloadBlob } from '@/shared/browser/download';
import stylesheet from './receiptDocument.css?inline';

const vatRates = [
  '',
  '',
  '0%',
  '10%',
  '20%',
  '10/110',
  '20/120',
  '5%',
  '7%',
  '5/105',
  '7/107',
  '22%',
  '22/122',
];

export function receiptVatLabel(
  code: number,
  translate: (key: string, values?: Record<string, string>) => string,
): string {
  return code === 1
    ? translate('billing.receiptDocument.noVat')
    : translate('billing.receiptDocument.vat', { rate: vatRates[code] ?? String(code) });
}

/** Reuse the same rendered, escaped content for the dialog, download and print. */
export function receiptHtml(
  article: HTMLElement,
  title: string,
  lang: string,
  font: string,
): string {
  const file = document.implementation.createHTMLDocument(title);
  file.documentElement.lang = lang;
  const charset = file.createElement('meta');
  charset.setAttribute('charset', 'utf-8');
  const viewport = file.createElement('meta');
  viewport.name = 'viewport';
  viewport.content = 'width=device-width, initial-scale=1';
  const policy = file.createElement('meta');
  policy.httpEquiv = 'Content-Security-Policy';
  policy.content =
    "default-src 'none'; font-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";
  file.head.prepend(charset, policy, viewport);
  const style = file.createElement('style');
  const computed = getComputedStyle(article);
  const variables = new Set(stylesheet.match(/--[a-z0-9-]+/g));
  const typography = Array.from(variables, (name) => {
    const value = computed.getPropertyValue(name);
    return value && !/[<>{};]/.test(value) ? `${name}:${value};` : '';
  }).join('');
  style.textContent = `
    @font-face { font-family: Inter; font-weight: 100 900; src: url("${font}") format("woff2"); }
    :root { ${typography} color-scheme: light; font-family: Inter, sans-serif; }
    body { margin: 0 auto; padding: 1.25rem; max-width: 34rem; }
    ${stylesheet}
    .receipt-document, .receipt-document__secondary { color: CanvasText; }
    @page { margin: 12mm; }
    @media print {
      body { padding: 0; }
      .receipt-document__qr svg { width: 35mm; height: 35mm; }
    }`;
  file.head.append(style);
  const copy = file.importNode(article, true);
  const heading = file.createElement('h1');
  heading.textContent = title;
  copy.querySelector('header')?.prepend(heading);
  file.body.append(copy);
  return '<!doctype html>\n' + file.documentElement.outerHTML;
}

export async function downloadReceipt(
  article: HTMLElement,
  title: string,
  lang: string,
  id: string,
): Promise<void> {
  const { default: font } =
    await import('@/shared/fonts/Inter/Inter-VariableFont_opsz,wght.woff2?inline');
  if (!article.isConnected) return;
  const html = receiptHtml(article, title, lang, font);
  downloadBlob(new Blob([html], { type: 'text/html;charset=utf-8' }), `receipt-${id}.html`);
}
