import { hexToRgb, normalizeHex, rgbToHex } from '@/shared/formatting/color';

export type ColorMode = 'default' | 'custom' | 'monochrome';
export const SURFACE_CONTRAST = { min: 0, max: 100, step: 5, defaultValue: 50 } as const;

export const DEFAULT_PALETTE = {
  palettePresetId: 'default_blue',
  colorMode: 'default',
  accentColor: '#2260FF',
  backgroundColor: '#F6F8FC',
  surfaceContrast: SURFACE_CONTRAST.defaultValue,
} as const;

export type FontFamilyKey = 'inter' | 'roboto' | 'system' | 'mono' | 'serif';

export interface PalettePreset {
  id: string;
  accent: string;
  background?: string;
  mode: ColorMode;
}

export const PALETTE_PRESETS: readonly PalettePreset[] = [
  {
    id: DEFAULT_PALETTE.palettePresetId,
    accent: DEFAULT_PALETTE.accentColor,
    mode: DEFAULT_PALETTE.colorMode,
  },
  { id: 'indigo_focus', accent: '#4F46E5', mode: 'monochrome' },
  { id: 'emerald_fresh', accent: '#00865D', mode: 'monochrome' },
  { id: 'violet_studio', accent: '#7C3AED', mode: 'monochrome' },
  { id: 'rose_vivid', accent: '#E11D48', mode: 'monochrome' },
  { id: 'amber_warm', accent: '#D97706', mode: 'monochrome' },
  { id: 'mono_sapphire', accent: '#2260FF', mode: 'monochrome' },
  { id: 'mono_forest', accent: '#007C6B', mode: 'monochrome' },
  { id: 'mono_plum', accent: '#6D28D9', mode: 'monochrome' },
  { id: 'mono_graphite', accent: '#475569', mode: 'monochrome' },
  // Accent and background seeds adapted from Monkeytype's theme catalog.
  // Platform still computes readable surfaces for the chosen light/dark theme.
  { id: 'mt_9009', accent: '#7FA480', background: '#EEEBE2', mode: 'custom' },
  { id: 'mt_hanok', accent: '#513A2A', background: '#D8D2C3', mode: 'custom' },
  { id: 'mt_lil_dragon', accent: '#8A5BD6', background: '#EBE1EF', mode: 'custom' },
  { id: 'mt_rose_pine_dawn', accent: '#56949F', background: '#FFFAF3', mode: 'custom' },
  { id: 'mt_blueberry', accent: '#DF4576', background: '#DAE0F5', mode: 'custom' },
  { id: 'mt_vaporwave', accent: '#E368DA', background: '#A4A7EA', mode: 'custom' },
  { id: 'mt_matcha_moccha', accent: '#7EC160', background: '#523525', mode: 'custom' },
  { id: 'mt_bento', accent: '#FF7A90', background: '#2D394D', mode: 'custom' },
  { id: 'mt_nord', accent: '#88C0D0', background: '#242933', mode: 'custom' },
  { id: 'mt_8008', accent: '#F44C7F', background: '#333A45', mode: 'custom' },
  { id: 'mt_dracula', accent: '#BD93F9', background: '#282A36', mode: 'custom' },
  { id: 'mt_serika', accent: '#E2B714', background: '#323437', mode: 'custom' },
] as const;

export function palettePresetById(id: unknown): PalettePreset | undefined {
  return PALETTE_PRESETS.find((preset) => preset.id === id);
}

export const FONT_STACKS: Record<FontFamilyKey, { primary: string; full: string }> = {
  inter: {
    primary: 'Inter',
    full: "'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif",
  },
  roboto: {
    primary: 'Roboto',
    full: "'Roboto', 'Inter', system-ui, -apple-system, 'Segoe UI', Arial, sans-serif",
  },
  system: {
    primary: 'system-ui',
    full: "system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif",
  },
  mono: {
    primary: 'Space Mono',
    full: "'Space Mono', ui-monospace, 'Cascadia Code', Menlo, monospace",
  },
  serif: {
    primary: 'Georgia',
    full: "Georgia, 'Times New Roman', serif",
  },
};

