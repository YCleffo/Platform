import { createHash } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { qrcodegenTyped } from './qrcodegen';

describe('local QR generator', () => {
  it.each([
    ['', 'd50382c16bec94db594cce311e58e82d768b961f6ecfa5081ad5c42ed7ee78d2'],
    ['12345678901234567890', 'b990e019c84aa20fd9fe8a3235430e2efaa6ebb61cf638e1392ce4cdebe6e75a'],
    ['ABC-1234:9', '4752e7795f55b72d1a61a8098155f8255932139e9b42f9be866d26f51d28d72d'],
    ['Урок 5 📚', 'd6421b042ae62cc66079dd8c38da0dc5b25499ccadbe6a74dbfd119ffd564759'],
    [
      'https://platform.example/drive?q=test',
      '4fd9d8ffe14e31992f8596d68d80911ee02801533d047d9fec8297450a982c3f',
    ],
    ['A'.repeat(320), 'd3e1ef7f2f0120896d13ec9e6cc9cbb0f595f83c40a9ba7d93e933e0ccb66ead'],
  ])('preserves the encoded QR matrix for case %#', (text, digest) => {
    const matrix = qrcodegenTyped.QrCode.encodeText(text, qrcodegenTyped.QrCode.Ecc.MEDIUM);
    const hash = createHash('sha256');
    for (let y = 0; y < matrix.size; y++)
      for (let x = 0; x < matrix.size; x++) hash.update(matrix.getModule(x, y) ? '1' : '0');
    expect(hash.digest('hex')).toBe(digest);
  });

  it('encodes an otpauth URI into a square matrix with finder patterns', () => {
    const qr = qrcodegenTyped.QrCode.encodeText(
      'otpauth://totp/Platform:user@example.test?secret=JBSWY3DPEHPK3PXP&issuer=Platform',
      qrcodegenTyped.QrCode.Ecc.MEDIUM,
    );
    expect(qr.size).toBeGreaterThanOrEqual(21);
    for (let index = 0; index < qr.size; index += 1) {
      expect(qr.getModule(0, index)).toBeTypeOf('boolean');
      expect(qr.getModule(index, 0)).toBeTypeOf('boolean');
    }
    expect(qr.getModule(0, 0)).toBe(true);
    expect(qr.getModule(6, 6)).toBe(true);
    expect(qr.getModule(0, 6)).toBe(true);
    expect(qr.getModule(6, 0)).toBe(true);
  });
});
