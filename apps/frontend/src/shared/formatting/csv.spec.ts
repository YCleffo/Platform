import { describe, expect, it } from 'vitest';
import { buildCsv } from './csv';

describe('CSV files', () => {
  it('quotes cells and separates rows for spreadsheet applications', () => {
    expect(
      buildCsv([
        ['Name', 'Note'],
        ['Ada; Lovelace', 'says "hi"\nand leaves'],
        [null, undefined],
      ]),
    ).toBe('\uFEFF"Name";"Note"\r\n"Ada; Lovelace";"says ""hi""\nand leaves"\r\n"";""');
  });

  it.each([
    '=1+1',
    '+1+cmd|calc',
    '-1+1',
    '-cmd',
    '@SUM(A1)',
    '\t=1',
    '\r=1',
    '\n=1',
    '＝1+1',
    '+79990000000',
    '-',
  ])('keeps %j as text instead of a formula', (value) => {
    expect(buildCsv([[value]])).toBe(`\uFEFF"'${value}"`);
  });

  it.each([
    [-5, '-5'],
    [-0.25, '-0.25'],
    ['-5', '-5'],
    ['-3,5', '-3,5'],
    ['-12.75%', '-12.75%'],
    [0, '0'],
  ])('keeps the number %j intact', (value, expected) => {
    expect(buildCsv([[value]])).toBe(`\uFEFF"${expected}"`);
  });

  it('does not touch signs inside a cell', () => {
    expect(buildCsv([['a=b', 'x - y', '—']])).toBe('\uFEFF"a=b";"x - y";"—"');
  });
});
