import { updateBrandIcon } from '@/shared/branding';
import { normalizeHex } from '@/shared/formatting/color';
import { computed, reactive, readonly, ref } from 'vue';
import {
  applyFontFamilyToRoot,
  applyPaletteToRoot,
  DEFAULT_PALETTE,
  FONT_STACKS,
  PALETTE_PRESETS,
  palettePresetById,
  SURFACE_CONTRAST,
  type ColorMode,
  type FontFamilyKey,
  type PalettePreset,
} from '@/app/theme/palette';

export type Density = 'compact' | 'comfortable' | 'spacious';
export type Shadows = 'none' | 'subtle' | 'normal' | 'strong';
export type { ColorMode, FontFamilyKey };
export interface Appearance {
  density: Density;
  fontScale: number;
  spacingScale: number;
  blockGap: number;
  radiusScale: number;
  buttonPaddingX: number;
  buttonPaddingY: number;
  shadows: Shadows;
  cardOutlines: boolean;
  surfaceContrast: number;
  animations: boolean;
  reduceTransparency: boolean;
  animationSpeed: number;
  themeDuration: number;
  menuShortcutHints: boolean;
  mobileNavLabel: boolean;
  mobilePageSwipe: boolean;
  shortcutRecordingHint: boolean;
  noteRules: boolean;
  fontFamily: FontFamilyKey;
  palettePresetId: string | null;
  colorMode: ColorMode;
  accentColor: string;
  backgroundColor: string;
}

export const APPEARANCE_KEY = 'platform.appearance.v1';
export const BLOCK_GAP = { min: 4, max: 24, step: 2, defaultValue: 12 } as const;
export const DEFAULT_APPEARANCE: Readonly<Appearance> = Object.freeze({
  density: 'comfortable',
  fontScale: 1,
  spacingScale: 1,
  blockGap: BLOCK_GAP.defaultValue,
  radiusScale: 1,
  buttonPaddingX: 12,
  buttonPaddingY: 6,
  shadows: 'normal',
  cardOutlines: false,
  animations: true,
  reduceTransparency: false,
  animationSpeed: 1,
  themeDuration: 200,
  menuShortcutHints: true,
  mobileNavLabel: true,
  mobilePageSwipe: true,
  shortcutRecordingHint: true,
  noteRules: true,
  fontFamily: 'inter',
  ...DEFAULT_PALETTE,
});

export const APPEARANCE_PRESETS = {
  default: {
    density: 'comfortable',
    fontScale: 1,
    spacingScale: 1,
    blockGap: BLOCK_GAP.defaultValue,
    buttonPaddingX: DEFAULT_APPEARANCE.buttonPaddingX,
    buttonPaddingY: DEFAULT_APPEARANCE.buttonPaddingY,
  },
  compact: {
    density: 'compact',
    fontScale: 1,
    spacingScale: 1,
    blockGap: 8,
    buttonPaddingX: 10,
    buttonPaddingY: DEFAULT_APPEARANCE.buttonPaddingY,
  },
  reading: {
    density: 'comfortable',
    fontScale: 1.2,
    spacingScale: 1.1,
    blockGap: 16,
    buttonPaddingX: 16,
    buttonPaddingY: 8,
  },
} satisfies Record<string, Partial<Appearance>>;
export type AppearancePreset = keyof typeof APPEARANCE_PRESETS;

const NUMERIC_STEPS = {
  fontScale: { min: 0.85, max: 1.4, step: 0.05 },
  spacingScale: { min: 0.75, max: 1.25, step: 0.05 },
  radiusScale: { min: 0, max: 1.5, step: 0.1 },
  buttonPaddingX: { min: 8, max: 32, step: 1 },
  buttonPaddingY: { min: 6, max: 16, step: 1 },
  animationSpeed: { min: 0.5, max: 2, step: 0.25 },
  themeDuration: { min: 0, max: 600, step: 20 },
} as const;

function bounded(value: unknown, fallback: number, min: number, max: number): number {
  return typeof value === 'number' && Number.isFinite(value)
    ? Math.max(min, Math.min(max, value))
    : fallback;
}

/**
 * Native range inputs snap to `min + n * step`. Stored preferences must use the
 * same grid so the thumb, output and applied CSS cannot disagree.
 */
function stepped(
  value: unknown,
  fallback: number,
  limits: { min: number; max: number; step: number },
): number {
  const current = bounded(value, fallback, limits.min, limits.max);
  const aligned = limits.min + Math.round((current - limits.min) / limits.step) * limits.step;
  return Number(Math.max(limits.min, Math.min(limits.max, aligned)).toFixed(6));
}

