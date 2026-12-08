export type ColorMode = 'default' | 'accent' | 'custom' | 'monochrome';
export type FontFamilyKey = 'inter' | 'roboto' | 'system' | 'mono' | 'serif';

export interface PalettePreset {
  id: string;
  accent: string;
  background?: string;
  mode: ColorMode;
}

export const PALETTE_PRESETS: readonly PalettePreset[] = [
  { id: 'default_blue', accent: '#2260FF', mode: 'default' },
  { id: 'indigo_focus', accent: '#4F46E5', mode: 'accent' },
  { id: 'emerald_fresh', accent: '#00865D', mode: 'accent' },
  { id: 'violet_studio', accent: '#7C3AED', mode: 'accent' },
  { id: 'rose_vivid', accent: '#E11D48', mode: 'accent' },
  { id: 'amber_warm', accent: '#D97706', mode: 'accent' },
  { id: 'mono_sapphire', accent: '#2260FF', mode: 'monochrome' },
  { id: 'mono_forest', accent: '#007C6B', mode: 'monochrome' },
  { id: 'mono_plum', accent: '#6D28D9', mode: 'monochrome' },
  { id: 'mono_graphite', accent: '#475569', mode: 'monochrome' },
] as const;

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

export interface Rgb {
  r: number;
  g: number;
  b: number;
}

export function normalizeHex(input: unknown, fallback: string): string {
  if (typeof input !== 'string') return fallback;
  const trimmed = input.trim();
  const shortMatch = /^#([0-9a-fA-F]{3})$/.exec(trimmed);
  if (shortMatch) {
    const c = shortMatch[1]!;
    return `#${c[0]}${c[0]}${c[1]}${c[1]}${c[2]}${c[2]}`.toUpperCase();
  }
  if (/^#[0-9a-fA-F]{6}$/.test(trimmed)) {
    return trimmed.toUpperCase();
  }
  return fallback;
}

function hexToRgb(hex: string): Rgb {
  const normalized = normalizeHex(hex, '#2260FF');
  return {
    r: parseInt(normalized.slice(1, 3), 16),
    g: parseInt(normalized.slice(3, 5), 16),
    b: parseInt(normalized.slice(5, 7), 16),
  };
}

function rgbToHex({ r, g, b }: Rgb): string {
  const clamp = (n: number) => Math.max(0, Math.min(255, Math.round(n)));
  return `#${clamp(r).toString(16).padStart(2, '0')}${clamp(g).toString(16).padStart(2, '0')}${clamp(b).toString(16).padStart(2, '0')}`.toUpperCase();
}

