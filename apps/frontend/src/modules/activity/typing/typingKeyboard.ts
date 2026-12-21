import type { TypingLanguage } from './typingEngine';

export interface TypingKey {
  code: string;
  label: string;
  shifted?: string;
  width: number;
}

const letterRows = [
  { codes: 'QWERTYUIOP', en: 'qwertyuiop', ru: 'йцукенгшщз' },
  { codes: 'ASDFGHJKL', en: 'asdfghjkl', ru: 'фывапролд' },
  { codes: 'ZXCVBNM', en: 'zxcvbnm', ru: 'ячсмить' },
];

const symbols = {
  en: [
    ['`', '~'],
    ['-', '_'],
    ['=', '+'],
    ['[', '{'],
    [']', '}'],
    ['\\', '|'],
    [';', ':'],
    ["'", '"'],
    [',', '<'],
    ['.', '>'],
    ['/', '?'],
  ],
  ru: [
    ['ё', 'Ё'],
    ['-', '_'],
    ['=', '+'],
    ['х', 'Х'],
    ['ъ', 'Ъ'],
    ['\\', '/'],
    ['ж', 'Ж'],
    ['э', 'Э'],
    ['б', 'Б'],
    ['ю', 'Ю'],
    ['.', ','],
  ],
};
const digitShift = { en: '!@#$%^&*()', ru: '!"№;%:?*()' };
const symbolCodes = [
  'Backquote',
  'Minus',
  'Equal',
  'BracketLeft',
  'BracketRight',
  'Backslash',
  'Semicolon',
  'Quote',
  'Comma',
  'Period',
  'Slash',
];

export function typingKeyboardRows(language: TypingLanguage, spaceLabel: string): TypingKey[][] {
  const key = (code: string, label: string, width = 1, shifted?: string): TypingKey => ({
    code,
    label,
    shifted,
    width,
  });
  const symbol = (index: number) => {
    const [label, shifted] = symbols[language][index]!;
    return key(symbolCodes[index]!, label!, 1, shifted);
  };
  const letters = letterRows.map((row) =>
    Array.from(row.codes, (code, index) => {
      const label = row[language][index]!;
      return key(`Key${code}`, label, 1, label.toUpperCase());
    }),
  );
  const digits = Array.from('1234567890', (digit, index) =>
    key(`Digit${digit}`, digit, 1, digitShift[language][index]),
  );
  return [
    [symbol(0), ...digits, symbol(1), symbol(2), key('Backspace', '⌫', 2)],
    [key('Tab', 'Tab', 1.5), ...letters[0]!, symbol(3), symbol(4), symbol(5)],
    [
      key('CapsLock', 'Caps', 1.8),
      ...letters[1]!,
      symbol(6),
      symbol(7),
      key('Enter', 'Enter', 2.2),
    ],
    [
      key('ShiftLeft', 'Shift', 2.3),
      ...letters[2]!,
      symbol(8),
      symbol(9),
      symbol(10),
      key('ShiftRight', 'Shift', 2.7),
    ],
    [
      key('ControlLeft', 'Ctrl', 1.4),
      key('AltLeft', 'Alt', 1.2),
      key('MetaLeft', 'Win', 1.2),
      key('Space', spaceLabel, 6),
      key('MetaRight', 'Win', 1.2),
      key('AltRight', 'Alt', 1.2),
      key('ControlRight', 'Ctrl', 1.4),
    ],
  ];
}

export function typingKeyHint(rows: TypingKey[][], expected: string, capsLock: boolean) {
  const code =
    expected === ' ' || expected === '\u00a0' ? 'Space' : expected === '\n' ? 'Enter' : null;
  const target = rows
    .flat()
    .find(
      (key) =>
        key.code === code ||
        (key.shifted !== undefined && (expected === key.label || expected === key.shifted)),
    );
  if (!target) return { code: null, shift: false, capsWarning: false };
  const letter =
    target.label.toLowerCase() !== target.label.toUpperCase() &&
    target.shifted === target.label.toUpperCase();
  const shifted = expected === target.shifted;
  return {
    code: target.code,
    shift: shifted !== (letter && capsLock),
    capsWarning: letter && capsLock && !shifted,
  };
}
