import { describe, expect, it } from 'vitest';
import {
  accessibleOnColor,
  applyPaletteToRoot,
  contrastRatio,
  PALETTE_PRESETS,
  relativeLuminance,
} from './palette';

describe('palette WCAG contrast', () => {
  it('picks high-contrast button text for bright and dark custom accents', () => {
    expect(accessibleOnColor('#FDE047')).toBe('#0B1020');
    expect(accessibleOnColor('#1E293B')).toBe('#FFFFFF');

    for (const preset of PALETTE_PRESETS) {
      const onAccent = accessibleOnColor(preset.accent);
      expect(contrastRatio(onAccent, preset.accent)).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('maintains WCAG AA text (>=4.5:1) and UI/focus (>=3:1) across monochrome and custom palettes', () => {
    const root = document.createElement('html');

    const configs = [
      {
        colorMode: 'monochrome' as const,
        accentColor: '#2260FF',
        backgroundColor: '#F6F8FC',
        resolvedTheme: 'light' as const,
      },
      {
        colorMode: 'monochrome' as const,
        accentColor: '#0F766E',
        backgroundColor: '#0B1020',
        resolvedTheme: 'dark' as const,
      },
      {
        colorMode: 'custom' as const,
        accentColor: '#FACC15',
        backgroundColor: '#FFFFFF',
        resolvedTheme: 'light' as const,
      },
      {
        colorMode: 'custom' as const,
        accentColor: '#38BDF8',
        backgroundColor: '#0F172A',
        resolvedTheme: 'dark' as const,
      },
      {
        colorMode: 'accent' as const,
        accentColor: '#E11D48',
        backgroundColor: '#F6F8FC',
        resolvedTheme: 'light' as const,
      },
    ];

    for (const cfg of configs) {
      applyPaletteToRoot(root, cfg);
      const surface =
        root.style.getPropertyValue('--surface') ||
        (cfg.resolvedTheme === 'dark' ? '#111827' : '#FFFFFF');
      const text1 = root.style.getPropertyValue('--text-1');
      const text2 = root.style.getPropertyValue('--text-2');
      const text3 = root.style.getPropertyValue('--text-3');
      const accentText = root.style.getPropertyValue('--accent-text');
      const focusBorder = root.style.getPropertyValue('--focus-border');
      const accent = root.style.getPropertyValue('--accent');
      const onAccent = root.style.getPropertyValue('--on-accent');

      expect(contrastRatio(onAccent, accent)).toBeGreaterThanOrEqual(4.5);
      expect(contrastRatio(accentText, surface)).toBeGreaterThanOrEqual(4.5);
      expect(contrastRatio(focusBorder, surface)).toBeGreaterThanOrEqual(3.0);

      if (text1 && text2 && text3) {
        expect(contrastRatio(text1, surface)).toBeGreaterThanOrEqual(4.5);
        expect(contrastRatio(text2, surface)).toBeGreaterThanOrEqual(4.5);
        expect(contrastRatio(text3, surface)).toBeGreaterThanOrEqual(4.5);
      }
    }
  });

  it('keeps dark surfaces and readable button states with very light user colors', () => {
    const root = document.createElement('html');
    const color = (key: string) => root.style.getPropertyValue(key);
    for (const colorMode of ['accent', 'custom', 'monochrome'] as const) {
      for (const accentColor of ['#FFFFFF', '#FDE047', '#737373', '#000000']) {
        applyPaletteToRoot(root, {
          colorMode,
          accentColor,
          backgroundColor: '#FFFFFF',
          resolvedTheme: 'dark',
        });

        for (const key of ['--accent', '--accent-hover', '--accent-pressed']) {
          expect(relativeLuminance(color(key)), key).toBeLessThan(0.4);
          expect(contrastRatio(color('--on-accent'), color(key)), key).toBeGreaterThanOrEqual(4.5);
        }
        if (colorMode !== 'accent') {
          for (const key of [
            '--bg',
            '--surface',
            '--surface-2',
            '--surface-hover',
            '--card',
            '--overlay-surface',
          ]) {
            expect(relativeLuminance(color(key)), key).toBeLessThan(0.2);
            expect(contrastRatio(color('--text-1'), color(key)), key).toBeGreaterThanOrEqual(4.5);
          }
        }
      }
    }

    applyPaletteToRoot(root, {
      colorMode: 'default',
      accentColor: '#FFFFFF',
      backgroundColor: '#FFFFFF',
      resolvedTheme: 'dark',
    });
    expect(root.style.length).toBe(0);
  });

  it('keeps monochrome background neutral while distinguishing green actions', () => {
    const preset = PALETTE_PRESETS.find((entry) => entry.id === 'mono_forest')!;
    const root = document.createElement('html');
    for (const resolvedTheme of ['light', 'dark'] as const) {
      applyPaletteToRoot(root, {
        colorMode: preset.mode,
        backgroundColor: '#F6F8FC',
        accentColor: preset.accent,
        resolvedTheme,
      });
      const color = (token: string) => root.style.getPropertyValue(token);
      const background = color('--bg');
      const channels = background
        .slice(1)
        .match(/../g)!
        .map((part) => parseInt(part, 16));
      expect(Math.max(...channels) - Math.min(...channels)).toBeLessThan(10);
      expect(contrastRatio(color('--accent-text'), color('--surface'))).toBeGreaterThanOrEqual(4.5);
      expect(contrastRatio(color('--focus-border'), color('--surface-2'))).toBeGreaterThanOrEqual(
        3,
      );
    }
  });

  it('keeps text and focus readable on hover, overlay and tinted surfaces in custom palettes', () => {
    const root = document.createElement('html');
    const color = (token: string) => root.style.getPropertyValue(token);
    const page = [
      '--bg',
      '--surface',
      '--surface-2',
      '--surface-hover',
      '--card',
      '--overlay-surface',
    ];
    const interaction = [...page, '--accent-soft', '--accent-soft-2'];
    for (const resolvedTheme of ['light', 'dark'] as const) {
      for (const [accentColor, backgroundColor] of [
        ['#FFFFFF', '#00FF00'],
        ['#FFFFFF', '#FF0000'],
        ['#000000', '#808080'],
        ['#41FFFF', '#8041FF'],
        ['#FF00BE', '#BEFF80'],
        ['#FF4180', '#808080'],
      ]) {
        applyPaletteToRoot(root, {
          colorMode: 'custom',
          accentColor: accentColor!,
          backgroundColor: backgroundColor!,
          resolvedTheme,
        });
        for (const background of interaction) {
          expect(
            contrastRatio(color('--accent-text'), color(background)),
            background,
          ).toBeGreaterThanOrEqual(4.5);
          expect(
            contrastRatio(color('--focus-border'), color(background)),
            background,
          ).toBeGreaterThanOrEqual(3);
        }
        for (const background of page) {
          expect(
            contrastRatio(color('--link-hover'), color(background)),
            background,
          ).toBeGreaterThanOrEqual(4.5);
          expect(
            contrastRatio(color('--text-3'), color(background)),
            background,
          ).toBeGreaterThanOrEqual(4.5);
        }
      }
    }
  });
});
