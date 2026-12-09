<script setup lang="ts">
import { computed } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { useEducationI18n } from './i18n';

const props = defineProps<{
  groupId: string;
  active: 'roster' | 'attendance' | 'journal' | 'activities' | 'homework';
}>();
const auth = useAdminAuthStore();
const { t } = useEducationI18n();
const tabs = computed<AppTabItem[]>(() => {
  if (!props.groupId) return [];
  const id = props.groupId;
  const managePeople = auth.can('education.people.manage');
  return [
    ...(managePeople
      ? [
          {
            value: 'roster',
            label: t('education.groupStudents'),
            to: { name: 'education-group', params: { id } },
          },
          {
            value: 'attendance',
            label: t('education.attendance'),
            to: { name: 'education-group-attendance', params: { id } },
          },
          {
            value: 'journal',
            label: t('education.openJournal'),
            to: { name: 'education-group-journal', params: { id } },
          },
        ]
      : []),
    ...(auth.can('education.activities.manage')
      ? [
          {
            value: 'activities',
            label: t('education.activities'),
            to: { name: 'education-group-activities', params: { id } },
          },
        ]
      : []),
    ...(auth.can('education.homework.manage')
      ? [
          {
            value: 'homework',
            label: t('education.homework'),
            to: { name: 'education-homework', query: { groupId: id } },
          },
        ]
      : []),
  ];
});
</script>

<template>
  <AppTabs
    v-if="tabs.length"
    :model-value="active"
    :items="tabs"
    :label="t('education.groupSections')"
  />
</template>