function mix(hexA: string, hexB: string, weightA: number): string {
  const a = hexToRgb(normalizeHex(hexA, '#2260FF'));
  const b = hexToRgb(normalizeHex(hexB, '#2260FF'));
  const w = Math.max(0, Math.min(1, weightA));
  return rgbToHex({
    r: a.r * w + b.r * (1 - w),
    g: a.g * w + b.g * (1 - w),
    b: a.b * w + b.b * (1 - w),
  });
}

function withAlpha(hex: string, alpha: number): string {
  const { r, g, b } = hexToRgb(hex);
  return `rgb(${r} ${g} ${b} / ${Math.max(0, Math.min(1, alpha)).toFixed(2)})`;
}

export function relativeLuminance(hex: string): number {
  const { r, g, b } = hexToRgb(hex);
  const channel = (c: number) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
  };
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

export function contrastRatio(hexA: string, hexB: string): number {
  const l1 = relativeLuminance(hexA);
  const l2 = relativeLuminance(hexB);
  const lighter = Math.max(l1, l2);
  const darker = Math.min(l1, l2);
  return (lighter + 0.05) / (darker + 0.05);
}

export function accessibleOnColor(backgroundHex: string): string {
  const whiteContrast = contrastRatio(backgroundHex, '#FFFFFF');
  const darkContrast = contrastRatio(backgroundHex, '#0B1020');
  if (whiteContrast < 4.5 && darkContrast < 4.5) return '#000000';
  return whiteContrast >= darkContrast ? '#FFFFFF' : '#0B1020';
}

function ensureTextContrast(foregroundHex: string, backgroundHex: string, minRatio = 4.6): string {
  if (contrastRatio(foregroundHex, backgroundHex) >= minRatio) return foregroundHex;
  const target =
    contrastRatio('#FFFFFF', backgroundHex) >= contrastRatio('#000000', backgroundHex)
      ? '#FFFFFF'
      : '#000000';
  let candidate = foregroundHex;
  for (let step = 1; step <= 16; step++) {
    candidate = mix(target, foregroundHex, step / 16);
    if (contrastRatio(candidate, backgroundHex) >= minRatio) return candidate;
  }
  return target;
}

function ensureUiContrast(foregroundHex: string, backgroundHex: string, minRatio = 3.1): string {
  return ensureTextContrast(foregroundHex, backgroundHex, minRatio);
}

// Theme surfaces all have the same polarity. Use the hardest one to read on,
// including hover and tinted states, instead of choosing a color for one card.
function contrastSurface(surfaces: readonly string[], dark: boolean): string {
  return surfaces.reduce((hardest, next) => {
    const delta = relativeLuminance(next) - relativeLuminance(hardest);
    return (dark ? delta > 0 : delta < 0) ? next : hardest;
  });
}

function constrainLuminance(color: string, target: string, limit: number): string {
  const darken = target === '#000000';
  for (let step = 0; step < 32; step++) {
    const candidate = mix(color, target, 1 - step / 32);
    const luminance = relativeLuminance(candidate);
    if (darken ? luminance <= limit : luminance >= limit) return candidate;
  }
  return target;
}

export function accentControlColors(accent: string, isDark: boolean) {
  const fill = isDark ? constrainLuminance(mix(accent, '#FFFFFF', 0.76), '#000000', 0.29) : accent;
  const text = accessibleOnColor(fill);
  const hover = isDark ? mix(fill, '#FFFFFF', 0.93) : mix(fill, '#000000', 0.86);
  const pressed = mix(fill, '#000000', isDark ? 0.88 : 0.72);
  return {
    fill,
    text,
    hover: ensureTextContrast(hover, text, 4.5),
    pressed: ensureTextContrast(pressed, text, 4.5),
  };
}

