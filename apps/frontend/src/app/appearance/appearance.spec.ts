import { palettePresetById } from '@/app/theme/palette';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  APPEARANCE_KEY,
  DEFAULT_APPEARANCE,
  initAppearance,
  normalizeAppearance,
  useAppearance,
} from './index';

let stop: (() => void) | undefined;
afterEach(() => {
  stop?.();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  useAppearance().resetAppearance();
});

describe('appearance preferences', () => {
  it('defaults to no card outlines, persists enabling them and resets back to off', () => {
    localStorage.setItem(APPEARANCE_KEY, JSON.stringify({ cardOutlines: 'true' }));
    stop = initAppearance();
    const root = document.documentElement;
    const prefs = useAppearance();
    expect(prefs.appearance.cardOutlines).toBe(false);
    expect(root.hasAttribute('data-card-outlines')).toBe(false);
    prefs.updateAppearance({ cardOutlines: true });
    expect(root.hasAttribute('data-card-outlines')).toBe(true);
    stop = initAppearance();
    expect(prefs.appearance.cardOutlines).toBe(true);
    prefs.resetAppearance();
    expect(prefs.appearance.cardOutlines).toBe(false);
    expect(root.hasAttribute('data-card-outlines')).toBe(false);
  });

  it('previews palettes without persisting a choice or creating undo entries', () => {
    localStorage.removeItem(APPEARANCE_KEY);
    stop = initAppearance();
    const prefs = useAppearance();
    const root = document.documentElement;
    const before = root.style.getPropertyValue('--bg');
    prefs.previewPalettePreset('mt_lil_dragon');
    const preview = root.style.getPropertyValue('--bg');
    expect(preview).not.toBe(before);
    expect(prefs.appearance.palettePresetId).toBe(DEFAULT_APPEARANCE.palettePresetId);
    expect(localStorage.getItem(APPEARANCE_KEY)).toBeNull();
    expect(prefs.canUndo.value).toBe(false);
    prefs.previewPalettePreset();
    expect(root.style.getPropertyValue('--bg')).toBe(before);
    prefs.previewPalettePreset('violet_studio');
    prefs.applyPalettePreset(palettePresetById('mt_lil_dragon')!);
    expect(root.style.getPropertyValue('--bg')).toBe(preview);
    expect(JSON.parse(localStorage.getItem(APPEARANCE_KEY)!).palettePresetId).toBe('mt_lil_dragon');
    prefs.undoAppearance();
    expect(root.style.getPropertyValue('--bg')).toBe(before);
    expect(prefs.canUndo.value).toBe(false);
  });

  it('coalesces a continuous edit into one undo and does not record no-op updates', () => {
    localStorage.removeItem(APPEARANCE_KEY);
    stop = initAppearance();
    const prefs = useAppearance();
    prefs.updateAppearance({ fontScale: 1 });
    expect(prefs.canUndo.value).toBe(false);
    prefs.beginEdit();
    prefs.updateAppearance({ fontScale: 1.1 });
    prefs.updateAppearance({ fontScale: 1.2 });
    prefs.updateAppearance({ fontScale: 1.4 });
    prefs.endEdit();
    expect(prefs.canUndo.value).toBe(true);
    prefs.undoAppearance();
    expect(prefs.appearance.fontScale).toBe(1);
    expect(prefs.canUndo.value).toBe(false);
    expect(JSON.parse(localStorage.getItem(APPEARANCE_KEY)!).fontScale).toBe(1);
  });

  it('applies presets without changing motion preferences and can undo a reset', () => {
    localStorage.removeItem(APPEARANCE_KEY);
    stop = initAppearance();
    const prefs = useAppearance();
    prefs.updateAppearance({ animations: false, themeDuration: 420 });
    prefs.applyPreset('reading');
    expect(prefs.activePreset.value).toBe('reading');
    expect(prefs.appearance).toMatchObject({
      fontScale: 1.2,
      buttonPaddingX: 16,
      buttonPaddingY: 8,
      animations: false,
      themeDuration: 420,
    });
    prefs.resetAppearance();
    expect(prefs.isDefault.value).toBe(true);
    prefs.undoAppearance();
    expect(prefs.appearance).toMatchObject({
      fontScale: 1.2,
      animations: false,
      themeDuration: 420,
    });
    prefs.updateAppearance({ buttonPaddingX: 22 });
    expect(prefs.activePreset.value).toBe(null);
  });

  it('drops stale undo history when another tab changes the preferences', () => {
    localStorage.removeItem(APPEARANCE_KEY);
    stop = initAppearance();
    const prefs = useAppearance();
    prefs.updateAppearance({ fontScale: 1.4 });
    localStorage.setItem(APPEARANCE_KEY, JSON.stringify({ fontScale: 0.95 }));
    window.dispatchEvent(new StorageEvent('storage', { key: APPEARANCE_KEY }));
    expect(prefs.canUndo.value).toBe(false);
    prefs.undoAppearance();
    expect(prefs.appearance.fontScale).toBe(0.95);
  });

  it('commits each palette mode without clearing a concurrent theme transition', () => {
    localStorage.removeItem(APPEARANCE_KEY);
    stop = initAppearance();
    const root = document.documentElement;
    const prefs = useAppearance();
    try {
      root.dataset.themeChanging = '';
      prefs.updateAppearance({ colorMode: 'monochrome' });
      expect(root.dataset.colorMode).toBe('monochrome');
      expect(root.dataset.themeChanging).toBe('');

      delete root.dataset.themeChanging;
      prefs.updateAppearance({ colorMode: 'custom' });
      expect(root.dataset.colorMode).toBe('custom');
      expect(root.dataset.themeChanging).toBeUndefined();
      expect(JSON.parse(localStorage.getItem(APPEARANCE_KEY)!).colorMode).toBe('custom');
    } finally {
      delete root.dataset.themeChanging;
    }
  });

  it('reports blocked storage immediately and keeps corrupt JSON recoverable', () => {
    localStorage.setItem(APPEARANCE_KEY, '{broken');
    stop = initAppearance();
    expect(useAppearance().storageAvailable.value).toBe(true);
    vi.stubGlobal('localStorage', {
      getItem: () => {
        throw new DOMException('Blocked', 'SecurityError');
      },
    });
    stop = initAppearance();
    expect(useAppearance().storageAvailable.value).toBe(false);
    expect(useAppearance().isDefault.value).toBe(true);
  });

  it('bounds untrusted stored values and drops unknown fields', () => {
    const value = normalizeAppearance({
      fontScale: 99,
      spacingScale: -1,
      blockGap: 999,
      themeDuration: 'url(https://invalid)',
      radiusScale: NaN,
      density: 'unknown',
      buttonPaddingX: Infinity,
      extra: 'ignored',
    });
    expect(value.fontScale).toBe(1.4);
    expect(value.spacingScale).toBe(0.75);
    expect(value.blockGap).toBe(24);
    expect(value.themeDuration).toBe(DEFAULT_APPEARANCE.themeDuration);
    expect(value.radiusScale).toBe(1);
    expect(value.density).toBe('comfortable');
    expect(value.buttonPaddingX).toBe(12);
    expect(value).not.toHaveProperty('extra');
  });

  it('aligns stored numeric values with the native range steps', () => {
    const value = normalizeAppearance({
      fontScale: 1.03,
      spacingScale: 1.03,
      blockGap: 7.6,
      radiusScale: 0.12,
      buttonPaddingX: 16.6,
      buttonPaddingY: 9.4,
      animationSpeed: 1.1,
      themeDuration: 201,
    });
    expect(value).toMatchObject({
      fontScale: 1.05,
      spacingScale: 1.05,
      blockGap: 8,
      radiusScale: 0.1,
      buttonPaddingX: 17,
      buttonPaddingY: 9,
      animationSpeed: 1,
      themeDuration: 200,
    });

    localStorage.setItem(APPEARANCE_KEY, JSON.stringify({ fontScale: 1.03 }));
    stop = initAppearance();
    const prefs = useAppearance();
    expect(prefs.appearance.fontScale).toBe(1.05);
    expect(document.documentElement.style.getPropertyValue('--ui-font-scale')).toBe('1.05');
  });

  it('persists and resets the block gap independently of overall spacing', () => {
    localStorage.setItem(APPEARANCE_KEY, JSON.stringify({ spacingScale: 0.75 }));
    stop = initAppearance();
    const prefs = useAppearance();
    const style = document.documentElement.style;
    expect(prefs.appearance.blockGap).toBe(12);
    expect(style.getPropertyValue('--ui-block-gap')).toBe('12px');
    prefs.updateAppearance({ blockGap: 4 });
    expect(style.getPropertyValue('--ui-block-gap')).toBe('4px');
    expect(style.getPropertyValue('--ui-spacing-scale')).toBe('0.75');
    stop = initAppearance();
    expect(prefs.appearance.blockGap).toBe(4);
    prefs.applyPreset('compact');
    expect(prefs.appearance.blockGap).toBe(8);
    expect(style.getPropertyValue('--ui-block-gap')).toBe('8px');
    expect(style.getPropertyValue('--ui-density-scale')).toBe('0.85');
    prefs.resetAppearance();
    expect(style.getPropertyValue('--ui-block-gap')).toBe('12px');
  });

  it('restores and synchronizes CSS, persists changes and resets defaults', () => {
    localStorage.setItem(APPEARANCE_KEY, JSON.stringify({ density: 'compact', fontScale: 1.2 }));
    stop = initAppearance();
    const { appearance, updateAppearance, resetAppearance } = useAppearance();
    expect(appearance.density).toBe('compact');
    expect(document.documentElement.style.getPropertyValue('--ui-font-scale')).toBe('1.2');
    updateAppearance({ animationSpeed: 2, shadows: 'none', buttonPaddingX: 24 });
    expect(JSON.parse(localStorage.getItem(APPEARANCE_KEY)!)).toMatchObject({
      animationSpeed: 2,
      buttonPaddingX: 24,
    });
    expect(document.documentElement.style.getPropertyValue('--ui-motion-scale')).toBe('0.5');
    expect(document.documentElement.dataset.shadows).toBe('none');
    resetAppearance();
    expect({ ...appearance }).toEqual(DEFAULT_APPEARANCE);
  });

  it('handles corrupt JSON, blocked storage and another tab clearing preferences', () => {
    localStorage.setItem(APPEARANCE_KEY, '{invalid');
    stop = initAppearance();
    const { appearance, updateAppearance, storageAvailable } = useAppearance();
    expect({ ...appearance }).toEqual(DEFAULT_APPEARANCE);
    updateAppearance({ density: 'spacious' });
    localStorage.removeItem(APPEARANCE_KEY);
    window.dispatchEvent(new StorageEvent('storage', { key: APPEARANCE_KEY, newValue: null }));
    expect(appearance.density).toBe('comfortable');
    vi.stubGlobal('localStorage', {
      setItem: () => {
        throw new Error('blocked');
      },
    });
    updateAppearance({ fontScale: 1.3 });
    expect(appearance.fontScale).toBe(1.3);
    expect(storageAvailable.value).toBe(false);
  });

  it('honors live system reduced motion and explicit animation disabling', () => {
    let onChange: ((event: MediaQueryListEvent) => void) | undefined;
    vi.spyOn(window, 'matchMedia').mockReturnValue({
      matches: true,
      addEventListener: (_: string, callback: EventListenerOrEventListenerObject) => {
        onChange = callback as (event: MediaQueryListEvent) => void;
      },
      removeEventListener: vi.fn(),
    } as unknown as MediaQueryList);
    stop = initAppearance();
    expect(document.documentElement.dataset.motion).toBe('reduced');
    onChange?.({ matches: false } as MediaQueryListEvent);
    expect(document.documentElement.dataset.motion).toBe('full');
    useAppearance().updateAppearance({ animations: false });
    expect(document.documentElement.dataset.motion).toBe('reduced');
    expect(document.documentElement.style.getPropertyValue('--ui-motion-scale')).toBe('0');
  });

  it('loads a saved accent-only color as a full palette without resetting preferences', () => {
    localStorage.setItem(
      APPEARANCE_KEY,
      JSON.stringify({
        colorMode: 'accent',
        accentColor: '#d97706',
        fontScale: 1.4,
        animations: false,
      }),
    );
    stop = initAppearance();
    expect(useAppearance().appearance).toMatchObject({
      colorMode: 'monochrome',
      accentColor: '#D97706',
      fontScale: 1.4,
      animations: false,
    });
    expect(document.documentElement.style.getPropertyValue('--bg')).not.toBe('');
    expect(document.documentElement.style.getPropertyValue('--overlay-surface')).not.toBe('');
  });

  it('drops independent background colors when switching palettes, including older saved values', () => {
    expect(
      normalizeAppearance({
        colorMode: 'monochrome',
        accentColor: '#6D28D9',
        backgroundColor: '#8FB4FF',
      }).backgroundColor,
    ).toBe(DEFAULT_APPEARANCE.backgroundColor);

    stop = initAppearance();
    const prefs = useAppearance();
    prefs.updateAppearance({
      colorMode: 'custom',
      backgroundColor: '#8FB4FF',
      surfaceContrast: 70,
    });
    prefs.applyPalettePreset(palettePresetById('violet_studio')!);
    expect(prefs.appearance).toMatchObject({
      colorMode: 'monochrome',
      accentColor: '#7C3AED',
      backgroundColor: DEFAULT_APPEARANCE.backgroundColor,
      surfaceContrast: 70,
    });
    prefs.updateAppearance({ colorMode: 'custom' });
    expect(prefs.appearance.backgroundColor).toBe(DEFAULT_APPEARANCE.backgroundColor);
  });

  it('restores only both colors of the selected preset and persists the selection', () => {
    stop = initAppearance();
    const prefs = useAppearance();
    prefs.applyPalettePreset(palettePresetById('mt_lil_dragon')!);
    expect(prefs.hasPaletteColorOverrides.value).toBe(false);
    prefs.updateAppearance({
      accentColor: '#007C6B',
      backgroundColor: '#8FB4FF',
      surfaceContrast: 70,
      fontScale: 1.2,
      fontFamily: 'mono',
    });
    expect(prefs.hasPaletteColorOverrides.value).toBe(true);
    expect(prefs.appearance.palettePresetId).toBe('mt_lil_dragon');
    stop();
    stop = initAppearance();
    prefs.resetPalette();
    expect(prefs.hasPaletteColorOverrides.value).toBe(false);
    expect(prefs.isDefault.value).toBe(false);
    expect(prefs.appearance).toMatchObject({
      palettePresetId: 'mt_lil_dragon',
      colorMode: 'custom',
      accentColor: '#8A5BD6',
      backgroundColor: '#EBE1EF',
      surfaceContrast: 70,
      fontScale: 1.2,
      fontFamily: 'mono',
    });
    expect(JSON.parse(localStorage.getItem(APPEARANCE_KEY)!)).toMatchObject({
      palettePresetId: 'mt_lil_dragon',
      backgroundColor: '#EBE1EF',
    });
    prefs.updateAppearance({ colorMode: 'monochrome' });
    prefs.updateAppearance({ colorMode: 'custom' });
    expect(prefs.appearance.backgroundColor).toBe('#EBE1EF');
  });

  it('keeps an unidentified legacy accent when resetting its independent background', () => {
    localStorage.setItem(
      APPEARANCE_KEY,
      JSON.stringify({
        colorMode: 'custom',
        accentColor: '#124578',
        backgroundColor: '#8FB4FF',
      }),
    );
    stop = initAppearance();
    const prefs = useAppearance();
    expect(prefs.appearance.palettePresetId).toBeNull();
    prefs.resetPalette();
    expect(prefs.appearance).toMatchObject({
      palettePresetId: null,
      accentColor: '#124578',
      backgroundColor: DEFAULT_APPEARANCE.backgroundColor,
      colorMode: 'custom',
    });
  });

  it('applies monochrome and custom palettes with WCAG contrast and font families', () => {
    stop = initAppearance();
    const { updateAppearance, resetAppearance } = useAppearance();

    updateAppearance({
      colorMode: 'monochrome',
      accentColor: '#0f766e',
      fontFamily: 'mono',
    });
    expect(document.documentElement.dataset.colorMode).toBe('monochrome');
    expect(document.documentElement.style.getPropertyValue('--accent')).toBe('#0F766E');
    expect(document.documentElement.style.getPropertyValue('--on-accent')).toBe('#FFFFFF');
    expect(document.documentElement.style.getPropertyValue('--bg')).not.toBe('');
    expect(document.documentElement.style.getPropertyValue('--font-sans')).toContain('Space Mono');

    updateAppearance({
      colorMode: 'custom',
      accentColor: '#FDE047',
      backgroundColor: '#F6F8FC',
      fontFamily: 'roboto',
    });
    expect(document.documentElement.dataset.colorMode).toBe('custom');
    expect(document.documentElement.style.getPropertyValue('--on-accent')).toBe('#0B1020');
    expect(document.documentElement.style.getPropertyValue('--bg')).toBe('#F6F8FC');
    expect(document.documentElement.style.getPropertyValue('--font-sans')).toContain('Roboto');

    resetAppearance();
    expect(document.documentElement.dataset.colorMode).toBeUndefined();
    expect(document.documentElement.style.getPropertyValue('--accent')).toBe('');
    expect(document.documentElement.style.getPropertyValue('--font-sans')).toBe('');
  });
});
