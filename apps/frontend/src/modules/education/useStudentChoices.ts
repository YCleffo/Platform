import type { Student } from './educationTypes';
import { educationApi } from './api';
import { useEducationChoices } from './useEducationChoices';

export function useStudentChoices(
  groupId: () => string | null | undefined = () => null,
  enabled: () => boolean = () => true,
) {
  const { items: students, ...choices } = useEducationChoices<Student>(
    (org, offset, signal, search) => {
      const group = groupId();
      return group
        ? educationApi.groupStudents(org, group, offset, signal, search)
        : educationApi.students(org, offset, signal, search);
    },
    { context: groupId, enabled, searchLimit: 160 },
  );
  return { ...choices, students };
}
