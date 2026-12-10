<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Pencil, Trash2 } from '@/shared/ui/icons';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { roleVariant } from './accountPresentation';
import type { CommercialMembership } from '@/shared/types';

defineProps<{
  memberships: CommercialMembership[];
  manageableIds: string[];
  removableIds: string[];
}>();

const emit = defineEmits<{
  'change-role': [membership: CommercialMembership];
  remove: [membership: CommercialMembership];
}>();

const { t, locale } = useI18n();

const columns = computed<AppDataTableColumn<CommercialMembership>[]>(() => [
  { key: 'email', label: t('auth.email') },
  { key: 'role', label: t('invitations.role') },
]);

const rowKey = (row: CommercialMembership): string => row.id;
</script>

<template>
  <AppDataTable
    :columns="columns"
    :rows="memberships"
    :row-key="rowKey"
    :label="t('account.membersTitle')"
    mobile-layout="list"
    row-class="member"
  >
    <template #cell-email="{ row }">
      <div class="member__identity">
        <span class="member__email">{{ row.email }}</span>
        <span class="member__since">
          {{ t('account.memberSince') }} {{ formatDateTime(row.created_at, locale) }}
        </span>
      </div>
    </template>

    <template #cell-role="{ row }">
      <AppBadge :variant="roleVariant(row.role)">
        {{ t(`cabinet.role_${row.role}`) }}
      </AppBadge>
    </template>

    <template #actions="{ row }">
      <AppIconButton
        v-if="manageableIds.includes(row.id)"
        :label="t('account.changeRole')"
        @click="emit('change-role', row)"
      >
        <Pencil
          :size="18"
          aria-hidden="true"
        />
      </AppIconButton>
      <AppIconButton
        v-if="removableIds.includes(row.id)"
        :label="t('account.removeMember')"
        @click="emit('remove', row)"
      >
        <Trash2
          :size="18"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>
  </AppDataTable>
</template>

<style scoped>
.member__identity {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
}

.member__email {
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  overflow-wrap: anywhere;
}

.member__since {
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
