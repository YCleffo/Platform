import { describe, expect, it } from 'vitest';
import { hexToRgb, hsvToRgb, parseColor, rgbToHex, rgbToHsv } from './color';

describe('opaque palette colors', () => {
  it.each([
    ['#39c', '#3399CC'],
    ['f79a32', '#F79A32'],
    ['rgb(12, 120, 240)', '#0C78F0'],
    ['rgb(100% 50% 0%)', '#FF8000'],
    ['hsl(210deg 50% 40%)', '#336699'],
    ['hsl(-120, 100%, 50%)', '#0000FF'],
  ])('normalizes %s into %s', (input, hex) => expect(parseColor(input)).toBe(hex));

  it.each([
    'red',
    '#FFCC0080',
    'rgb(5, 5, 256)',
    'hsl(0 10 20%)',
    'rgb(10 20 30 / .5)',
    'url(test)',
  ])('rejects non-opaque or invalid input %s', (input) => expect(parseColor(input)).toBeNull());

  it.each(['#FFFFFF', '#000000', '#F79A32', '#4F46E5', '#32C9A1'])(
    'round-trips %s through the visual editor coordinates',
    (hex) => expect(rgbToHex(hsvToRgb(rgbToHsv(hexToRgb(hex))))).toBe(hex),
  );
});
