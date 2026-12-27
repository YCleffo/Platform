import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  applyPlatformBranding,
  isPlatformBranding,
  loadPlatformBranding,
  platformBranding,
  updateBrandIcon,
} from './branding';
import { i18n } from './i18n';

const icon = '/api/branding/favicon/01900000-0000-7000-8000-000000000001';
describe('installation branding', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('loads a successful Core envelope once and retains the brand on denial', async () => {
    const fetch = vi
      .fn()
      .mockResolvedValueOnce(
        Response.json({ status: 'success', data: { name: 'School', favicon: null } }),
      )
      .mockResolvedValueOnce(
        Response.json(
          { error: { code: 'limited', message: 'retry' } },
          {
            status: 429,
            headers: { 'Retry-After': '12' },
          },
        ),
      );
    vi.stubGlobal('fetch', fetch);
    await loadPlatformBranding();
    expect(platformBranding.name).toBe('School');
    expect(fetch.mock.calls[0]![1]).toMatchObject({
      credentials: 'same-origin',
      cache: 'no-store',
    });
    await expect(loadPlatformBranding()).rejects.toMatchObject({
      code: 'limited',
      retryAfterSeconds: 12,
    });
    expect(platformBranding.name).toBe('School');
    expect(fetch).toHaveBeenCalledTimes(2);
  });

  beforeEach(() => {
    document.head.innerHTML = '';
    applyPlatformBranding({ name: 'Platform', favicon: null });
  });

  it('updates both languages and the validated favicon', () => {
    applyPlatformBranding({
      name: 'School Example',
      favicon: { url: icon, mime: 'image/png', sha256: 'a'.repeat(64) },
    });
    expect(platformBranding.name).toBe('School Example');
    expect(i18n.global.t('app.name', {}, { locale: 'ru' })).toBe('School Example');
    expect(i18n.global.t('app.name', {}, { locale: 'en' })).toBe('School Example');
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toBe(icon);
  });

  it('rejects foreign and executable icon URLs without changing the current brand', () => {
    for (const url of [
      'https://outside.example/icon.png',
      'javascript:alert(1)',
      '/api/storage/file?ticket=value',
    ]) {
      const value = {
        name: 'Invalid',
        favicon: { url, mime: 'image/png', sha256: 'a'.repeat(64) },
      };
      expect(isPlatformBranding(value)).toBe(false);
      expect(() => applyPlatformBranding(value)).toThrow();
    }
    expect(platformBranding.name).toBe('Platform');
  });

  it('paints the bundled icon from the active accent without outlining the tile', () => {
    const root = document.documentElement;
    const link = document.querySelector<HTMLLinkElement>('link[rel="icon"]')!;
    try {
      root.style.setProperty('--accent', '#6253cb');
      root.style.setProperty('--on-accent', '#ffffff');
      updateBrandIcon(root);
      expect(link.type).toBe('image/svg+xml');
      const svg = new DOMParser().parseFromString(
        decodeURIComponent(link.href.split(',')[1]!),
        'image/svg+xml',
      );
      expect(svg.querySelector('rect')?.getAttribute('fill')).toBe('#6253cb');
      expect(svg.querySelector('rect')?.hasAttribute('stroke')).toBe(false);
      expect(svg.querySelector('path')?.getAttribute('stroke')).toBe('#ffffff');

      root.style.setProperty('--accent', '#201b37');
      updateBrandIcon(root);
      expect(decodeURIComponent(link.href)).toContain('fill="#201b37"');
    } finally {
      for (const token of ['--accent', '--on-accent']) root.style.removeProperty(token);
    }
  });

  it('restores the bundled icon when a customized icon is removed', () => {
    applyPlatformBranding({
      name: 'Example',
      favicon: { url: icon, mime: 'image/png', sha256: 'b'.repeat(64) },
    });
    applyPlatformBranding({ name: 'Example', favicon: null });
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toBe(
      '/platform-icon-192.png',
    );
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('type')).toBe('image/png');
  });
});
