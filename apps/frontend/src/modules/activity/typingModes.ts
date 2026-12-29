// TypingActivityPlugin accepts these exercise types in assignments and attempts.
const typingModes = [
  'words',
  'sentences',
  'numbers',
  'code',
  'quote',
  'zen',
  'accuracy',
  'custom',
  'keys',
  'python',
  'js',
] as const;
export type TypingMode = (typeof typingModes)[number];

export function isTypingMode(value: unknown): value is TypingMode {
  return typingModes.some((mode) => mode === value);
}

const typingSubmodes = ['time', 'words', 'quote', 'zen', 'custom'] as const;
export type TypingSubmode = (typeof typingSubmodes)[number];

export function isTypingSubmode(value: unknown): value is TypingSubmode {
  return typingSubmodes.some((submode) => submode === value);
}

// Free practice shows the same choices in the student catalog and the arena.
export const typingPracticeModes = [
  'time',
  'words',
  'quote',
  'zen',
  'keys',
  'python',
  'js',
  'custom',
] as const satisfies readonly (TypingMode | TypingSubmode)[];
export type TypingPracticeMode = (typeof typingPracticeModes)[number] | 'code';