const PALETTE_VAR_KEYS = [
  '--color-primary-50',
  '--color-primary-100',
  '--color-primary-200',
  '--color-primary-300',
  '--color-primary-400',
  '--color-primary-500',
  '--color-primary-600',
  '--color-primary-700',
  '--color-primary-800',
  '--color-primary-900',
  '--color-hover-primary',
  '--color-pressed-primary',
  '--color-focus-border',
  '--color-focus-ring',
  '--color-selected-surface',
  '--color-selected-accent',
  '--color-link',
  '--color-link-hover',
  '--color-app-background',
  '--color-surface',
  '--color-surface-secondary',
  '--color-surface-hover',
  '--color-card',
  '--color-elevated',
  '--color-overlay',
  '--color-border-default',
  '--color-border-strong',
  '--color-text-primary',
  '--color-text-secondary',
  '--color-text-muted',
  '--color-text-disabled',
  '--accent',
  '--accent-hover',
  '--accent-pressed',
  '--accent-soft',
  '--accent-soft-2',
  '--accent-strong',
  '--accent-text',
  '--link',
  '--link-hover',
  '--focus-border',
  '--shadow-focus-ring',
  '--bg',
  '--surface',
  '--surface-2',
  '--surface-hover',
  '--card',
  '--overlay-surface',
  '--border',
  '--border-strong',
  '--text-1',
  '--text-2',
  '--text-3',
  '--text-disabled',
  '--selected-surface',
  '--selected-accent',
  '--on-accent',
  '--disabled-text',
  '--disabled-border',
  '--disabled-surface',
  '--color-disabled-text',
  '--color-disabled-border',
  '--color-disabled-surface',
] as const;

