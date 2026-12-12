import type { AssessmentQuestion } from '@/modules/activity/assessmentTypes';

export function assessmentMedia(value: unknown): AssessmentQuestion['media'] {
  if (typeof value !== 'object' || value === null || !('kind' in value) || !('url' in value))
    return;
  if ((value.kind !== 'audio' && value.kind !== 'video') || typeof value.url !== 'string') return;
  try {
    const url = new URL(value.url.trim());
    if (url.protocol !== 'https:' || url.username || url.password || url.href.length > 2048) return;
    return { kind: value.kind, url: url.href };
  } catch {
    return;
  }
}
