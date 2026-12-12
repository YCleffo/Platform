const maxMetadataBytes = 4 * 1024 * 1024;
const maxArtworkBytes = 2 * 1024 * 1024;
const imageTypes = new Set(['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
const decoder = new TextDecoder();

function artwork(bytes: Uint8Array<ArrayBuffer>, mime: string): Blob | null {
  return imageTypes.has(mime) && bytes.length > 0 && bytes.length <= maxArtworkBytes
    ? new Blob([bytes], { type: mime })
    : null;
}

function safeSize(bytes: Uint8Array, offset: number): number {
  let size = 0;
  for (const byte of bytes.subarray(offset, offset + 4)) {
    if (byte >= 128) return 0;
    size = size * 128 + byte;
  }
  return size;
}

function id3Picture(frame: Uint8Array<ArrayBuffer>): Blob | null {
  const encoding = frame[0];
  if (encoding === undefined || encoding > 3) return null;
  const mimeEnd = frame.indexOf(0, 1);
  if (mimeEnd < 0 || mimeEnd + 2 >= frame.length) return null;
  const mime = decoder.decode(frame.subarray(1, mimeEnd)).toLowerCase();
  const step = encoding === 1 || encoding === 2 ? 2 : 1;
  for (let start = mimeEnd + 2; start <= frame.length - step; start += step) {
    if (frame[start] === 0 && (step === 1 || frame[start + 1] === 0)) {
      return artwork(frame.subarray(start + step), mime);
    }
  }
  return null;
}

function mp3Artwork(bytes: Uint8Array<ArrayBuffer>, view: DataView): Blob | null {
  const version = bytes[3];
  // Unsupported tag transforms and extended headers fall back to the file icon.
  if ((version !== 3 && version !== 4) || (bytes[5]! & 0xc0) !== 0) return null;
  const limit = Math.min(bytes.length, 10 + safeSize(bytes, 6));
  for (let offset = 10; offset + 10 <= limit;) {
    const size = version === 4 ? safeSize(bytes, offset + 4) : view.getUint32(offset + 4);
    const end = offset + 10 + size;
    if (!size || end > limit) break;
    if (bytes[offset + 9] === 0 && decoder.decode(bytes.subarray(offset, offset + 4)) === 'APIC') {
      const image = id3Picture(bytes.subarray(offset + 10, end));
      if (image) return image;
    }
    offset = end;
  }
  return null;
}

function flacPicture(bytes: Uint8Array<ArrayBuffer>, start: number, end: number, view: DataView) {
  if (start + 32 > end) return null;
  const mimeStart = start + 8;
  const descriptionSizeAt = mimeStart + view.getUint32(start + 4);
  if (descriptionSizeAt + 24 > end) return null;
  const dataSizeAt = descriptionSizeAt + 20 + view.getUint32(descriptionSizeAt);
  if (dataSizeAt + 4 > end) return null;
  const dataStart = dataSizeAt + 4;
  const dataEnd = dataStart + view.getUint32(dataSizeAt);
  if (dataEnd > end) return null;
  const mime = decoder.decode(bytes.subarray(mimeStart, descriptionSizeAt)).toLowerCase();
  return artwork(bytes.subarray(dataStart, dataEnd), mime);
}

function flacArtwork(bytes: Uint8Array<ArrayBuffer>, view: DataView): Blob | null {
  for (let offset = 4; offset + 4 <= bytes.length;) {
    const header = view.getUint32(offset);
    const start = offset + 4;
    const end = start + (header & 0xffffff);
    if (end > bytes.length) break;
    if (((header >>> 24) & 0x7f) === 6) {
      const image = flacPicture(bytes, start, end, view);
      if (image) return image;
    }
    if (header >>> 31) break;
    offset = end;
  }
  return null;
}

/** Read bounded, embedded raster artwork from local ID3v2 or FLAC metadata. */
export async function readAudioArtwork(file: Blob): Promise<Blob | null> {
  const header = new Uint8Array(await file.slice(0, 10).arrayBuffer());
  if (header.length < 10) return null;
  const type = decoder.decode(header.subarray(0, 4));
  if (!type.startsWith('ID3') && type !== 'fLaC') return null;
  const length =
    type === 'fLaC' ? maxMetadataBytes : Math.min(10 + safeSize(header, 6), maxMetadataBytes);
  const content = await file.slice(0, length).arrayBuffer();
  const bytes = new Uint8Array(content);
  const view = new DataView(content);
  return type === 'fLaC' ? flacArtwork(bytes, view) : mp3Artwork(bytes, view);
}
