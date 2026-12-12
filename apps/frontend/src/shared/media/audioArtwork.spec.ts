import { describe, expect, it } from 'vitest';
import { readAudioArtwork } from './audioArtwork';

const text = new TextEncoder();
const picture = Uint8Array.of(0xff, 0xd8, 0xff, 0xd9);

function mp3(mime: string): Blob {
  const body = Uint8Array.of(0, ...text.encode(mime), 0, 3, 0, ...picture);
  const frame = Uint8Array.of(...text.encode('APIC'), 0, 0, 0, body.length, 0, 0, ...body);
  const header = Uint8Array.of(...text.encode('ID3'), 3, 0, 0, 0, 0, 0, frame.length);
  return new Blob([header, frame], { type: 'audio/mpeg' });
}

function flac(truncated = false): Blob {
  const mime = text.encode('image/jpeg');
  const body = new Uint8Array(32 + mime.length + picture.length);
  const view = new DataView(body.buffer);
  view.setUint32(0, 3);
  view.setUint32(4, mime.length);
  body.set(mime, 8);
  view.setUint32(28 + mime.length, picture.length);
  body.set(picture, 32 + mime.length);
  const header = Uint8Array.of(...text.encode('fLaC'), 0x86, 0, 0, body.length);
  return new Blob([header, truncated ? body.subarray(0, body.length - 1) : body], {
    type: 'audio/flac',
  });
}

describe('local audio artwork', () => {
  it.each([mp3('image/jpeg'), flac()])('reads the embedded raster bytes', async (file) => {
    const cover = await readAudioArtwork(file);
    expect(cover?.type).toBe('image/jpeg');
    expect(new Uint8Array(await cover!.arrayBuffer())).toEqual(picture);
  });

  it('ignores unsupported artwork and rejects truncated metadata safely', async () => {
    expect(await readAudioArtwork(mp3('image/svg+xml'))).toBeNull();
    expect(await readAudioArtwork(flac(true))).toBeNull();
    expect(await readAudioArtwork(new Blob(['ordinary WAV data']))).toBeNull();
  });
});
