export function readMediaPosition(element: HTMLMediaElement, durationHint = 0) {
  const duration =
    Number.isFinite(element.duration) && element.duration > 0 ? element.duration : durationHint;
  const buffered =
    duration > 0 && element.buffered.length
      ? Math.min(1, element.buffered.end(element.buffered.length - 1) / duration)
      : 0;
  return { currentTime: element.currentTime, duration, buffered };
}
