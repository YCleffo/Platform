const objectUrlLifetimeMs = 1000;

export function downloadFromUrl(source: string | URL, name: string): void {
  const url = new URL(source, document.baseURI);
  if (!['http:', 'https:', 'blob:'].includes(url.protocol) || url.username || url.password) {
    throw new Error('Invalid download URL');
  }

  const anchor = document.createElement('a');
  anchor.href = url.href;
  anchor.download = name;
  anchor.rel = 'noopener noreferrer';
  anchor.referrerPolicy = 'no-referrer';
  document.body.append(anchor);
  try {
    anchor.click();
  } finally {
    anchor.remove();
  }
}

/** Release automatically after download handoff, or sooner when its owner closes. */
export function downloadBlob(blob: Blob, name: string): () => void {
  const url = URL.createObjectURL(blob);
  let timer: ReturnType<typeof setTimeout> | undefined;
  function release(): void {
    if (timer === undefined) return;
    clearTimeout(timer);
    timer = undefined;
    URL.revokeObjectURL(url);
  }
  try {
    downloadFromUrl(url, name);
    timer = setTimeout(release, objectUrlLifetimeMs);
  } catch (error) {
    URL.revokeObjectURL(url);
    throw error;
  }
  return release;
}
