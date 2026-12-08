import { TextReader, Uint8ArrayWriter, ZipWriter } from '@zip.js/zip.js';

export function samplePdf() {
  const page = (stream) => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 6 0 R >> >> /Contents ' + stream + ' 0 R >>';
  const contents = (text) => {
    const data = 'BT /F1 24 Tf 72 650 Td (' + text + ') Tj ET';
    return '<< /Length ' + Buffer.byteLength(data) + ' >>\nstream\n' + data + '\nendstream';
  };
  const padding = '% ' + ' '.repeat(160 * 1024) + '\n';
  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Count 2 /Kids [3 0 R 4 0 R] >>',
    page(5), page(7), contents('First page'), '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    contents('Independent search phrase'),
  ];
  let pdf = '%PDF-1.7\n';
  const offsets = [0];
  for (const [index, value] of objects.entries()) {
    if (index === 6) pdf += padding;
    offsets.push(Buffer.byteLength(pdf));
    pdf += (index + 1) + ' 0 obj\n' + value + '\nendobj\n';
  }
  const xref = Buffer.byteLength(pdf);
  pdf += 'xref\n0 ' + offsets.length + '\n0000000000 65535 f \n';
  pdf += offsets.slice(1).map((offset) => String(offset).padStart(10, '0') + ' 00000 n \n').join('');
  pdf += 'trailer\n<< /Size ' + offsets.length + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';
  return Buffer.from(pdf);
}

async function makeOffice(parts) {
  const writer = new ZipWriter(new Uint8ArrayWriter(), { useWebWorkers: false });
  await writer.add('[Content_Types].xml', new TextReader('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>'));
  for (const [path, content] of Object.entries(parts)) await writer.add(path, new TextReader(content));
  return Buffer.from(await writer.close());
}

const word = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
const sheet = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const slide = 'http://schemas.openxmlformats.org/presentationml/2006/main';
const draw = 'http://schemas.openxmlformats.org/drawingml/2006/main';

export const viewerFixtureData = {
  'gallery-a': [Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==', 'base64'), 'image/png', 'Picture A.png'],
  'gallery-b': [Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==', 'base64'), 'image/png', 'Picture B.png'],
  'pdf': [samplePdf(), 'application/pdf', 'Range document.pdf'],
  'corrupt': [Buffer.from('<html><script>window.fileViewerScript = true</script></html>'), 'application/pdf', 'Damaged.pdf'],
  'code': [Buffer.from('{\n  "name":"<img src=x onerror=window.fileViewerScript=true>",\n  "count":42\n}'), 'application/json', 'Source.json'],
  'unsupported': [Buffer.from([1, 2, 3]), 'application/octet-stream', 'Unknown.bin'],
  'empty': [Buffer.alloc(0), 'text/plain', 'Empty.txt'],
  'word': [await makeOffice({ 'word/document.xml': '<w:document xmlns:w="' + word + '"><w:body><w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Word preview</w:t></w:r></w:p><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Bold text</w:t></w:r><w:r><w:br/><w:t>Next line</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Word table cell</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>' }),
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Word.docx'],
  'sheet': [await makeOffice({
    'xl/workbook.xml': '<workbook xmlns="' + sheet + '"><sheets><sheet name="Example"/></sheets></workbook>',
    'xl/sharedStrings.xml': '<sst xmlns="' + sheet + '"><si><r><t>Shared </t></r><r><t>sheet cell</t></r></si></sst>',
    'xl/worksheets/sheet1.xml': '<worksheet xmlns="' + sheet + '"><sheetData><row><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>Safe sheet cell</t></is></c><c r="C1"><f>WEBSERVICE("https://third-party.invalid/")</f><v>42</v></c></row><row><c r="A2" t="s"><v>0</v></c></row></sheetData></worksheet>',
  }), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Sheet.xlsx'],
  'slides': [await makeOffice({
    'ppt/slides/slide1.xml': '<p:sld xmlns:p="' + slide + '" xmlns:a="' + draw + '"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>First slide</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>',
  }), 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'Slides.pptx'],
};
