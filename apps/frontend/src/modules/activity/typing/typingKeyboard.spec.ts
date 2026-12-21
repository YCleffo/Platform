import { describe, expect, it } from 'vitest';
import { typingKeyboardRows, typingKeyHint } from './typingKeyboard';

describe('physical keyboard hints', () => {
  it('resolves zero, shifted punctuation and space in both layouts', () => {
    for (const language of ['ru', 'en'] as const) {
      const rows = typingKeyboardRows(language, 'Space');
      expect(typingKeyHint(rows, '0', false)).toEqual({
        code: 'Digit0',
        shift: false,
        capsWarning: false,
      });
      expect(typingKeyHint(rows, ')', false)).toMatchObject({ code: 'Digit0', shift: true });
      expect(typingKeyHint(rows, ' ', false)).toMatchObject({ code: 'Space', shift: false });
      expect(typingKeyHint(rows, '🙂', false).code).toBeNull();
    }
  });

  it('uses the active language, including ё, and handles Caps Lock', () => {
    const ru = typingKeyboardRows('ru', 'Space');
    expect(typingKeyHint(ru, 'Ё', false)).toMatchObject({ code: 'Backquote', shift: true });
    expect(typingKeyHint(ru, 'Ё', true)).toMatchObject({ code: 'Backquote', shift: false });
    expect(typingKeyHint(ru, 'ё', true)).toMatchObject({
      code: 'Backquote',
      shift: true,
      capsWarning: true,
    });
    expect(typingKeyHint(ru, 'ф', false)).toMatchObject({ code: 'KeyA', shift: false });
    expect(typingKeyHint(ru, 'a', false).code).toBeNull();
  });
});
