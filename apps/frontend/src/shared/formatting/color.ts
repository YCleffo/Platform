export interface Rgb {
  r: number;
  g: number;
  b: number;
}

export interface Hsv {
  h: number;
  s: number;
  v: number;
}

export function normalizeHex(input: unknown, fallback: string): string {
  if (typeof input !== 'string') return fallback;
  const hex = input.trim();
  if (/^#[\da-f]{3}$/i.test(hex)) {
    return (
      '#' +
      [...hex.slice(1)]
        .map((digit) => digit.repeat(2))
        .join('')
        .toUpperCase()
    );
  }
  return /^#[\da-f]{6}$/i.test(hex) ? hex.toUpperCase() : fallback;
}

export function hexToRgb(hex: string): Rgb {
  const value = Number.parseInt(hex.slice(1), 16);
  return { r: (value >>> 16) & 255, g: (value >>> 8) & 255, b: value & 255 };
}

export function rgbToHex({ r, g, b }: Rgb): string {
  return (
    '#' +
    [r, g, b]
      .map((value) =>
        Math.round(Math.max(0, Math.min(255, value)))
          .toString(16)
          .padStart(2, '0'),
      )
      .join('')
      .toUpperCase()
  );
}

function hue(degrees: number): number {
  return ((degrees % 360) + 360) % 360;
}

export function rgbToHsv({ r, g, b }: Rgb): Hsv {
  const largest = Math.max(r, g, b);
  const spread = largest - Math.min(r, g, b);
  const sector = !spread
    ? 0
    : largest === r
      ? (g - b) / spread
      : largest === g
        ? 2 + (b - r) / spread
        : 4 + (r - g) / spread;
  return { h: hue(sector * 60), s: largest ? spread / largest : 0, v: largest / 255 };
}

export function hsvToRgb({ h, s, v }: Hsv): Rgb {
  const at = (offset: number) => {
    const k = (offset + hue(h) / 60) % 6;
    return 255 * (v - v * s * Math.max(0, Math.min(k, 4 - k, 1)));
  };
  return { r: at(5), g: at(3), b: at(1) };
}

function number(part: string, unit = ''): number {
  if (!new RegExp(`^[+-]?(?:\\d+(?:\\.\\d+)?|\\.\\d+)${unit}$`, 'i').test(part)) return NaN;
  return Number.parseFloat(part);
}

/** Parse an opaque color for theme inputs. CSS names and alpha are intentionally not part of the theme contract. */
export function parseColor(input: string): string | null {
  const value = input.trim();
  const hex = normalizeHex(value.startsWith('#') ? value : '#' + value, '');
  if (hex) return hex;
  const functional = /^(rgb|hsl)\(\s*(.*?)\s*\)$/i.exec(value);
  if (!functional) return null;
  const [first, second, third, extra] = functional[2]!.trim().split(/\s*,\s*|\s+/);
  if (!first || !second || !third || extra !== undefined) return null;
  if (functional[1]!.toLowerCase() === 'rgb') {
    const channels = [first, second, third].map((part) =>
      part.endsWith('%') ? (number(part, '%') * 255) / 100 : number(part),
    );
    if (channels.some((channel) => !Number.isFinite(channel) || channel < 0 || channel > 255))
      return null;
    return rgbToHex({ r: channels[0]!, g: channels[1]!, b: channels[2]! });
  }
  const h = number(first, '(?:deg)?');
  const s = number(second, '%') / 100;
  const l = number(third, '%') / 100;
  if (!Number.isFinite(h) || ![s, l].every((part) => part >= 0 && part <= 1)) return null;
  const v = l + s * Math.min(l, 1 - l);
  return rgbToHex(hsvToRgb({ h, s: v ? 2 * (1 - l / v) : 0, v }));
}
