/** Browser permission failures leave the caller's content available for manual copy. */
export async function writeClipboardText(value: string): Promise<boolean> {
  try {
    const clipboard = navigator.clipboard;
    if (!clipboard?.writeText) return false;
    await clipboard.writeText(value);
    return true;
  } catch {
    return false;
  }
}