function isColorMode(value: unknown): value is ColorMode {
  return value === 'default' || value === 'custom' || value === 'monochrome';
}

function isFontFamily(value: unknown): value is FontFamilyKey {
  return typeof value === 'string' && value in FONT_STACKS;
}

function paletteForStoredColors(
  id: unknown,
  mode: ColorMode,
  accent: string,
  background: string,
): PalettePreset | undefined {
  const stored = palettePresetById(id);
  if (stored || id === null) return stored;
  if (mode === 'default') return palettePresetById(DEFAULT_PALETTE.palettePresetId);
  // Older preferences did not store preset identity. Infer it only when the
  // original colors still identify one. Never reset an unknown accent to blue.
  const matching = PALETTE_PRESETS.filter(
    (preset) => preset.mode !== 'default' && preset.accent === accent,
  );
  const exact = matching.find(
    (preset) =>
      preset.mode === mode && (preset.background ?? DEFAULT_PALETTE.backgroundColor) === background,
  );
  return exact ?? matching.find((preset) => preset.mode === 'monochrome');
}

export function normalizeAppearance(value: unknown): Appearance {
  const v = typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : {};
  const d = DEFAULT_APPEARANCE;
  // Older accent-only preferences now use the full tonal palette.
  const colorMode =
    v.colorMode === 'accent' ? 'monochrome' : isColorMode(v.colorMode) ? v.colorMode : d.colorMode;
  const accentColor =
    colorMode === 'default' ? d.accentColor : normalizeHex(v.accentColor, d.accentColor);
  const enteredBackground = normalizeHex(v.backgroundColor, d.backgroundColor);
  const preset = paletteForStoredColors(
    v.palettePresetId,
    colorMode,
    accentColor,
    enteredBackground,
  );
  const baselineBackground = preset?.background ?? d.backgroundColor;
  return {
    density: v.density === 'compact' || v.density === 'spacious' ? v.density : d.density,
    fontScale: stepped(v.fontScale, d.fontScale, NUMERIC_STEPS.fontScale),
    spacingScale: stepped(v.spacingScale, d.spacingScale, NUMERIC_STEPS.spacingScale),
    blockGap: stepped(v.blockGap, d.blockGap, BLOCK_GAP),
    radiusScale: stepped(v.radiusScale, d.radiusScale, NUMERIC_STEPS.radiusScale),
    buttonPaddingX: stepped(v.buttonPaddingX, d.buttonPaddingX, NUMERIC_STEPS.buttonPaddingX),
    buttonPaddingY: stepped(v.buttonPaddingY, d.buttonPaddingY, NUMERIC_STEPS.buttonPaddingY),
    surfaceContrast: stepped(v.surfaceContrast, d.surfaceContrast, SURFACE_CONTRAST),
    shadows:
      v.shadows === 'none' || v.shadows === 'subtle' || v.shadows === 'strong'
        ? v.shadows
        : d.shadows,
    cardOutlines: typeof v.cardOutlines === 'boolean' ? v.cardOutlines : d.cardOutlines,
    animations: typeof v.animations === 'boolean' ? v.animations : d.animations,
    reduceTransparency:
      typeof v.reduceTransparency === 'boolean' ? v.reduceTransparency : d.reduceTransparency,
    animationSpeed: stepped(v.animationSpeed, d.animationSpeed, NUMERIC_STEPS.animationSpeed),
    themeDuration: stepped(v.themeDuration, d.themeDuration, NUMERIC_STEPS.themeDuration),
    menuShortcutHints:
      typeof v.menuShortcutHints === 'boolean' ? v.menuShortcutHints : d.menuShortcutHints,
    mobileNavLabel: typeof v.mobileNavLabel === 'boolean' ? v.mobileNavLabel : d.mobileNavLabel,
    mobilePageSwipe: typeof v.mobilePageSwipe === 'boolean' ? v.mobilePageSwipe : d.mobilePageSwipe,
    shortcutRecordingHint:
      typeof v.shortcutRecordingHint === 'boolean'
        ? v.shortcutRecordingHint
        : d.shortcutRecordingHint,
    noteRules: typeof v.noteRules === 'boolean' ? v.noteRules : d.noteRules,
    fontFamily: isFontFamily(v.fontFamily) ? v.fontFamily : d.fontFamily,
    palettePresetId: preset?.id ?? null,
    colorMode,
    accentColor,
    // Only separate colors have a background override. Else keep the preset's
    // baseline so switching back never resurrects an abandoned override.
    backgroundColor:
      colorMode === 'custom'
        ? normalizeHex(v.backgroundColor, baselineBackground)
        : baselineBackground,
  };
}