function mix(hexA: string, hexB: string, weightA: number): string {
  const a = hexToRgb(hexA);
  const b = hexToRgb(hexB);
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
  },
): void {
  const { colorMode, resolvedTheme } = options;

  if (colorMode === 'default') {
    for (const key of PALETTE_VAR_KEYS) {
      root.style.removeProperty(key);
    }
    delete root.dataset.colorMode;
    return;
  }

  root.dataset.colorMode = colorMode;
  const accent = normalizeHex(options.accentColor, '#2260FF');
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

  let surfaceRef = isDark ? '#111827' : '#FFFFFF';
  let pageSurfaces = isDark
    ? ['#0B1020', surfaceRef, '#182235', '#1B2A44', '#172033']
    : ['#F6F8FC', surfaceRef, '#F1F4FA', '#EAEEF5'];

  if (colorMode === 'monochrome') {
    // Keep a tint on interactive surfaces without washing the entire interface in the accent.
    const tint = (dark: string, light: string, weight: number) =>
      mix(accent, isDark ? dark : light, weight);
    const bg = tint('#101216', '#F4F6F8', 0.025);
    const surface = isDark ? tint('#181B21', '#FFFFFF', 0.04) : '#FFFFFF';
    const surface2 = tint('#1E2229', '#F3F5F7', 0.06);
    const surfaceHover = tint('#272C34', '#EDF0F3', 0.09);
    const card = isDark ? tint('#1B1E25', '#FFFFFF', 0.04) : '#FFFFFF';
    const border = tint('#303641', '#D8DEE5', 0.08);
    const borderStrong = ensureUiContrast(tint('#59616D', '#8B96A4', 0.1), surface, 3.1);
    const text1 = ensureTextContrast(isDark ? '#F8FAFC' : '#131822', surface, 7);
    const text2 = ensureTextContrast(isDark ? '#CBD2DD' : '#384451', surface, 4.8);
    const text3 = ensureTextContrast(isDark ? '#A7B1BF' : '#536171', surface, 4.6);
    const disabledSurface = surface2;
    const disabledBorder = border;
    const disabledText = ensureTextContrast('#64748B', disabledSurface, 3.0);
    surfaceRef = surface;
    pageSurfaces = [bg, surface, surface2, surfaceHover, card];

    Object.assign(vars, {
      '--color-app-background': bg,
      '--color-surface': surface,
      '--color-surface-secondary': surface2,
      '--color-surface-hover': surfaceHover,
      '--color-card': card,
      '--color-elevated': card,
      '--color-overlay': card,
      '--color-border-default': border,
      '--color-border-strong': borderStrong,
      '--color-text-primary': text1,
      '--color-text-secondary': text2,
      '--color-text-muted': text3,
      '--color-text-disabled': disabledText,
      '--color-disabled-text': disabledText,
      '--color-disabled-border': disabledBorder,
      '--color-disabled-surface': disabledSurface,
      '--bg': bg,
      '--surface': surface,
      '--surface-2': surface2,
      '--surface-hover': surfaceHover,
      '--card': card,
      '--overlay-surface': card,
      '--border': border,
      '--border-strong': borderStrong,
      '--text-1': text1,
      '--text-2': text2,
      '--text-3': text3,
      '--text-disabled': disabledText,
      '--disabled-text': disabledText,
      '--disabled-border': disabledBorder,
      '--disabled-surface': disabledSurface,
    });
  } else if (colorMode === 'custom') {
    const chosenBackground = normalizeHex(options.backgroundColor, '#F6F8FC');
    const bg = isDark
      ? constrainLuminance(chosenBackground, '#000000', 0.045)
      : constrainLuminance(chosenBackground, '#FFFFFF', 0.68);
    const surface = isDark ? mix(bg, '#FFFFFF', 0.94) : mix(bg, '#FFFFFF', 0.45);
    const surface2 = isDark ? mix(bg, '#FFFFFF', 0.88) : mix(bg, '#0B1020', 0.95);
    const surfaceHover = isDark ? mix(bg, '#FFFFFF', 0.82) : mix(bg, '#0B1020', 0.91);
    const card = isDark ? mix(bg, '#FFFFFF', 0.92) : mix(bg, '#FFFFFF', 0.35);
    const border = isDark ? mix(bg, '#FFFFFF', 0.8) : mix(bg, '#0B1020', 0.86);
    const borderStrong = ensureUiContrast(
      isDark ? mix(bg, '#FFFFFF', 0.68) : mix(bg, '#0B1020', 0.74),
      surface,
      3.1,
    );
    const text1 = ensureTextContrast(isDark ? '#F8FAFC' : '#101828', surface, 7);
    const text2 = ensureTextContrast(isDark ? '#D0D5DD' : '#475467', surface, 4.8);
    const text3 = ensureTextContrast(isDark ? '#98A2B3' : '#475467', surface, 4.6);
    const disabledSurface = surface2;
    const disabledBorder = border;
    const disabledText = ensureTextContrast(isDark ? '#8B95A7' : '#667085', disabledSurface, 3.0);
    surfaceRef = surface;
    pageSurfaces = [bg, surface, surface2, surfaceHover, card];

    Object.assign(vars, {
      '--color-app-background': bg,
      '--color-surface': surface,
      '--color-surface-secondary': surface2,
      '--color-surface-hover': surfaceHover,
      '--color-card': card,
      '--color-elevated': card,
      '--color-overlay': card,
      '--color-border-default': border,
      '--color-border-strong': borderStrong,
      '--color-text-primary': text1,
      '--color-text-secondary': text2,
      '--color-text-muted': text3,
      '--color-text-disabled': disabledText,
      '--color-disabled-text': disabledText,
      '--color-disabled-border': disabledBorder,
      '--color-disabled-surface': disabledSurface,
      '--bg': bg,
      '--surface': surface,
      '--surface-2': surface2,
      '--surface-hover': surfaceHover,
      '--card': card,
      '--overlay-surface': card,
      '--border': border,
      '--border-strong': borderStrong,
      '--text-1': text1,
      '--text-2': text2,
      '--text-3': text3,
      '--text-disabled': disabledText,
      '--disabled-text': disabledText,
      '--disabled-border': disabledBorder,
      '--disabled-surface': disabledSurface,
    });
  } else {
    // 'accent' mode keeps neutral surface polarity matching theme, clearing custom bg vars
    const bgResetKeys = [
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
      '--color-disabled-text',
      '--color-disabled-border',
      '--color-disabled-surface',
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
      '--disabled-text',
      '--disabled-border',
      '--disabled-surface',
    ] as const;
    for (const key of bgResetKeys) {
      root.style.removeProperty(key);
    }
  }

  const softSurface = isDark
    ? constrainLuminance(mix(accent, surfaceRef, 0.22), '#000000', 0.165)
    : p50;
  const softSurface2 = isDark
    ? constrainLuminance(mix(accent, surfaceRef, 0.34), '#000000', 0.165)
    : p100;
  const pageReference = contrastSurface(pageSurfaces, isDark);
  const interactionReference = contrastSurface(
    [...pageSurfaces, softSurface, softSurface2],
    isDark,
  );
  const accentText = ensureTextContrast(isDark ? p300 : p600, interactionReference, 4.6);
  const focusBorder = ensureUiContrast(isDark ? p300 : p500, interactionReference, 3.2);
  const linkHover = ensureTextContrast(isDark ? p200 : p700, pageReference, 4.6);

  for (const [alias, token, minimum] of [
    ['--text-1', '--color-text-primary', 4.6],
    ['--text-2', '--color-text-secondary', 4.8],
    ['--text-3', '--color-text-muted', 4.6],
  ] as const) {
    const color = vars[alias];
    if (color) {
      const readable = ensureTextContrast(color, pageReference, minimum);
      vars[alias] = vars[token] = readable;
    }
  }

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
    if (token !== '--font-sans') {
      root.style.setProperty(token, stack.primary);
    }
  }
}
