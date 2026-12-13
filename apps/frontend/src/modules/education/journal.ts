import type { JournalStudentResult } from './educationTypes';

export function resultStatusKey(status: string): string {
  if (status === 'pending') return 'notAssessed';
  if (status === 'needs_support') return 'needsSupport';
  return status;
}

export function resultStatusTone(status: string): string {
  return status === 'needs_support' ? 'cancelled' : status;
}

export function summarizeJournal(results: readonly JournalStudentResult[]) {
  let present = 0;
  let absences = 0;
  let mastered = 0;
  let needsSupport = 0;
  for (const entry of results) {
    if (entry.attendance === 'present') present++;
    if (entry.attendance === 'absent') absences++;
    if (entry.status === 'mastered') mastered++;
    if (entry.status === 'needs_support') needsSupport++;
  }
  const recorded = present + absences;
  return {
    present,
    absences,
    recorded,
    mastered,
    needsSupport,
    percent: recorded ? Math.round((present * 100) / recorded) : null,
  };
}
