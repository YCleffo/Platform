import { computed, reactive } from 'vue';

function emptySession() {
  return { organizationId: '', displayName: null as string | null, timezone: 'UTC', personId: '' };
}

export const studentSession = reactive(emptySession());

export function clearStudentSession() {
  Object.assign(studentSession, emptySession());
}

export const studentRunnerContext = computed(() => ({
  organizationId: studentSession.organizationId,
  participantPersonId: studentSession.personId,
  embedded: true,
}));
