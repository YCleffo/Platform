export type CsvCell = string | number | null | undefined;

const formulaStart = /^[=+\-@\t\r\n\uFF1D\uFF0B\uFF0D\uFF20]/;
const negativeNumber = /^-\d+(?:[.,]\d+)?%?$/;

/** Spreadsheet applications execute text that starts like a formula, even inside quotes. */
function cell(value: CsvCell): string {
  const text = value === null || value === undefined ? '' : String(value);
  const safe = formulaStart.test(text) && !negativeNumber.test(text) ? `'${text}` : text;
  return `"${safe.replace(/"/g, '""')}"`;
}

/** The byte order mark and semicolons let spreadsheet applications open Cyrillic text directly. */
export function buildCsv(rows: readonly (readonly CsvCell[])[]): string {
  return '\uFEFF' + rows.map((row) => row.map(cell).join(';')).join('\r\n');
}
