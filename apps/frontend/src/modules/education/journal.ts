import type { JournalEntry, JournalStudentResult } from './educationTypes';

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

/** The latest known name of everyone who took part in the lessons, in alphabetical order. */
export function journalRoster(lessons: readonly JournalEntry[], locale: string) {
  return [
    ...new Map(
      lessons.flatMap(({ results }) =>
        results.map(({ studentId, name }) => [studentId, { id: studentId, name }] as const),
      ),
    ).values(),
  ].sort((a, b) => a.name.localeCompare(b.name, locale));
}

export function summarizeStudents(lessons: readonly JournalEntry[]) {
  const byStudent = new Map<string, JournalStudentResult[]>();
  for (const result of lessons.flatMap(({ results }) => results)) {
    const results = byStudent.get(result.studentId);
    if (results) results.push(result);
    else byStudent.set(result.studentId, [result]);
  }
  return new Map([...byStudent].map(([id, results]) => [id, summarizeJournal(results)]));
}
