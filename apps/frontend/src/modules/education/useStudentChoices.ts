import { computed, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import type { Student } from './educationTypes';
import { educationApi } from './api';
import { useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';

export function useStudentChoices(
  groupId: () => string | null | undefined = () => null,
  enabled: () => boolean = () => true,
) {
  const workspace = useEducationWorkspace();
  const scope = computed(() =>
    [coreAdminSessionEpoch.value, workspace.organizationId, workspace.revision, groupId()].join(
      ':',
    ),
  );
  const search = ref('');
  const term = computed(() => [...search.value.trim()].slice(0, 160).join(''));
  const query = ref('');
  const offset = ref(0);
  const students = shallowRef<Student[]>([]);
  const next = ref<number | null>(null);
  function reset() {
    offset.value = 0;
    students.value = [];
    next.value = null;
  }
  watch(
    [scope, enabled],
    () => {
      search.value = '';
      query.value = '';
      reset();
    },
    { flush: 'sync' },
  );
  watch(
    term,
    (value, _, cleanup) => {
      reset();
      if (!value) {
        query.value = '';
        return;
      }
      const timer = setTimeout(() => {
        query.value = value;
      }, 250);
      cleanup(() => clearTimeout(timer));
    },
    { flush: 'sync' },
  );

  const page = useEducationResource(
    (org, signal) => {
      const group = groupId();
      return group
        ? educationApi.groupStudents(org, group, offset.value, signal, query.value)
        : educationApi.students(org, offset.value, signal, query.value);
    },
    [scope, offset, query],
    () => enabled() && term.value === query.value,
  );
  watch(
    page.data,
    (value) => {
      if (!value) return;
      const rows = value.offset ? [...students.value, ...value.items] : value.items;
      students.value = [...new Map(rows.map((student) => [student.id, student])).values()];
      next.value = value.nextOffset;
    },
    { flush: 'sync' },
  );
  const loading = computed(() => page.loading.value || term.value !== query.value);
  const hasMore = computed(() => next.value !== null);
  function loadMore() {
    if (!loading.value && next.value !== null && !page.error.value) offset.value = next.value;
  }
  return {
    scope,
    search,
    students,
    loading,
    error: page.error,
    refresh: page.refresh,
    hasMore,
    loadMore,
  };
}