const storageAvailable = ref(true);
function readStored(): Appearance {
  let raw: string | null;
  try {
    raw = localStorage.getItem(APPEARANCE_KEY);
    storageAvailable.value = true;
  } catch {
    storageAvailable.value = false;
    return { ...DEFAULT_APPEARANCE };
  }
  try {
    return normalizeAppearance(JSON.parse(raw ?? 'null'));
  } catch {
    return { ...DEFAULT_APPEARANCE };
  }
}

const state = reactive<Appearance>(readStored());
const systemReduced = ref(false);
const accountInterfacePolicy = ref<{ animations: boolean; transparency: boolean } | null>(null);
const reducedMotion = computed(
  () =>
    !state.animations || systemReduced.value || accountInterfacePolicy.value?.animations === false,
);
const transparencyRestricted = computed(() => accountInterfacePolicy.value?.transparency === false);
/** Session-only policy; never writes account data into browser appearance preferences. */
export function setAccountInterfacePolicy(
  policy: { animations: boolean; transparency: boolean } | null,
): void {
  accountInterfacePolicy.value = policy;
  apply();
}
let stop: (() => void) | undefined;
const history = ref<Appearance[]>([]);
let editSnapshot: Appearance | undefined;
function equal(a: Appearance, b: Appearance): boolean {
  return (Object.keys(DEFAULT_APPEARANCE) as Array<keyof Appearance>).every(
    (key) => a[key] === b[key],
  );
}
function remember(value: Appearance): void {
  history.value = [...history.value.slice(-19), { ...value }];
}
function beginEdit(): void {
  if (!editSnapshot) editSnapshot = { ...state };
}
function endEdit(): void {
  if (editSnapshot && !equal(editSnapshot, state)) remember(editSnapshot);
  editSnapshot = undefined;
}

let previewedPreset: PalettePreset | undefined;

function renderPalette(root: HTMLElement): void {
  applyPaletteToRoot(root, {
    colorMode: previewedPreset?.mode ?? state.colorMode,
    accentColor: previewedPreset?.accent ?? state.accentColor,
    backgroundColor: previewedPreset
      ? (previewedPreset.background ?? DEFAULT_PALETTE.backgroundColor)
      : state.backgroundColor,
    resolvedTheme: root.dataset.theme === 'dark' ? 'dark' : 'light',
    surfaceContrast: state.surfaceContrast,
  });
  updateBrandIcon(root);
}

function previewPalettePreset(id?: string): void {
  const next = palettePresetById(id);
  if (next === previewedPreset) return;
  previewedPreset = next;
  const root = document.documentElement;
  applyAtomically(root, () => renderPalette(root));
}

function applyAtomically(root: HTMLElement, render: () => void): void {
  const ownsColorLock = root.dataset.themeChanging === undefined;
  if (ownsColorLock) root.dataset.themeChanging = '';
  try {
    render();
    if (ownsColorLock) void root.offsetWidth;
  } finally {
    if (ownsColorLock) delete root.dataset.themeChanging;
  }
}

function apply(): void {
  const root = document.documentElement;
  root.dataset.density = state.density;
  root.dataset.shadows = state.shadows;
  root.toggleAttribute('data-card-outlines', state.cardOutlines);
  const reduced = reducedMotion.value;
  root.dataset.motion = reduced ? 'reduced' : 'full';
  if (state.reduceTransparency || transparencyRestricted.value)
    root.dataset.transparency = 'opaque';
  else delete root.dataset.transparency;
  const values: Record<string, string> = {
    '--ui-density-scale': String({ compact: 0.85, comfortable: 1, spacious: 1.15 }[state.density]),
    '--ui-font-scale': String(state.fontScale),
    '--ui-spacing-scale': String(state.spacingScale),
    '--ui-block-gap': `${state.blockGap}px`,
    '--ui-radius-scale': String(state.radiusScale),
    '--ui-button-padding-x': `${state.buttonPaddingX}px`,
    '--ui-button-padding-y': `${state.buttonPaddingY}px`,
    '--ui-shadow-strength': String(
      { none: 0, subtle: 0.38, normal: 1, strong: 1.85 }[state.shadows],
    ),
    '--ui-shadow-depth': String({ none: 0, subtle: 0.7, normal: 1, strong: 1.4 }[state.shadows]),
    '--ui-motion-scale': String(reduced ? 0 : 1 / state.animationSpeed),
    '--ui-theme-duration': `${state.themeDuration}ms`,
  };
  for (const [key, value] of Object.entries(values)) root.style.setProperty(key, value);

  applyFontFamilyToRoot(root, state.fontFamily);
  renderPalette(root);
}

