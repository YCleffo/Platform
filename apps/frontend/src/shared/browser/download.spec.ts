import { afterEach, describe, expect, it, vi } from 'vitest';
import { downloadBlob, downloadFromUrl } from './download';

afterEach(() => {
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe('browser downloads', () => {
  it('hands the original filename and download URL to the browser without a referrer', () => {
    const source = 'https://files.example.test/report?download=1&ticket=fixture';
    const name = 'Отчёт за июнь.pdf';
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      expect(this.isConnected).toBe(true);
      expect(this.href).toBe(source);
      expect(this.download).toBe(name);
      expect(this.rel.split(/\s+/)).toEqual(['noopener', 'noreferrer']);
      expect(this.referrerPolicy).toBe('no-referrer');
    });
    downloadFromUrl(source, name);
    expect(click).toHaveBeenCalledOnce();
    expect(document.querySelector('a[download]')).toBeNull();
  });

  it('keeps a generated file available for handoff and releases it once', () => {
    vi.useFakeTimers();
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    const firstUrl = 'blob:https://files.example.test/generated-1';
    const secondUrl = 'blob:https://files.example.test/generated-2';
    vi.spyOn(URL, 'createObjectURL').mockReturnValueOnce(firstUrl).mockReturnValueOnce(secondUrl);
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    const file = new Blob(['export'], { type: 'application/json' });

    const release = downloadBlob(file, 'first.json');
    expect(revoke).not.toHaveBeenCalled();
    release();
    release();
    expect(revoke).toHaveBeenCalledExactlyOnceWith(firstUrl);

    downloadBlob(file, 'second.json');
    vi.runAllTimers();
    expect(revoke.mock.calls).toEqual([[firstUrl], [secondUrl]]);
  });

  it('removes a temporary anchor and revokes a failed browser handoff', () => {
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {
      throw new Error('Browser rejected the download');
    });
    const url = 'blob:https://files.example.test/generated';
    vi.spyOn(URL, 'createObjectURL').mockReturnValue(url);
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});

    expect(() => downloadBlob(new Blob(), 'report.json')).toThrow('Browser rejected the download');
    expect(document.querySelector('a[download]')).toBeNull();
    expect(revoke).toHaveBeenCalledExactlyOnceWith(url);
  });
});