export function applyPaletteToRoot(
  root: HTMLElement,
  options: {
    colorMode: ColorMode;
    accentColor: string;
    backgroundColor: string;
    resolvedTheme: 'light' | 'dark';
    surfaceContrast?: number;
  },
): void {
  const { colorMode, resolvedTheme } = options;

  const level = options.surfaceContrast ?? DEFAULT_PALETTE.surfaceContrast;
  const standard = colorMode === 'default';
  let standardColors: CSSStyleDeclaration | undefined;
  if (standard) {
    for (const key of PALETTE_VAR_KEYS) root.style.removeProperty(key);
    delete root.dataset.colorMode;
    if (level === SURFACE_CONTRAST.defaultValue) return;
    standardColors = getComputedStyle(root);
  } else root.dataset.colorMode = colorMode;

  const standardColor = (token: string, fallback: string) =>
    normalizeHex(standardColors?.getPropertyValue(token), fallback);
  const accent = standard
    ? standardColor('--color-primary-500', '#2260FF')
    : normalizeHex(options.accentColor, DEFAULT_PALETTE.accentColor);
  const isDark = resolvedTheme === 'dark';
  const control = accentControlColors(accent, isDark);

  // Build accent ramp
  const p50 = mix(accent, '#FFFFFF', 0.08);
  const p100 = mix(accent, '#FFFFFF', 0.16);
  const p200 = mix(accent, '#FFFFFF', 0.34);
  const p300 = mix(accent, '#FFFFFF', 0.54);
  const p400 = mix(accent, '#FFFFFF', 0.76);
  const p500 = accent;
  const p600 = mix(accent, '#000000', 0.86);
  const p700 = mix(accent, '#000000', 0.72);
  const p800 = mix(accent, '#000000', 0.56);
  const p900 = mix(accent, '#000000', 0.4);

  const vars: Record<string, string> = {
    '--color-primary-50': p50,
    '--color-primary-100': p100,
    '--color-primary-200': p200,
    '--color-primary-300': p300,
    '--color-primary-400': p400,
    '--color-primary-500': p500,
    '--color-primary-600': p600,
    '--color-primary-700': p700,
    '--color-primary-800': p800,
    '--color-primary-900': p900,
    '--accent': control.fill,
    '--accent-hover': control.hover,
    '--accent-pressed': control.pressed,
    '--color-hover-primary': control.hover,
    '--color-pressed-primary': control.pressed,
    '--on-accent': control.text,
    '--shadow-focus-ring': `0px 0px 0px 1px ${withAlpha(isDark ? p300 : p500, 0.32)}`,
    '--color-focus-ring': withAlpha(isDark ? p300 : p500, 0.32),
  };

  // A single seed colors the full set of surfaces. The neutral poles keep their
  // hierarchy intact for both very bright and very dark seeds.
  const separateBackground = colorMode === 'custom';
  const seed = separateBackground
    ? normalizeHex(options.backgroundColor, DEFAULT_PALETTE.backgroundColor)
    : accent;
  const tone = (darkBase: string, lightBase: string, darkWeight: number, lightWeight: number) =>
    mix(seed, isDark ? darkBase : lightBase, isDark ? darkWeight : lightWeight);
  const originalBg = standardColor(
    '--bg',
    separateBackground
      ? isDark
        ? constrainLuminance(seed, '#000000', 0.038)
        : constrainLuminance(seed, '#FFFFFF', 0.67)
      : tone('#0B0B0B', '#F9F9F9', 0.155, 0.2),
  );
  const layerSeed = separateBackground ? originalBg : seed;
  const layer = (darkBase: string, lightBase: string, darkWeight: number, lightWeight: number) =>
    mix(layerSeed, isDark ? darkBase : lightBase, isDark ? darkWeight : lightWeight);
  const originalCard = standardColor(
    '--card',
    layer('#202020', '#FFFFFF', 0.19, separateBackground ? 0.57 : 0.1),
  );
  const middle = hexToRgb(mix(originalCard, originalBg, 0.55));
  // Change the distance between surfaces, never the contrast floor for text.
  const separation = level <= 50 ? 0.35 + (level / 50) * 0.65 : 1 + ((level - 50) / 50) * 0.65;
  function tuned(color: string): string {
    if (separation === 1) return color;
    const { r, g, b } = hexToRgb(color);
    const result = rgbToHex({
      r: middle.r + (r - middle.r) * separation,
      g: middle.g + (g - middle.g) * separation,
      b: middle.b + (b - middle.b) * separation,
    });
    return isDark
      ? constrainLuminance(result, '#000000', 0.17)
      : constrainLuminance(result, '#FFFFFF', 0.55);
  }
  const bg = tuned(originalBg);
  const card = tuned(originalCard);
  const surface = tuned(
    standardColor('--surface', layer('#131313', '#FFFFFF', 0.17, separateBackground ? 0.38 : 0.05)),
  );
  const surface2 = tuned(
    standardColor(
      '--surface-2',
      layer('#282828', '#FAFAFA', 0.2, separateBackground ? 0.68 : 0.15),
    ),
  );
  const elevated = tuned(
    standardColor(
      '--color-elevated',
      layer('#2D2D2D', '#FFFFFF', 0.21, separateBackground ? 0.28 : 0.075),
    ),
  );
  const overlay = tuned(
    standardColor(
      '--overlay-surface',
      layer('#323232', '#FFFFFF', 0.22, separateBackground ? 0.48 : 0.12),
    ),
  );
  const surfaceHover = tuned(
    standardColor(
      '--surface-hover',
      layer('#383838', '#F7F7F7', 0.23, separateBackground ? 0.8 : 0.22),
    ),
  );
  const pageSurfaces = [bg, surface, surface2, surfaceHover, card, elevated, overlay];
  const pageReference = contrastSurface(pageSurfaces, isDark);
  const border = tone('#5A5A5A', '#C6C6C6', 0.21, 0.24);
  const borderStrong = ensureUiContrast(tone('#8A8A8A', '#737373', 0.23, 0.22), pageReference);
  const text1 = ensureTextContrast(tone('#FAFAFA', '#151515', 0.045, 0.1), pageReference, 7);
  const text2 = ensureTextContrast(tone('#DBDBDB', '#333333', 0.09, 0.17), pageReference, 5.2);
  const text3 = ensureTextContrast(tone('#BDBDBD', '#515151', 0.14, 0.24), pageReference, 4.6);
  const disabledText = ensureTextContrast(
    tone('#A8A8A8', '#626262', 0.16, 0.25),
    pageReference,
    3.2,
  );

  Object.assign(vars, {
    '--color-app-background': bg,
    '--color-surface': surface,
    '--color-surface-secondary': surface2,
    '--color-surface-hover': surfaceHover,
    '--color-card': card,
    '--color-elevated': elevated,
    '--color-overlay': overlay,
    '--color-border-default': border,
    '--color-border-strong': borderStrong,
    '--color-text-primary': text1,
    '--color-text-secondary': text2,
    '--color-text-muted': text3,
    '--color-text-disabled': disabledText,
    '--color-disabled-text': disabledText,
    '--color-disabled-border': border,
    '--color-disabled-surface': surface2,
    '--bg': bg,
    '--surface': surface,
    '--surface-2': surface2,
    '--surface-hover': surfaceHover,
    '--card': card,
    '--overlay-surface': overlay,
    '--border': border,
    '--border-strong': borderStrong,
    '--text-1': text1,
    '--text-2': text2,
    '--text-3': text3,
    '--text-disabled': disabledText,
    '--disabled-text': disabledText,
    '--disabled-border': border,
    '--disabled-surface': surface2,
  });

  const softSurface = isDark
    ? constrainLuminance(mix(accent, surface, 0.22), '#000000', 0.165)
    : p50;
  const softSurface2 = isDark
    ? constrainLuminance(mix(accent, surface, 0.34), '#000000', 0.165)
    : p100;
  const interactionReference = contrastSurface(
    [...pageSurfaces, softSurface, softSurface2],
    isDark,
  );
  const accentText = ensureTextContrast(isDark ? p300 : p600, interactionReference, 4.6);
  const focusBorder = ensureUiContrast(isDark ? p300 : p500, interactionReference, 3.2);
  const linkHover = ensureTextContrast(isDark ? p200 : p700, pageReference, 4.6);

  Object.assign(vars, {
    '--accent-soft': softSurface,
    '--accent-soft-2': softSurface2,
    '--accent-strong': accentText,
    '--accent-text': accentText,
    '--link': accentText,
    '--link-hover': linkHover,
    '--color-link': accentText,
    '--color-link-hover': linkHover,
    '--selected-surface': softSurface,
    '--color-selected-surface': softSurface,
    '--selected-accent': focusBorder,
    '--color-selected-accent': focusBorder,
    '--focus-border': focusBorder,
    '--color-focus-border': focusBorder,
  });

  for (const [key, value] of Object.entries(vars)) {
    root.style.setProperty(key, value);
  }
}