/** Re-applies dynamic palette after a light/dark theme switch. */
export function refreshAppearancePalette(): void {
  apply();
}

function persist(atomicPalette = false): void {
  if (atomicPalette) applyAtomically(document.documentElement, apply);
  else apply();
  try {
    localStorage.setItem(APPEARANCE_KEY, JSON.stringify(state));
    storageAvailable.value = true;
  } catch {
    storageAvailable.value = false;
  }
}
function updateAppearance(patch: Partial<Appearance>): boolean {
  const next = normalizeAppearance({ ...state, ...patch });
  if (equal(next, state)) return false;
  // A mode switch repaints the whole page. Commit its colors together so the
  // selection indicator does not compete with hundreds of color transitions.
  const atomicPalette =
    (Object.keys(patch).length === 1 &&
      patch.colorMode !== undefined &&
      next.colorMode !== state.colorMode) ||
    next.palettePresetId !== state.palettePresetId;
  if (!editSnapshot) remember({ ...state });
  Object.assign(state, next);
  persist(atomicPalette);
  return true;
}
function undoAppearance(): void {
  endEdit();
  const previous = history.value.pop();
  if (previous) {
    Object.assign(state, previous);
    persist();
  }
}
const paletteColorDefaults = computed(() => {
  const preset = palettePresetById(state.palettePresetId);
  return {
    accentColor: preset?.accent ?? state.accentColor,
    backgroundColor: preset?.background ?? DEFAULT_PALETTE.backgroundColor,
  };
});
const hasPaletteColorOverrides = computed(
  () =>
    state.accentColor !== paletteColorDefaults.value.accentColor ||
    state.backgroundColor !== paletteColorDefaults.value.backgroundColor,
);

function resetPalette(): void {
  endEdit();
  updateAppearance(paletteColorDefaults.value);
}
function applyPalettePreset(preset: PalettePreset): void {
  endEdit();
  const known = palettePresetById(preset.id);
  if (!known) return;
  const hadPreview = !!previewedPreset;
  previewedPreset = undefined;
  const committed = updateAppearance({
    palettePresetId: known.id,
    colorMode: known.mode,
    accentColor: known.accent,
    backgroundColor: known.background ?? DEFAULT_PALETTE.backgroundColor,
  });
  if (!committed && hadPreview) {
    const root = document.documentElement;
    applyAtomically(root, () => renderPalette(root));
  }
}
function resetAppearance(): void {
  endEdit();
  updateAppearance(DEFAULT_APPEARANCE);
}
const canUndo = computed(() => history.value.length > 0);
const isDefault = computed(() => equal(state, { ...DEFAULT_APPEARANCE }));
const activePreset = computed(
  () =>
    (Object.keys(APPEARANCE_PRESETS) as AppearancePreset[]).find((key) =>
      Object.entries(APPEARANCE_PRESETS[key]).every(
        ([name, value]) => state[name as keyof Appearance] === value,
      ),
    ) ?? null,
);

export function initAppearance(): () => void {
  stop?.();
  history.value = [];
  editSnapshot = undefined;
  previewedPreset = undefined;
  Object.assign(state, readStored());
  const media = window.matchMedia('(prefers-reduced-motion: reduce)');
  systemReduced.value = media.matches;
  const onMotion = (event: MediaQueryListEvent) => {
    systemReduced.value = event.matches;
    apply();
  };
  const onStorage = (event: StorageEvent) => {
    if (event.key === APPEARANCE_KEY || event.key === null) {
      history.value = [];
      editSnapshot = undefined;
      Object.assign(state, readStored());
      apply();
    }
  };
  media.addEventListener('change', onMotion);
  window.addEventListener('storage', onStorage);
  apply();
  stop = () => {
    media.removeEventListener('change', onMotion);
    window.removeEventListener('storage', onStorage);
  };
  return stop;
}

export function useAppearance() {
  return {
    appearance: readonly(state),
    systemReduced: readonly(systemReduced),
    reducedMotion,
    transparencyRestricted,
    storageAvailable: readonly(storageAvailable),
    updateAppearance,
    beginEdit,
    endEdit,
    undoAppearance,
    canUndo,
    isDefault,
    hasPaletteColorOverrides,
    applyPalettePreset,
    previewPalettePreset,
    resetPalette,
    activePreset,
    applyPreset: (preset: AppearancePreset) => {
      endEdit();
      updateAppearance(APPEARANCE_PRESETS[preset]);
    },
    resetAppearance,
  };
}

if (import.meta.hot) import.meta.hot.dispose(() => stop?.());
