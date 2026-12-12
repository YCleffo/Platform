import { afterEach, describe, expect, it, vi } from 'vitest';
import { writeClipboardText } from './clipboard';

afterEach(() => vi.unstubAllGlobals());

describe('browser clipboard writes', () => {
  it('keeps the native receiver and preserves multiline values', async () => {
    const clipboard = {
      writeText: vi.fn(async function (this: Clipboard, _value: string) {
        expect(this).toBe(clipboard);
      }),
    };
    vi.stubGlobal('navigator', { clipboard });

    await expect(writeClipboardText('one\nдва')).resolves.toBe(true);
    expect(clipboard.writeText).toHaveBeenCalledExactlyOnceWith('one\nдва');
  });

  it('reports denied and unsupported writes to the calling control', async () => {
    vi.stubGlobal('navigator', {});
    await expect(writeClipboardText('fixture')).resolves.toBe(false);

    vi.stubGlobal('navigator', {
      clipboard: { writeText: vi.fn().mockRejectedValue(new Error('Clipboard denied')) },
    });
    await expect(writeClipboardText('fixture')).resolves.toBe(false);
  });
});