export function applyFontFamilyToRoot(root: HTMLElement, fontFamily: FontFamilyKey): void {
  const stack = FONT_STACKS[fontFamily] ?? FONT_STACKS.inter;
  const familyTokens = [
    '--font-sans',
    '--font-mono',
    '--type-display-family',
    '--type-h1-family',
    '--type-h2-family',
    '--type-h3-family',
    '--type-body-large-family',
    '--type-body-large-emphasis-family',
    '--type-body-medium-family',
    '--type-body-medium-emphasis-family',
    '--type-body-small-family',
    '--type-body-small-emphasis-family',
    '--type-body-caption-family',
    '--type-body-ultra-small-family',
    '--type-button-s-family',
    '--type-button-m-family',
    '--type-button-l-family',
    '--type-metric-number-family',
    '--type-overline-label-family',
    '--type-link-medium-family',
    '--type-link-small-family',
    '--type-strikethrough-medium-family',
    '--type-strikethrough-small-family',
    '--type-table-text-family',
    '--type-table-header-family',
  ] as const;

  if (fontFamily === 'inter') {
    for (const token of familyTokens) {
      root.style.removeProperty(token);
    }
    return;
  }

  root.style.setProperty('--font-sans', stack.full);
  for (const token of familyTokens) {
    if (token === '--font-mono') {
      root.style.setProperty(token, stack.full);
    } else if (token !== '--font-sans') {
      root.style.setProperty(token, stack.primary);
    }
  }
}
