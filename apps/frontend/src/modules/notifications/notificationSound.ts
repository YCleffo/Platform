let context: AudioContext | null = null;
let lastPlayedAt = 0;

function audioContext(): AudioContext | null {
  if (typeof AudioContext === 'undefined') return null;
  try {
    context ??= new AudioContext();
    return context;
  } catch {
    return null;
  }
}

/**
 * Single shared notification sound controller for all tabs.
 *
 * Browsers may keep the context suspended until a user gesture; that state is
 * respected instead of trying to bypass autoplay policies.
 */
export function playNotificationSound(): void {
  if (
    typeof document === 'undefined' ||
    document.visibilityState !== 'visible' ||
    !document.hasFocus()
  ) {
    return;
  }
  const now = performance.now();
  if (now - lastPlayedAt < 1500) return;
  const mediaPlaying = Array.from(document.querySelectorAll('audio, video')).some(
    (element) => !(element as HTMLMediaElement).paused,
  );
  if (mediaPlaying) return;
  const ctx = audioContext();
  if (!ctx || ctx.state === 'closed') return;
  if (ctx.state === 'suspended') {
    void ctx.resume().catch(() => undefined);
    return;
  }
  lastPlayedAt = now;
  const oscillator = ctx.createOscillator();
  const gain = ctx.createGain();
  oscillator.type = 'sine';
  oscillator.frequency.setValueAtTime(880, ctx.currentTime);
  gain.gain.setValueAtTime(0.0001, ctx.currentTime);
  gain.gain.exponentialRampToValueAtTime(0.08, ctx.currentTime + 0.02);
  gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.18);
  oscillator.connect(gain);
  gain.connect(ctx.destination);
  oscillator.start();
  oscillator.stop(ctx.currentTime + 0.2);
  oscillator.addEventListener('ended', () => {
    oscillator.disconnect();
    gain.disconnect();
  });
}
