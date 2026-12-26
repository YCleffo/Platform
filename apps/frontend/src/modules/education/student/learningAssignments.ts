import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { studentPortalApi, type StudentAssignment } from './api';
import { studentSession } from './session';

export function isLearningAssignmentOpen(assignment: StudentAssignment): boolean {
  const now = Date.now();
  return (
    (!assignment.opensAt || Date.parse(assignment.opensAt) <= now) &&
    (!assignment.dueAt || Date.parse(assignment.dueAt) >= now)
  );
}

export type StudentActivityCode = 'platform-typing' | 'platform-logic';

export function useLearningAssignments(
  code: () => StudentActivityCode,
  homeworkId: () => string,
  enabled: () => boolean,
) {
  const route = useRoute();
  const id = computed(() =>
    typeof route.query.assignment === 'string' ? route.query.assignment : '',
  );
  const resource = useOrganizationResource(
    () => (homeworkId() || !enabled() ? '' : studentSession.organizationId),
    (org, signal) => studentPortalApi.activityConfig(org, code(), signal),
    [code],
  );
  const items = computed(
    () =>
      resource.data.value?.assignments.filter(
        (assignment) => assignment.origin === 'learning' && assignment.activityCode === code(),
      ) ?? [],
  );
  const selected = computed(
    () => items.value.find((assignment) => assignment.id === id.value) ?? null,
  );
  const allowed = computed(
    () => !id.value || (!!selected.value && isLearningAssignmentOpen(selected.value)),
  );
  return { ...resource, id, items, selected, allowed };
}
