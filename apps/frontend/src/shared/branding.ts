import { reactive, readonly } from 'vue';
import faviconSource from '../../public/favicon.svg?raw';
import { i18n } from './i18n';
import { ApiResponseError } from './api/errors';

export interface PlatformBranding {
  name: string;
  favicon: { url: string; mime: string; sha256: string } | null;
}

const state = reactive<PlatformBranding>({ name: 'Platform', favicon: null });
export const platformBranding = readonly(state);

export function isPlatformBranding(value: unknown): value is PlatformBranding {
  if (typeof value !== 'object' || value === null) return false;
  const item = value as Record<string, unknown>;
  if (typeof item.name !== 'string' || !item.name.trim() || item.name.length > 200) return false;
  if (item.favicon === null) return true;
  if (typeof item.favicon !== 'object' || item.favicon === null) return false;
  const icon = item.favicon as Record<string, unknown>;
  return (
    typeof icon.url === 'string' &&
    /^\/api\/branding\/favicon\/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(icon.url) &&
    ['image/png', 'image/vnd.microsoft.icon'].includes(String(icon.mime)) &&
    typeof icon.sha256 === 'string' &&
    /^[a-f0-9]{64}$/.test(icon.sha256)
  );
}

export function applyPlatformBranding(value: unknown): PlatformBranding {
  if (!isPlatformBranding(value)) throw new ApiResponseError('/branding');
  state.name = value.name;
  state.favicon = value.favicon;
  i18n.global.mergeLocaleMessage('en', { app: { name: value.name } });
  i18n.global.mergeLocaleMessage('ru', { app: { name: value.name } });
  updateBrandIcon(document.documentElement);
  return value;
}

let iconPalette = '';

/** Recolor the bundled mark using the same tokens as the header brand. */
export function updateBrandIcon(root: HTMLElement): void {
  const palette = [
    root.dataset.theme,
    root.style.getPropertyValue('--accent'),
    root.style.getPropertyValue('--on-accent'),
    root.style.getPropertyValue('--surface'),
  ].join('|');
  const current = state.favicon;
  const link =
    document.querySelector<HTMLLinkElement>('link[rel="icon"]') ?? document.createElement('link');
  if (link.isConnected && iconPalette === palette && link.dataset.customIcon === current?.url)
    return;
  iconPalette = palette;
  link.rel = 'icon';
  if (!link.hasAttribute('href') || current || link.dataset.customIcon) {
    link.href = current?.url ?? '/platform-icon-192.png';
    link.type = current?.mime ?? 'image/png';
  }
  if (!link.isConnected) document.head.appendChild(link);
  if (current) {
    link.dataset.customIcon = current.url;
    link.removeAttribute('sizes');
    return;
  }
  delete link.dataset.customIcon;

  const style = getComputedStyle(root);
  const accent = style.getPropertyValue('--accent').trim();
  const onAccent = style.getPropertyValue('--on-accent').trim();
  const surface = style.getPropertyValue('--surface').trim();
  if (![accent, onAccent, surface].every((color) => color && CSS.supports('color', color))) return;

  const icon = new DOMParser().parseFromString(faviconSource, 'image/svg+xml').documentElement;
  const tile = icon.querySelector('rect');
  if (!tile) return;
  tile.setAttribute('fill', accent);
  tile.setAttribute('stroke', surface);
  tile.setAttribute('stroke-width', '2');
  tile.setAttribute('x', '1');
  tile.setAttribute('y', '1');
  tile.setAttribute('width', '30');
  tile.setAttribute('height', '30');
  icon.querySelectorAll('path[stroke]').forEach((path) => path.setAttribute('stroke', onAccent));
  link.type = 'image/svg+xml';
  link.removeAttribute('sizes');
  link.href =
    'data:image/svg+xml,' + encodeURIComponent(new XMLSerializer().serializeToString(icon));
}

export async function loadPlatformBranding(signal?: AbortSignal): Promise<PlatformBranding> {
  const response = await fetch('/api/branding', {
    signal,
    cache: 'no-store',
    credentials: 'same-origin',
  });
  if (!response.ok) throw new Error('Branding is unavailable');
  const envelope: unknown = await response.json();
  if (typeof envelope !== 'object' || envelope === null || !('data' in envelope)) {
    throw new ApiResponseError('/branding');
  }
  return applyPlatformBranding(envelope.data);
}
